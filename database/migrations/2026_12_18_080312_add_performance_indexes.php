<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->index(['status', 'date']);
            $table->index(['status', 'payment_status', 'payment_type', 'due_date'], 'invoices_status_pay_type_due_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['is_void', 'payment_date']);
            // Covering index untuk menghindari type=ALL saat agregasi grafik 6 bulan
            $table->index(['is_void', 'payment_date', 'amount'], 'payments_void_date_amount_idx');
        });

        Schema::table('stock_ins', function (Blueprint $table): void {
            $table->index(['status', 'date']);
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->index(['movement_date', 'id']);
        });

        Schema::table('items', function (Blueprint $table): void {
            $table->index(['is_active', 'min_stock', 'current_stock'], 'items_active_min_current_stock_idx');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->dropIndex('items_active_min_current_stock_idx');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropIndex(['movement_date', 'id']);
        });

        Schema::table('stock_ins', function (Blueprint $table): void {
            $table->dropIndex(['status', 'date']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_void_date_amount_idx');
            $table->dropIndex(['is_void', 'payment_date']);
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex('invoices_status_pay_type_due_idx');
            $table->dropIndex(['status', 'date']);
        });
    }
};
