<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddLoanBalanceSnapshotToDisbursements extends Migration
{
    public function up()
    {
        Schema::table('loan_disbursements', function (Blueprint $table) {
            $table->decimal('loan_balance_after', 15, 2)->nullable()->after('net_amount');
        });

        // A current loan balance is an exact opening snapshot only when there
        // have been no confirmed repayments or recorded payments/penalties.
        // Leave other historical rows null: their original balances cannot be
        // reconstructed reliably from the current loan state.
        DB::table('loan_disbursements as d')
            ->join('loans as l', 'l.id', '=', 'd.loan_id')
            ->where('d.status', 'processed')
            ->whereNull('d.loan_balance_after')
            ->where('l.total_paid', 0)
            ->where('l.penalty_balance', 0)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('loan_repayments as r')
                    ->whereColumn('r.loan_id', 'd.loan_id')
                    ->where('r.status', 'confirmed');
            })
            ->select('d.id', 'l.total_outstanding_balance')
            ->orderBy('d.id')
            ->chunkById(100, function ($disbursements) {
                foreach ($disbursements as $disbursement) {
                    DB::table('loan_disbursements')
                        ->where('id', $disbursement->id)
                        ->update(['loan_balance_after' => $disbursement->total_outstanding_balance]);
                }
            }, 'd.id', 'id');
    }

    public function down()
    {
        Schema::table('loan_disbursements', function (Blueprint $table) {
            $table->dropColumn('loan_balance_after');
        });
    }
}
