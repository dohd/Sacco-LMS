<?php

namespace App\Services;

use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanRepaymentSchedule;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/** Read-only allocation and schedule impact preview for a proposed repayment. */
class LoanRepaymentAllocationPreviewService
{
    public function preview(Loan $loan, float $amount, string $paymentDate): array
    {
        if (!$loan->is_opening_balance && (float) $loan->amount_disbursed <= 0) {
            throw ValidationException::withMessages(['loan_id' => 'The loan must be disbursed before accepting repayments.']);
        }
        if (!in_array($loan->status, ['active', 'in_arrears', 'restructured'], true)) {
            throw ValidationException::withMessages(['loan_id' => "Repayments cannot be posted to a {$loan->status} loan."]);
        }

        $paymentDate = Carbon::parse($paymentDate)->toDateString();
        $schedules = LoanRepaymentSchedule::where('loan_id', $loan->id)
            ->whereIn('status', ['pending', 'partially_paid', 'overdue'])
            ->where('outstanding_amount', '>', 0)
            ->orderBy('due_date')->orderBy('installment_number')->get();
        $hasSchedules = LoanRepaymentSchedule::where('loan_id', $loan->id)->exists();
        $scheduleFreeOpeningLoan = $loan->is_opening_balance && !$hasSchedules;

        $remaining = round($amount, 4);
        $principal = $interest = $fees = $penalties = $scheduledPrincipal = $scheduledInstallments = 0.0;
        $calculator = app(LoanRepaymentConfirmationService::class);

        if ($scheduleFreeOpeningLoan) {
            $allocation = $calculator->allocateOpeningBalance($loan, $remaining);
            $remaining = $allocation['remaining'];
            $principal = $allocation['principal'];
            $interest = $allocation['interest'];
            $fees = $allocation['fees'];
            $penalties = $allocation['penalty'];
        } else {
            foreach ($schedules as $schedule) {
                if (Carbon::parse($schedule->due_date)->toDateString() > $paymentDate || $remaining <= 0) {
                    continue;
                }
                $allocation = $calculator->allocateScheduleAmount($schedule, $remaining);
                $remaining = $allocation['remaining'];
                $principal = round($principal + $allocation['principal'], 4);
                $interest = round($interest + $allocation['interest'], 4);
                $fees = round($fees + $allocation['fees'], 4);
                $penalties = round($penalties + $allocation['penalty'], 4);
                $scheduledPrincipal = round($scheduledPrincipal + $allocation['principal'], 4);
                $scheduledInstallments = round($scheduledInstallments + $allocation['total'], 4);
            }
        }

        $overpaymentPrincipal = 0.0;
        if (!$scheduleFreeOpeningLoan && $remaining > 0) {
            $hasPrepaidFutureInstallment = $schedules->contains(function ($schedule) use ($paymentDate) {
                return Carbon::parse($schedule->due_date)->toDateString() > $paymentDate
                    && round((float) $schedule->total_paid, 2) > 0;
            });
            if ($hasPrepaidFutureInstallment) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'The remaining schedule includes a previously prepaid future installment. Resolve that advance before applying an additional principal prepayment.',
                ]);
            }

            $remainingPrincipal = max(0, round((float) $loan->principal_balance - $principal - $fees, 4));
            $overpaymentPrincipal = min($remaining, $remainingPrincipal);
            $principal = round($principal + $overpaymentPrincipal, 4);
            $remaining = round($remaining - $overpaymentPrincipal, 4);
        }

        $unallocated = round($remaining, 4);
        $futureSchedules = $schedules->filter(function ($schedule) use ($paymentDate) {
            return Carbon::parse($schedule->due_date)->toDateString() > $paymentDate;
        })->values();
        $schedulePlan = null;

        if ($overpaymentPrincipal > 0 && $futureSchedules->isNotEmpty()) {
            $newPrincipal = max(0, round((float) $loan->principal_balance - $principal - $fees, 4));
            $newInterest = max(0, round((float) $loan->interest_balance - $interest, 4));
            $newFees = max(0, round((float) $loan->fees_balance - $fees, 4));
            $newPenalties = max(0, round((float) $loan->penalty_balance - $penalties, 4));
            $schedulePlan = $this->buildSchedulePlan($loan, $futureSchedules, $newPrincipal, $newInterest, $newFees, $newPenalties);

            if ($schedulePlan) {
                $newInterest = $schedulePlan['interest_balance'];
            } else {
                $principal = round($principal - $overpaymentPrincipal, 4);
                $remaining = round($remaining + $overpaymentPrincipal, 4);
                $unallocated = round($remaining, 4);
                $overpaymentPrincipal = 0.0;
            }
        }

        return [
            'amount_paid' => round($amount, 2),
            'penalties' => round($penalties, 2),
            'interest' => round($interest, 2),
            'fees' => round($fees, 2),
            'principal' => round($principal, 2),
            'scheduled_principal' => round($scheduledPrincipal, 2),
            'principal_prepayment' => round($overpaymentPrincipal, 2),
            'scheduled_installments' => round($scheduledInstallments, 2),
            'unallocated' => round($unallocated, 2),
            'schedule_recalculated' => (bool) $schedulePlan,
            'monthly_installment' => round((float) ($schedulePlan['monthly_installment'] ?? $loan->monthly_installment), 2),
            'remaining_installments' => $futureSchedules->count(),
        ];
    }

    private function buildSchedulePlan(Loan $loan, $futureSchedules, float $principal, float $interestBalance, float $feesBalance, float $penaltyBalance): ?array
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
        $schedule = app(LoanAmortizationService::class)->buildRestructureSchedule(
            $principal,
            $capitalizedFees,
            $carriedInterest,
            $feesBalance,
            $penaltyBalance,
            $futureSchedules->count(),
            (float) ($loan->interest_rate ?: $product->interest_rate),
            $loan->interest_method ?: $product->interest_method,
            $product->interest_frequency,
            $firstSchedule->due_date,
            (int) $futureSchedules->min('installment_number'),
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

        return [
            'interest_balance' => round($carriedInterest + $schedule['interest_total'], 2),
            'monthly_installment' => $schedule['monthly_installment'],
        ];
    }
}
