<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->string('image_path')->nullable()->after('category');
        });

        Schema::table('stock_in_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('previous_cost_price')->nullable()->after('cost_price');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->index('name');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->index(['status', 'payment_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex(['status', 'payment_status']);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex(['name']);
        });

        Schema::table('stock_in_items', function (Blueprint $table): void {
            $table->dropColumn('previous_cost_price');
        });

        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn('image_path');
        });
    }
};
