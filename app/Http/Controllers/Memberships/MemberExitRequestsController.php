<?php

namespace App\Http\Controllers\Memberships;

use App\Http\Controllers\Controller;
use App\Models\Memberships\Member;
use App\Models\Memberships\MemberExitRequest;
use App\Models\Savings\SavingsAccount;
use App\Models\Savings\SavingsProduct;
use App\Models\Savings\SavingsTransaction;
use App\Models\Savings\SavingsWithdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberExitRequestsController extends Controller
{
    public function index()
    {
        $this->requireSaccoPermission('manage-member-exits');
        $exitRequests = MemberExitRequest::with('member')->latest()->paginate(25);
        return view('member_exits.index', compact('exitRequests'));
    }

    public function create()
    {
        $this->requireSaccoPermission('manage-member-exits');
        $members = Member::where('status', 'active')->orderBy('last_name')->orderBy('first_name')->get();
        return view('member_exits.create', compact('members'));
    }

    public function store(Request $request)
    {
        $this->requireSaccoPermission('manage-member-exits');
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'notice_received_on' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $exit = DB::transaction(function () use ($validated) {
            $member = Member::whereKey($validated['member_id'])->lockForUpdate()->firstOrFail();
            if ($member->status !== 'active' || !$member->is_active) {
                throw ValidationException::withMessages(['member_id' => 'Only active members can be processed for exit.']);
            }
            if (MemberExitRequest::where('member_id', $member->id)
                ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
                throw ValidationException::withMessages(['member_id' => 'This member already has an exit case in progress.']);
            }
            $exit = MemberExitRequest::create([
                'request_number' => $this->generateRequestNumber(),
                'member_id' => $member->id,
                'notice_received_on' => $validated['notice_received_on'],
                'reason' => $validated['reason'] ?? null,
                'requested_by' => Auth::id(),
                'status' => 'pending_clearance',
            ]);
            $this->recordEvent($exit, 'notice_received', null, [
                'notice_received_on' => $exit->notice_received_on->toDateString(),
                'reason' => $exit->reason,
            ]);
            return $exit;
        });

        return redirect()->route('member_exits.show', $exit)->with('success', 'Member exit notice recorded. Complete clearance before approval.');
    }

    public function show(MemberExitRequest $memberExit)
    {
        $this->requireSaccoPermission('manage-member-exits');
        $memberExit->load(['member', 'withdrawals.savingsAccount.savingsProduct', 'events']);
        $accounts = SavingsAccount::with('savingsProduct')
            ->where('member_id', $memberExit->member_id)
            ->orderBy('id')->get();
        return view('member_exits.show', compact('memberExit', 'accounts'));
    }

    public function clear(Request $request, MemberExitRequest $memberExit)
    {
        $this->requireSaccoPermission('manage-member-exits');
        $validated = $request->validate(['clearance_notes' => ['required', 'string', 'max:4000']]);

        try {
            DB::transaction(function () use ($memberExit, $validated) {
                $exit = MemberExitRequest::whereKey($memberExit->id)->lockForUpdate()->firstOrFail();
                if (!in_array($exit->status, ['pending_clearance', 'pending_approval'], true)) {
                    throw ValidationException::withMessages(['exit' => 'Only open cases awaiting clearance or approval can be cleared.']);
                }
                [$accounts, $amount, $eligibleOn] = $this->settlementSnapshot($exit);
                if (Carbon::today()->lt($eligibleOn)) {
                    throw ValidationException::withMessages(['exit' => 'The exit notice period ends on ' . $eligibleOn->format('d M Y') . '.']);
                }

                $exit->update([
                    'status' => 'pending_approval',
                    'eligible_on' => $eligibleOn->toDateString(),
                    'settlement_amount' => $amount,
                    'clearance_notes' => $validated['clearance_notes'],
                    'cleared_by' => Auth::id(),
                    'cleared_at' => now(),
                ]);
                $this->recordEvent($exit, 'cleared', $amount, [
                    'eligible_on' => $eligibleOn->toDateString(),
                    'clearance_notes' => $validated['clearance_notes'],
                    'accounts' => $accounts->map(fn ($account) => [
                        'account_number' => $account->account_number,
                        'product' => optional($account->savingsProduct)->name,
                        'balance' => round((float) $account->ledger_balance, 2),
                    ])->values()->all(),
                ]);
            });
        } catch (\Throwable $e) {
            if ($e instanceof ValidationException) throw $e;
            return errorHandler('The exit clearance could not be saved. Please try again.', $e);
        }

        return redirect()->route('member_exits.show', $memberExit)->with('success', 'Clearance recorded. The case is ready for approval.');
    }

    public function approve(Request $request, MemberExitRequest $memberExit)
    {
        $this->requireSaccoPermission('manage-member-exits');
        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,mobile_money,bank_transfer,cheque'],
            'mobile_money_number' => ['nullable', 'string', 'max:50'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['nullable', 'string', 'max:100'],
        ]);
        $this->validatePaymentDetails($validated);

        try {
            DB::transaction(function () use ($memberExit, $validated) {
                $exit = MemberExitRequest::whereKey($memberExit->id)->lockForUpdate()->firstOrFail();
                if ($exit->status !== 'pending_approval') {
                    throw ValidationException::withMessages(['exit' => 'Only cleared exit cases can be approved.']);
                }
                if (empty($exit->eligible_on) || Carbon::today()->lt(Carbon::parse($exit->eligible_on))) {
                    throw ValidationException::withMessages(['exit' => 'The exit notice period has not elapsed.']);
                }

                [$accounts, $amount] = $this->settlementSnapshot($exit);
                if (round($amount, 2) !== round((float) $exit->settlement_amount, 2)) {
                    throw ValidationException::withMessages(['exit' => 'The member’s savings balance changed after clearance. Re-run clearance and review the updated amount.']);
                }

                $createdCount = 0;
                foreach ($accounts as $account) {
                    $balance = round((float) $account->ledger_balance, 2);
                    if ($balance <= 0) continue;

                    $transaction = SavingsTransaction::create([
                        'savings_account_id' => $account->id,
                        'transaction_number' => app(\App\Http\Controllers\SavingsTransactions\SavingsTransactionsController::class)->generateSavingsTransactionNumber(),
                        'transaction_type' => 'withdrawal',
                        'direction' => 'debit',
                        'amount' => $balance,
                        'running_balance' => $account->ledger_balance,
                        'transaction_date' => today()->toDateString(),
                        'value_date' => today()->toDateString(),
                        'payment_method' => $validated['payment_method'],
                        'status' => 'pending',
                        'recorded_by' => Auth::id(),
                        'description' => 'Member exit refund ' . $exit->request_number,
                    ]);

                    SavingsWithdrawal::create([
                        'savings_account_id' => $account->id,
                        'member_exit_request_id' => $exit->id,
                        'request_number' => $this->generateWithdrawalNumber(),
                        'amount' => $balance,
                        'penalty_amount' => 0,
                        'requested_date' => today()->toDateString(),
                        'payment_method' => $validated['payment_method'],
                        'mobile_money_number' => $validated['mobile_money_number'] ?? null,
                        'bank_account_number' => $validated['bank_account_number'] ?? null,
                        'bank_name' => $validated['bank_name'] ?? null,
                        'cheque_number' => $validated['cheque_number'] ?? null,
                        'requested_by' => Auth::id(),
                        'status' => 'pending',
                        'savings_transaction_id' => $transaction->id,
                        'reason' => 'Full BOSA deposit refund on member exit ' . $exit->request_number,
                    ]);
                    $createdCount++;
                }

                $exit->update([
                    'status' => 'approved',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                ]);
                $this->recordEvent($exit, 'approved', $amount, [
                    'payment_method' => $validated['payment_method'],
                    'withdrawals_created' => $createdCount,
                ]);
            });
        } catch (\Throwable $e) {
            if ($e instanceof ValidationException) throw $e;
            return errorHandler('The member exit settlement could not be approved. Please try again.', $e);
        }

        return redirect()->route('member_exits.show', $memberExit)->with('success', 'Settlement approved. The generated refunds now follow the savings withdrawal approval and payment workflow.');
    }

    public function reject(Request $request, MemberExitRequest $memberExit)
    {
        $this->requireSaccoPermission('manage-member-exits');
        $validated = $request->validate(['decision_reason' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($memberExit, $validated) {
            $exit = MemberExitRequest::whereKey($memberExit->id)->lockForUpdate()->firstOrFail();
            if (!in_array($exit->status, ['pending_clearance', 'pending_approval'], true)) {
                throw ValidationException::withMessages(['exit' => 'Only open exit cases can be rejected.']);
            }
            $exit->update([
                'status' => 'rejected', 'decision_reason' => $validated['decision_reason'],
                'rejected_by' => Auth::id(), 'rejected_at' => now(),
            ]);
            $this->recordEvent($exit, 'rejected', $exit->settlement_amount, [
                'decision_reason' => $validated['decision_reason'],
            ]);
        });
        return redirect()->route('member_exits.show', $memberExit)->with('success', 'Member exit case rejected.');
    }

    private function settlementSnapshot(MemberExitRequest $exit): array
    {
        $member = Member::whereKey($exit->member_id)->lockForUpdate()->firstOrFail();
        if ($member->status !== 'active' || !$member->is_active) {
            throw ValidationException::withMessages(['member' => 'Only active members can be processed for exit.']);
        }

        $accounts = SavingsAccount::with('savingsProduct')->where('member_id', $member->id)->lockForUpdate()->get();
        if ($accounts->isEmpty()) {
            throw ValidationException::withMessages(['accounts' => 'The member has no savings accounts to settle.']);
        }

        foreach ($accounts as $account) {
            $balance = round((float) $account->ledger_balance, 2);
            $product = $account->savingsProduct;
            if ($balance < 0) {
                throw ValidationException::withMessages(['accounts' => 'Savings account ' . $account->account_number . ' has a negative balance that must be reconciled before exit.']);
            }
            if ($balance > 0 && (!$product || !$product->refundable_on_member_exit)) {
                throw ValidationException::withMessages(['accounts' => 'Resolve the balance in savings account ' . $account->account_number . ' through its normal withdrawal process before clearing the exit.']);
            }
            if ($balance > 0 && $product->product_type === 'fixed_deposit') {
                throw ValidationException::withMessages(['accounts' => 'Fixed-deposit account ' . $account->account_number . ' must be settled under its maturity terms before the member exit can be completed.']);
            }
            if ($balance > 0 && $account->status !== 'active') {
                throw ValidationException::withMessages(['accounts' => 'Savings account ' . $account->account_number . ' with a balance must be active to settle.']);
            }
            if ((float) $account->held_balance > 0 || $account->holds()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['accounts' => 'Release all holds on savings account ' . $account->account_number . ' before settling the exit.']);
            }
            if ($balance > 0 && $account->withdrawals()->whereIn('status', ['pending', 'approved'])->exists()) {
                throw ValidationException::withMessages(['accounts' => 'Resolve existing withdrawal requests on account ' . $account->account_number . ' before settling the exit.']);
            }
        }

        $activeLoans = DB::table('loans')->where('member_id', $member->id)
            ->where(function ($query) {
                $query->whereNotIn('status', ['fully_paid', 'closed'])
                    ->orWhere('total_outstanding_balance', '>', 0);
            })->exists();
        if ($activeLoans) {
            throw ValidationException::withMessages(['clearance' => 'The member has an outstanding loan. Clear the loan before approving the deposit refund.']);
        }

        $openLoanApplications = DB::table('loan_applications')->where('member_id', $member->id)
            ->whereIn('status', ['draft', 'submitted', 'under_review', 'approved', 'deferred'])->exists();
        if ($openLoanApplications) {
            throw ValidationException::withMessages(['clearance' => 'The member has an open loan application. Resolve it before approving the deposit refund.']);
        }

        $unresolvedGuarantees = DB::table('loan_guarantors')->where('member_id', $member->id)
            ->whereIn('status', ['pending', 'accepted', 'held'])->exists();
        if ($unresolvedGuarantees) {
            throw ValidationException::withMessages(['clearance' => 'The member has an unresolved loan guarantee. Release or resolve it before approving the deposit refund.']);
        }

        $pendingOtherWithdrawals = SavingsWithdrawal::whereHas('savingsAccount', function ($query) use ($member) {
            $query->where('member_id', $member->id);
        })->whereNull('member_exit_request_id')->whereIn('status', ['pending', 'approved'])->exists();
        if ($pendingOtherWithdrawals) {
            throw ValidationException::withMessages(['clearance' => 'Resolve the member’s other pending savings withdrawals before exit clearance.']);
        }

        $pendingSavingsTransactions = \App\Models\Savings\SavingsTransaction::whereHas('savingsAccount', function ($query) use ($member) {
            $query->where('member_id', $member->id);
        })->where('status', 'pending')->exists();
        if ($pendingSavingsTransactions) {
            throw ValidationException::withMessages(['clearance' => 'Confirm, reject, or otherwise resolve pending savings transactions before exit clearance.']);
        }

        $eligibleOn = Carbon::parse($exit->notice_received_on)->startOfDay();
        foreach ($accounts as $account) {
            if ($account->savingsProduct && $account->savingsProduct->refundable_on_member_exit) {
                $productEligibleOn = Carbon::parse($exit->notice_received_on)
                    ->addDays((int) $account->savingsProduct->member_exit_notice_days)->startOfDay();
                if ($productEligibleOn->gt($eligibleOn)) $eligibleOn = $productEligibleOn;
            }
        }

        $amount = round((float) $accounts->sum(fn ($account) => max(0, (float) $account->ledger_balance)), 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['settlement_amount' => 'There are no refundable BOSA deposits to settle.']);
        }
        return [$accounts->filter(fn ($account) => $account->savingsProduct && $account->savingsProduct->refundable_on_member_exit), $amount, $eligibleOn];
    }

    private function validatePaymentDetails(array $data): void
    {
        if ($data['payment_method'] === 'mobile_money' && empty($data['mobile_money_number'])) {
            throw ValidationException::withMessages(['mobile_money_number' => 'Enter the mobile money number for the exit refund.']);
        }
        if ($data['payment_method'] === 'bank_transfer' && (empty($data['bank_account_number']) || empty($data['bank_name']))) {
            throw ValidationException::withMessages(['bank_account_number' => 'Enter both the bank name and account number for the exit refund.']);
        }
        if ($data['payment_method'] === 'cheque' && empty($data['cheque_number'])) {
            throw ValidationException::withMessages(['cheque_number' => 'Enter the cheque number for the exit refund.']);
        }
    }

    private function generateRequestNumber(): string
    {
        do { $number = 'EXIT-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(4)); }
        while (MemberExitRequest::where('request_number', $number)->exists());
        return $number;
    }

    private function generateWithdrawalNumber(): string
    {
        do { $number = 'WDR-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(4)); }
        while (SavingsWithdrawal::where('request_number', $number)->exists());
        return $number;
    }

    private function recordEvent(MemberExitRequest $exit, string $type, $amount = null, array $details = []): void
    {
        \App\Models\Memberships\MemberExitEvent::create([
            'member_exit_request_id' => $exit->id,
            'event_type' => $type,
            'actor_id' => Auth::id(),
            'settlement_amount' => $amount,
            'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }
}
