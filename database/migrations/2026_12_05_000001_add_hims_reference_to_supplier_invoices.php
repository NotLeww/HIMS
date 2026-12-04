<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->string('hims_invoice_reference', 160)->nullable()->after('invoice_number');
        });

        $sequencesByPurchaseOrder = [];

        DB::table('supplier_invoices')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'supplier_invoices.purchase_order_id')
            ->select([
                'supplier_invoices.id as invoice_id',
                'supplier_invoices.purchase_order_id',
                'purchase_orders.po_number',
            ])
            ->orderBy('supplier_invoices.id')
            ->chunkById(100, function ($invoices) use (&$sequencesByPurchaseOrder): void {
                foreach ($invoices as $invoice) {
                    $purchaseOrderId = (int) $invoice->purchase_order_id;
                    $sequence = ($sequencesByPurchaseOrder[$purchaseOrderId] ?? 0) + 1;
                    $sequencesByPurchaseOrder[$purchaseOrderId] = $sequence;

                    DB::table('supplier_invoices')
                        ->where('id', $invoice->invoice_id)
                        ->update([
                            'hims_invoice_reference' => sprintf(
                                'HIMS-INV-%s-%02d',
                                $invoice->po_number,
                                $sequence,
                            ),
                        ]);
                }
            }, 'supplier_invoices.id', 'invoice_id');

        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->unique('hims_invoice_reference');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->dropUnique(['hims_invoice_reference']);
            $table->dropColumn('hims_invoice_reference');
        });
    }
};
