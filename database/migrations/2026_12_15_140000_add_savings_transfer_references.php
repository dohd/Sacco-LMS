<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSavingsTransferReferences extends Migration
{
    public function up()
    {
        Schema::table('savings_transactions', function (Blueprint $table) {
            $table->uuid('transfer_group_id')->nullable()->after('offset_account_id');
            $table->unsignedBigInteger('transfer_counterpart_account_id')->nullable()->after('transfer_group_id');
            $table->index('transfer_group_id');
            $table->index('transfer_counterpart_account_id');
        });
    }

    public function down()
    {
        Schema::table('savings_transactions', function (Blueprint $table) {
            $table->dropIndex(['transfer_group_id']);
            $table->dropIndex(['transfer_counterpart_account_id']);
            $table->dropColumn(['transfer_group_id', 'transfer_counterpart_account_id']);
        });
    }
}
