<?php

namespace App\Models\Memberships;

use App\Models\Savings\SavingsWithdrawal;
use Illuminate\Database\Eloquent\Model;

class MemberExitRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'notice_received_on' => 'date',
        'eligible_on' => 'date',
        'settlement_amount' => 'decimal:2',
        'cleared_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'settled_at' => 'datetime',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function withdrawals()
    {
        return $this->hasMany(SavingsWithdrawal::class);
    }

    public function events()
    {
        return $this->hasMany(MemberExitEvent::class, 'member_exit_request_id')->orderBy('created_at');
    }
}
