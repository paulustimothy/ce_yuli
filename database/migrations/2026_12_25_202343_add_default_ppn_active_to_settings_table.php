<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('settings') && ! Schema::hasColumn('settings', 'default_ppn_active')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->boolean('default_ppn_active')->default(true)->after('ppn_rate');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'default_ppn_active')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->dropColumn('default_ppn_active');
            });
        }
    }
};
