<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddReplacementTopUpWorkflow extends Migration
{
    public function up()
    {
        Schema::table('loan_applications', function (Blueprint $table) {
            $table->unsignedBigInteger('top_up_loan_id')->nullable()->after('loan_product_id');
            $table->foreign('top_up_loan_id')->references('id')->on('loans')->onDelete('restrict');
        });

        Schema::table('loan_disbursements', function (Blueprint $table) {
            $table->decimal('top_up_payoff_amount', 15, 2)->nullable()->after('net_amount');
            $table->unsignedBigInteger('top_up_repayment_id')->nullable()->after('top_up_payoff_amount');
            $table->foreign('top_up_repayment_id')->references('id')->on('loan_repayments')->onDelete('restrict');
        });

        DB::statement("ALTER TABLE loan_repayments MODIFY payment_method ENUM('cash','bank_transfer','mobile_money','cheque','standing_order','check_off','post_dated_cheque','account_credit','guarantee','refinance') NOT NULL");
    }

    public function down()
    {
        Schema::table('loan_disbursements', function (Blueprint $table) {
            $table->dropForeign(['top_up_repayment_id']);
            $table->dropColumn(['top_up_repayment_id', 'top_up_payoff_amount']);
        });
        Schema::table('loan_applications', function (Blueprint $table) {
            $table->dropForeign(['top_up_loan_id']);
            $table->dropColumn('top_up_loan_id');
        });
        DB::statement("ALTER TABLE loan_repayments MODIFY payment_method ENUM('cash','bank_transfer','mobile_money','cheque','standing_order','check_off','post_dated_cheque','account_credit','guarantee') NOT NULL");
    }
}
