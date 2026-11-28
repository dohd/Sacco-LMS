<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddConsentedSavingsAmountToLoanGuarantors extends Migration
{
    public function up()
    {
        Schema::table('loan_guarantors', function (Blueprint $table) {
            $table->decimal('consented_savings_amount', 15, 2)->nullable()->after('savings_offered');
        });
    }

    public function down()
    {
        Schema::table('loan_guarantors', function (Blueprint $table) {
            $table->dropColumn('consented_savings_amount');
        });
    }
}
