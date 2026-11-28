<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RemoveShareBackedLoanGuarantees extends Migration
{
    public function up()
    {
        if (Schema::hasTable('loan_guarantor_holds')) {
            $heldByAccount = DB::table('loan_guarantor_holds')
                ->where('status', 'active')
                ->select('share_account_id', DB::raw('SUM(amount) as held_amount'))
                ->groupBy('share_account_id')
                ->get();

            foreach ($heldByAccount as $hold) {
                $account = DB::table('share_accounts')->where('id', $hold->share_account_id)->first();
                if (!$account) {
                    continue;
                }

                $heldAmount = max(0, round((float) $account->held_amount - (float) $hold->held_amount, 2));
                DB::table('share_accounts')->where('id', $account->id)->update([
                    'held_amount' => $heldAmount,
                    'available_amount' => max(0, round((float) $account->share_balance - $heldAmount, 2)),
                    'updated_at' => now(),
                ]);
            }

            $guarantorIds = DB::table('loan_guarantor_holds')->where('status', 'active')
                ->distinct()->pluck('loan_guarantor_id');

            foreach ($guarantorIds as $guarantorId) {
                $savingsHeld = Schema::hasTable('savings_account_holds') && Schema::hasColumn('savings_account_holds', 'loan_guarantor_id')
                    ? (float) DB::table('savings_account_holds')
                        ->where('loan_guarantor_id', $guarantorId)
                        ->where('hold_type', 'loan_security')
                        ->where('status', 'active')
                        ->sum('amount')
                    : 0;

                $guarantor = DB::table('loan_guarantors')->where('id', $guarantorId)->first();
                if (!$guarantor) {
                    continue;
                }

                if ($savingsHeld > 0) {
                    DB::table('loan_guarantors')->where('id', $guarantorId)->update([
                        'status' => 'held',
                        'held_amount' => $savingsHeld,
                        'updated_at' => now(),
                    ]);
                    continue;
                }

                DB::table('loan_guarantors')->where('id', $guarantorId)->update([
                    'status' => 'pending',
                    'loan_id' => null,
                    'held_amount' => 0,
                    'consented_at' => null,
                    'consented_by' => null,
                    'consent_note' => 'Fresh consent required to pledge compulsory savings.',
                    'signature' => null,
                    'updated_at' => now(),
                ]);
            }

            Schema::drop('loan_guarantor_holds');
        }

        if (Schema::hasColumn('loan_guarantors', 'shares_offered')) {
            Schema::table('loan_guarantors', function (Blueprint $table) {
                $table->dropColumn('shares_offered');
            });
        }

        if (Schema::hasColumn('loan_applications', 'security_shares')) {
            Schema::table('loan_applications', function (Blueprint $table) {
                $table->dropColumn('security_shares');
            });
        }

        if (Schema::hasColumn('share_transactions', 'loan_guarantor_id')) {
            Schema::table('share_transactions', function (Blueprint $table) {
                $table->dropColumn('loan_guarantor_id');
            });
        }

        if (Schema::hasColumn('share_products', 'can_secure_loan')) {
            Schema::table('share_products', function (Blueprint $table) {
                $table->dropColumn('can_secure_loan');
            });
        }
    }

    public function down()
    {
        if (!Schema::hasColumn('loan_guarantors', 'shares_offered')) {
            Schema::table('loan_guarantors', function (Blueprint $table) {
                $table->decimal('shares_offered', 15, 2)->default(0);
            });
        }

        if (!Schema::hasColumn('loan_applications', 'security_shares')) {
            Schema::table('loan_applications', function (Blueprint $table) {
                $table->decimal('security_shares', 15, 2)->default(0);
            });
        }

        if (!Schema::hasColumn('share_transactions', 'loan_guarantor_id')) {
            Schema::table('share_transactions', function (Blueprint $table) {
                $table->unsignedBigInteger('loan_guarantor_id')->nullable();
            });
        }

        if (!Schema::hasColumn('share_products', 'can_secure_loan')) {
            Schema::table('share_products', function (Blueprint $table) {
                $table->boolean('can_secure_loan')->default(false);
            });
        }

        if (!Schema::hasTable('loan_guarantor_holds')) {
            Schema::create('loan_guarantor_holds', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('loan_guarantor_id');
                $table->unsignedBigInteger('loan_id');
                $table->unsignedBigInteger('share_account_id');
                $table->decimal('amount', 15, 2);
                $table->string('status', 20)->default('active');
                $table->timestamp('released_at')->nullable();
                $table->timestamps();
                $table->index(['loan_guarantor_id', 'status']);
                $table->index(['share_account_id', 'status']);
            });
        }
    }
}
