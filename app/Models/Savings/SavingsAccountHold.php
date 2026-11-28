<?php

namespace App\Models\Savings;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SavingsAccountHold extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'held_date' => 'date',
        'released_date' => 'date',
    ];

    public function account()
    {
        return $this->belongsTo(SavingsAccount::class, 'savings_account_id');
    }

    public function guarantor()
    {
        return $this->belongsTo(\App\Models\LoanApplications\LoanGuarantor::class, 'loan_guarantor_id');
    }
}
