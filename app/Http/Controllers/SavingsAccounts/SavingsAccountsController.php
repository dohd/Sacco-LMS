<?php

namespace App\Http\Controllers\SavingsAccounts;

use App\Http\Controllers\Controller;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Memberships\Member;
use App\Models\Savings\SavingsAccount;
use App\Models\Savings\SavingsProduct;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class SavingsAccountsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->requireSaccoPermission('manage-savings-accounts');
            $this->rejectSystemFields($request, ['status']);
            return $next($request);
        })->except(['index', 'show']);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $query = SavingsAccount::latest();
        if (!$this->hasSaccoPermission('manage-savings-accounts')) {
            $this->requireSaccoPermission('view-own-savings');
            $query->whereIn('member_id', Member::where('user_id', auth()->id())->select('id'));
        }
        $savingsAccounts = $query->get();

        return view('savings_accounts.index', compact('savingsAccounts'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $savingsProducts = SavingsProduct::all();
        $depositAccounts = ChartOfAccount::cashAndBank()->orderBy('code')->get();

        return view('savings_accounts.create', compact('savingsProducts', 'depositAccounts'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'savings_product_id' => ['required', 'integer', 'exists:savings_products,id'],
            'opened_date' => ['required', 'date', 'before_or_equal:today'],
            'fixed_deposit_term_months' => ['nullable', 'integer', 'min:1'],
            'initial_deposit_amount' => ['nullable', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'deposit_account_id' => ['nullable', 'integer', 'exists:chart_of_accounts,id'],
        ]);

        try {
            $savingsAccount = DB::transaction(function () use ($validated) {

                $member = Member::find($validated['member_id']);

                if (!$member) {
                    throw ValidationException::withMessages([
                        'member_id' => 'The selected member does not exist.'
                    ]);
                }

                $product = SavingsProduct::where('id', $validated['savings_product_id'])
                    ->where('is_active', true)
                    ->first();

                if (!$product) {
                    throw ValidationException::withMessages([
                        'savings_product_id' => 'The selected savings product is not active.'
                    ]);
                }

                $isFixedDeposit = $product->product_type === 'fixed_deposit';
                $termMonths = (int) ($validated['fixed_deposit_term_months'] ?? 0);
                $initialDeposit = round((float) ($validated['initial_deposit_amount'] ?? 0), 2);
                if ($isFixedDeposit) {
                    if ($product->interest_frequency !== 'at_maturity') {
                        throw ValidationException::withMessages(['savings_product_id' => 'Fixed-deposit products must calculate interest at maturity.']);
                    }
                    if ($termMonths < (int) $product->minimum_term_months ||
                        ($product->maximum_term_months && $termMonths > (int) $product->maximum_term_months)) {
                        throw ValidationException::withMessages(['fixed_deposit_term_months' => 'Select a term within the fixed-deposit product limits.']);
                    }
                    if ($initialDeposit < (float) $product->minimum_balance ||
                        (!is_null($product->maximum_balance) && $initialDeposit > (float) $product->maximum_balance)) {
                        throw ValidationException::withMessages(['initial_deposit_amount' => 'The opening deposit must be within the product balance limits.']);
                    }
                    $depositAccount = ChartOfAccount::cashAndBank()->whereKey($validated['deposit_account_id'] ?? null)->first();
                    if (!$depositAccount) {
                        throw ValidationException::withMessages(['deposit_account_id' => 'Select the cash or bank account that receives the opening deposit.']);
                    }
                }

                if ($member->status !== 'active' || !$member->is_active) {
                    throw ValidationException::withMessages(['member_id' => 'A savings account can only be opened for an active member.']);
                }

                if (\App\Models\Memberships\MemberExitRequest::where('member_id', $member->id)
                    ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['member_id' => 'A savings account cannot be opened while this member exit case is in progress.']);
                }

                $existingAccount = !$isFixedDeposit && SavingsAccount::where('member_id', $member->id)
                    ->where('savings_product_id', $product->id)
                    ->whereIn('status', ['active', 'frozen'])
                    ->exists();

                if ($existingAccount) {
                    throw ValidationException::withMessages([
                        'savings_product_id' => 'This member already has an account for this savings product.'
                    ]);
                }

                $savingsAccount = SavingsAccount::create([
                    'member_id' => $member->id,
                    'savings_product_id' => $product->id,
                    'account_number' => $this->generateSavingsAccountNumber(),
                    'ledger_balance' => 0,
                    'held_balance' => 0,
                    'available_balance' => 0,
                    'opened_date' => $validated['opened_date'],
                    'fixed_deposit_term_months' => $isFixedDeposit ? $termMonths : null,
                    'fixed_deposit_locked_principal' => $isFixedDeposit ? $initialDeposit : 0,
                    'fixed_deposit_interest_rate' => $isFixedDeposit ? $product->interest_rate : null,
                    'fixed_deposit_calculation_method' => $isFixedDeposit ? $product->interest_calculation_method : null,
                    'fixed_deposit_auto_rollover' => $isFixedDeposit ? (bool) $product->auto_rollover : null,
                    'fixed_deposit_rollover_option' => $isFixedDeposit && $product->auto_rollover ? $product->rollover_option : null,
                    'fixed_deposit_term_start_date' => $isFixedDeposit ? $validated['opened_date'] : null,
                    'fixed_deposit_maturity_date' => $isFixedDeposit
                        ? Carbon::parse($validated['opened_date'])->addMonthsNoOverflow($termMonths)->toDateString()
                        : null,
                    'opened_by' => Auth::id(),
                    'status' => 'active',
                ]);

                if ($isFixedDeposit) {
                    $transaction = \App\Models\Savings\SavingsTransaction::create([
                        'savings_account_id' => $savingsAccount->id,
                        'transaction_number' => 'SAV-TRX-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(6)),
                        'transaction_type' => 'deposit',
                        'direction' => 'credit',
                        'amount' => $initialDeposit,
                        'running_balance' => $initialDeposit,
                        'transaction_date' => $validated['opened_date'],
                        'value_date' => $validated['opened_date'],
                        'payment_method' => 'cash',
                        'deposit_account_id' => $depositAccount->id,
                        'external_reference' => 'fixed-deposit-opening:' . $savingsAccount->id,
                        'status' => 'confirmed',
                        'recorded_by' => Auth::id(),
                        'confirmed_by' => Auth::id(),
                        'confirmed_at' => now(),
                        'description' => 'Opening funding for fixed deposit account ' . $savingsAccount->account_number,
                    ]);
                    $savingsAccount->update([
                        'ledger_balance' => $initialDeposit,
                        'available_balance' => 0,
                        'last_transaction_date' => $validated['opened_date'],
                    ]);
                    app(\App\Services\JournalPostingService::class)->postSavingsDeposit($transaction);
                }

                return $savingsAccount;
            });

            return redirect()
                ->route('savings_accounts.index')
                ->with('success', 'Savings account opened successfully.');
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        } catch (Exception $e) {
            return errorHandler("Error opening savings account. Please try again.", $e);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(SavingsAccount $savingsAccount)
    {
        if (!$this->hasSaccoPermission('manage-savings-accounts')) {
            $this->requireSaccoPermission('view-own-savings');
            abort_unless(Member::where('id', $savingsAccount->member_id)
                ->where('user_id', auth()->id())->exists(), 403);
        }
        return view('savings_accounts.view', compact('savingsAccount'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(SavingsAccount $savingsAccount)
    {
        $savingsProducts = SavingsProduct::all();

        return view('savings_accounts.edit', compact('savingsAccount', 'savingsProducts'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, SavingsAccount $savingsAccount)
    {
        $validated = $request->validate([
            'savings_product_id' => ['required', 'integer', 'exists:savings_products,id'],
            'status' => ['sometimes', 'in:active,frozen,closed'],
            'closed_date' => ['nullable', 'date'],
            'closure_reason' => ['nullable', 'string'],
        ]);

        try {
            DB::transaction(function () use ($savingsAccount, $validated) {
                $savingsAccount = SavingsAccount::whereKey($savingsAccount->id)->lockForUpdate()->firstOrFail();
                $validated['status'] = $validated['status'] ?? $savingsAccount->status;

                $product = SavingsProduct::where('id', $validated['savings_product_id'])
                    ->when($validated['savings_product_id'] != $savingsAccount->savings_product_id,
                        fn ($query) => $query->where('is_active', true))->first();

                if (!$product) {
                    throw ValidationException::withMessages([
                        'savings_product_id' => 'The selected savings product is not active.'
                    ]);
                }

                if ($savingsAccount->savingsProduct && $savingsAccount->savingsProduct->product_type === 'fixed_deposit' &&
                    $savingsAccount->savings_product_id != $product->id) {
                    throw ValidationException::withMessages([
                        'savings_product_id' => 'A fixed-deposit account cannot be switched to another product.'
                    ]);
                }

                /*
                 * A closed account should not be reopened through
                 * a normal update without an explicit workflow.
                 */
                if ($savingsAccount->status === 'closed' && $validated['status'] !== 'closed') {
                    throw ValidationException::withMessages([
                        'status' => 'A closed savings account cannot be reopened.'
                    ]);
                }

                /*
                 * Closing an account requires a closure date and reason.
                 */
                if ($validated['status'] === 'closed') {

                    if (empty($validated['closed_date'])) {
                        throw ValidationException::withMessages([
                            'closed_date' => 'A closure date is required when closing an account.'
                        ]);
                    }

                    if (empty($validated['closure_reason'])) {
                        throw ValidationException::withMessages([
                            'closure_reason' => 'A closure reason is required when closing an account.'
                        ]);
                    }

                    /*
                     * Do not allow an account with money to be closed.
                     */
                    if ((float) $savingsAccount->ledger_balance != 0 || (float) $savingsAccount->held_balance != 0 || \App\Models\Savings\SavingsWithdrawal::where('savings_account_id', $savingsAccount->id)->whereIn('status', ['pending', 'approved'])->exists()) {
                        throw ValidationException::withMessages([
                            'status' => 'An account with an outstanding balance cannot be closed.'
                        ]);
                    }

                    $savingsAccount->closed_by = Auth::id();
                }

                /*
                 * Clear closure information when the account is not closed.
                 */
                if ($validated['status'] !== 'closed') {
                    $savingsAccount->closed_date = null;
                    $savingsAccount->closed_by = null;
                    $savingsAccount->closure_reason = null;
                }

                $savingsAccount->savings_product_id = $validated['savings_product_id'];
                $savingsAccount->status = $validated['status'];

                if ($validated['status'] === 'closed') {
                    $savingsAccount->closed_date = $validated['closed_date'];
                    $savingsAccount->closure_reason = $validated['closure_reason'];
                }

                $savingsAccount->save();
            });

            return redirect()
                ->route('savings_accounts.show', $savingsAccount->id)
                ->with('success', 'Savings account updated successfully.');
        } catch (Exception $e) {
            return errorHandler("Error updating savings account. Please try again.", $e);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    public function transition(Request $request, SavingsAccount $savingsAccount)
    {
        $validated = $request->validate(['action' => ['required', 'in:freeze,unfreeze,close'],
            'closure_reason' => ['required_if:action,close', 'nullable', 'string', 'max:1000']]);
        return DB::transaction(function () use ($request, $savingsAccount, $validated) {
            $account = SavingsAccount::whereKey($savingsAccount->id)->lockForUpdate()->firstOrFail();
            $action = $validated['action'];
            $allowed = $action === 'freeze' ? ['active'] : ($action === 'unfreeze' ? ['frozen'] : ['active', 'frozen']);
            if (!in_array($account->status, $allowed, true)) {
                throw ValidationException::withMessages(['action' => 'Invalid account status transition.']);
            }
            $request->merge(['savings_product_id' => $account->savings_product_id,
                'status' => ['freeze' => 'frozen', 'unfreeze' => 'active', 'close' => 'closed'][$action],
                'closed_date' => today()->toDateString()]);
            return $this->update($request, $account);
        });
    }

    private function generateSavingsAccountNumber()
    {
        do {
            $number = 'SAV-ACC-' . date('Y') . '-' . str_pad((SavingsAccount::max('id') ?? 0) + 1, 6, '0', STR_PAD_LEFT);
        } while (SavingsAccount::where('account_number', $number)->exists());

        return $number;
    }
}
