<?php

namespace App\Services;

use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanApplication;
use App\Models\LoanApplications\LoanGuarantor;
use App\Models\LoanApplications\LoanRepayment;
use App\Models\LoanApplications\LoanRepaymentSchedule;
use App\Models\Savings\SavingsAccountHold;
use App\Models\Savings\SavingsProduct;
use App\Models\Savings\SavingsTransaction;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Turns a recorded guarantee into an enforceable one by holding the
 * guarantor's explicitly pledged eligible savings for the life of the loan.
 *
 * Balance movements must run inside a database transaction.
 */
class LoanGuarantorService
{
    /**
     * Guarantors must have consented and signed before a loan is approved.
     */
    public function assertConsented(LoanApplication $application): void
    {
        $blocked = $application->guarantors
            ->filter(fn($guarantor) => $guarantor->status !== 'accepted'
                || !$guarantor->signature
                || (float) $guarantor->consented_savings_amount <= 0);

        if ($blocked->isNotEmpty()) {
            throw ValidationException::withMessages([
                'guarantors' => 'Every guarantor must accept, agree to an amount, and sign before approval. Pending: '
                    . $blocked->pluck('guarantor_name')->implode(', ') . '.',
            ]);
        }
    }

    /**
     * Hold eligible savings of every accepted guarantor against the new loan.
     */
    public function placeHolds(LoanApplication $application, Loan $loan): void
    {
        foreach ($application->guarantors as $guarantor) {
            $this->holdGuarantor($guarantor, $loan);
        }
    }

