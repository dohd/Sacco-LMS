<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddMemberExitSettlementWorkflow extends Migration
{
    public function up()
    {
        Schema::table('savings_products', function (Blueprint $table) {
            $table->boolean('refundable_on_member_exit')->default(false)->after('allows_withdrawals');
            $table->unsignedInteger('member_exit_notice_days')->default(0)->after('refundable_on_member_exit');
        });
        DB::table('savings_products')->where('name', 'Non-Withdrawable Member Deposits')->update([
            'refundable_on_member_exit' => true,
            'member_exit_notice_days' => 60,
        ]);

        Schema::create('member_exit_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number')->unique();
            $table->unsignedBigInteger('member_id')->index();
            $table->date('notice_received_on');
            $table->date('eligible_on')->nullable();
            $table->text('reason')->nullable();
            $table->text('clearance_notes')->nullable();
            $table->decimal('settlement_amount', 15, 2)->default(0);
            $table->enum('status', ['pending_clearance', 'pending_approval', 'approved', 'settled', 'rejected', 'cancelled'])->default('pending_clearance');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('cleared_by')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'notice_received_on']);
        });

        Schema::create('member_exit_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_exit_request_id')->index();
            $table->string('event_type', 40);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->decimal('settlement_amount', 15, 2)->nullable();
            $table->text('details')->nullable();
            $table->timestamps();
        });

        Schema::table('savings_withdrawals', function (Blueprint $table) {
            $table->unsignedBigInteger('member_exit_request_id')->nullable()->after('savings_account_id')->index();
        });
    }

    public function down()
    {
        Schema::table('savings_withdrawals', function (Blueprint $table) {
            $table->dropIndex(['member_exit_request_id']);
            $table->dropColumn('member_exit_request_id');
        });
        Schema::dropIfExists('member_exit_events');
        Schema::dropIfExists('member_exit_requests');
        Schema::table('savings_products', function (Blueprint $table) {
            $table->dropColumn(['refundable_on_member_exit', 'member_exit_notice_days']);
        });
    }
}
