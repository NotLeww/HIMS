<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierInvoice extends Model
{
    protected $fillable = [
        'supplier_id',
        'purchase_order_id',
        'invoice_number',
        'hims_invoice_reference',
        'invoice_date',
        'total_amount',
        'status',
        'match_notes',
        'submitted_by',
        'submitted_at',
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
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'total_amount' => 'decimal:2',
            'submitted_at' => 'datetime',
            'finance_paid_amount' => 'decimal:2',
            'finance_paid_at' => 'datetime',
            'finance_last_synced_at' => 'datetime',
        ];
    }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function purchaseOrder(): BelongsTo { return $this->belongsTo(PurchaseOrder::class); }
    public function lines(): HasMany { return $this->hasMany(SupplierInvoiceLine::class); }
}
