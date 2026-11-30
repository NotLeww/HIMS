<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('finance_status', 40)->nullable()->index();
            $table->string('finance_voucher_number', 100)->nullable()->index();
            $table->string('finance_gl_reference', 100)->nullable();
            $table->string('finance_payment_method', 50)->nullable();
            $table->string('finance_payment_reference', 100)->nullable();
            $table->string('finance_currency', 10)->nullable();
            $table->decimal('finance_paid_amount', 12, 2)->nullable();
            $table->timestamp('finance_paid_at')->nullable();
            $table->timestamp('finance_last_synced_at')->nullable();
            $table->text('finance_notes')->nullable();
        });

        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->string('finance_status', 40)->nullable()->index();
            $table->string('finance_voucher_number', 100)->nullable()->index();
            $table->string('finance_gl_reference', 100)->nullable();
            $table->string('finance_payment_method', 50)->nullable();
            $table->string('finance_payment_reference', 100)->nullable();
            $table->string('finance_currency', 10)->nullable();
            $table->decimal('finance_paid_amount', 12, 2)->nullable();
            $table->timestamp('finance_paid_at')->nullable();
            $table->timestamp('finance_last_synced_at')->nullable();
            $table->text('finance_notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->dropColumn([
                'finance_status',
                'finance_voucher_number',
                'finance_gl_reference',
                'finance_payment_method',
                'finance_payment_reference',
                'finance_currency',
                'finance_paid_amount',
                'finance_paid_at',
                'finance_last_synced_at',
                'finance_notes',
            ]);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn([
                'finance_status',
                'finance_voucher_number',
                'finance_gl_reference',
                'finance_payment_method',
                'finance_payment_reference',
                'finance_currency',
                'finance_paid_amount',
                'finance_paid_at',
                'finance_last_synced_at',
                'finance_notes',
            ]);
        });
    }
};
