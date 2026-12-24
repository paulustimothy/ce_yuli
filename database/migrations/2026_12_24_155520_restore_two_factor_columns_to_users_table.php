<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'app_authentication_secret')) {
                    $table->text('app_authentication_secret')->nullable()->after('remember_token');
                }
                if (! Schema::hasColumn('users', 'app_authentication_recovery_codes')) {
                    $table->text('app_authentication_recovery_codes')->nullable()->after('app_authentication_secret');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (Schema::hasColumn('users', 'app_authentication_recovery_codes')) {
                    $table->dropColumn('app_authentication_recovery_codes');
                }
                if (Schema::hasColumn('users', 'app_authentication_secret')) {
                    $table->dropColumn('app_authentication_secret');
                }
            });
        }
    }
};
