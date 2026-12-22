<?php

namespace App\Http\Controllers\LoanDisbursements;

use App\Http\Controllers\Controller;
use App\Models\LoanApplications\{Loan, LoanDisbursement, LoanRepayment, LoanRepaymentSchedule};
use App\Models\Accounting\ChartOfAccount;
use App\Models\Memberships\Member;
use App\Services\JournalPostingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoanDisbursementsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $action = $request->route()->getActionMethod();
            abort_if(in_array($action, ['create', 'store', 'destroy', 'submit', 'approve'], true),
                405, 'Disbursements are generated and approved through loan approval.');
            if (!in_array($action, ['index', 'show', 'loanShow'], true)) {
                $this->requireSaccoPermission($action === 'reverse' ? 'reverse-disbursement' : 'process-disbursement');
                $this->rejectSystemFields($request, ['loan_id', 'loan_application_id', 'gross_amount',
                    'deductions_amount', 'net_amount', 'disbursement_number', 'status']);
            }
            return $next($request);
        });
    }

    public function index()
    {
        $query = LoanDisbursement::latest();
        if (!$this->hasSaccoPermission('process-disbursement')) {
            $this->requireSaccoPermission('view-own-loan');
            $query->whereHas('loan', function ($loan) {
                $loan->whereIn('member_id', Member::where('user_id', auth()->id())->select('id'));
            });
        }
        $loanDisbursements = $query->get();
        return view('loan_disbursements.index', compact('loanDisbursements'));
    }

    public function show(LoanDisbursement $loanDisbursement)
    {
        if (!$this->hasSaccoPermission('process-disbursement')) {
            $this->requireSaccoPermission('view-own-loan');
            abort_unless($loanDisbursement->loan && Member::whereKey($loanDisbursement->loan->member_id)
                ->where('user_id', auth()->id())->exists(), 403);
        }
        return view('loan_disbursements.view', compact('loanDisbursement'));
    }

    public function edit(LoanDisbursement $loanDisbursement)
    {
        $this->requireState($loanDisbursement, ['approved']);
        $topUpQuote = null;
        if ($loanDisbursement->loanApplication && $loanDisbursement->loanApplication->top_up_loan_id) {
            $oldLoan = Loan::findOrFail($loanDisbursement->loanApplication->top_up_loan_id);
            $topUpQuote = app(\App\Services\LoanTopUpService::class)->quote(
                $oldLoan, Carbon::parse($loanDisbursement->disbursement_date)->toDateString()
            );
            $topUpQuote['net_disbursement'] = round((float) $loanDisbursement->gross_amount - $topUpQuote['settlement_amount'], 2);
        }
        $depositAccounts = ChartOfAccount::where('account_type', 'asset')
            ->where('is_active', true)
            ->where('is_postable', true)
            ->where('is_control_account', false)
            ->orderBy('code')
            ->get();
        return view('loan_disbursements.edit', compact('loanDisbursement', 'depositAccounts', 'topUpQuote'));
    }

    public function update(Request $request, LoanDisbursement $loanDisbursement)
    {
        $validated = $request->validate([
            'disbursement_method' => ['required', 'in:bank_transfer,mobile_money,cheque,cash,account_credit'],
            'disbursement_account_id' => [
                'required_unless:disbursement_method,account_credit',
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn($query) => $query
                    ->where('account_type', 'asset')
                    ->where('is_active', true)
                    ->where('is_postable', true)
                    ->where('is_control_account', false)),
            ],
            'transaction_reference' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['required_if:disbursement_method,cheque', 'nullable', 'string', 'max:255'],
            'cheque_date' => ['nullable', 'date'],
            'bank_name' => ['required_if:disbursement_method,bank_transfer', 'nullable', 'string', 'max:255'],
            'payee_name' => ['nullable', 'string', 'max:255'],
            'payee_national_id' => ['nullable', 'string', 'max:255'],
            'payee_phone' => ['required_if:disbursement_method,mobile_money', 'nullable', 'string', 'max:255'],
            'disbursement_date' => ['required', 'date'],
            'value_date' => ['nullable', 'date'],
            'collection_date' => ['nullable', 'date'],
            'postal_reference' => ['nullable', 'string', 'max:255'],
            'supporting_document' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string'],
        ]);
        DB::transaction(function () use ($loanDisbursement, $validated) {
            $record = LoanDisbursement::whereKey($loanDisbursement->id)->lockForUpdate()->firstOrFail();
            $this->requireState($record, ['approved']);
            if ($record->loanApplication && $record->loanApplication->top_up_loan_id) {
                $oldLoan = Loan::whereKey($record->loanApplication->top_up_loan_id)->lockForUpdate()->firstOrFail();
                $quote = app(\App\Services\LoanTopUpService::class)->quote(
                    $oldLoan, Carbon::parse($validated['disbursement_date'])->toDateString()
                );
                $net = round((float) $record->gross_amount - $quote['settlement_amount'], 2);
                if ($net <= 0) {
                    throw ValidationException::withMessages(['disbursement_date' => 'The existing loan payoff is equal to or greater than the replacement loan amount.']);
                }
                $validated['top_up_payoff_amount'] = $quote['settlement_amount'];
                $validated['net_amount'] = $net;
            }
            if ($validated['disbursement_method'] === 'account_credit') {
                $validated['disbursement_account_id'] = null;
            }
            $record->update($validated);
        });
        return redirect()->route('loan_disbursements.show', $loanDisbursement)->with('success', 'Payment details updated.');
    }

    public function process($id)
    {
        DB::transaction(function () use ($id) {
            $record = LoanDisbursement::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->requireState($record, ['approved', 'processing']);
            $loan = Loan::whereKey($record->loan_id)->lockForUpdate()->firstOrFail();
            if (!$record->loanApplication || $record->loanApplication->status !== 'approved'
                || $loan->loan_application_id != $record->loan_application_id) {
                throw ValidationException::withMessages(['disbursement' => 'An approved application and matching loan are required.']);
            }
            $external = in_array($record->disbursement_method, ['bank_transfer', 'mobile_money'], true);
            $status = $external && $record->status === 'approved' ? 'processing' : 'processed';
            if ($external && !$record->transaction_reference) {
                throw ValidationException::withMessages(['transaction_reference' => 'Save the payment reference before processing, then confirm settlement.']);
            }
            if ($status === 'processed') {
                if ((float) $loan->amount_disbursed > 0) {
                    throw ValidationException::withMessages(['disbursement' => 'This loan already has a posted disbursement.']);
                }
                $isTopUp = (bool) optional($record->loanApplication)->top_up_loan_id;
                if ($isTopUp) {
                    app(\App\Services\LoanTopUpService::class)->settleForDisbursement($record);
                }
                $firstDueDate = Carbon::parse($record->disbursement_date)->addMonthNoOverflow();
                $schedules = LoanRepaymentSchedule::where('loan_id', $loan->id)
                    ->orderBy('installment_number')
                    ->lockForUpdate()
                    ->get();
                foreach ($schedules as $schedule) {
                    $schedule->update(['due_date' => $firstDueDate->toDateString()]);
                    $firstDueDate->addMonthNoOverflow();
                }
                $loan->update(['amount_disbursed' => $record->gross_amount,
                    'disbursement_method' => $record->disbursement_method,
                    'disbursement_reference' => $record->transaction_reference,
                    'disbursement_date' => $record->disbursement_date,
                    'first_repayment_date' => $schedules->isNotEmpty() ? $schedules->first()->fresh()->due_date : null,
                    'maturity_date' => $schedules->isNotEmpty() ? $schedules->last()->fresh()->due_date : null,
                    'disbursed_by' => auth()->id()]);
            }
            $disbursementUpdate = ['status' => $status, 'processed_by' => auth()->id(), 'processed_at' => now()];
            if ($status === 'processed') {
                $disbursementUpdate['loan_balance_after'] = round((float) $loan->fresh()->total_outstanding_balance, 2);
            }
            $record->update($disbursementUpdate);
            if ($status === 'processed') {
                // Post the payout to the general ledger; any failure rolls back the disbursement.
                if (optional($record->loanApplication)->top_up_loan_id) {
                    app(JournalPostingService::class)->postLoanTopUpDisbursement($record->fresh());
                } else {
                    app(JournalPostingService::class)->postLoanDisbursement($record->fresh());
                }
            }
        });
        return back()->with('success', 'Disbursement processing updated.');
    }

    public function reverse($id)
    {
        $validated = request()->validate(['reversal_reason' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($id, $validated) {
            $record = LoanDisbursement::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->requireState($record, ['processed']);
            $loan = Loan::whereKey($record->loan_id)->lockForUpdate()->firstOrFail();
            if (optional($record->loanApplication)->top_up_loan_id) {
                throw ValidationException::withMessages(['disbursement' => 'A processed replacement loan cannot be reversed through the standard disbursement reversal. Contact an administrator to reverse the replacement and its payoff together.']);
            }
            if (LoanRepayment::where('loan_id', $loan->id)->whereIn('status', ['pending', 'confirmed'])->exists()) {
                throw ValidationException::withMessages(['disbursement' => 'Resolve repayments before reversing this disbursement.']);
            }
            $loan->update(['amount_disbursed' => 0, 'principal_balance' => 0, 'interest_balance' => 0,
                'fees_balance' => 0, 'penalty_balance' => 0, 'total_outstanding_balance' => 0,
                'status' => 'closed', 'closed_by' => auth()->id(), 'closed_date' => today(),
                'closure_reason' => $validated['reversal_reason']]);
            \App\Models\LoanApplications\LoanRepaymentSchedule::where('loan_id', $loan->id)
                ->update(['status' => 'waived', 'outstanding_amount' => 0]);
            app(\App\Services\LoanGuarantorService::class)->releaseForLoan($loan);
            $record->update(['status' => 'reversed', 'reversed_by' => auth()->id(),
                'reversed_at' => now(), 'reversal_reason' => $validated['reversal_reason']]);
            app(JournalPostingService::class)->reverseLoanDisbursement($record->fresh(), $validated['reversal_reason']);
        });
        return back()->with('success', 'Disbursement reversed and loan closed.');
    }

    private function requireState(LoanDisbursement $record, array $states): void
    {
        if (!in_array($record->status, $states, true)) {
            throw ValidationException::withMessages(['disbursement' => 'This action is not allowed in the current disbursement status.']);
        }
    }

    public function create() { abort(405); }
    public function store() { abort(405); }
    public function destroy() { abort(405); }
    public function submit() { abort(405); }
    public function approve() { abort(405); }
    public function loanShow($id) { return redirect()->route('loan_disbursements.show', $id); }

    public function generateDisbursementNumber()
    {
        do {
            $number = 'DIS-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(8));
        } while (LoanDisbursement::where('disbursement_number', $number)->exists());
        return $number;
    }
}
