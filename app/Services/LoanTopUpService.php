<?php

namespace App\Services;

use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanApplication;
use App\Models\LoanApplications\LoanDisbursement;
use App\Models\LoanApplications\LoanRepayment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoanTopUpService
{
    public function validateExistingLoan(int $loanId, int $memberId, $product, ?int $applicationId = null): Loan
    {
        if (!$product || !$product->allows_top_up) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'The selected loan product does not allow top-ups.']);
        }

        $loan = Loan::whereKey($loanId)->lockForUpdate()->firstOrFail();
        if ((int) $loan->member_id !== $memberId) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'Choose one of this member\'s loans.']);
        }
        $pendingReplacement = LoanApplication::where('top_up_loan_id', $loan->id)
            ->whereIn('status', ['submitted', 'under_review', 'approved', 'disbursed'])
            ->when($applicationId, fn ($query) => $query->where('id', '!=', $applicationId))
            ->exists();
        if ($pendingReplacement) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'Another replacement application is already linked to this loan.']);
        }
        if (LoanRepayment::where('loan_id', $loan->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'Resolve pending repayments on the existing loan before applying for a top-up.']);
        }
        if ($loan->is_opening_balance || (float) $loan->amount_disbursed <= 0 || (float) $loan->approved_amount <= 0
            || !in_array($loan->status, ['active', 'in_arrears', 'restructured'], true)) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'Only a disbursed, non-opening loan that is still active can be topped up.']);
        }
        if (!$loan->loanApplication || !$loan->loanApplication->loanProduct) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'The existing loan must have a loan product with accounting mappings before it can be topped up.']);
        }

        $repaidPercentage = round((float) $loan->principal_paid / (float) $loan->approved_amount * 100, 4);
        $minimum = (float) ($product->minimum_repaid_percentage_for_top_up ?? 0);
        if ($repaidPercentage + 0.0001 < $minimum) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'The existing loan has not reached the product\'s minimum repaid percentage.']);
        }

        return $loan;
    }

    public function quote(Loan $loan, string $date): array
    {
        if ($loan->is_opening_balance || (float) $loan->amount_disbursed <= 0
            || !in_array($loan->status, ['active', 'in_arrears', 'restructured'], true)) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'This loan cannot be settled as part of a top-up.']);
        }
        if (LoanRepayment::where('loan_id', $loan->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['top_up_loan_id' => 'Resolve pending repayments on the existing loan before quoting a top-up.']);
        }

        return app(LoanEarlySettlementService::class)->quote($loan, $date);
    }

    /** Settle the old loan, release its holds, then secure the replacement loan atomically. */
    public function settleForDisbursement(LoanDisbursement $disbursement): array
    {
        $disbursement->loadMissing(['loan.loanApplication.loanProduct', 'loan.loanApplication.topUpLoan']);
        $loan = $disbursement->loan;
        $application = $loan->loanApplication;
        if (!$application || !$application->top_up_loan_id) {
            return [];
        }

        $oldLoan = Loan::whereKey($application->top_up_loan_id)->lockForUpdate()->firstOrFail();
        $quote = $this->quote($oldLoan, $disbursement->disbursement_date ?: today()->toDateString());
        $gross = round((float) $disbursement->gross_amount, 2);
        $net = round($gross - $quote['settlement_amount'], 2);
        if ($net <= 0) {
            throw ValidationException::withMessages(['disbursement' => 'The approved top-up must exceed the old loan payoff amount.']);
        }
        if ($disbursement->top_up_payoff_amount !== null
            && abs(round((float) $disbursement->top_up_payoff_amount - $quote['settlement_amount'], 2)) > 0.009) {
            throw ValidationException::withMessages(['disbursement' => 'The payoff changed since payment details were saved. Update the disbursement date and confirm the new net payout before processing.']);
        }

        $oldRepayment = LoanRepayment::create([
            'loan_id' => $oldLoan->id,
            'member_id' => $oldLoan->member_id,
            'repayment_number' => 'REFI-' . $disbursement->disbursement_number,
            'payment_date' => $quote['settlement_date'],
            'value_date' => $quote['settlement_date'],
            'amount_paid' => $quote['settlement_amount'],
            'principal_amount' => 0,
            'interest_amount' => 0,
            'fees_amount' => 0,
            'penalty_amount' => 0,
            'unallocated_amount' => 0,
            'payment_method' => 'refinance',
            'is_early_settlement' => true,
            'recorded_by' => Auth::id(),
            'status' => 'pending',
            'remarks' => 'Settled by replacement loan disbursement ' . $disbursement->disbursement_number,
        ]);

        $oldRepayment = app(LoanRepaymentConfirmationService::class)->confirm($oldRepayment->id, false);
        if ((float) $oldRepayment->interest_waived > 0) {
            app(JournalPostingService::class)->postEarlySettlementInterestWaiver($oldRepayment, (float) $oldRepayment->interest_waived);
        }

        app(LoanGuarantorService::class)->placeHolds($application->load('guarantors'), $loan);
        $application->update([
            'guarantor_security' => $application->guarantors()->where('status', 'held')->sum('held_amount'),
        ]);
        $disbursement->update([
            'net_amount' => $net,
            'top_up_payoff_amount' => $quote['settlement_amount'],
            'top_up_repayment_id' => $oldRepayment->id,
        ]);

        return $quote + ['net_disbursement' => $net, 'repayment' => $oldRepayment];
    }
}
