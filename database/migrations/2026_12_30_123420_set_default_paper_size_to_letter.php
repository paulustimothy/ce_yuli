<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->string('paper_size', 20)->default('Letter')->change();
        });

        DB::table('settings')->where('paper_size', 'HalfLetter')->update(['paper_size' => 'Letter']);
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table): void {
            $table->string('paper_size', 20)->default('HalfLetter')->change();
        });

        DB::table('settings')->where('paper_size', 'Letter')->update(['paper_size' => 'HalfLetter']);
    }
};
