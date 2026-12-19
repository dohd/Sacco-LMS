<?php

namespace App\Models\Memberships;

use Illuminate\Database\Eloquent\Model;

class MemberExitEvent extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['settlement_amount' => 'decimal:2'];

    public function exitRequest()
    {
        return $this->belongsTo(MemberExitRequest::class, 'member_exit_request_id');
    }
}
