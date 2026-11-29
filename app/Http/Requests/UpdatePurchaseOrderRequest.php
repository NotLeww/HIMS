<?php

namespace App\Http\Requests;

use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Rules\ProcurementEligibleSupplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePurchaseOrderRequest extends FormRequest
{
    public function authorize()
    {
        return $this->user()?->role !== UserRole::FinanceReviewer;
    }

    public function rules()
    {
        return [
            'po_number' => 'sometimes|required|string',
            'supplier_id' => ['sometimes', 'required', 'integer', new ProcurementEligibleSupplier],
            'item_id' => 'sometimes|required|integer|exists:inventory_items,id',
            'quantity' => 'sometimes|required|numeric|min:0.01',
            'unit_cost' => 'nullable|numeric|min:0',
            'total_amount' => 'nullable|numeric|min:0',
            // A status outside the enum would leave the order in a state no
            // guard recognises: unreceivable, and not closed either.
            'status' => ['sometimes', 'required', Rule::enum(PurchaseOrderStatus::class)],
            'notes' => 'nullable|string',
            'requested_at' => 'prohibited',
            'received_at' => 'prohibited',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $purchaseOrder = $this->route('purchase_order');

            if (! $purchaseOrder instanceof PurchaseOrder || ! in_array($purchaseOrder->statusEnum(), [
                PurchaseOrderStatus::Draft,
                PurchaseOrderStatus::Submitted,
                PurchaseOrderStatus::PendingApproval,
            ], true)) {
                return;
            }

            foreach (['po_number', 'supplier_id', 'item_id', 'quantity', 'unit_cost', 'total_amount', 'status'] as $field) {
                if ($this->exists($field)) {
                    $validator->errors()->add($field, 'Purchase-order terms and status cannot be changed through this API while approval is pending.');
                }
            }
        });
    }
}
