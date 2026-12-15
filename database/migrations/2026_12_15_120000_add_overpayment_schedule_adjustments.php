<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddOverpaymentScheduleAdjustments extends Migration
{
    public function up()
    {
        Schema::table('loan_repayment_schedules', function (Blueprint $table) {
            $table->decimal('interest_adjustment_amount', 15, 2)->default(0);
            $table->date('interest_adjustment_posted_on')->nullable();
        });

        Schema::table('loan_repayments', function (Blueprint $table) {
            $table->json('schedule_recalculation_snapshot')->nullable();
        });
    }

    public function down()
    {
        Schema::table('loan_repayments', function (Blueprint $table) {
            $table->dropColumn('schedule_recalculation_snapshot');
        });

        Schema::table('loan_repayment_schedules', function (Blueprint $table) {
            $table->dropColumn(['interest_adjustment_amount', 'interest_adjustment_posted_on']);
        });
    }
}
