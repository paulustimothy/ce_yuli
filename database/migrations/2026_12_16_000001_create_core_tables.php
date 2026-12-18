<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 30)->default('owner')->after('password');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('company_name')->default('PT. NAMA PERUSAHAAN');
            $table->string('company_tagline')->nullable()->default('General Sparepart & Technical Supply');
            $table->text('company_address')->nullable();
            $table->string('company_phone', 50)->nullable();
            $table->string('company_email', 100)->nullable();
            $table->string('company_npwp', 50)->nullable();
            $table->string('logo_path')->nullable();
            $table->boolean('show_logo_on_print')->default(false);

            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_number', 100)->nullable();
            $table->string('bank_account_name')->nullable();
            $table->string('signer_name')->nullable();

            $table->decimal('ppn_rate', 5, 2)->default(11.00);
            $table->unsignedBigInteger('stamp_duty_threshold')->default(5000000);
            $table->unsignedInteger('default_credit_days')->default(30);
            $table->text('default_quotation_terms')->nullable();
            $table->boolean('allow_negative_stock')->default(false);
            $table->string('paper_size', 20)->default('A4');

            $table->string('invoice_prefix', 20)->default('');
            $table->unsignedTinyInteger('invoice_digits')->default(5);
            $table->unsignedInteger('invoice_start_number')->default(1);

            $table->string('delivery_note_prefix', 20)->default('SJ-');
            $table->unsignedTinyInteger('delivery_note_digits')->default(5);
            $table->unsignedInteger('delivery_note_start_number')->default(1);

            $table->string('quotation_prefix', 20)->default('PN-');
            $table->unsignedTinyInteger('quotation_digits')->default(5);
            $table->unsignedInteger('quotation_start_number')->default(1);

            $table->string('stock_in_prefix', 20)->default('SM-');
            $table->unsignedTinyInteger('stock_in_digits')->default(5);
            $table->unsignedInteger('stock_in_start_number')->default(1);

            $table->string('backup_time', 10)->default('23:00');
            $table->string('backup_extra_path')->nullable();
            $table->unsignedInteger('backup_keep_count')->default(30);
            $table->timestamp('last_backup_at')->nullable();
            $table->string('last_backup_status', 20)->nullable();
            $table->text('last_backup_message')->nullable();

            $table->timestamps();
        });

        Schema::create('document_counters', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['type', 'year']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 50);
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('description');
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('document_counters');
        Schema::dropIfExists('settings');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
