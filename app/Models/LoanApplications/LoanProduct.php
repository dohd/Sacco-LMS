<?php

namespace App\Models\LoanApplications;

use App\Models\Accounting\ChartOfAccount;
use App\Models\ModelTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoanProduct extends Model
{
    use HasFactory, ModelTrait;

    protected $guarded = ['id'];

    protected $casts = [
        'requires_guarantors' => 'boolean',
        'allows_top_up' => 'boolean',
        'allows_refinancing' => 'boolean',
        'is_active' => 'boolean',
        'eligibility_rules' => 'array',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'application_fees' => 'decimal:2',
        'processing_fee_percentage' => 'decimal:2',
        'insurance_fee_percentage' => 'decimal:2',
        'interest_rate' => 'decimal:2',
        'minimum_savings_balance' => 'decimal:2',
        'savings_multiplier' => 'decimal:2',
    ];

    /**
     * Getters
     * */
    public function getActionButtonsAttribute()
    {
        return $this->getButtonWrapperAttribute(
            $this->getViewButtonAttribute('loan_products.show', 'manage-loan-products'),
            $this->getEditButtonAttribute('loan_products.edit', 'manage-loan-products'),
            null,
        );
    }

    /**
     * Relationships
     * */
    public function loanPrincipalAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'loan_principal_account_id');
    }

    public function interestReceivableAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'interest_receivable_account_id');
    }

    public function interestIncomeAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'interest_income_account_id');
    }

    public function feeReceivableAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'fee_receivable_account_id');
    }

    public function penaltyIncomeAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'penalty_income_account_id');
    }

    public function processingFeeIncomeAccount()
    {
        return $this->belongsTo(ChartOfAccount::class, 'processing_fee_income_account_id');
    }
}
