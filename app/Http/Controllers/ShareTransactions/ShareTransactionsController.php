<?php

namespace App\Http\Controllers\ShareTransactions;

use App\Http\Controllers\Controller;
use App\Models\Shares\ShareAccount;
use App\Models\Shares\ShareProduct;
use App\Models\Accounting\ChartOfAccount;
use App\Models\Accounting\JournalEntry;
use App\Models\Shares\ShareTransaction;
use App\Services\JournalPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShareTransactionsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $action = $request->route()->getActionMethod();
            if (!in_array($action, ['index', 'show'], true)) {
                $this->requireSaccoPermission($action === 'reverse' ? 'reverse-share-transaction' : 'confirm-share-transaction');
            } elseif (!$this->hasSaccoPermission('confirm-share-transaction')) {
                $this->requireSaccoPermission('view-own-shares');
                $record = $request->route('share_transaction');
                if ($record) {
                    abort_unless($record->shareAccount && $this->ownsMember($record->shareAccount->member_id), 403);
                }
            }
            $this->rejectSystemFields($request, ['status', 'unit_value', 'amount', 'running_units', 'running_balance', 'reversal_of_id']);
            return $next($request);
        });
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $shareTransactions = ShareTransaction::with('shareAccount.member')->when(!$this->hasSaccoPermission('confirm-share-transaction'), function ($query) {
            $query->whereHas('shareAccount', function ($account) {
                $account->whereIn('member_id', \App\Models\Memberships\Member::where('user_id', auth()->id())->select('id'));
            });
        })->latest()->get();

        return view('share_transactions.index', compact('shareTransactions'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        request()->session()->forget(['_old_input', 'errors']);

        return view('share_transactions.create');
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
            'share_account_id' => ['required', 'integer', 'exists:share_accounts,id'],
            'transaction_type' => ['required', 'in:purchase,transfer,redemption,bonus_issue,adjustment'],
            'destination_share_account_id' => ['required_if:transaction_type,transfer', 'nullable', 'integer', 'different:share_account_id', 'exists:share_accounts,id'],
            'direction' => ['nullable', 'in:credit,debit'],
            'units' => ['required', 'integer', 'min:1'],
            'transaction_date' => ['required', 'date'],
            'value_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:cash,mobile_money,bank_transfer,cheque,check_off,internal_transfer,system'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'receipt_number' => ['nullable', 'string', 'max:255', 'unique:share_transactions,receipt_number'],
            'description' => ['nullable', 'string'],
        ]);

        try {
            $transaction = DB::transaction(function () use ($validated) {
                $type = $validated['transaction_type'];
                $lockedAccounts = null;
                if ($type === 'transfer') {
                    $lockedAccounts = ShareAccount::whereIn('id', [$validated['share_account_id'], $validated['destination_share_account_id']])
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $account = $lockedAccounts->get($validated['share_account_id']);
                } else {
                    $account = ShareAccount::whereKey($validated['share_account_id'])->lockForUpdate()->first();
                }

                if (!$account) {
                    throw ValidationException::withMessages(['share_account_id' => 'Share account not found.']);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages(['share_account_id' => "Transactions cannot be posted to a {$account->status} share account."]);
                }

                $product = ShareProduct::find($account->share_product_id);

                if (!$product || !$product->is_active) {
                    throw ValidationException::withMessages(['share_account_id' => 'The share product is inactive or unavailable.']);
                }

                if ($type === 'transfer') {
                    $destination = $lockedAccounts->get($validated['destination_share_account_id']);
                    if (!$destination) {
                        throw ValidationException::withMessages(['destination_share_account_id' => 'Recipient share account not found.']);
                    }
                    if ($destination->status !== 'active') {
                        throw ValidationException::withMessages(['destination_share_account_id' => "Transfers cannot be posted to a {$destination->status} share account."]);
                    }
                    if ((int) $destination->share_product_id !== (int) $account->share_product_id) {
                        throw ValidationException::withMessages(['destination_share_account_id' => 'Share transfers must use accounts with the same share product.']);
                    }

                    $units = (int) $validated['units'];
                    $unitValue = round((float) $product->unit_value, 2);
                    $amount = round($units * $unitValue, 2);
                    if ($units > (int) $account->total_units || round((float) $account->share_balance - $amount, 2) < (float) $account->held_amount) {
                        throw ValidationException::withMessages(['units' => 'The source account does not have enough unheld units for this transfer.']);
                    }
                    if (!is_null($product->maximum_units) && (int) $destination->total_units + $units > (int) $product->maximum_units) {
                        throw ValidationException::withMessages(['units' => 'The transfer would exceed the recipient account maximum units.']);
                    }

                    $groupId = (string) Str::uuid();
                    $base = [
                        'units' => $units,
                        'unit_value' => $unitValue,
                        'amount' => $amount,
                        'transaction_date' => $validated['transaction_date'],
                        'value_date' => $validated['value_date'],
                        'payment_method' => 'internal_transfer',
                        'payment_reference' => $validated['payment_reference'] ?? null,
                        'status' => 'pending',
                        'recorded_by' => Auth::id(),
                        'transfer_group_id' => $groupId,
                        'description' => $validated['description'] ?? 'Internal share transfer',
                    ];

                    ShareTransaction::create($base + [
                        'share_account_id' => $account->id,
                        'transaction_number' => $this->generateShareTransactionNumber(),
                        'transaction_type' => 'transfer_out',
                        'direction' => 'debit',
                        'running_units' => (int) $account->total_units - $units,
                        'running_balance' => round((float) $account->share_balance - $amount, 2),
                        'receipt_number' => null,
                    ]);

                    ShareTransaction::create($base + [
                        'share_account_id' => $destination->id,
                        'transaction_number' => $this->generateShareTransactionNumber(),
                        'transaction_type' => 'transfer_in',
                        'direction' => 'credit',
                        'running_units' => (int) $destination->total_units + $units,
                        'running_balance' => round((float) $destination->share_balance + $amount, 2),
                        'receipt_number' => null,
                    ]);

                    return ShareTransaction::where('transfer_group_id', $groupId)
                        ->where('transaction_type', 'transfer_out')->firstOrFail();
                }

                $creditTypes = ['purchase', 'transfer_in', 'bonus_issue'];
                $debitTypes = ['transfer_out', 'redemption'];

                $direction = in_array($type, $creditTypes) ? 'credit' : (in_array($type, $debitTypes) ? 'debit' : $validated['direction']);

                if (!$direction) {
                    throw ValidationException::withMessages(['direction' => 'An adjustment must specify credit or debit.']);
                }

                $units = (int) $validated['units'];
                $unitValue = round((float) $product->unit_value, 2);
                $amount = round($units * $unitValue, 2);
                $currentUnits = (int) $account->total_units;
                $currentBalance = round((float) $account->share_balance, 2);

                if ($direction === 'debit' && $units > $currentUnits) {
                    throw ValidationException::withMessages(['units' => 'Insufficient share units. Available units: ' . number_format($currentUnits)]);
                }

                $newUnits = $direction === 'credit' ? $currentUnits + $units : $currentUnits - $units;
                $newBalance = $direction === 'credit' ? $currentBalance + $amount : $currentBalance - $amount;

                if ($newBalance < 0) {
                    throw ValidationException::withMessages(['units' => 'The transaction would result in a negative share balance.']);
                }

                if ($direction === 'debit' && $newBalance < (float) $account->held_amount) {
                    throw ValidationException::withMessages(['units' => 'Shares held as loan security cannot be withdrawn. Available: ' . number_format(max(0, $currentBalance - (float) $account->held_amount), 2)]);
                }

                if ($direction === 'credit' && !is_null($product->maximum_units) && $newUnits > $product->maximum_units) {
                    throw ValidationException::withMessages(['units' => 'The transaction would exceed the maximum units allowed for this share product.']);
                }

                $transaction = ShareTransaction::create([
                    'share_account_id' => $account->id,
                    'transaction_number' => $this->generateShareTransactionNumber(),
                    'transaction_type' => $type,
                    'direction' => $direction,
                    'units' => $units,
                    'unit_value' => $unitValue,
                    'amount' => $amount,
                    'running_units' => $newUnits,
                    'running_balance' => $newBalance,
                    'transaction_date' => $validated['transaction_date'],
                    'value_date' => $validated['value_date'],
                    'payment_method' => $validated['payment_method'] ?? null,
                    'payment_reference' => $validated['payment_reference'] ?? null,
                    'receipt_number' => $validated['receipt_number'] ?? null,
                    'status' => 'pending',
                    'recorded_by' => Auth::id(),
                    'reversal_of_id' => null,
                    'description' => $validated['description'] ?? null,
                ]);

                return $transaction;
            });

            return redirect()->route('share_transactions.show', $transaction->id)
                ->with('success', 'Share transaction posted successfully.');
        } catch (\Exception $e) {
            return errorHandler('Error posting share transaction. Please try again.', $e);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(ShareTransaction $shareTransaction)
    {
        $journalEntries = JournalEntry::with(['lines.account'])
            ->where('source_type', ShareTransaction::class)
            ->where('source_id', $shareTransaction->id)
            ->where('event_type', 'like', 'share_%')
            ->orderBy('id')
            ->get();
        $cashAccounts = ChartOfAccount::cashAndBank()->orderBy('code')->get();
        $offsetAccounts = ChartOfAccount::where('is_active', true)
            ->where('is_postable', true)
            ->where('is_control_account', false)
            ->orderBy('code')->get();
        $transferCounterpart = $shareTransaction->transfer_group_id ? $shareTransaction->transferEntries()->first() : null;
        return view('share_transactions.view', compact('shareTransaction', 'cashAccounts', 'offsetAccounts', 'transferCounterpart', 'journalEntries'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(ShareTransaction $shareTransaction)
    {
        if (!request()->session()->hasOldInput()) {
            request()->merge($shareTransaction->toArray());
            request()->flash();
        }

        $transferCounterpart = $shareTransaction->transfer_group_id ? $shareTransaction->transferEntries()->first() : null;
        return view('share_transactions.edit', compact('shareTransaction', 'transferCounterpart'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, ShareTransaction $shareTransaction)
    {
        $validated = $request->validate([
            'transaction_date' => ['required', 'date'],
            'value_date' => ['required', 'date'],
            'payment_method' => ['nullable', 'in:cash,mobile_money,bank_transfer,cheque,check_off,internal_transfer,system'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'receipt_number' => ['nullable', 'string', 'max:255', Rule::unique('share_transactions', 'receipt_number')->ignore($shareTransaction->id)],
            'description' => ['nullable', 'string'],
        ]);

        try {

            DB::transaction(function() use($shareTransaction, $validated) {
                $transaction  = ShareTransaction::whereKey($shareTransaction->id)
                    ->lockForUpdate()
                    ->first();

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'Confirmed or reversed share transactions cannot be edited. Use the reversal workflow.'
                    ]);
                }

                if ($transaction->transfer_group_id) {
                    $pairData = $validated;
                    $pairData['receipt_number'] = null;
                    $pair = ShareTransaction::where('transfer_group_id', $transaction->transfer_group_id)
                        ->orderBy('id')->lockForUpdate()->get();
                    if ($pair->count() !== 2 || $pair->contains(fn ($entry) => $entry->status !== 'pending')) {
                        throw ValidationException::withMessages(['transaction' => 'Both sides of a share transfer must still be pending to edit it.']);
                    }
                    ShareTransaction::where('transfer_group_id', $transaction->transfer_group_id)->update($pairData);
                } else {
                    $transaction->update($validated);
                }
            });

            return redirect()->route('share_transactions.show', $shareTransaction->id)
                ->with('success', 'Share transaction updated successfully.');
        } catch (\Exception $e) {
            return errorHandler('Error updating share transaction. Please try again.', $e);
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

    /**
     * Confirm transaction
     * */
    public function confirm(Request $request, $id)
    {
        $this->requireSaccoPermission('confirm-share-transaction');
        $validated = $request->validate([
            'ledger_account_id' => [
                'nullable',
                'integer',
                Rule::exists('chart_of_accounts', 'id')->where(fn($query) => $query
                    ->where('is_active', true)
                    ->where('is_postable', true)
                    ->where('is_control_account', false)),
            ],
        ]);
        $shareTransaction = ShareTransaction::findOrFail($id);

        try {
            DB::transaction(function () use ($shareTransaction, $validated) {

                $transaction = ShareTransaction::whereKey($shareTransaction->id)
                    ->lockForUpdate()
                    ->first();

                if ($transaction->status !== 'pending') {
                    throw ValidationException::withMessages([
                        'transaction' => 'Only pending transactions can be confirmed.'
                    ]);
                }

                if ($transaction->transfer_group_id) {
                    $this->confirmTransferGroup($transaction);
                    return;
                }
                if (in_array($transaction->transaction_type, ['transfer_in', 'transfer_out'], true)) {
                    throw ValidationException::withMessages(['transaction' => 'This is a legacy one-sided transfer. Create a new linked Transfer instead of confirming one side.']);
                }

                $account = ShareAccount::whereKey($transaction->share_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Share account not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'transaction' => "Transactions cannot be posted to a {$account->status} share account."
                    ]);
                }

                $product = ShareProduct::find($account->share_product_id);

                if (!$product || !$product->is_active) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The share product is inactive or unavailable.'
                    ]);
                }

                $currentUnits = (int) $account->total_units;
                $currentBalance = round((float) $account->share_balance, 2);

                if ($transaction->direction === 'debit' &&
                    $transaction->units > $currentUnits) {

                    throw ValidationException::withMessages([
                        'transaction' => 'Insufficient share units. Available units: ' .
                            number_format($currentUnits)
                    ]);
                }

                $newUnits = $transaction->direction === 'credit'
                    ? $currentUnits + $transaction->units
                    : $currentUnits - $transaction->units;

                $newBalance = $transaction->direction === 'credit'
                    ? $currentBalance + $transaction->amount
                    : $currentBalance - $transaction->amount;

                if ($newBalance < 0) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The transaction would result in a negative share balance.'
                    ]);
                }

                if ($transaction->direction === 'debit' && $newBalance < (float) $account->held_amount) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Shares held as loan security cannot be withdrawn. Available: ' .
                            number_format(max(0, $currentBalance - (float) $account->held_amount), 2)
                    ]);
                }

                if (
                    $transaction->direction === 'credit' &&
                    !is_null($product->maximum_units) &&
                    $newUnits > $product->maximum_units
                ) {
                    throw ValidationException::withMessages([
                        'transaction' => 'The transaction would exceed the maximum units allowed for this share product.'
                    ]);
                }

                // Purchases and redemptions move cash or bank; bonus issues and
                // adjustments need the account that balances them.
                $ledgerAccountId = null;
                if (in_array($transaction->transaction_type, ['purchase', 'redemption', 'bonus_issue', 'adjustment'], true)) {
                    $ledgerAccountId = $validated['ledger_account_id'] ?? $transaction->ledger_account_id;
                    $cashType = in_array($transaction->transaction_type, ['purchase', 'redemption'], true);
                    if (!$ledgerAccountId || ($cashType && !ChartOfAccount::cashAndBank()->whereKey($ledgerAccountId)->exists())) {
                        throw ValidationException::withMessages([
                            'ledger_account_id' => $cashType
                                ? 'Select the cash or bank ledger account for this share transaction.'
                                : 'Select the ledger account that balances this share transaction.',
                        ]);
                    }
                }

                $transaction->update([
                    'running_units' => $newUnits,
                    'running_balance' => $newBalance,
                    'ledger_account_id' => $ledgerAccountId,
                    'status' => 'confirmed',
                    'confirmed_by' => Auth::id(),
                    'confirmed_at' => now(),
                ]);

                $account->update([
                    'total_units' => $newUnits,
                    'share_balance' => $newBalance,
                    'available_amount' => max(
                        0,
                        $newBalance - $account->held_amount
                    ),
                ]);

                // Post to the general ledger; any failure rolls back the confirmation.
                if ($ledgerAccountId) {
                    app(JournalPostingService::class)->postShareTransaction($transaction->fresh());
                }
            });

            return back()->with(
                'success',
                'Share transaction confirmed successfully.'
            );

        } catch (\Exception $e) {
            return errorHandler(
                'Error confirming share transaction. Please try again.',
                $e
            );
        }
    }

    private function confirmTransferGroup(ShareTransaction $transaction): void
    {
        $entries = ShareTransaction::where('transfer_group_id', $transaction->transfer_group_id)
            ->orderBy('id')->lockForUpdate()->get();
        $out = $entries->firstWhere('transaction_type', 'transfer_out');
        $in = $entries->firstWhere('transaction_type', 'transfer_in');
        if ($entries->count() !== 2 || !$out || !$in || $out->status !== 'pending' || $in->status !== 'pending'
            || (int) $out->units !== (int) $in->units
            || abs((float) $out->unit_value - (float) $in->unit_value) > 0.001
            || abs((float) $out->amount - (float) $in->amount) > 0.001) {
            throw ValidationException::withMessages(['transaction' => 'The linked share transfer is incomplete or inconsistent.']);
        }

        $accounts = ShareAccount::whereIn('id', [$out->share_account_id, $in->share_account_id])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $accounts->get($out->share_account_id);
        $recipient = $accounts->get($in->share_account_id);
        if (!$source || !$recipient || $source->id === $recipient->id) {
            throw ValidationException::withMessages(['transaction' => 'Both transfer accounts must exist and be different.']);
        }
        if ($source->status !== 'active' || $recipient->status !== 'active') {
            throw ValidationException::withMessages(['transaction' => 'Both transfer accounts must be active at confirmation.']);
        }
        if ((int) $source->share_product_id !== (int) $recipient->share_product_id) {
            throw ValidationException::withMessages(['transaction' => 'Share transfers must use accounts with the same share product.']);
        }

        $product = ShareProduct::find($source->share_product_id);
        if (!$product || !$product->is_active) {
            throw ValidationException::withMessages(['transaction' => 'The shared share product is inactive or unavailable.']);
        }

        $units = (int) $out->units;
        $unitValue = round((float) $out->unit_value, 2);
        $amount = round($units * $unitValue, 2);
        if (abs($amount - (float) $out->amount) > 0.009) {
            throw ValidationException::withMessages(['transaction' => 'The transfer value does not match its recorded unit value.']);
        }
        $sourceUnits = (int) $source->total_units - $units;
        $sourceBalance = round((float) $source->share_balance - $amount, 2);
        $recipientUnits = (int) $recipient->total_units + $units;
        $recipientBalance = round((float) $recipient->share_balance + $amount, 2);
        if ($sourceUnits < 0 || $sourceBalance < (float) $source->held_amount) {
            throw ValidationException::withMessages(['transaction' => 'The source account no longer has enough unheld shares for this transfer.']);
        }
        if (!is_null($product->maximum_units) && $recipientUnits > (int) $product->maximum_units) {
            throw ValidationException::withMessages(['transaction' => 'The transfer would exceed the recipient account maximum units.']);
        }

        $out->update(['amount' => $amount, 'running_units' => $sourceUnits, 'running_balance' => $sourceBalance, 'status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now()]);
        $in->update(['amount' => $amount, 'running_units' => $recipientUnits, 'running_balance' => $recipientBalance, 'status' => 'confirmed', 'confirmed_by' => Auth::id(), 'confirmed_at' => now()]);
        $source->update(['total_units' => $sourceUnits, 'share_balance' => $sourceBalance, 'available_amount' => max(0, $sourceBalance - (float) $source->held_amount)]);
        $recipient->update(['total_units' => $recipientUnits, 'share_balance' => $recipientBalance, 'available_amount' => max(0, $recipientBalance - (float) $recipient->held_amount)]);
    }

    /**
     * Reverse transaction
     * */
    public function reverse(Request $request, $id)
    {
        $this->requireSaccoPermission('reverse-share-transaction');
        $validated = $request->validate([
            'description' => ['required', 'string', 'max:1000'],
        ]);

        $shareTransaction = ShareTransaction::findOrFail($id);

        try {
            $reversal = DB::transaction(function () use ($shareTransaction, $validated) {

                $original = ShareTransaction::whereKey($shareTransaction->id)
                    ->lockForUpdate()
                    ->first();

                if ($original->status !== 'confirmed') {
                    throw ValidationException::withMessages([
                        'transaction' => 'Only confirmed transactions can be reversed.'
                    ]);
                }

                if ($original->transaction_type === 'reversal'
                    && $original->reversalOf
                    && $original->reversalOf->transfer_group_id) {
                    throw ValidationException::withMessages(['transaction' => 'A linked transfer reversal cannot be reversed as a single side. Create a new linked transfer if a correction is required.']);
                }

                if ($original->transfer_group_id && in_array($original->transaction_type, ['transfer_out', 'transfer_in'], true)) {
                    return $this->reverseTransferGroup($original, $validated['description']);
                }

                if (ShareTransaction::where('reversal_of_id', $original->id)->exists()) {
                    throw ValidationException::withMessages([
                        'transaction' => 'This transaction has already been reversed.'
                    ]);
                }

                $account = ShareAccount::whereKey($original->share_account_id)
                    ->lockForUpdate()
                    ->first();

                if (!$account) {
                    throw ValidationException::withMessages([
                        'transaction' => 'Share account not found.'
                    ]);
                }

                if ($account->status !== 'active') {
                    throw ValidationException::withMessages([
                        'transaction' =>
                            "Transactions cannot be posted to a {$account->status} share account."
                    ]);
                }

                if (
                    $original->direction === 'credit' &&
                    $original->units > $account->total_units
                ) {
                    throw ValidationException::withMessages([
                        'transaction' =>
                            'The transaction cannot be reversed because the account no longer has sufficient units.'
                    ]);
                }

                $direction = $original->direction === 'credit'
                    ? 'debit'
                    : 'credit';

                $newUnits = $direction === 'credit'
                    ? $account->total_units + $original->units
                    : $account->total_units - $original->units;

                $newBalance = $direction === 'credit'
                    ? $account->share_balance + $original->amount
                    : $account->share_balance - $original->amount;

                if ($newBalance < 0) {
                    throw ValidationException::withMessages([
                        'transaction' =>
                            'The reversal would result in a negative share balance.'
                    ]);
                }

                if ($direction === 'debit' && $newBalance < (float) $account->held_amount) {
                    throw ValidationException::withMessages([
                        'transaction' =>
                            'The reversal would take the balance below shares currently held.'
                    ]);
                }

                $reversal = ShareTransaction::create([
                    'share_account_id' => $account->id,
                    'transaction_number' => $this->generateShareTransactionNumber(),
                    'transaction_type' => 'reversal',
                    'direction' => $direction,
                    'units' => $original->units,
                    'unit_value' => $original->unit_value,
                    'amount' => $original->amount,
                    'running_units' => $newUnits,
                    'running_balance' => $newBalance,
                    'transaction_date' => now()->toDateString(),
                    'value_date' => now()->toDateString(),
                    'payment_method' => 'system',
                    'payment_reference' => null,
                    'receipt_number' => null,
                    'status' => 'confirmed',
                    'recorded_by' => Auth::id(),
                    'reversal_of_id' => $original->id,
                    'description' => $validated['description'],
                ]);

                $account->update([
                    'total_units' => $newUnits,
                    'share_balance' => $newBalance,
                    'available_amount' => max(
                        0,
                        $newBalance - $account->held_amount
                    ),
                ]);

                $original->update([
                    'status' => 'reversed',
                ]);

                app(JournalPostingService::class)->reverseShareTransaction($original->fresh(), $validated['description']);

                return $reversal;
            });

            return redirect()
                ->route('share_transactions.show', $reversal->id)
                ->with('success', 'Share transaction reversed successfully.');

        } catch (\Exception $e) {
            return errorHandler(
                'Error reversing share transaction. Please try again.',
                $e
            );
        }
    }

    private function reverseTransferGroup(ShareTransaction $original, string $reason): ShareTransaction
    {
        $entries = ShareTransaction::where('transfer_group_id', $original->transfer_group_id)
            ->orderBy('id')->lockForUpdate()->get();
        $out = $entries->firstWhere('transaction_type', 'transfer_out');
        $in = $entries->firstWhere('transaction_type', 'transfer_in');
        if ($entries->count() !== 2 || !$out || !$in || $out->status !== 'confirmed' || $in->status !== 'confirmed'
            || (int) $out->units !== (int) $in->units
            || abs((float) $out->unit_value - (float) $in->unit_value) > 0.001
            || abs((float) $out->amount - (float) $in->amount) > 0.001) {
            throw ValidationException::withMessages(['transaction' => 'The linked transfer is incomplete or has already been reversed.']);
        }
        foreach ($entries as $entry) {
            if (ShareTransaction::where('reversal_of_id', $entry->id)->exists()) {
                throw ValidationException::withMessages(['transaction' => 'This share transfer has already been reversed.']);
            }
        }

        $accounts = ShareAccount::whereIn('id', [$out->share_account_id, $in->share_account_id])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $accounts->get($out->share_account_id);
        $recipient = $accounts->get($in->share_account_id);
        if (!$source || !$recipient || $source->status !== 'active' || $recipient->status !== 'active') {
            throw ValidationException::withMessages(['transaction' => 'Both transfer accounts must be active to reverse the transfer.']);
        }

        $units = (int) $out->units;
        $amount = round((float) $out->amount, 2);
        $sourceUnits = (int) $source->total_units + $units;
        $sourceBalance = round((float) $source->share_balance + $amount, 2);
        $recipientUnits = (int) $recipient->total_units - $units;
        $recipientBalance = round((float) $recipient->share_balance - $amount, 2);
        $product = ShareProduct::find($source->share_product_id);
        if (!$product || !$product->is_active || (int) $source->share_product_id !== (int) $recipient->share_product_id) {
            throw ValidationException::withMessages(['transaction' => 'The transfer accounts no longer use the same active share product.']);
        }
        if (!is_null($product->maximum_units) && $sourceUnits > (int) $product->maximum_units) {
            throw ValidationException::withMessages(['transaction' => 'Reversing the transfer would exceed the source account maximum units.']);
        }
        if ($recipientUnits < 0 || $recipientBalance < (float) $recipient->held_amount) {
            throw ValidationException::withMessages(['transaction' => 'The recipient no longer has enough unheld shares to reverse this transfer.']);
        }

        $groupId = (string) Str::uuid();
        $reverseOut = ShareTransaction::create([
            'share_account_id' => $source->id,
            'transaction_number' => $this->generateShareTransactionNumber(),
            'transaction_type' => 'reversal', 'direction' => 'credit', 'units' => $units,
            'unit_value' => $out->unit_value, 'amount' => $amount,
            'running_units' => $sourceUnits, 'running_balance' => $sourceBalance,
            'transaction_date' => now()->toDateString(), 'value_date' => now()->toDateString(),
            'payment_method' => 'system', 'status' => 'confirmed', 'recorded_by' => Auth::id(),
            'reversal_of_id' => $out->id, 'transfer_group_id' => $groupId, 'description' => $reason,
        ]);
        ShareTransaction::create([
            'share_account_id' => $recipient->id,
            'transaction_number' => $this->generateShareTransactionNumber(),
            'transaction_type' => 'reversal', 'direction' => 'debit', 'units' => $units,
            'unit_value' => $in->unit_value, 'amount' => $amount,
            'running_units' => $recipientUnits, 'running_balance' => $recipientBalance,
            'transaction_date' => now()->toDateString(), 'value_date' => now()->toDateString(),
            'payment_method' => 'system', 'status' => 'confirmed', 'recorded_by' => Auth::id(),
            'reversal_of_id' => $in->id, 'transfer_group_id' => $groupId, 'description' => $reason,
        ]);

        $source->update(['total_units' => $sourceUnits, 'share_balance' => $sourceBalance, 'available_amount' => max(0, $sourceBalance - (float) $source->held_amount)]);
        $recipient->update(['total_units' => $recipientUnits, 'share_balance' => $recipientBalance, 'available_amount' => max(0, $recipientBalance - (float) $recipient->held_amount)]);
        $out->update(['status' => 'reversed']);
        $in->update(['status' => 'reversed']);

        return $original->id === $out->id ? $reverseOut : ShareTransaction::where('reversal_of_id', $original->id)->firstOrFail();
    }

    public function generateShareTransactionNumber()
    {
        do {
            $number = 'SHA-TRX-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(6));
        } while (ShareTransaction::where('transaction_number', $number)->exists());

        return $number;
    }
}
