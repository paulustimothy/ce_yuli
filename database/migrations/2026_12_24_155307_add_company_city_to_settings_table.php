<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings') && ! Schema::hasColumn('settings', 'company_city')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->string('company_city', 100)->nullable()->after('company_address');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'company_city')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->dropColumn('company_city');
            });
        }
    }
};
