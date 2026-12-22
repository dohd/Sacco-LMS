<?php

namespace App\Services;

use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanRepayment;
use App\Models\LoanApplications\LoanRepaymentSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Confirms a pending loan repayment: allocates it to due installments (penalty,
 * interest, fees, then principal, oldest first), applies excess to principal,
 * updates any remaining schedule and posts the receipt to the ledger.
 *
 * Must run inside a transaction.
 */
class LoanRepaymentConfirmationService
{
    public function confirm(int $id, bool $post = true): LoanRepayment
    {
        $repayment = LoanRepayment::whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($repayment->status !== 'pending') {
            throw ValidationException::withMessages([
                'repayment' => 'Only pending repayments can be confirmed.'
            ]);
        }

        $loan = Loan::whereKey($repayment->loan_id)
            ->lockForUpdate()
            ->firstOrFail();

        if (!$loan->is_opening_balance && (float) $loan->amount_disbursed <= 0) {
            throw ValidationException::withMessages(['loan_id' => 'The loan must be disbursed before accepting repayments.']);
        }

        if (!in_array($loan->status, ['active', 'in_arrears', 'restructured'])) {
            throw ValidationException::withMessages([
                'repayment' => "Repayments cannot be posted to a {$loan->status} loan."
            ]);
        }

        // Match the 4-decimal precision tracking used in the approval workflow engine
        $remaining = round((float) $repayment->amount_paid, 4);

        $principalAmount = 0;
        $interestAmount = 0;
        $feesAmount = 0;
        $penaltyAmount = 0;

        $allocations = [];
        $scheduleStatuses = []; // Tracks schedule outcomes dynamically for absolute status updating

        $schedules = LoanRepaymentSchedule::where('loan_id', $loan->id)
            ->whereIn('status', ['pending', 'partially_paid', 'overdue'])
            ->where('outstanding_amount', '>', 0)
            ->orderBy('due_date')
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();
        $loanBefore = $loan->only([
            'principal_balance', 'interest_balance', 'fees_balance', 'penalty_balance',
            'total_outstanding_balance', 'principal_paid', 'interest_paid', 'fees_paid',
            'penalties_paid', 'total_paid', 'monthly_installment', 'maturity_date',
            'repayment_period_months', 'first_repayment_date', 'status',
        ]);

        $isEarlySettlement = (bool) $repayment->is_early_settlement;
        if ($isEarlySettlement && !$post && $repayment->payment_method !== 'refinance') {
            throw ValidationException::withMessages([
                'repayment' => 'Early settlements require the normal ledger-posting workflow.',
            ]);
        }
        $interestWaived = 0.0;
        if ($isEarlySettlement) {
            $settlementService = app(LoanEarlySettlementService::class);
            $quote = $settlementService->quote($loan, $repayment->payment_date, $schedules);
            if (abs(round((float) $repayment->amount_paid, 2) - $quote['settlement_amount']) > 0.009) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'The early settlement amount is no longer current. Refresh the settlement quote before confirming.',
                ]);
            }

            $waiverRemaining = $quote['interest_waived'];
            foreach ($schedules as $schedule) {
                if (Carbon::parse($schedule->due_date)->toDateString() <= Carbon::parse($repayment->payment_date)->toDateString()) {
                    continue;
                }

                $unpaidInterest = $settlementService->unpaidFutureInterest($schedule);
                $waived = round(min($unpaidInterest, $waiverRemaining), 2);
                if ($waived <= 0) {
                    continue;
                }

                $updates = [
                    'interest_due' => round((float) $schedule->interest_due - $waived, 2),
                    'interest_waived' => round((float) $schedule->interest_waived + $waived, 2),
                    'total_due' => max(0, round((float) $schedule->total_due - $waived, 2)),
                ];
                if ($loan->interest_deferred) {
                    $updates['deferred_interest_due'] = max(0, round((float) $schedule->deferred_interest_due - $waived, 2));
                }
                $schedule->update($updates);
                $schedule->outstanding_amount = max(0, round((float) $schedule->total_due - (float) $schedule->total_paid, 2));
                $schedule->save();

                $interestWaived = round($interestWaived + $waived, 2);
                $waiverRemaining = max(0, round($waiverRemaining - $waived, 2));
            }

            if (abs($interestWaived - $quote['interest_waived']) > 0.009) {
                throw ValidationException::withMessages([
                    'interest' => 'The scheduled future interest does not match the loan balance. Review the schedule before early settlement.',
                ]);
            }
        }

        $scheduleFreeOpeningLoan = $loan->is_opening_balance
            && !LoanRepaymentSchedule::where('loan_id', $loan->id)->exists();

        if ($scheduleFreeOpeningLoan) {
            // Legacy balances have no reliable historical schedule. Apply receipts
            // directly to their carried balances: penalties, accrued interest,
            // fees, then principal. No disbursement or schedule is fabricated.
            $openingAllocation = $this->allocateOpeningBalance($loan, $remaining);
            $remaining = $openingAllocation['remaining'];
            $penaltyAmount = round($penaltyAmount + $openingAllocation['penalty'], 4);
            $interestAmount = round($interestAmount + $openingAllocation['interest'], 4);
            $feesAmount = round($feesAmount + $openingAllocation['fees'], 4);
            $principalAmount = round($principalAmount + $openingAllocation['principal'], 4);
        }

        foreach (($scheduleFreeOpeningLoan ? [] : $schedules) as $schedule) {

            if (!$isEarlySettlement && Carbon::parse($schedule->due_date)->toDateString() > Carbon::parse($repayment->payment_date)->toDateString()) {
                $scheduleStatuses[] = $schedule->status;
                continue;
            }

            if ($remaining <= 0) {
                // Unmodified schedules retain their existing state profiles
                $scheduleStatuses[] = $schedule->status;
                continue;
            }

            $scheduleAllocation = $this->allocateScheduleAmount($schedule, $remaining);
            $penaltyPaid = $scheduleAllocation['penalty'];
            $interestPaid = $scheduleAllocation['interest'];
            $feesPaid = $scheduleAllocation['fees'];
            $principalPaid = $scheduleAllocation['principal'];
            $remaining = $scheduleAllocation['remaining'];
            $penaltyAmount = round($penaltyAmount + $penaltyPaid, 4);
            $interestAmount = round($interestAmount + $interestPaid, 4);
            $feesAmount = round($feesAmount + $feesPaid, 4);
            $principalAmount = round($principalAmount + $principalPaid, 4);

            $allocationTotal = round($principalPaid + $interestPaid + $feesPaid + $penaltyPaid, 4);

            if ($allocationTotal <= 0) {
                $scheduleStatuses[] = $schedule->status;
                continue;
            }

            $newPrincipalPaid = round($schedule->principal_paid + $principalPaid, 4);
            $newInterestPaid = round($schedule->interest_paid + $interestPaid, 4);
            $newFeesPaid = round($schedule->fees_paid + $feesPaid, 4);
            $newPenaltyPaid = round($schedule->penalty_paid + $penaltyPaid, 4);

            $totalPaid = round($newPrincipalPaid + $newInterestPaid + $newFeesPaid + $newPenaltyPaid, 4);
            $outstanding = max(0, round($schedule->total_due - $totalPaid, 4));

            if ($outstanding <= 0) {
                $status = 'paid';
                $fullyPaidDate = $repayment->payment_date;
            } elseif (Carbon::parse($schedule->due_date)->lt(Carbon::parse($repayment->payment_date))) {
                $status = 'overdue';
                $fullyPaidDate = null;
            } else {
                $status = 'partially_paid';
                $fullyPaidDate = null;
            }

            $scheduleStatuses[] = $status;

            // Compute the closing principal balance reduction to align with approval capitalization flow
            $newClosingPrincipal = max(0, round($schedule->opening_principal_balance - ($newPrincipalPaid + $newFeesPaid), 4));

            $schedule->update([
                'principal_paid' => $newPrincipalPaid,
                'interest_paid' => $newInterestPaid,
                'fees_paid' => $newFeesPaid,
                'penalty_paid' => $newPenaltyPaid,
                'total_paid' => $totalPaid,
                'outstanding_amount' => $outstanding,
                'closing_principal_balance' => $newClosingPrincipal,
                'fully_paid_date' => $fullyPaidDate,
                'status' => $status,
            ]);

            $allocations[] = [
                'loan_repayment_schedule_id' => $schedule->id,
                'principal_allocated' => $principalPaid,
                'interest_allocated' => $interestPaid,
                'fees_allocated' => $feesPaid,
                'penalty_allocated' => $penaltyPaid,
                'total_allocated' => $allocationTotal,
            ];
        }

        $overpaymentAppliedToPrincipal = 0.0;
        if (!$isEarlySettlement && !$scheduleFreeOpeningLoan && $remaining > 0) {
            $hasPreviouslyPaidFutureInstallment = $schedules->contains(function ($schedule) use ($repayment) {
                return Carbon::parse($schedule->due_date)->toDateString() > Carbon::parse($repayment->payment_date)->toDateString()
                    && round((float) $schedule->total_paid, 2) > 0;
            });
            if ($hasPreviouslyPaidFutureInstallment) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'The remaining schedule includes a previously prepaid future installment. Resolve that advance before applying an additional principal prepayment.',
                ]);
            }
            $remainingPrincipal = max(0, round((float) $loan->principal_balance - $principalAmount - $feesAmount, 4));
            $overpaymentAppliedToPrincipal = min($remaining, $remainingPrincipal);
            $principalAmount = round($principalAmount + $overpaymentAppliedToPrincipal, 4);
            $remaining = round($remaining - $overpaymentAppliedToPrincipal, 4);
        }

        $unallocatedAmount = round($remaining, 4);

        /*
         * Process structural adjustments against Loan balances.
         * NOTE: Because fees were capitalized into the principal asset baseline at approval,
         * both principalAmount and feesAmount are deducted from the principal_balance parameter.
         */
        $newPrincipalBalance = max(0, round($loan->principal_balance - ($principalAmount + $feesAmount), 4));
        $newInterestBalance = max(0, round($loan->interest_balance - $interestAmount - $interestWaived, 4));
        $newFeesBalance = max(0, round($loan->fees_balance - $feesAmount, 4));
        $newPenaltyBalance = max(0, round($loan->penalty_balance - $penaltyAmount, 4));

        $scheduleRecalculation = null;
        if ($overpaymentAppliedToPrincipal > 0) {
            $futureSchedules = $schedules->filter(function ($schedule) use ($repayment) {
                return Carbon::parse($schedule->due_date)->toDateString() > Carbon::parse($repayment->payment_date)->toDateString();
            })->values();

            if ($futureSchedules->isNotEmpty()) {
                $scheduleRecalculation = $this->recalculateRemainingSchedule(
                    $loan,
                    $repayment,
                    $futureSchedules,
                    $newPrincipalBalance,
                    $newInterestBalance,
                    $newFeesBalance,
                    $newPenaltyBalance,
                    $loanBefore
                );
                if ($scheduleRecalculation) {
                    $newInterestBalance = $scheduleRecalculation['interest_balance'];
                } else {
                    $principalAmount = round($principalAmount - $overpaymentAppliedToPrincipal, 4);
                    $remaining = round($remaining + $overpaymentAppliedToPrincipal, 4);
                    $unallocatedAmount = round($remaining, 4);
                    $newPrincipalBalance = max(0, round($loan->principal_balance - ($principalAmount + $feesAmount), 4));
                }
            }
        }

        $newTotalOutstanding = round($newPrincipalBalance + $newInterestBalance + $newFeesBalance + $newPenaltyBalance, 4);

        $newLoanPrincipalPaid = round($loan->principal_paid + $principalAmount, 4);
        $newLoanInterestPaid = round($loan->interest_paid + $interestAmount, 4);
        $newLoanFeesPaid = round($loan->fees_paid + $feesAmount, 4);
        $newLoanPenaltiesPaid = round($loan->penalties_paid + $penaltyAmount, 4);

        $newTotalPaid = round($loan->total_paid + $principalAmount + $interestAmount + $feesAmount + $penaltyAmount, 4);

        // Deterministically deduce the target loan state matrix directly from active records
        $hasOverdue = in_array('overdue', $scheduleStatuses);
        $loanStatus = $newTotalOutstanding <= 0
            ? 'fully_paid'
            : ($scheduleFreeOpeningLoan
                ? $loan->status
                : ($hasOverdue ? 'in_arrears' : ($loan->status === 'restructured' ? 'restructured' : 'active')));

        if ($isEarlySettlement && ($newTotalOutstanding > 0.001 || $unallocatedAmount > 0.001)) {
            throw ValidationException::withMessages([
                'amount_paid' => 'The early settlement quote does not fully clear this loan. Review its balances and schedule before confirming.',
            ]);
        }

        /*
         * Persist transaction allocation detail records
         */
        foreach ($allocations as $allocation) {
            $repayment->allocations()->create([
                'loan_repayment_schedule_id' => $allocation['loan_repayment_schedule_id'],
                'loan_id' => $loan->id,
                'member_id' => $loan->member_id,
                'principal_allocated' => $allocation['principal_allocated'],
                'interest_allocated' => $allocation['interest_allocated'],
                'fees_allocated' => $allocation['fees_allocated'],
                'penalty_allocated' => $allocation['penalty_allocated'],
                'total_allocated' => $allocation['total_allocated'],
                'allocated_by' => Auth::id(),
                'allocated_at' => now(),
                'status' => 'active',
            ]);
        }

        /*
         * Update the parent repayment execution entity ledger state
         */
        $snapshot = $scheduleRecalculation
            ? $scheduleRecalculation['snapshot']
            : [
                'old_schedules' => [],
                'created_schedule_ids' => [],
                'loan_before' => $loanBefore,
            ];
        $snapshot['loan_after'] = [
            'total_outstanding_balance' => round($newTotalOutstanding, 2),
        ];

        $repayment->update([
            'loan_status_before' => $loan->status,
            'principal_amount' => round($principalAmount, 2),
            'interest_amount' => round($interestAmount, 2),
            'fees_amount' => round($feesAmount, 2),
            'penalty_amount' => round($penaltyAmount, 2),
            'interest_waived' => round($interestWaived, 2),
            'unallocated_amount' => round($unallocatedAmount, 2),
            'schedule_recalculation_snapshot' => $snapshot,
            'status' => 'confirmed',
        ]);

        /*
         * Sync core parameters on the active Loan entity model
         */
        $loan->update([
            'principal_balance' => round($newPrincipalBalance, 2),
            'interest_balance' => round($newInterestBalance, 2),
            'fees_balance' => round($newFeesBalance, 2),
            'penalty_balance' => round($newPenaltyBalance, 2),
            'total_outstanding_balance' => round($newTotalOutstanding, 2),
            'principal_paid' => round($newLoanPrincipalPaid, 2),
            'interest_paid' => round($newLoanInterestPaid, 2),
            'fees_paid' => round($newLoanFeesPaid, 2),
            'penalties_paid' => round($newLoanPenaltiesPaid, 2),
            'total_paid' => round($newTotalPaid, 2),
            'status' => $loanStatus,
            'monthly_installment' => $scheduleRecalculation['monthly_installment'] ?? $loan->monthly_installment,
            'maturity_date' => $scheduleRecalculation['maturity_date'] ?? $loan->maturity_date,
            'closed_date' => $isEarlySettlement ? $repayment->payment_date : $loan->closed_date,
            'closed_by' => $isEarlySettlement ? Auth::id() : $loan->closed_by,
            'closure_reason' => $isEarlySettlement
                ? 'Early settlement via repayment ' . $repayment->repayment_number
                : $loan->closure_reason,
        ]);

        // A fully repaid loan releases guarantors' eligible savings holds.
        if ($loanStatus === 'fully_paid') {
            app(\App\Services\LoanGuarantorService::class)->releaseForLoan($loan);
        }

        // Post the receipt to the general ledger; any failure rolls back the confirmation.
        // Guarantee repayments are posted by the guarantee invocation itself.
        if ($post) {
            if ($isEarlySettlement && $interestWaived > 0) {
                app(JournalPostingService::class)->postEarlySettlementInterestWaiver($repayment->fresh(), $interestWaived);
            }
            app(JournalPostingService::class)->postLoanRepaymentReceipt($repayment->fresh());
        }

        return $repayment->fresh();
    }

    /** Calculate a schedule's waterfall allocation without changing the schedule. */
    public function allocateScheduleAmount(LoanRepaymentSchedule $schedule, float $remaining): array
    {
        $penalty = min($remaining, max(0, round((float) $schedule->penalty_due - (float) $schedule->penalty_paid, 4)));
        $remaining = round($remaining - $penalty, 4);
        $interest = min($remaining, max(0, round((float) $schedule->interest_due - (float) $schedule->interest_paid, 4)));
        $remaining = round($remaining - $interest, 4);
        $fees = min($remaining, max(0, round((float) $schedule->fees_due - (float) $schedule->fees_paid, 4)));
        $remaining = round($remaining - $fees, 4);
        $principal = min($remaining, max(0, round((float) $schedule->principal_due - (float) $schedule->principal_paid, 4)));
        $remaining = round($remaining - $principal, 4);

        return [
            'penalty' => $penalty,
            'interest' => $interest,
            'fees' => $fees,
            'principal' => $principal,
            'total' => round($penalty + $interest + $fees + $principal, 4),
            'remaining' => $remaining,
        ];
    }

    /** Calculate an opening-balance loan's waterfall allocation without changing the loan. */
    public function allocateOpeningBalance(Loan $loan, float $remaining): array
    {
        $penalty = min($remaining, max(0, round((float) $loan->penalty_balance, 4)));
        $remaining = round($remaining - $penalty, 4);
        $interest = min($remaining, max(0, round((float) $loan->interest_balance, 4)));
        $remaining = round($remaining - $interest, 4);
        $fees = min($remaining, max(0, round((float) $loan->fees_balance, 4)));
        $remaining = round($remaining - $fees, 4);
        $principal = min($remaining, max(0, round((float) $loan->principal_balance, 4)));
        $remaining = round($remaining - $principal, 4);

        return compact('penalty', 'interest', 'fees', 'principal', 'remaining');
    }

    /** Rebuild unpaid installments across the same remaining term after principal prepayment. */
    private function recalculateRemainingSchedule($loan, LoanRepayment $repayment, $futureSchedules, float $principal, float $interestBalance, float $feesBalance, float $penaltyBalance, array $loanBefore): ?array
    {
        $loan->loadMissing('loanApplication.loanProduct');
        $product = optional($loan->loanApplication)->loanProduct;
        if (!$product || $principal <= 0) {
            return null;
        }

        $oldForecasts = $futureSchedules->map(function ($schedule) {
            return $schedule->future_interest_due !== null
                ? round((float) $schedule->future_interest_due, 2)
                : round((float) $schedule->interest_due, 2);
        })->values();
        $oldForecastTotal = round($oldForecasts->sum(), 2);
        $carriedInterest = max(0, round($interestBalance - $oldForecastTotal, 2));
        $capitalizedFees = min($principal, round($futureSchedules->sum(function ($schedule) {
            return max(0, (float) $schedule->fees_due - (float) $schedule->fees_paid);
        }), 2));
        $firstSchedule = $futureSchedules->first();
        // Waived schedule rows keep their unique loan/installment numbers for audit and reversal.
        // Assign replacement rows numbers after the highest existing installment.
        $firstNumber = ((int) LoanRepaymentSchedule::where('loan_id', $loan->id)->max('installment_number')) + 1;
        $months = $futureSchedules->count();

        $schedule = app(LoanAmortizationService::class)->buildRestructureSchedule(
            $principal,
            $capitalizedFees,
            $carriedInterest,
            $feesBalance,
            $penaltyBalance,
            $months,
            (float) ($loan->interest_rate ?: $product->interest_rate),
            $loan->interest_method ?: $product->interest_method,
            $product->interest_frequency,
            $firstSchedule->due_date,
            $firstNumber,
            (bool) $loan->interest_deferred
        );

        $forecastDelta = round($schedule['interest_total'] - $oldForecastTotal, 2);
        if (abs($forecastDelta) >= 0.01 && (!$product->interest_receivable_account_id || ($loan->interest_deferred
            ? !$product->unearned_interest_account_id
            : !$product->interest_income_account_id))) {
            throw ValidationException::withMessages([
                'amount_paid' => 'The loan product needs interest receivable and the configured unearned interest or interest income account before its schedule can be recalculated.',
            ]);
        }

        $scheduleSnapshot = $futureSchedules->map(function ($item) {
            return $item->getAttributes();
        })->values()->all();

        foreach ($futureSchedules as $oldSchedule) {
            $oldSchedule->update(['status' => 'waived', 'outstanding_amount' => 0]);
        }

        $newRows = [];
        foreach ($schedule['rows'] as $index => $row) {
            $oldForecast = (float) ($oldForecasts[$index] ?? 0);
            $row['interest_adjustment_amount'] = round((float) $row['future_interest_due'] - $oldForecast, 2);
            $row['loan_id'] = $loan->id;
            $row['member_id'] = $loan->member_id;
            $row['remarks'] = 'Installment recalculated after principal overpayment ' . $repayment->repayment_number . '.';
            $row['created_at'] = now();
            $row['updated_at'] = now();
            $newRows[] = $row;
        }
        LoanRepaymentSchedule::insert($newRows);

        $createdIds = LoanRepaymentSchedule::where('loan_id', $loan->id)
            ->where('remarks', 'Installment recalculated after principal overpayment ' . $repayment->repayment_number . '.')
            ->pluck('id')->all();

        return [
            'interest_balance' => round($carriedInterest + $schedule['interest_total'], 2),
            'monthly_installment' => $schedule['monthly_installment'],
            'maturity_date' => $schedule['maturity_date'],
            'snapshot' => [
                'old_schedules' => $scheduleSnapshot,
                'created_schedule_ids' => $createdIds,
                'loan_before' => $loanBefore,
            ],
        ];
    }
}
