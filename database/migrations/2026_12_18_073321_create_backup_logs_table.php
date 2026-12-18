<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 20)->default('automatic'); // automatic, manual, pre_restore
            $table->string('formats', 50)->default('sql');
            $table->string('status', 20)->default('running')->index(); // running, success, failed
            $table->string('folder')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'backup_time')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->string('backup_time', 10)->default('17:30')->change();
            });

            DB::table('settings')
                ->where('backup_time', '23:00')
                ->update(['backup_time' => '17:30']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'backup_time')) {
            Schema::table('settings', function (Blueprint $table): void {
                $table->string('backup_time', 10)->default('23:00')->change();
            });
        }

        Schema::dropIfExists('backup_logs');
    }
};