    public function holdGuarantor(LoanGuarantor $guarantor, Loan $loan): void
    {
        $amount = round((float) $guarantor->consented_savings_amount, 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'guarantors' => $guarantor->guarantor_name . ' must pledge a positive amount of eligible savings.',
            ]);
        }

        $eligibleProductIds = SavingsProduct::whereIn('product_type', ['compulsory', 'voluntary'])
            ->where('can_secure_loan', true)
            ->where('is_active', true)
            ->pluck('id');
        if ($eligibleProductIds->isEmpty()) {
            throw ValidationException::withMessages([
                'guarantors' => 'Configure at least one active compulsory or voluntary savings product for loan security before approving loans.',
            ]);
        }

        $remaining = $amount;
        $accounts = DB::table('savings_accounts')
            ->where('member_id', $guarantor->member_id)
            ->whereIn('savings_product_id', $eligibleProductIds)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($accounts as $account) {
            if ($remaining <= 0) {
                break;
            }
            $free = max(0, round(
                (float) $account->ledger_balance
                - (float) $account->held_balance
                - (float) $account->fixed_deposit_locked_principal,
                2
            ));
            $take = round(min($remaining, $free), 2);
            if ($take <= 0) {
                continue;
            }
            $newHeld = round((float) $account->held_balance + $take, 2);
            DB::table('savings_accounts')->where('id', $account->id)->update([
                'held_balance' => $newHeld,
                'available_balance' => max(0, round(
                    (float) $account->ledger_balance - $newHeld - (float) $account->fixed_deposit_locked_principal,
                    2
                )),
                'updated_at' => now(),
            ]);
            SavingsAccountHold::create([
                'savings_account_id' => $account->id,
                'loan_id' => $loan->id,
                'loan_guarantor_id' => $guarantor->id,
                'amount' => $take,
                'hold_type' => 'loan_security',
                'held_date' => now()->toDateString(),
                'status' => 'active',
                'created_by' => Auth::id() ?: 0,
                'released_by' => 0,
                'remarks' => 'Eligible savings pledged for loan ' . $loan->loan_number,
            ]);
            $remaining = round($remaining - $take, 2);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'guarantors' => $guarantor->guarantor_name . ' no longer has enough available eligible savings to secure this loan.',
            ]);
        }

        $guarantor->update([
            'status' => 'held',
            'loan_id' => $loan->id,
            'held_amount' => $amount,
            'released_at' => null,
            'released_by' => null,
        ]);
    }

    /**
     * Release one guarantor's holds. The final status is 'released' when the
     * loan is complete and 'replaced' when another guarantor takes over.
     */
    public function releaseGuarantor(LoanGuarantor $guarantor, string $finalStatus = 'released'): void
    {
        $savingsHolds = SavingsAccountHold::where('loan_guarantor_id', $guarantor->id)
            ->where('hold_type', 'loan_security')
            ->where('status', 'active')
            ->lockForUpdate()
            ->get();

        foreach ($savingsHolds as $hold) {
            $account = DB::table('savings_accounts')->where('id', $hold->savings_account_id)->lockForUpdate()->first();
            if ($account) {
                $newHeld = max(0, round((float) $account->held_balance - (float) $hold->amount, 2));
                DB::table('savings_accounts')->where('id', $account->id)->update([
                    'held_balance' => $newHeld,
                    'available_balance' => max(0, round(
                        (float) $account->ledger_balance - $newHeld - (float) $account->fixed_deposit_locked_principal,
                        2
                    )),
                    'updated_at' => now(),
                ]);
            }
            $hold->update([
                'status' => 'released',
                'released_date' => now()->toDateString(),
                'released_by' => Auth::id() ?: 0,
            ]);
        }

        $guarantor->update([
            'status' => $finalStatus,
            'held_amount' => 0,
            'released_at' => now(),
            'released_by' => Auth::id(),
        ]);
    }

    /**
     * Release every held guarantee on a loan that has been fully repaid.
     */
    public function releaseForLoan(Loan $loan): void
    {
        LoanGuarantor::where('loan_id', $loan->id)->where('status', 'held')->lockForUpdate()->get()
            ->each(fn($guarantor) => $this->releaseGuarantor($guarantor));
    }

    /**
     * Re-hold guarantees released by full repayment when a repayment is
     * reversed. Best effort: a guarantor who has since spent the savings is
     * logged for staff follow-up rather than blocking the reversal.
     */
    public function reinstateForLoan(Loan $loan): void
    {
        LoanGuarantor::where('loan_id', $loan->id)->where('status', 'released')->lockForUpdate()->get()
            ->each(function ($guarantor) use ($loan) {
                try {
                    DB::transaction(function () use ($guarantor, $loan) {
                        $this->holdGuarantor($guarantor, $loan);
                    });
                } catch (ValidationException $e) {
                    Log::warning("Guarantee {$guarantor->id} on loan {$loan->id} could not be re-held after repayment reversal.");
                }
            });
    }

    /**
     * Call a guarantee on a defaulting loan.
     *
     * Held eligible savings are applied to the loan
     * as a repayment (penalty, interest, fees, then principal, oldest
     * installment first). Only what is held can be taken, and never more than
     * the loan's open installments.
     *
     * @return array{repayment: LoanRepayment, amount: float}
     */
    public function invoke(LoanGuarantor $guarantor, ?float $requested, string $reason, string $date): array
    {
        return DB::transaction(function () use ($guarantor, $requested, $reason, $date) {
            $guarantor = LoanGuarantor::whereKey($guarantor->id)->lockForUpdate()->firstOrFail();
            if ($guarantor->status !== 'held' || !$guarantor->loan_id) {
                throw ValidationException::withMessages(['guarantee' => 'Only a guarantee that is currently held can be invoked.']);
            }

            $loan = Loan::whereKey($guarantor->loan_id)->lockForUpdate()->firstOrFail();
            if (!in_array($loan->status, ['active', 'in_arrears'], true)) {
                throw ValidationException::withMessages(['guarantee' => 'A guarantee can only be invoked on an active loan.']);
            }
            if (LoanRepayment::where('loan_id', $loan->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['guarantee' => 'Confirm or cancel the pending repayments before invoking a guarantee.']);
            }

            $owed = round((float) LoanRepaymentSchedule::where('loan_id', $loan->id)
                ->whereIn('status', ['pending', 'partially_paid', 'overdue'])
                ->sum('outstanding_amount'), 2);
            if ($owed <= 0) {
                throw ValidationException::withMessages(['guarantee' => 'Nothing is owed on this loan.']);
            }

            $target = $requested !== null ? round($requested, 2)
                : (round((float) $loan->arrears_amount, 2) > 0 ? round((float) $loan->arrears_amount, 2) : $owed);
            if ($target <= 0) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount greater than zero.']);
            }
            if ($target > $owed) {
                throw ValidationException::withMessages(['amount' => 'The amount is more than the ' . number_format($owed, 2) . ' owed on the loan.']);
            }

            $savingsHolds = SavingsAccountHold::where('loan_guarantor_id', $guarantor->id)
                ->where('hold_type', 'loan_security')
                ->where('status', 'active')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $remaining = $target;
            $savingsDebits = [];

            foreach ($savingsHolds as $hold) {
                if ($remaining <= 0) {
                    break;
                }
                $account = \App\Models\Savings\SavingsAccount::with('savingsProduct')
                    ->whereKey($hold->savings_account_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $amount = round(min($remaining, (float) $hold->amount), 2);
                $amount = min($amount, round((float) $account->ledger_balance, 2));
                if ($amount <= 0 || (float) $account->held_balance + 0.001 < $amount) {
                    continue;
                }

                $newBalance = round((float) $account->ledger_balance - $amount, 2);
                $newHeld = max(0, round((float) $account->held_balance - $amount, 2));
                $newAvailable = max(0, round(
                    $newBalance - $newHeld - (float) $account->fixed_deposit_locked_principal,
                    2
                ));

                $transaction = SavingsTransaction::create([
                    'savings_account_id' => $account->id,
                    'transaction_number' => $this->savingsTransactionNumber(),
                    'transaction_type' => 'withdrawal',
                    'direction' => 'debit',
                    'amount' => $amount,
                    'running_balance' => $newBalance,
                    'transaction_date' => $date,
                    'value_date' => $date,
                    'payment_method' => 'system',
                    'status' => 'confirmed',
                    'recorded_by' => Auth::id() ?: 0,
                    'confirmed_by' => Auth::id(),
                    'confirmed_at' => now(),
                    'loan_guarantor_id' => $guarantor->id,
                    'description' => 'Pledged savings applied to loan ' . $loan->loan_number,
                ]);

                $account->update([
                    'ledger_balance' => $newBalance,
                    'held_balance' => $newHeld,
                    'available_balance' => $newAvailable,
                    'last_transaction_date' => $date,
                ]);

                $left = round((float) $hold->amount - $amount, 2);
                $hold->update($left > 0
                    ? ['amount' => $left]
                    : [
                        'amount' => 0,
                        'status' => 'released',
                        'released_date' => $date,
                        'released_by' => Auth::id() ?: 0,
                        'remarks' => 'Applied to loan ' . $loan->loan_number,
                    ]);

                $savingsDebits[] = $transaction;
                $remaining = round($remaining - $amount, 2);
            }
            $taken = round($target - $remaining, 2);
            if ($taken <= 0) {
                throw ValidationException::withMessages(['guarantee' => 'The guarantor has no held security available to apply.']);
            }

            $stillHeld = round(
                (float) SavingsAccountHold::where('loan_guarantor_id', $guarantor->id)->where('hold_type', 'loan_security')->where('status', 'active')->sum('amount'),
                2
            );
            $guarantor->update([
                'status' => $stillHeld > 0 ? 'held' : 'invoked',
                'held_amount' => $stillHeld,
                'invoked_at' => now(),
                'invoked_by' => Auth::id(),
                'invoked_amount' => round((float) $guarantor->invoked_amount + $taken, 2),
                'invocation_reason' => $reason,
            ]);

            $repayment = LoanRepayment::create([
                'loan_id' => $loan->id,
                'member_id' => $loan->member_id,
                'repayment_number' => $this->repaymentNumber(),
                'payment_date' => $date,
                'value_date' => $date,
                'amount_paid' => $taken,
                'principal_amount' => 0,
                'interest_amount' => 0,
                'penalty_amount' => 0,
                'fees_amount' => 0,
                'unallocated_amount' => 0,
                'payment_method' => 'guarantee',
                'payer_name' => $guarantor->guarantor_name,
                'recorded_by' => Auth::id(),
                'status' => 'pending',
                'loan_guarantor_id' => $guarantor->id,
                'remarks' => 'Guarantor security applied: ' . $reason,
            ]);

            $repayment = app(LoanRepaymentConfirmationService::class)->confirm($repayment->id, false);
            app(JournalPostingService::class)->postSavingsGuaranteeInvocation($repayment, $savingsDebits);

            return ['repayment' => $repayment, 'amount' => $taken];
        });
    }

    private function savingsTransactionNumber(): string
    {
        do {
            $number = 'SAV-TRX-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(6));
        } while (SavingsTransaction::where('transaction_number', $number)->exists());

        return $number;
    }

    private function repaymentNumber(): string
    {
        do {
            $number = 'RP-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(6));
        } while (LoanRepayment::where('repayment_number', $number)->exists());

        return $number;
    }
}
