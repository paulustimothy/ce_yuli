<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoice_receipts')) {
            return;
        }

        Schema::create('invoice_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->string('number', 50);
            $table->unsignedSmallInteger('doc_year');
            $table->date('receipt_date');
            $table->json('snapshot');
            $table->timestamps();

            $table->unique(['customer_id', 'period_start'], 'invoice_receipts_customer_id_period_start_unique');
            $table->unique(['doc_year', 'number'], 'invoice_receipts_doc_year_number_unique');
        });
    }

    public function down(): void
    {
        // Non-destruktif: tabel invoice_receipts tidak di-drop otomatis agar data historis aman.
    }
};
