<?php

namespace App\Http\Controllers\SavingsWithdrawals;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SavingsTransactions\SavingsTransactionsController;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Savings\SavingsAccount;
use App\Models\Savings\SavingsProduct;
use App\Models\Savings\SavingsTransaction;
use App\Models\Savings\SavingsWithdrawal;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Services\JournalPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SavingsWithdrawalsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->rejectSystemFields($request, ['status', 'savings_transaction_id', 'balance_before', 'balance_after', 'member_exit_request_id']);
            $action = $request->route()->getActionMethod();
            $staff = $this->hasSaccoPermission('approve-savings-withdrawal');
            if (!$staff && in_array($action, ['create', 'store', 'edit', 'update', 'index', 'show'], true)) {
                $this->requireSaccoPermission(in_array($action, ['index', 'show'], true) ? 'view-own-savings' : 'request-savings-withdrawal');
                $record = $request->route('savings_withdrawal') ?? $request->route('id');
                if ($record && !is_object($record)) {
                    $record = SavingsWithdrawal::findOrFail($record);
                }
                if ($record) {
                    $account = SavingsAccount::findOrFail($record->savings_account_id);
                    abort_unless($this->ownsMember($account->member_id), 403);
                }
                if ($request->filled('savings_account_id')) {
                    $account = SavingsAccount::findOrFail($request->input('savings_account_id'));
                    abort_unless($this->ownsMember($account->member_id), 403);
                }

            }
            return $next($request);
        });
    }

    private function visibleAccounts()
    {
        $query = SavingsAccount::query();
        if (!$this->hasSaccoPermission('approve-savings-withdrawal')) {
            $query->whereIn('member_id', \App\Models\Memberships\Member::where('user_id', auth()->id())->select('id'));
        }
        return $query;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $savingsWithdrawals = SavingsWithdrawal::whereIn('savings_account_id', $this->visibleAccounts()->select('id'))
            ->latest()
            ->get();

        return view('savings_withdrawals.index', compact('savingsWithdrawals'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        return view('savings_withdrawals.create');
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
            'savings_account_id' => ['required', 'integer', 'exists:savings_accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'requested_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:cash,mobile_money,bank_transfer,cheque'],
            'mobile_money_number' => ['nullable', 'string', 'max:50'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string'],
        ]);

        try {
            $withdrawal = DB::transaction(function () use ($validated) {

                $account = SavingsAccount::where('id', $validated['savings_account_id'])
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'A withdrawal cannot be requested from a ' . $account->status . ' savings account.'
                    ]);
                }

                if (\App\Models\Memberships\MemberExitRequest::where('member_id', $account->member_id)
                    ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['savings_account_id' => 'New withdrawal requests are paused while the member exit settlement is in progress.']);
                }

                $amount = round((float) $validated['amount'], 2);
                $availableBalance = round((float) $account->available_balance, 2);

                $product = SavingsProduct::find($account->savings_product_id);

                if (!$product) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'The savings product associated with this account was not found.'
                    ]);
                }

                if (!$product->allows_withdrawals && $product->product_type !== 'fixed_deposit') {
                    throw ValidationException::withMessages([
                        'amount' => 'Withdrawals are not allowed for this savings product.'
                    ]);
                }
                $penaltyAmount = 0.0;
                if ($product->product_type === 'fixed_deposit') {
                    $penaltyAmount = app(\App\Services\SavingsWithdrawalPolicy::class)
                        ->validate($product, now(), $account, $amount, false);
                }
                $totalAvailable = round((float) $account->ledger_balance - (float) $account->held_balance, 2);
                if ($amount > $availableBalance && $product->product_type !== 'fixed_deposit') {
                    throw ValidationException::withMessages([
                        'amount' => 'Insufficient available savings balance. Available balance is KES ' . number_format($availableBalance, 2)
                    ]);
                }
                if ($product->product_type === 'fixed_deposit' && $amount > $totalAvailable) {
                    throw ValidationException::withMessages(['amount' => 'The withdrawal exceeds the fixed-deposit balance.']);
                }

                if (
                    $validated['payment_method'] === 'mobile_money' &&
                    empty($validated['mobile_money_number'])
                ) {
                    throw ValidationException::withMessages([
                        'mobile_money_number' => 'Mobile money number is required for mobile money payments.'
                    ]);
                }

                if (
                    $validated['payment_method'] === 'bank_transfer' &&
                    (empty($validated['bank_account_number']) || empty($validated['bank_name']))
                ) {
                    throw ValidationException::withMessages([
                        'bank_account_number' => 'Bank account number and bank name are required for bank transfers.'
                    ]);
                }

                if (
                    $validated['payment_method'] === 'cheque' &&
                    empty($validated['cheque_number'])
                ) {
                    throw ValidationException::withMessages([
                        'cheque_number' => 'Cheque number is required for cheque payments.'
                    ]);
                }

                /*
                 * Create the pending savings transaction first because
                 * savings_transaction_id is mandatory on withdrawals.
                 *
                 * This transaction does NOT affect the account balance
                 * while it remains pending.
                 */
                $transaction = SavingsTransaction::create([
                    'savings_account_id' => $account->id,
                    'transaction_number' => app(SavingsTransactionsController::class)->generateSavingsTransactionNumber(),
                    'transaction_type' => 'withdrawal',
                    'direction' => 'debit',
                    'amount' => $amount,
                    'running_balance' => $account->ledger_balance,
                    'transaction_date' => $validated['requested_date'],
                    'value_date' => now()->toDateString(),
                    'payment_method' => $validated['payment_method'],
                    'status' => 'pending',
                    'recorded_by' => Auth::id(),
                    'description' => $validated['reason'] ?? null,
                ]);

                $withdrawal = SavingsWithdrawal::create([
                    'savings_account_id' => $account->id,
                    'request_number' => $this->generateWithdrawalRequestNumber(),
                    'amount' => $amount,
                    'penalty_amount' => $penaltyAmount,
                    'requested_date' => $validated['requested_date'],
                    'payment_method' => $validated['payment_method'],
                    'mobile_money_number' => $validated['mobile_money_number'] ?? null,
                    'bank_account_number' => $validated['bank_account_number'] ?? null,
                    'bank_name' => $validated['bank_name'] ?? null,
                    'cheque_number' => $validated['cheque_number'] ?? null,
                    'requested_by' => Auth::id(),
                    'status' => 'pending',
                    'savings_transaction_id' => $transaction->id,
                    'reason' => $validated['reason'] ?? null,
                ]);

                if ($product->product_type === 'fixed_deposit' && $account->fixed_deposit_maturity_date &&
                    \Carbon\Carbon::parse($account->fixed_deposit_maturity_date)->lte(today())) {
                    app(\App\Services\SavingsFixedDepositService::class)
                        ->processMaturities(\Carbon\Carbon::today(), (int) Auth::id());
                    $account->refresh();
                    if (!$product->allows_partial_withdrawals && $account->fixed_deposit_matured_at) {
                        $amount = round((float) $account->available_balance, 2);
                        $withdrawal->update(['amount' => $amount]);
                        $transaction->update(['amount' => $amount, 'running_balance' => $account->ledger_balance]);
                    }
                }

                return $withdrawal;
            });

            return redirect()
                ->route('savings_withdrawals.show', $withdrawal->id)
                ->with('success', 'Savings withdrawal request submitted successfully.');

        } catch (Exception $e) {

            return errorHandler(
                'Error submitting savings withdrawal request. Please try again.',
                $e
            );
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(SavingsWithdrawal $savingsWithdrawal)
    {
        $paymentAccounts = ChartOfAccount::cashAndBank()->orderBy('code')->get();
        return view('savings_withdrawals.view', compact('savingsWithdrawal', 'paymentAccounts'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(SavingsWithdrawal $savingsWithdrawal)
    {
        if ($savingsWithdrawal->member_exit_request_id) {
            return redirect()->route('savings_withdrawals.show', $savingsWithdrawal->id)
                ->with('error', 'Exit settlement withdrawals cannot be edited. Update the member exit case before approval.');
        }
        if ($savingsWithdrawal->status !== 'pending') {
            return redirect()->back()->with('error', 'Only withdrawal requests with pending status can be edited');
        }

        if (!request()->session()->hasOldInput()) {
            request()->merge($savingsWithdrawal->toArray());
            request()->flash();
        }

        return view('savings_withdrawals.edit', compact('savingsWithdrawal'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $withdrawal = SavingsWithdrawal::findOrFail($id);
        if ($withdrawal->member_exit_request_id) {
            throw ValidationException::withMessages(['withdrawal' => 'Exit settlement withdrawals cannot be edited.']);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'requested_date' => ['required', 'date'],
            'payment_method' => ['required', 'in:cash,mobile_money,bank_transfer,cheque'],
            'mobile_money_number' => ['nullable', 'string', 'max:50'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'cheque_number' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string'],
        ]);

        try {
            DB::transaction(function () use ($validated, $id) {

                $withdrawal = SavingsWithdrawal::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$withdrawal) {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Withdrawal request was not found.'
                    ]);
                }

                if ($withdrawal->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Only pending withdrawal requests can be edited.'
                    ]);
                }

                $account = SavingsAccount::where('id', $withdrawal->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'The savings account is no longer active.'
                    ]);
                }

                $amount = round((float) $validated['amount'], 2);
                $availableBalance = round((float) $account->available_balance, 2);
                $product = SavingsProduct::find($account->savings_product_id);

                if (!$product || (!$product->allows_withdrawals && $product->product_type !== 'fixed_deposit')) {
                    throw ValidationException::withMessages([
                        'amount' => 'Withdrawals are not allowed for this savings product.'
                    ]);
                }

                $penaltyAmount = 0.0;
                if ($product->product_type === 'fixed_deposit') {
                    $penaltyAmount = app(\App\Services\SavingsWithdrawalPolicy::class)
                        ->validate($product, now(), $account, $amount, false);
                    $totalAvailable = max(0, round((float) $account->ledger_balance - (float) $account->held_balance, 2));
                    if ($amount > $totalAvailable) {
                        throw ValidationException::withMessages(['amount' => 'The withdrawal exceeds the fixed-deposit balance.']);
                    }
                } elseif ($amount > $availableBalance) {
                    throw ValidationException::withMessages([
                        'amount' => 'Insufficient available savings balance. Available balance is KES ' . number_format($availableBalance, 2)
                    ]);
                }

                if (
                    $validated['payment_method'] === 'mobile_money' &&
                    empty($validated['mobile_money_number'])
                ) {
                    throw ValidationException::withMessages([
                        'mobile_money_number' => 'Mobile money number is required for mobile money payments.'
                    ]);
                }

                if (
                    $validated['payment_method'] === 'bank_transfer' &&
                    (empty($validated['bank_account_number']) || empty($validated['bank_name']))
                ) {
                    throw ValidationException::withMessages([
                        'bank_account_number' => 'Bank account number and bank name are required for bank transfers.'
                    ]);
                }

                if (
                    $validated['payment_method'] === 'cheque' &&
                    empty($validated['cheque_number'])
                ) {
                    throw ValidationException::withMessages([
                        'cheque_number' => 'Cheque number is required for cheque payments.'
                    ]);
                }

                /*
                 * Lock the linked pending transaction.
                 */
                $transaction = SavingsTransaction::where('id', $withdrawal->savings_transaction_id)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'The linked savings transaction could not be found.'
                    ]);
                }

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'The linked savings transaction has already been processed and the withdrawal cannot be edited.'
                    ]);
                }

                /*
                 * Update withdrawal request.
                 */
                $withdrawal->update([
                    'amount' => $amount,
                    'penalty_amount' => $penaltyAmount,
                    'requested_date' => $validated['requested_date'],
                    'payment_method' => $validated['payment_method'],
                    'mobile_money_number' => $validated['mobile_money_number'] ?? null,
                    'bank_account_number' => $validated['bank_account_number'] ?? null,
                    'bank_name' => $validated['bank_name'] ?? null,
                    'cheque_number' => $validated['cheque_number'] ?? null,
                    'reason' => $validated['reason'] ?? null,
                ]);

                /*
                 * Keep the pending savings transaction synchronized
                 * with the withdrawal request.
                 */
                $transaction->update([
                    'amount' => $amount,
                    'transaction_date' => $validated['requested_date'],
                    'value_date' => now()->toDateString(),
                    'payment_method' => $validated['payment_method'],
                    'description' => $validated['reason'] ?? null,
                ]);
            });

            return redirect()
                ->route('savings_withdrawals.show', $id)
                ->with('success', 'Savings withdrawal request updated successfully.');

        } catch (Exception $e) {

            return errorHandler(
                'Error updating savings withdrawal request. Please try again.',
                $e
            );
        }
    }

    /**
     *  Withdrawal Approval Workflow
     * */
    public function approve($id)
    {
        $this->requireSaccoPermission('approve-savings-withdrawal');
        try {

            $withdrawal = DB::transaction(function () use ($id) {

                app(\App\Services\SavingsFixedDepositService::class)
                    ->processMaturities(\Carbon\Carbon::today(), (int) Auth::id());

                $withdrawal = SavingsWithdrawal::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$withdrawal) {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Withdrawal request was not found.'
                    ]);
                }

                if ($withdrawal->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Only pending withdrawal requests can be approved.'
                    ]);
                }

                $account = SavingsAccount::where('id', $withdrawal->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'The savings account is not active.'
                    ]);
                }

                $transaction = SavingsTransaction::where(
                    'id',
                    $withdrawal->savings_transaction_id
                )->lockForUpdate()->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction was not found.'
                    ]);
                }

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction has already been processed.'
                    ]);
                }

                if (
                    $transaction->transaction_type !== 'withdrawal' ||
                    $transaction->direction !== 'debit'
                ) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked transaction is not a valid withdrawal transaction.'
                    ]);
                }

                $amount = round((float) $withdrawal->amount, 2);
                $ledgerBalance = round((float) $account->ledger_balance, 2);
                $heldBalance = round((float) $account->held_balance, 2);
                $availableBalance = round((float) $account->available_balance, 2);

                $product = SavingsProduct::whereKey($account->savings_product_id)->lockForUpdate()->first();
                if (!$product) {
                    throw ValidationException::withMessages(['savings_account_id' => 'Savings product was not found.']);
                }
                $isExitRefund = !empty($withdrawal->member_exit_request_id);
                if ($isExitRefund) {
                    $exitCase = \App\Models\Memberships\MemberExitRequest::whereKey($withdrawal->member_exit_request_id)
                        ->lockForUpdate()->first();
                    if (!$exitCase || $exitCase->status !== 'approved' || (int) $exitCase->member_id !== (int) $account->member_id || !$product->refundable_on_member_exit) {
                        throw ValidationException::withMessages(['withdrawal' => 'This exit refund is not linked to an approved member exit case and eligible product.']);
                    }
                    if ($heldBalance > 0 || $amount !== $ledgerBalance) {
                        throw ValidationException::withMessages(['amount' => 'An exit refund must settle the full unheld account balance. Recalculate the member exit settlement.']);
                    }
                }
                $isFixedDeposit = $product->product_type === 'fixed_deposit';
                $isMatured = $isFixedDeposit && ($account->fixed_deposit_matured_at ||
                    ($account->fixed_deposit_maturity_date && \Carbon\Carbon::parse($account->fixed_deposit_maturity_date)->lte(today())));
                if ($isMatured && !$product->allows_partial_withdrawals) {
                    $amount = round((float) $account->available_balance, 2);
                    $withdrawal->update(['amount' => $amount]);
                    $transaction->update(['amount' => $amount, 'running_balance' => $ledgerBalance]);
                }

                /*
                 * Confirm that the withdrawal amount has not changed
                 * independently from the linked transaction.
                 */
                if (round((float) $transaction->amount, 2) !== $amount) {
                    throw ValidationException::withMessages([
                        'amount' => 'The withdrawal amount does not match the linked savings transaction.'
                    ]);
                }

                $penaltyAmount = $isExitRefund ? 0 : app(\App\Services\SavingsWithdrawalPolicy::class)
                    ->validate($product, $withdrawal->created_at, $account, $amount);
                $totalAvailable = max(0, round($ledgerBalance - $heldBalance, 2));
                if ($amount > $totalAvailable || ($amount > $availableBalance && !$isFixedDeposit)) {
                    throw ValidationException::withMessages([
                        'amount' => 'Insufficient available savings balance. Available balance is KES ' . number_format($availableBalance, 2)
                    ]);
                }

                $newLedgerBalance = round($ledgerBalance - $amount, 2);
                $lockedPrincipal = (float) $account->fixed_deposit_locked_principal;
                if ($isFixedDeposit && $isMatured) {
                    $lockedPrincipal = 0;
                    $account->fixed_deposit_matured_at = $account->fixed_deposit_matured_at ?: $account->fixed_deposit_maturity_date;
                } elseif ($isFixedDeposit && $penaltyAmount > 0) {
                    $lockedPrincipal = max(0, min($lockedPrincipal, $newLedgerBalance - $heldBalance));
                    if ($lockedPrincipal <= 0) {
                        $account->fixed_deposit_terminated_at = today()->toDateString();
                    }
                }
                $newAvailableBalance = round($newLedgerBalance - $heldBalance - $lockedPrincipal, 2);

                if ($newAvailableBalance < 0) {
                    throw ValidationException::withMessages(['amount' => 'The withdrawal would exceed available savings balance.']);
                }
                if (!$isExitRefund && !$isFixedDeposit && $newAvailableBalance < round((float) $product->minimum_balance, 2)) {
                    throw ValidationException::withMessages([
                        'amount' => 'The withdrawal would reduce available savings below the product minimum balance.'
                    ]);
                }

                /*
                 * Update the savings transaction.
                 *
                 * This is the point at which the withdrawal actually
                 * becomes part of the financial ledger.
                 */
                $approvedAt = now();
                $transaction->update([
                    'running_balance' => $newLedgerBalance,
                    'status' => 'confirmed',
                    'value_date' => $approvedAt->toDateString(),
                    'confirmed_by' => Auth::id(),
                    'confirmed_at' => $approvedAt,
                ]);

                /*
                 * Update the savings account.
                 */
                $account->update([
                    'ledger_balance' => $newLedgerBalance,
                    'available_balance' => $newAvailableBalance,
                    'fixed_deposit_locked_principal' => $lockedPrincipal,
                    'last_transaction_date' => $transaction->transaction_date,
                ]);

                /*
                 * Approve the withdrawal request.
                 *
                 * It is NOT marked as paid here.
                 */
                $withdrawal->update([
                    'status' => 'approved',
                    'penalty_amount' => $penaltyAmount,
                    'approved_by' => Auth::id(),
                    'approved_at' => $approvedAt,
                ]);

                return $withdrawal;
            });

            return redirect()
                ->route('savings_withdrawals.show', $withdrawal->id)
                ->with('success', 'Savings withdrawal approved successfully.');

        } catch (Exception $e) {

            return errorHandler(
                'Error approving savings withdrawal. Please try again.',
                $e
            );
        }
    }

    /**
     * Withdrawl payment workflow
     * */
    public function pay(Request $request, $id)
    {
        $this->requireSaccoPermission('pay-savings-withdrawal');
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:255'],
            'payment_account_id' => [
                'required',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn($query) => $query
                    ->where('account_type', 'asset')
                    ->where('is_active', true)
                    ->where('is_postable', true)
                    ->where('is_control_account', false)),
            ],
        ]);

        try {

            $withdrawal = DB::transaction(function () use ($validated, $id) {

                $withdrawal = SavingsWithdrawal::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$withdrawal) {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Withdrawal request was not found.'
                    ]);
                }

                if ($withdrawal->status !== 'approved') {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Only approved withdrawals can be paid.'
                    ]);
                }

                $account = SavingsAccount::where('id', $withdrawal->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'The savings account is not active.'
                    ]);
                }

                /*
                 * Make sure the linked transaction exists and
                 * has already been confirmed during approval.
                 */
                $transaction = SavingsTransaction::where(
                    'id',
                    $withdrawal->savings_transaction_id
                )->lockForUpdate()->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction was not found.'
                    ]);
                }

                if ($transaction->status !== 'confirmed') {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction has not been confirmed.'
                    ]);
                }

                if (
                    $transaction->transaction_type !== 'withdrawal' ||
                    $transaction->direction !== 'debit'
                ) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction is not a valid withdrawal transaction.'
                    ]);
                }

                /*
                 * Prevent a mismatch between the withdrawal request
                 * and the posted savings transaction.
                 */
                if (
                    round((float) $withdrawal->amount, 2) !==
                    round((float) $transaction->amount, 2)
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'The withdrawal amount does not match the posted savings transaction.'
                    ]);
                }

                /*
                 * Record actual payment.
                 *
                 * The account balance is NOT changed here because
                 * it was already reduced when the withdrawal was approved.
                 */
                $withdrawal->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'paid_by' => Auth::id(),
                    'payment_reference' => $validated['payment_reference'],
                    'payment_account_id' => $validated['payment_account_id'],
                ]);

                // Cash leaves here, so post it to the general ledger; any failure rolls back the payment.
                app(JournalPostingService::class)->postSavingsWithdrawal($withdrawal->fresh());

                if ($withdrawal->member_exit_request_id) {
                    $exitCase = \App\Models\Memberships\MemberExitRequest::whereKey($withdrawal->member_exit_request_id)
                        ->lockForUpdate()->firstOrFail();
                    $allPaid = SavingsWithdrawal::where('member_exit_request_id', $exitCase->id)
                        ->where('status', '!=', 'paid')->doesntExist();
                    if ($allPaid) {
                        $member = \App\Models\Memberships\Member::whereKey($exitCase->member_id)->lockForUpdate()->firstOrFail();
                        SavingsAccount::where('member_id', $member->id)->whereIn('status', ['active', 'frozen'])
                            ->where('ledger_balance', '<=', 0)->where('held_balance', '<=', 0)
                            ->update([
                                'status' => 'closed', 'closed_date' => today()->toDateString(),
                                'closed_by' => Auth::id(), 'closure_reason' => 'Member exit settlement ' . $exitCase->request_number,
                            ]);
                        $exitCase->update(['status' => 'settled', 'settled_at' => now()]);
                        \App\Models\Memberships\MemberExitEvent::create([
                            'member_exit_request_id' => $exitCase->id,
                            'event_type' => 'settled',
                            'actor_id' => Auth::id(),
                            'settlement_amount' => $exitCase->settlement_amount,
                            'details' => json_encode([
                                'withdrawal_id' => $withdrawal->id,
                                'payment_reference' => $withdrawal->payment_reference,
                                'payment_account_id' => $withdrawal->payment_account_id,
                            ]),
                        ]);
                        $member->update([
                            'status' => 'withdrawn', 'is_active' => false,
                            'closure_date' => today()->toDateString(), 'closed_by' => Auth::id(),
                            'closure_reason' => 'Member exit settlement ' . $exitCase->request_number,
                        ]);
                    }
                }

                return $withdrawal;
            });

            return redirect()
                ->route('savings_withdrawals.show', $withdrawal->id)
                ->with('success', 'Savings withdrawal paid successfully.');

        } catch (Exception $e) {

            return errorHandler(
                'Error processing savings withdrawal payment. Please try again.',
                $e
            );
        }
    }

    /**
     * Withdrawal Rejection workflow
     * */
    public function reject(Request $request, $id)
    {
        $this->requireSaccoPermission('approve-savings-withdrawal');
        $validated = $request->validate([
            'decision_reason' => ['required', 'string', 'max:2000'],
        ]);

        try {

            DB::transaction(function () use ($validated, $id) {

                $withdrawal = SavingsWithdrawal::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$withdrawal) {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Withdrawal request was not found.'
                    ]);
                }

                if ($withdrawal->member_exit_request_id) {
                    throw ValidationException::withMessages(['withdrawal' => 'Generated exit settlement withdrawals cannot be rejected individually. Resolve the member exit case with the SACCO administrator.']);
                }

                if ($withdrawal->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'withdrawal' => 'Only pending withdrawal requests can be rejected.'
                    ]);
                }

                $transaction = SavingsTransaction::where(
                    'id',
                    $withdrawal->savings_transaction_id
                )
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction was not found.'
                    ]);
                }

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'The linked savings transaction has already been processed.'
                    ]);
                }

                $withdrawal->update([
                    'status' => 'rejected',
                    'rejected_by' => Auth::id(),
                    'rejected_at' => now(),
                    'decision_reason' => $validated['decision_reason'],
                ]);

                /*
                 * The transaction was never posted to the account,
                 * therefore the account balance is not changed.
                 *
                 * Mark the pending transaction as reversed so that
                 * it cannot subsequently be confirmed.
                 */
                $transaction->update([
                    'status' => 'reversed',
                    'description' => trim(
                        ($transaction->description ? $transaction->description . "\n" : '') .
                        'Withdrawal request rejected: ' .
                        $validated['decision_reason']
                    ),
                ]);
            });

            return redirect()
                ->route('savings_withdrawals.show', $id)
                ->with('success', 'Savings withdrawal rejected successfully.');

        } catch (Exception $e) {

            return errorHandler(
                'Error rejecting savings withdrawal. Please try again.',
                $e
            );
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

    private function generateWithdrawalRequestNumber()
    {
        do {
            $number = 'WDR-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(4));
        } while (SavingsWithdrawal::where('request_number', $number)->exists());

        return $number;
    }
}
