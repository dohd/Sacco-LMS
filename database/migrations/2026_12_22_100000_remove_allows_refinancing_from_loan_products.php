<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('loan_products', 'allows_refinancing')) {
            Schema::table('loan_products', function (Blueprint $table) {
                $table->dropColumn('allows_refinancing');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('loan_products', 'allows_refinancing')) {
            Schema::table('loan_products', function (Blueprint $table) {
                $table->boolean('allows_refinancing')->default(false)->after('allows_top_up');
            });
        }
    }
};
