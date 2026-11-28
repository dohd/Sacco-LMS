<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SwitchLoanGuarantorSecurityToCompulsorySavings extends Migration
{
    public function up()
    {
        Schema::table('loan_guarantors', function (Blueprint $table) {
            $table->decimal('savings_offered', 15, 2)->default(0)->after('shares_offered');
        });

        Schema::table('loan_products', function (Blueprint $table) {
            $table->decimal('minimum_savings_balance', 15, 2)->default(0);
            $table->decimal('savings_multiplier', 8, 2)->nullable();
        });

        DB::table('loan_products')->update([
            'minimum_savings_balance' => DB::raw('minimum_share_contribution'),
            'savings_multiplier' => DB::raw('share_multiplier'),
        ]);

        Schema::table('loan_applications', function (Blueprint $table) {
            $table->decimal('total_compulsory_savings', 15, 2)->default(0);
            $table->decimal('monthly_savings_contribution', 15, 2)->default(0);
        });

        DB::table('loan_guarantors')
            ->whereNull('loan_id')
            ->where('status', 'accepted')
            ->where('shares_offered', '>', 0)
            ->update([
                'status' => 'pending',
                'consented_at' => null,
                'consented_by' => null,
                'consent_note' => 'Fresh consent required for compulsory savings security.',
                'signature' => null,
            ]);

        Schema::table('savings_account_holds', function (Blueprint $table) {
            $table->unsignedBigInteger('loan_guarantor_id')->nullable()->after('loan_id');
            $table->index('loan_guarantor_id', 'savings_account_holds_guarantor_index');
        });

        Schema::table('savings_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('loan_guarantor_id')->nullable()->after('reversal_of_id');
            $table->index('loan_guarantor_id', 'savings_transactions_guarantor_index');
        });

        Schema::table('savings_products', function (Blueprint $table) {
            $table->unsignedTinyInteger('loan_security_slot')->nullable();
        });

        $eligible = DB::table('savings_products')
            ->where('product_type', 'compulsory')
            ->where('can_secure_loan', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id');

        if ($eligible->isNotEmpty()) {
            $designatedId = $eligible->first();
            DB::table('savings_products')->where('id', $designatedId)->update(['loan_security_slot' => 1]);
        } else {
            $designatedId = null;
        }

        $otherSecurityProducts = DB::table('savings_products')->where('can_secure_loan', true);
        if ($designatedId) {
            $otherSecurityProducts->where('id', '!=', $designatedId);
        }
        $otherSecurityProducts->update(['can_secure_loan' => false]);

        Schema::table('savings_products', function (Blueprint $table) {
            $table->unique('loan_security_slot', 'savings_products_loan_security_slot_unique');
        });

    }

    public function down()
    {
        Schema::table('savings_products', function (Blueprint $table) {
            $table->dropUnique('savings_products_loan_security_slot_unique');
            $table->dropColumn('loan_security_slot');
        });

        Schema::table('savings_transactions', function (Blueprint $table) {
            $table->dropIndex('savings_transactions_guarantor_index');
            $table->dropColumn('loan_guarantor_id');
        });

        Schema::table('savings_account_holds', function (Blueprint $table) {
            $table->dropIndex('savings_account_holds_guarantor_index');
            $table->dropColumn('loan_guarantor_id');
        });

        Schema::table('loan_guarantors', function (Blueprint $table) {
            $table->dropColumn('savings_offered');
        });

        Schema::table('loan_products', function (Blueprint $table) {
            $table->dropColumn(['minimum_savings_balance', 'savings_multiplier']);
        });

        Schema::table('loan_applications', function (Blueprint $table) {
            $table->dropColumn(['total_compulsory_savings', 'monthly_savings_contribution']);
        });
    }
}
