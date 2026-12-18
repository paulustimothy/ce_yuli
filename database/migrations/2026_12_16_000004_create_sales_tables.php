<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('number', 50)->nullable()->index();
            $table->date('date');
            $table->date('valid_until');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('customer_name');
            $table->text('customer_address')->nullable();
            $table->string('subject')->nullable();
            $table->unsignedBigInteger('sub_total')->default(0);
            $table->string('discount_type', 20)->default('nominal'); // nominal, percent
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('dpp')->default(0);
            $table->boolean('ppn_active')->default(true);
            $table->decimal('ppn_rate', 5, 2)->default(11.00);
            $table->unsignedBigInteger('ppn_amount')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->string('payment_type', 20)->default('cash'); // cash, credit
            $table->text('terms')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('status', 20)->default('draft'); // draft, terbit, disetujui, ditolak, kedaluwarsa, void
            $table->text('void_reason')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('item_code', 100);
            $table->string('item_name');
            $table->string('item_alt_code', 100)->nullable();
            $table->string('unit', 30);
            $table->decimal('quantity', 12, 3);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('sub_total')->default(0);
            $table->timestamps();
        });

        Schema::create('delivery_notes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 50)->nullable()->index();
            $table->date('date');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('customer_name');
            $table->text('shipping_address')->nullable();
            $table->foreignId('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference_no', 100)->nullable();
            $table->string('driver_name', 100)->nullable();
            $table->string('vehicle_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('status', 20)->default('draft'); // draft, terbit, void
            $table->text('void_reason')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('delivery_note_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('item_code', 100);
            $table->string('item_name');
            $table->string('item_alt_code', 100)->nullable();
            $table->string('unit', 30);
            $table->decimal('quantity', 12, 3);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 50)->nullable()->index();
            $table->date('date');
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('customer_name');
            $table->text('customer_address')->nullable();
            $table->foreignId('delivery_note_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('delivery_note_no', 100)->nullable();
            $table->string('po_no', 100)->nullable();
            $table->string('payment_type', 20)->default('cash'); // cash, credit
            $table->date('due_date')->nullable();

            $table->unsignedBigInteger('sub_total')->default(0);
            $table->string('discount_type', 20)->default('nominal'); // nominal, percent
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('dpp')->default(0);
            $table->boolean('ppn_active')->default(true);
            $table->decimal('ppn_rate', 5, 2)->default(11.00);
            $table->unsignedBigInteger('ppn_amount')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->string('payment_status', 20)->default('belum_lunas'); // belum_lunas, sebagian, lunas

            $table->boolean('show_stamp_duty')->default(false);
            $table->boolean('stamp_duty_override')->nullable();
            $table->string('signer_name')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('draft'); // draft, terbit, void
            $table->text('void_reason')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('item_code', 100);
            $table->string('item_name');
            $table->string('item_alt_code', 100)->nullable();
            $table->string('unit', 30);
            $table->decimal('quantity', 12, 3);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('cost_price_snapshot')->default(0);
            $table->unsignedBigInteger('sub_total')->default(0);
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->date('payment_date');
            $table->unsignedBigInteger('amount');
            $table->string('method', 30)->default('tunai'); // tunai, transfer
            $table->text('notes')->nullable();
            $table->boolean('is_void')->default(false);
            $table->text('void_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('delivery_note_items');
        Schema::dropIfExists('delivery_notes');
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
    }
};
