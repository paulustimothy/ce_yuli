<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('paper_size', 20)->default('HalfLetter')->change();
        });

        DB::table('settings')->where('paper_size', 'A4')->update(['paper_size' => 'HalfLetter']);
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('paper_size', 20)->default('A4')->change();
        });
    }
};
