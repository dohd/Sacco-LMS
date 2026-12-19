<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AllowMultipleSavingsProductsForLoanSecurity extends Migration
{
    public function up()
    {
        Schema::table('savings_products', function ($table) {
            $table->dropUnique('savings_products_loan_security_slot_unique');
        });
    }

    public function down()
    {
        $designatedId = DB::table('savings_products')
            ->whereNotNull('loan_security_slot')
            ->orderBy('id')
            ->value('id');

        if ($designatedId) {
            DB::table('savings_products')
                ->whereNotNull('loan_security_slot')
                ->where('id', '!=', $designatedId)
                ->update(['loan_security_slot' => null]);
        }

        Schema::table('savings_products', function ($table) {
            $table->unique('loan_security_slot', 'savings_products_loan_security_slot_unique');
        });
    }
}
