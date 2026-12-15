<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddShareTransferGroups extends Migration
{
    public function up()
    {
        Schema::table('share_transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('share_transactions', 'confirmed_by')) {
                $table->unsignedBigInteger('confirmed_by')->nullable()->after('recorded_by');
            }
            if (!Schema::hasColumn('share_transactions', 'confirmed_at')) {
                $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            }
            if (!Schema::hasColumn('share_transactions', 'transfer_group_id')) {
                $table->uuid('transfer_group_id')->nullable()->after('reversal_of_id');
                $table->index('transfer_group_id');
            }
        });
    }

    public function down()
    {
        Schema::table('share_transactions', function (Blueprint $table) {
            if (Schema::hasColumn('share_transactions', 'transfer_group_id')) {
                $table->dropIndex(['transfer_group_id']);
                $table->dropColumn('transfer_group_id');
            }
            if (Schema::hasColumn('share_transactions', 'confirmed_at')) {
                $table->dropColumn('confirmed_at');
            }
            if (Schema::hasColumn('share_transactions', 'confirmed_by')) {
                $table->dropColumn('confirmed_by');
            }
        });
    }
}
