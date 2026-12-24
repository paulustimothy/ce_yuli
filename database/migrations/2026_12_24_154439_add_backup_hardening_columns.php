<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings')) {
            Schema::table('settings', function (Blueprint $table): void {
                if (! Schema::hasColumn('settings', 'backup_max_total_mb')) {
                    $table->unsignedInteger('backup_max_total_mb')->default(300)->after('backup_keep_count');
                }
                if (! Schema::hasColumn('settings', 'backup_last_size_pruned_at')) {
                    $table->timestamp('backup_last_size_pruned_at')->nullable()->after('backup_max_total_mb');
                }
            });
        }

        if (Schema::hasTable('backup_logs')) {
            Schema::table('backup_logs', function (Blueprint $table): void {
                if (! Schema::hasColumn('backup_logs', 'size_bytes')) {
                    $table->unsignedBigInteger('size_bytes')->nullable()->after('folder');
                }
                if (! Schema::hasColumn('backup_logs', 'last_downloaded_at')) {
                    $table->timestamp('last_downloaded_at')->nullable()->after('finished_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings')) {
            Schema::table('settings', function (Blueprint $table): void {
                if (Schema::hasColumn('settings', 'backup_last_size_pruned_at')) {
                    $table->dropColumn('backup_last_size_pruned_at');
                }
                if (Schema::hasColumn('settings', 'backup_max_total_mb')) {
                    $table->dropColumn('backup_max_total_mb');
                }
            });
        }

        if (Schema::hasTable('backup_logs')) {
            Schema::table('backup_logs', function (Blueprint $table): void {
                if (Schema::hasColumn('backup_logs', 'last_downloaded_at')) {
                    $table->dropColumn('last_downloaded_at');
                }
                if (Schema::hasColumn('backup_logs', 'size_bytes')) {
                    $table->dropColumn('size_bytes');
                }
            });
        }
    }
};
