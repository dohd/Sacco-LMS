<?php

namespace App\Http\Controllers\SavingsTransactions;

use App\Http\Controllers\Controller;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\JournalEntry;
use App\Models\Savings\SavingsAccount;
use App\Models\Savings\SavingsProduct;
use App\Models\Savings\SavingsTransaction;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Services\JournalPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SavingsTransactionsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->rejectSystemFields($request, ['status', 'savings_transaction_id', 'balance_before', 'balance_after']);
            $action = $request->route()->getActionMethod();
            $staff = $this->hasSaccoPermission('confirm-savings-transaction');
            if (!$staff && in_array($action, ['create', 'store', 'edit', 'update', 'index', 'show'], true)) {
                $this->requireSaccoPermission(in_array($action, ['index', 'show'], true) ? 'view-own-savings' : 'create-savings-transaction');
                $record = $request->route('savings_transaction') ?? $request->route('id');
                if ($record && !is_object($record)) {
                    $record = SavingsTransaction::findOrFail($record);
                }
                if ($record) {
                    $account = SavingsAccount::findOrFail($record->savings_account_id);
                    abort_unless($this->ownsMember($account->member_id), 403);
                }
                if ($request->filled('savings_account_id')) {
                    $account = SavingsAccount::findOrFail($request->input('savings_account_id'));
                    abort_unless($this->ownsMember($account->member_id), 403);
                }
                if ($request->filled('transaction_type')) { abort_unless($request->input('transaction_type') === 'deposit', 403); }
            }
            return $next($request);
        });
    }

    private function visibleAccounts()
    {
        $query = SavingsAccount::query();
        if (!$this->hasSaccoPermission('confirm-savings-transaction')) {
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
        $savingsTranx = SavingsTransaction::with('savingsAccount.member')
            ->whereIn('savings_account_id', $this->visibleAccounts()->select('id'))
            ->latest()
            ->get();

        return view('savings_transactions.index', compact('savingsTranx'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        return view('savings_transactions.create');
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
            'transaction_type' => ['required', 'in:deposit,interest,fee,transfer_out,adjustment'],
            'destination_savings_account_id' => ['required_if:transaction_type,transfer_out', 'nullable', 'integer', 'exists:savings_accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'transaction_date' => ['required', 'date'],
            'value_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:cash,mobile_money,bank_transfer,cheque,check_off,internal_transfer,system'],
            'external_reference' => ['nullable', 'string', 'max:255'],
            'receipt_number' => ['nullable', 'string', 'max:255', 'unique:savings_transactions,receipt_number'],
            'description' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:credit,debit'],
        ]);

        try {
            if ($validated['transaction_type'] === 'reversal') {
                throw ValidationException::withMessages([
                    'transaction_type' => 'Reversals must be processed using the reversal workflow.'
                ]);
            }

            $transaction = DB::transaction(function () use ($validated, $request) {
                $accountIds = [$validated['savings_account_id']];
                if ($validated['transaction_type'] === 'transfer_out') {
                    $accountIds[] = $validated['destination_savings_account_id'];
                }
                $lockedAccounts = SavingsAccount::whereIn('id', $accountIds)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $account = $lockedAccounts->get($validated['savings_account_id']);

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Transactions cannot be posted to a ' . $account->status . ' savings account.'
                    ]);
                }

                if (\App\Models\Memberships\MemberExitRequest::where('member_id', $account->member_id)
                    ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
                    throw ValidationException::withMessages(['savings_account_id' => 'Savings transactions are paused while a member exit settlement is in progress.']);
                }

                if ($account->savingsProduct && $account->savingsProduct->product_type === 'fixed_deposit' &&
                    in_array($validated['transaction_type'], ['deposit', 'transfer_in'], true)) {
                    throw ValidationException::withMessages(['transaction_type' => 'Fixed deposits are funded once when the account is opened.']);
                }

                $destination = null;
                if ($validated['transaction_type'] === 'transfer_out') {
                    $destination = $lockedAccounts->get($validated['destination_savings_account_id']);
                    if (!$destination || $destination->status !== 'active') {
                        throw ValidationException::withMessages(['destination_savings_account_id' => 'Choose an active destination savings account.']);
                    }
                    if ((int) $destination->id === (int) $account->id) {
                        throw ValidationException::withMessages(['destination_savings_account_id' => 'Source and destination accounts must be different.']);
                    }
                    if ((int) $destination->member_id !== (int) $account->member_id) {
                        throw ValidationException::withMessages(['destination_savings_account_id' => 'Transfers are limited to savings accounts owned by the same member.']);
                    }
                    if (optional($destination->savingsProduct)->product_type === 'fixed_deposit') {
                        throw ValidationException::withMessages(['destination_savings_account_id' => 'A fixed-deposit account cannot receive a transfer.']);
                    }
                }

                if ($validated['transaction_type'] === 'adjustment') {
                    $direction = $validated['direction'] ?? null;

                    if (!$direction) {
                        throw ValidationException::withMessages([
                            'direction' => 'An adjustment must specify credit or debit.'
                        ]);
                    }
                } elseif (in_array($validated['transaction_type'], ['deposit', 'interest', 'transfer_in'])) {
                    $direction = 'credit';
                } elseif (in_array($validated['transaction_type'], ['withdrawal', 'fee', 'transfer_out'])) {
                    $direction = 'debit';
                } else {
                    throw ValidationException::withMessages([
                        'transaction_type' => 'This transaction type must be processed through its dedicated workflow.'
                    ]);
                }

                $amount = round((float) $validated['amount'], 2);

                /*
                 * The transaction is NOT posted to the account here.
                 *
                 * ledger_balance
                 * available_balance
                 * running_balance
                 *
                 * remain unchanged until confirmation.
                 */
                $transferGroupId = $destination ? (string) Str::uuid() : null;
                $transaction = SavingsTransaction::create([
                    'savings_account_id' => $account->id,
                    'transaction_number' => $this->generateSavingsTransactionNumber(),
                    'transaction_type' => $validated['transaction_type'],
                    'direction' => $direction,
                    'amount' => $amount,
                    'running_balance' => $account->ledger_balance,
                    'transaction_date' => $validated['transaction_date'],
                    'value_date' => $validated['value_date'],
                    'payment_method' => $validated['payment_method'] ?? null,
                    'external_reference' => $validated['external_reference'] ?? null,
                    'receipt_number' => $validated['receipt_number'] ?? null,
                    'status' => 'pending',
                    'recorded_by' => Auth::id(),
                    'description' => $validated['description'] ?? null,
                    'transfer_group_id' => $transferGroupId,
                    'transfer_counterpart_account_id' => $destination ? $destination->id : null,
                ]);

                if ($destination) {
                    SavingsTransaction::create([
                        'savings_account_id' => $destination->id,
                        'transaction_number' => $this->generateSavingsTransactionNumber(),
                        'transaction_type' => 'transfer_in',
                        'direction' => 'credit',
                        'amount' => $amount,
                        'running_balance' => $destination->ledger_balance,
                        'transaction_date' => $validated['transaction_date'],
                        'value_date' => $validated['value_date'],
                        'payment_method' => 'internal_transfer',
                        'external_reference' => $validated['external_reference'] ?? null,
                        'status' => 'pending',
                        'recorded_by' => Auth::id(),
                        'description' => $validated['description'] ?? 'Internal savings transfer',
                        'transfer_group_id' => $transferGroupId,
                        'transfer_counterpart_account_id' => $account->id,
                    ]);
                }

                return $transaction;
            });

            return redirect()
                ->route('savings_transactions.show', $transaction->id)
                ->with('success', 'Savings transaction saved and is awaiting confirmation.');

        } catch (Exception $e) {
            return errorHandler("Error saving savings transaction. Please try again.", $e);
        }
    }

    /**
     * Transaction confirmation
     * */
    public function confirm(Request $request, $id)
    {
        $this->requireSaccoPermission('confirm-savings-transaction');
        $validated = $request->validate([
            'deposit_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn($query) => $query
                    ->where('account_type', 'asset')
                    ->where('is_active', true)
                    ->where('is_postable', true)
                    ->where('is_control_account', false)),
            ],
            'offset_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn($query) => $query
                    ->where('is_active', true)
                    ->where('is_postable', true)
                    ->where('is_control_account', false)
                    ->where(fn($q) => $q->whereNull('config_key')->orWhere('config_key', '!=', 'individual_savings_register'))),
            ],
        ]);
        try {
            $pending = SavingsTransaction::findOrFail($id);
            if ($pending->transfer_group_id) {
                $transaction = $this->confirmTransferGroup($pending->transfer_group_id);
                return redirect()
                    ->route('savings_transactions.show', $transaction->id)
                    ->with('success', 'Savings transfer confirmed on both accounts.');
            }

            if (in_array($pending->transaction_type, ['transfer_in', 'transfer_out'], true)) {
                throw ValidationException::withMessages(['transaction' => 'This transfer has no linked counterpart. Create a new transfer so both accounts are posted together.']);
            }

            $transaction = DB::transaction(function () use ($id, $validated) {
                $transaction = SavingsTransaction::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Savings transaction was not found.'
                    ]);
                }

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'Only pending transactions can be confirmed.'
                    ]);
                }

                if ($transaction->transaction_type === 'withdrawal' ||
                    \App\Models\Savings\SavingsWithdrawal::where('savings_transaction_id', $transaction->id)->exists()) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Withdrawals must be confirmed through the withdrawal approval workflow.'
                    ]);
                }

                $account = SavingsAccount::where('id', $transaction->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Transactions cannot be posted to a ' . $account->status . ' savings account.'
                    ]);
                }

                $amount = round((float) $transaction->amount, 2);
                $ledgerBalance = round((float) $account->ledger_balance, 2);
                $heldBalance = round((float) $account->held_balance, 2);
                $availableBalance = round($ledgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal, 2);

                /*
                 * Determine the financial effect.
                 */
                if ($transaction->direction === 'credit') {
                    $newLedgerBalance = round(
                        $ledgerBalance + $amount,
                        2
                    );

                } else {
                    if ($amount > $availableBalance) {
                        throw ValidationException::withMessages([
                            'amount' => 'Insufficient available savings balance. Available balance is KES ' .
                                number_format($availableBalance, 2)
                        ]);
                    }

                    $newLedgerBalance = round(
                        $ledgerBalance - $amount,
                        2
                    );
                }

                $newAvailableBalance = round(
                    $newLedgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal,
                    2
                );

                if ($newAvailableBalance < 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would result in a negative available balance.'
                    ]);
                }

                /*
                 * Check savings product maximum balance.
                 */
                $product = SavingsProduct::whereKey($account->savings_product_id)->lockForUpdate()->first();

                if (!$product) {
                    throw ValidationException::withMessages(['savings_account_id' => 'Savings product was not found.']);
                }

                if ($product->product_type === 'fixed_deposit' && in_array($transaction->transaction_type, ['deposit', 'transfer_in'], true)) {
                    throw ValidationException::withMessages(['transaction' => 'Fixed deposits are funded once when the account is opened.']);
                }
                if ($transaction->transaction_type === 'transfer_out') {
                    app(\App\Services\SavingsWithdrawalPolicy::class)->validate($product, $transaction->created_at, $account, $amount);
                }
                if ($transaction->direction === 'debit' &&
                    $newAvailableBalance < round((float) $product->minimum_balance, 2)) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would reduce available savings below the product minimum balance.'
                    ]);
                }

                if (
                    $transaction->direction === 'credit' &&
                    $product &&
                    !is_null($product->maximum_balance) &&
                    $newLedgerBalance > $product->maximum_balance
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would exceed the maximum balance allowed for this savings product.'
                    ]);
                }

                // A deposit needs the cash or bank account that received the money.
                $depositAccountId = $transaction->transaction_type === 'deposit'
                    ? ($validated['deposit_account_id'] ?? $transaction->deposit_account_id)
                    : null;
                if ($transaction->transaction_type === 'deposit' && !$depositAccountId) {
                    throw ValidationException::withMessages([
                        'deposit_account_id' => 'Select the cash or bank ledger account that received this deposit.',
                    ]);
                }

                // An adjustment needs the ledger account that balances it.
                $offsetAccountId = $transaction->transaction_type === 'adjustment'
                    ? ($validated['offset_account_id'] ?? $transaction->offset_account_id)
                    : null;
                if ($transaction->transaction_type === 'adjustment' && !$offsetAccountId) {
                    throw ValidationException::withMessages([
                        'offset_account_id' => 'Select the ledger account that balances this adjustment.',
                    ]);
                }

                /*
                 * Update the transaction.
                 */
                $transaction->update([
                    'running_balance' => $newLedgerBalance,
                    'deposit_account_id' => $depositAccountId,
                    'offset_account_id' => $offsetAccountId,
                    'status' => 'confirmed',
                    'confirmed_by' => Auth::id(),
                    'confirmed_at' => now(),
                ]);

                /*
                 * Update the actual savings account.
                 */
                $account->update([
                    'ledger_balance' => $newLedgerBalance,
                    'available_balance' => $newAvailableBalance,
                    'last_transaction_date' => $transaction->transaction_date,
                ]);

                // Post deposits to the general ledger; any failure rolls back the confirmation.
                if ($transaction->transaction_type === 'deposit') {
                    app(JournalPostingService::class)->postSavingsDeposit($transaction->fresh());
                } elseif (in_array($transaction->transaction_type, ['fee', 'interest', 'adjustment'], true)) {
                    app(JournalPostingService::class)->postSavingsMovement($transaction->fresh());
                }

                return $transaction;
            });

            return redirect()
                ->route('savings_transactions.show', $transaction->id)
                ->with('success', 'Savings transaction confirmed and posted successfully.');
        } catch (Exception $e) {
            return errorHandler("Error confirming savings transaction. Please try again.", $e);
        }
    }


    /**
     *  Transaction reversal
     * */
    public function reverse(Request $request, $id)
    {
        $this->requireSaccoPermission('reverse-savings-transaction');
        // 1. Create the validator instance manually
        $validator = Validator::make($request->all(), [
            // 'value_date' => ['required', 'date'],
            'description' => ['nullable', 'string'],
        ]);

        // 2. Check if validation failed using an if-statement
        if ($validator->fails()) {

            // 3. Directly access the error object (MessageBag)
            $errors = $validator->errors();

            // You can now manipulate the error object freely:
            $allMessages = $errors->all();
            $firstDateError = $errors->first('value_date');

            // Example: Return a fully custom response
            return response()->json([
                'meta' => ['status' => 'error', 'code' => 400],
                'validation_failures' => $errors->messages()
            ], 400);
        }

        // 4. If it passes, get the validated data safely
        $validated = $validator->validated();
        $validated['value_date'] = date('Y-m-d');

        try {
            $transaction = DB::transaction(function () use ($id, $validated) {

                $original = SavingsTransaction::where('id', $id)->lockForUpdate()->first();

                if (!$original) {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'Transaction was not found.'
                    // ]);
                    trigger_error('Transaction was not found.');
                }

                if ($original->loan_guarantor_id) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Compulsory savings applied to a loan under guarantee cannot be reversed here.',
                    ]);
                }

                if ($original->status !== 'confirmed') {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'Only confirmed transactions can be reversed.'
                    // ]);
                    trigger_error('Only confirmed transactions can be reversed.');
                }

                if ($original->transaction_type === 'reversal') {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'A reversal transaction cannot be reversed.'
                    // ]);
                    trigger_error('A reversal transaction cannot be reversed.');
                }

                $alreadyReversed = SavingsTransaction::where('reversal_of_id', $original->id)
                    ->where('status', 'confirmed')
                    ->exists();

                if ($alreadyReversed) {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'This transaction has already been reversed.'
                    // ]);
                    trigger_error('This transaction has already been reversed.');
                }

                $account = SavingsAccount::where('id', $original->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'The associated savings account was not found.'
                    // ]);
                    trigger_error('The associated savings account was not found.');
                }

                if ($account->status !== 'active') {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'The savings account is not active.'
                    // ]);
                    trigger_error('The savings account is not active.');
                }

                $amount = round((float) $original->amount, 2);
                $ledgerBalance = round((float) $account->ledger_balance, 2);
                $heldBalance = round((float) $account->held_balance, 2);
                $availableBalance = round($ledgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal, 2);

                $direction = $original->direction === 'credit' ? 'debit' : 'credit';

                if ($direction === 'debit' && $amount > $availableBalance) {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'The reversal cannot be completed because the available balance is insufficient.'
                    // ]);
                    trigger_error('The reversal cannot be completed because the available balance is insufficient.');
                }

                $newLedgerBalance = $direction === 'credit'
                    ? $ledgerBalance + $amount
                    : $ledgerBalance - $amount;

                $newAvailableBalance = $newLedgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal;

                if ($newAvailableBalance < 0) {
                    // throw ValidationException::withMessages([
                    //     'transaction' => 'The reversal would result in a negative available balance.'
                    // ]);
                    trigger_error('The reversal would result in a negative available balance.');
                }

                $reversal = SavingsTransaction::create([
                    'savings_account_id' => $account->id,
                    'transaction_number' => $this->generateSavingsTransactionNumber(),
                    'transaction_type' => 'reversal',
                    'direction' => $direction,
                    'amount' => $amount,
                    'running_balance' => $newLedgerBalance,
                    'transaction_date' => now()->toDateString(),
                    'value_date' => $validated['value_date'],
                    'payment_method' => 'system',
                    'external_reference' => $original->transaction_number,
                    'status' => 'confirmed',
                    'recorded_by' => Auth::id(),
                    'reversal_of_id' => $original->id,
                    'description' => $validated['description'] ?? 'Reversal of transaction ' . $original->transaction_number,
                ]);

                $original->update(['status' => 'reversed']);

                $account->update([
                    'ledger_balance' => $newLedgerBalance,
                    'available_balance' => $newAvailableBalance,
                    'last_transaction_date' => now()->toDateString(),
                ]);

                // Reverse the ledger entry posted for a deposit or a paid withdrawal.
                app(JournalPostingService::class)->reverseSavingsTransaction(
                    $original->fresh(),
                    $validated['description'] ?? 'Reversal of transaction ' . $original->transaction_number
                );

                return $reversal;
            });

            // return redirect()->back()->with('success', 'Transaction reversed successfully.');
            return response()->json(['status' => 'success', 'message' => 'Transaction reversed successfully.']);
        } catch (ValidationException $e) {
            return response()->json(['status' => 'error', 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (Exception $e) {
            Log::error($e->getMessage() . ' at ' . $e->getFile() . ':'. $e->getLine());
            // return errorHandler("Error reversing transaction. Please try again.", $e);
            return response()->json(['status' => 'error', 'message' => "Error reversing transaction. Please try again."], 500);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(SavingsTransaction $savingsTransaction)
    {
        $journalEntries = JournalEntry::with(['lines.account'])
            ->where('source_type', SavingsTransaction::class)
            ->where('source_id', $savingsTransaction->id)
            ->where('event_type', 'like', 'savings_%')
            ->orderBy('id')
            ->get();
        $depositAccounts = ChartOfAccount::cashAndBank()->orderBy('code')->get();
        $offsetAccounts = ChartOfAccount::where('is_active', true)
            ->where('is_postable', true)
            ->where('is_control_account', false)
            ->where(fn($q) => $q->whereNull('config_key')->orWhere('config_key', '!=', 'individual_savings_register'))
            ->orderBy('code')->get();
        return view('savings_transactions.view', compact('savingsTransaction', 'depositAccounts', 'offsetAccounts', 'journalEntries'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(SavingsTransaction $savingsTransaction)
    {
        if ($savingsTransaction->transfer_group_id || in_array($savingsTransaction->transaction_type, ['transfer_in', 'transfer_out'], true)) {
            return redirect()->route('savings_transactions.show', $savingsTransaction->id)
                ->with('error', 'Transfer entries are linked and cannot be edited individually. Create a corrected transfer instead.');
        }
        return view('savings_transactions.edit', compact('savingsTransaction'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, SavingsTransaction $savingsTransaction)
    {
        if ($savingsTransaction->transfer_group_id || in_array($savingsTransaction->transaction_type, ['transfer_in', 'transfer_out'], true)) {
            return redirect()->route('savings_transactions.show', $savingsTransaction->id)
                ->with('error', 'Transfer entries are linked and cannot be edited individually. Create a corrected transfer instead.');
        }

        $validated = $request->validate([
            'transaction_type' => ['required', 'in:deposit,interest,fee,transfer_in,transfer_out,adjustment'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'transaction_date' => ['required', 'date'],
            'value_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:cash,mobile_money,bank_transfer,cheque,check_off,internal_transfer,system'],
            'external_reference' => ['nullable', 'string', 'max:255'],
            'receipt_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $id = $savingsTransaction->id;

        try {
            $transaction = DB::transaction(function () use ($validated, $request, $id) {

                $transaction = SavingsTransaction::where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Savings transaction was not found.'
                    ]);
                }

                /*
                 * Confirmed transactions must never be edited.
                 */
                if ($transaction->transaction_type === 'withdrawal' ||
                    \App\Models\Savings\SavingsWithdrawal::where('savings_transaction_id', $transaction->id)->exists()) {
                    throw ValidationException::withMessages(['transaction' => 'Edit withdrawals through the withdrawal request workflow.']);
                }

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'Only pending savings transactions can be edited. Confirmed transactions must be reversed.'
                    ]);
                }

                $account = SavingsAccount::where('id', $transaction->savings_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Savings account was not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'savings_account_id' => 'Transactions cannot be updated on a ' . $account->status . ' savings account.'
                    ]);
                }

                /*
                 * A pending transaction should not have been included
                 * in the account balance. Therefore, its original
                 * financial effect does not need to be reversed.
                 *
                 * However, do not allow editing if another transaction
                 * has already been posted after this transaction.
                 */
                $latestTransaction = SavingsTransaction::where('savings_account_id', $account->id)
                    ->where('id', '!=', $transaction->id)
                    ->orderByDesc('transaction_date')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($latestTransaction && $latestTransaction->transaction_date > $transaction->transaction_date) {
                    throw ValidationException::withMessages([
                        'transaction' => 'This transaction cannot be edited because later transactions already exist.'
                    ]);
                }

                if ($validated['transaction_type'] === 'adjustment') {

                    $direction = $request->input('direction');

                    if (!in_array($direction, ['credit', 'debit'])) {
                        throw ValidationException::withMessages([
                            'direction' => 'An adjustment must specify credit or debit.'
                        ]);
                    }

                } elseif (in_array($validated['transaction_type'], ['deposit', 'interest', 'transfer_in'])) {

                    $direction = 'credit';

                } elseif (in_array($validated['transaction_type'], ['withdrawal', 'fee', 'transfer_out'])) {

                    $direction = 'debit';

                } else {

                    throw ValidationException::withMessages([
                        'transaction_type' => 'This transaction type must be processed through its dedicated workflow.'
                    ]);
                }

                $amount = round((float) $validated['amount'], 2);

                $ledgerBalance = round((float) $account->ledger_balance, 2);
                $heldBalance = round((float) $account->held_balance, 2);
                $availableBalance = round($ledgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal, 2);

                if ($direction === 'debit' && $amount > $availableBalance) {
                    throw ValidationException::withMessages([
                        'amount' => 'Insufficient available savings balance. Available balance is KES ' . number_format($availableBalance, 2)
                    ]);
                }

                if ($direction === 'credit') {
                    $proposedLedgerBalance = round($ledgerBalance + $amount, 2);
                } else {
                    $proposedLedgerBalance = round($ledgerBalance - $amount, 2);
                }

                $proposedAvailableBalance = round(
                    $proposedLedgerBalance - $heldBalance - (float) $account->fixed_deposit_locked_principal,
                    2
                );

                if ($proposedAvailableBalance < 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would result in a negative available balance.'
                    ]);
                }

                $product = SavingsProduct::find($account->savings_product_id);

                if (!$product) {
                    throw ValidationException::withMessages(['savings_account_id' => 'Savings product was not found.']);
                }

                if ($product->product_type === 'fixed_deposit' && in_array($validated['transaction_type'], ['deposit', 'transfer_in'], true)) {
                    throw ValidationException::withMessages(['transaction_type' => 'Fixed deposits are funded once when the account is opened.']);
                }

                if ($validated['transaction_type'] === 'transfer_out') {
                    app(\App\Services\SavingsWithdrawalPolicy::class)->validate($product, $transaction->created_at, $account, $amount);
                }

                if ($direction === 'debit' && $product->product_type !== 'fixed_deposit' &&
                    $proposedAvailableBalance < round((float) $product->minimum_balance, 2)) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would reduce available savings below the product minimum balance.'
                    ]);
                }

                if (
                    $direction === 'credit' &&
                    !is_null($product->maximum_balance) &&
                    $proposedLedgerBalance > $product->maximum_balance
                ) {
                    throw ValidationException::withMessages([
                        'amount' => 'The transaction would exceed the maximum balance allowed for this savings product.'
                    ]);
                }

                /*
                 * Update the pending transaction.
                 */
                $transaction->update([
                    'transaction_type' => $validated['transaction_type'],
                    'direction' => $direction,
                    'amount' => $amount,
                    'running_balance' => $ledgerBalance,
                    'transaction_date' => $validated['transaction_date'],
                    'value_date' => $validated['value_date'],
                    'payment_method' => $validated['payment_method'] ?? null,
                    'external_reference' => $validated['external_reference'] ?? null,
                    'receipt_number' => $validated['receipt_number'] ?: null,
                    'description' => $validated['description'] ?? null,
                ]);

                return $transaction;
            });

            return redirect()
                ->route('savings_transactions.show', $transaction->id)
                ->with('success', 'Savings transaction updated successfully.');

        } catch (Exception $e) {
            return errorHandler( "Error updating savings transaction. Please try again.", $e);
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

    /** Confirm both ledger sides of an internal savings transfer atomically. */
    private function confirmTransferGroup(string $groupId): SavingsTransaction
    {
        return DB::transaction(function () use ($groupId) {
            $entries = SavingsTransaction::where('transfer_group_id', $groupId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $out = $entries->firstWhere('transaction_type', 'transfer_out');
            $in = $entries->firstWhere('transaction_type', 'transfer_in');
            if ($entries->count() !== 2 || !$out || !$in || $out->status !== 'pending' || $in->status !== 'pending') {
                throw ValidationException::withMessages(['transfer' => 'Both pending entries for this transfer must exist before confirmation.']);
            }
            if (round((float) $out->amount, 2) !== round((float) $in->amount, 2) ||
                (int) $out->transfer_counterpart_account_id !== (int) $in->savings_account_id ||
                (int) $in->transfer_counterpart_account_id !== (int) $out->savings_account_id) {
                throw ValidationException::withMessages(['transfer' => 'The linked transfer entries do not agree on their accounts or amount.']);
            }

            $accounts = SavingsAccount::whereIn('id', [$out->savings_account_id, $in->savings_account_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $accounts->get($out->savings_account_id);
            $destination = $accounts->get($in->savings_account_id);
            if (!$source || !$destination || $source->status !== 'active' || $destination->status !== 'active') {
                throw ValidationException::withMessages(['transfer' => 'Both source and destination accounts must be active.']);
            }
            if ((int) $source->member_id !== (int) $destination->member_id) {
                throw ValidationException::withMessages(['transfer' => 'Transfers are limited to accounts owned by the same member.']);
            }

            $products = SavingsProduct::whereIn('id', [$source->savings_product_id, $destination->savings_product_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sourceProduct = $products->get($source->savings_product_id);
            $destinationProduct = $products->get($destination->savings_product_id);
            if (!$sourceProduct || !$destinationProduct) {
                throw ValidationException::withMessages(['transfer' => 'A savings product for this transfer could not be found.']);
            }
            if ($destinationProduct->product_type === 'fixed_deposit') {
                throw ValidationException::withMessages(['transfer' => 'A fixed-deposit account cannot receive a transfer.']);
            }

            $amount = round((float) $out->amount, 2);
            app(\App\Services\SavingsWithdrawalPolicy::class)
                ->validate($sourceProduct, $out->created_at, $source, $amount);

            $sourceLedger = round((float) $source->ledger_balance, 2);
            $sourceAvailable = round($sourceLedger - (float) $source->held_balance - (float) $source->fixed_deposit_locked_principal, 2);
            $sourceAfter = round($sourceLedger - $amount, 2);
            $sourceAvailableAfter = round($sourceAfter - (float) $source->held_balance - (float) $source->fixed_deposit_locked_principal, 2);
            if ($amount > $sourceAvailable || $sourceAvailableAfter < round((float) $sourceProduct->minimum_balance, 2)) {
                throw ValidationException::withMessages(['amount' => 'The transfer would exceed available funds or reduce the source below its minimum balance.']);
            }

            $destinationAfter = round((float) $destination->ledger_balance + $amount, 2);
            if (!is_null($destinationProduct->maximum_balance) && $destinationAfter > (float) $destinationProduct->maximum_balance) {
                throw ValidationException::withMessages(['amount' => 'The transfer would exceed the destination product maximum balance.']);
            }
            $destinationAvailableAfter = round($destinationAfter - (float) $destination->held_balance - (float) $destination->fixed_deposit_locked_principal, 2);

            $source->update([
                'ledger_balance' => $sourceAfter,
                'available_balance' => $sourceAvailableAfter,
                'last_transaction_date' => $out->transaction_date,
            ]);
            $destination->update([
                'ledger_balance' => $destinationAfter,
                'available_balance' => $destinationAvailableAfter,
                'last_transaction_date' => $in->transaction_date,
            ]);
            $out->update([
                'running_balance' => $sourceAfter,
                'status' => 'confirmed',
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
            ]);
            $in->update([
                'running_balance' => $destinationAfter,
                'status' => 'confirmed',
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
            ]);

            // Both member accounts use the same savings register control account,
            // so this internal movement has no general-ledger effect.
            return $out->fresh();
        });
    }

    public function generateSavingsTransactionNumber()
    {
        do {
            $number = 'SAV-TRX-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(6));
        } while (SavingsTransaction::where('transaction_number', $number)->exists());

        return $number;
    }
}
