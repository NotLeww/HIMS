<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\CostCenter;
use App\Models\InventoryItem;
use App\Models\MaterialRequisition;
use App\Models\User;
use App\Services\Inventory\IssuanceEngine;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PharmacyIntegrationController extends Controller
{
    /** @var array<int, string> */
    private const PHARMACY_DEPARTMENTS = [
        'Pharmacy',
        'Department of Pharmacy',
        'Central Pharmacy',
        'Dispensary',
    ];

    public function catalog(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'regulatory_category' => ['nullable', 'string', 'max:50'],
            'in_stock_only' => ['nullable', 'boolean'],
            'updated_since' => ['nullable', 'date'],
        ]);

        $query = InventoryItem::query()
            ->where('status', 'active')
            ->with($this->catalogRelations())
            ->orderBy('name')
            ->orderBy('id');

        if (filled($validated['search'] ?? null)) {
            $term = '%'.trim((string) $validated['search']).'%';
            $query->where(fn (Builder $q) => $q
                ->where('sku', 'like', $term)
                ->orWhere('name', 'like', $term)
                ->orWhere('generic_name', 'like', $term)
                ->orWhere('brand_name', 'like', $term)
                ->orWhere('pndf_code', 'like', $term)
                ->orWhere('barcode_value', 'like', $term));
        }
        if (filled($validated['sku'] ?? null)) {
            $query->where('sku', trim((string) $validated['sku']));
        }
        if (filled($validated['barcode'] ?? null)) {
            $query->where('barcode_value', trim((string) $validated['barcode']));
        }
        if (filled($validated['regulatory_category'] ?? null)) {
            $query->where('regulatory_category', trim((string) $validated['regulatory_category']));
        }
        if (! empty($validated['in_stock_only'])) {
            $query->whereRaw('(quantity_on_hand - reserved_quantity) > 0');
        }
        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }

        $items = $query->paginate((int) ($validated['per_page'] ?? 25));
        $items->getCollection()->transform(fn (InventoryItem $item): array => $this->catalogPayload($item));

        return response()->json($items);
    }

    public function showCatalogItem(string $identifier): JsonResponse
    {
        $trimmed = trim($identifier);
        $item = InventoryItem::query()
            ->where('status', 'active')
            ->where(function (Builder $q) use ($trimmed) {
                $q->where('sku', $trimmed)
                    ->orWhere('barcode_value', $trimmed)
                    ->orWhere('pndf_code', $trimmed);
                if (ctype_digit($trimmed)) {
                    $q->orWhere('id', (int) $trimmed);
                }
            })
            ->with($this->catalogRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->catalogPayload($item)]);
    }

    public function requisitions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', 'max:50'],
            'updated_since' => ['nullable', 'date'],
        ]);

        $query = $this->pharmacyRequisitionsQuery()
            ->with($this->requisitionRelations())
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if (filled($validated['status'] ?? null)) {
            $query->where('status', trim((string) $validated['status']));
        }
        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }

        $requisitions = $query->paginate((int) ($validated['per_page'] ?? 25));
        $requisitions->getCollection()->transform(fn (MaterialRequisition $req): array => $this->requisitionPayload($req));

        return response()->json($requisitions);
    }

    public function showRequisition(string $requisitionNumber): JsonResponse
    {
        $requisition = $this->pharmacyRequisitionsQuery()
            ->where('requisition_number', trim($requisitionNumber))
            ->with($this->requisitionRelations())
            ->firstOrFail();

        return response()->json(['data' => $this->requisitionPayload($requisition)]);
    }

    public function storeRequisition(Request $request, IssuanceEngine $issuanceEngine): JsonResponse
    {
        $rawLines = $request->input('items', $request->input('lines'));
        if ($rawLines === null && (
            $request->filled('product_name')
            || $request->filled('sku')
            || $request->filled('medicine_code')
            || $request->filled('item_id')
        )) {
            $rawLines = [$request->only([
                'item_id',
                'sku',
                'medicine_code',
                'quantity',
                'requested_quantity',
                'quantity_requested',
                'product_name',
                'form_strength',
                'stock_at_request',
                'quantity_fulfilled',
                'unit',
                'specifications',
                'notes',
            ])];
        }

        if (is_array($rawLines)) {
            $rawLines = array_map(static function ($line) {
                if (! is_array($line)) {
                    return $line;
                }

                if (! array_key_exists('sku', $line) && array_key_exists('medicine_code', $line)) {
                    $line['sku'] = $line['medicine_code'];
                }

                if (! array_key_exists('quantity', $line)
                    && ! array_key_exists('requested_quantity', $line)
                    && array_key_exists('quantity_requested', $line)) {
                    $line['quantity'] = $line['quantity_requested'];
                }

                return $line;
            }, $rawLines);
        }

        $mergePayload = ['items' => $rawLines];
        if (! $request->filled('urgency') && $request->filled('priority')) {
            $mergePayload['urgency'] = $this->normalizePriorityToUrgency((string) $request->input('priority'));
        }
        $request->merge($mergePayload);

        $validated = $request->validate([
            'pms_request_id' => ['nullable', 'max:100'],
            'external_reference' => ['nullable', 'string', 'max:100'],
            'requesting_department' => ['nullable', 'string', 'max:100'],
            'request_date' => ['nullable', 'date'],
            'priority' => ['nullable', 'string', 'max:50'],
            'urgency' => ['nullable', Rule::in(['routine', 'urgent', 'stat_emergency'])],
            'required_date' => ['nullable', 'date', 'after_or_equal:today'],
            'delivery_method' => ['nullable', Rule::in(['fleet', 'department_pickup', 'other'])],
            'delivery_method_notes' => ['required_if:delivery_method,other', 'nullable', 'string', 'max:255'],
            'destination_location' => ['required_if:delivery_method,fleet', 'nullable', 'string', 'max:255'],
            'destination_address' => ['nullable', 'string', 'max:500'],
            'delivery_contact_name' => ['required_if:delivery_method,fleet', 'nullable', 'string', 'max:150'],
            'delivery_contact_phone' => ['nullable', 'string', 'max:40'],
            'delivery_window_start' => ['nullable', 'date_format:H:i', 'required_with:delivery_window_end', 'before:delivery_window_end'],
            'delivery_window_end' => ['nullable', 'date_format:H:i', 'required_with:delivery_window_start', 'after:delivery_window_start'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'justification' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.sku' => ['required_without_all:items.*.item_id,items.*.product_name', 'nullable', 'string', 'max:100'],
            'items.*.medicine_code' => ['nullable', 'string', 'max:100'],
            'items.*.item_id' => ['required_without_all:items.*.sku,items.*.product_name', 'nullable', 'integer'],
            'items.*.quantity' => ['required_without:items.*.requested_quantity', 'nullable', 'integer', 'min:1'],
            'items.*.requested_quantity' => ['required_without:items.*.quantity', 'nullable', 'integer', 'min:1'],
            'items.*.quantity_requested' => ['nullable', 'integer', 'min:1'],
            'items.*.product_name' => ['required_without_all:items.*.sku,items.*.item_id', 'nullable', 'string', 'max:255'],
            'items.*.form_strength' => ['nullable', 'string', 'max:150'],
            'items.*.stock_at_request' => ['nullable', 'integer', 'min:0'],
            'items.*.quantity_fulfilled' => ['nullable', 'integer', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.specifications' => ['nullable', 'string', 'max:500'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $resolvedLines = [];
        foreach ($validated['items'] as $index => $line) {
            $item = $this->resolveCatalogItem($line, $index);

            $qty = (int) ($line['quantity'] ?? $line['requested_quantity'] ?? 0);
            $lineNotes = array_filter([
                filled($line['notes'] ?? null) ? trim((string) $line['notes']) : null,
                filled($line['specifications'] ?? null) ? trim((string) $line['specifications']) : null,
                filled($line['form_strength'] ?? null) ? 'Form/Strength: '.trim((string) $line['form_strength']) : null,
                isset($line['stock_at_request']) ? 'PMS Stock at Request: '.(int) $line['stock_at_request'] : null,
            ]);
            $resolvedLines[] = [
                'item_id' => $item->id,
                'requested_quantity' => $qty,
                'allocation_strategy' => 'FEFO',
                'notes' => $lineNotes !== [] ? implode(' | ', $lineNotes) : null,
            ];
        }

        $requester = $this->resolvePharmacyRequester();
        if (! $requester) {
            return response()->json(['message' => 'No active Pharmacy or Inventory requester account is available in HIMS.'], 503);
        }

        $costCenter = CostCenter::resolveForDepartment('Pharmacy');
        if (! $costCenter) {
            return response()->json(['message' => 'Pharmacy cost center (CC-PHARM) is not configured in HIMS.'], 503);
        }

        $deliveryMethod = $validated['delivery_method'] ?? 'department_pickup';
        $pmsNarrative = implode(' — ', array_filter([
            filled($validated['purpose'] ?? null) ? trim((string) $validated['purpose']) : null,
            filled($validated['remarks'] ?? null) ? trim((string) $validated['remarks']) : null,
        ]));
        $justificationParts = array_filter([
            filled($validated['pms_request_id'] ?? null) ? 'PMS ID: '.trim((string) $validated['pms_request_id']) : null,
            filled($validated['external_reference'] ?? null) ? 'PMS Ref: '.trim((string) $validated['external_reference']) : null,
            filled($validated['request_date'] ?? null) ? 'Request Date: '.trim((string) $validated['request_date']) : null,
            filled($validated['justification'] ?? null)
                ? trim((string) $validated['justification'])
                : ($pmsNarrative !== '' ? $pmsNarrative : 'Pharmacy replenishment requisition via PMS integration.'),
        ]);

        try {
            $requisition = $issuanceEngine->createRequisition([
                'department' => 'Pharmacy',
                'cost_center_id' => $costCenter->id,
                'required_date' => $validated['required_date'] ?? now()->addDay()->toDateString(),
                'delivery_method' => $deliveryMethod,
                'delivery_method_notes' => $validated['delivery_method_notes'] ?? null,
                'destination_location' => $validated['destination_location'] ?? ($deliveryMethod === 'department_pickup' ? 'Central Pharmacy Dispensary' : null),
                'destination_address' => $validated['destination_address'] ?? null,
                'delivery_contact_name' => $validated['delivery_contact_name'] ?? null,
                'delivery_contact_phone' => $validated['delivery_contact_phone'] ?? null,
                'delivery_window_start' => $validated['delivery_window_start'] ?? null,
                'delivery_window_end' => $validated['delivery_window_end'] ?? null,
                'urgency' => $validated['urgency'] ?? 'routine',
                'justification' => implode(' | ', $justificationParts),
                'lines' => $resolvedLines,
            ], $requester);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['requisition' => [$e->getMessage()]]);
        }

        $requisition->load($this->requisitionRelations());

        return response()->json(['data' => $this->requisitionPayload($requisition)], 201);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolveCatalogItem(array $line, int $index): InventoryItem
    {
        if (! empty($line['item_id'])) {
            $byId = InventoryItem::query()->where('status', 'active')->find((int) $line['item_id']);
            if ($byId) {
                return $byId;
            }
        }

        $sku = filled($line['sku'] ?? null) ? trim((string) $line['sku']) : '';
        if ($sku !== '') {
            $lowerSku = mb_strtolower($sku);
            $byCode = InventoryItem::query()
                ->where('status', 'active')
                ->where(fn (Builder $q) => $q
                    ->whereRaw('LOWER(sku) = ?', [$lowerSku])
                    ->orWhereRaw('LOWER(barcode_value) = ?', [$lowerSku])
                    ->orWhereRaw('LOWER(pndf_code) = ?', [$lowerSku]))
                ->first();

            if ($byCode) {
                return $byCode;
            }
        }

        $productName = filled($line['product_name'] ?? null) ? trim((string) $line['product_name']) : '';
        $formStrength = filled($line['form_strength'] ?? null) ? trim((string) $line['form_strength']) : '';

        if ($productName !== '') {
            $queryTokens = $this->tokenizeCatalogText(trim("{$productName} {$formStrength}"));
            $nameTokens = $this->tokenizeCatalogText($productName);
            $anchor = $nameTokens[0] ?? '';

            if ($queryTokens !== [] && $anchor !== '') {
                $likeTerm = '%'.$anchor.'%';
                $candidates = InventoryItem::query()
                    ->where('status', 'active')
                    ->where(fn (Builder $q) => $q
                        ->whereRaw('LOWER(name) LIKE ?', [$likeTerm])
                        ->orWhereRaw('LOWER(generic_name) LIKE ?', [$likeTerm])
                        ->orWhereRaw('LOWER(brand_name) LIKE ?', [$likeTerm]))
                    ->get(['id', 'sku', 'name', 'generic_name', 'brand_name', 'dosage_form_strength', 'unit']);

                // Tier 2: exact normalized name/strength match
                $combinedNormalized = $this->normalizeCatalogText(trim("{$productName} {$formStrength}"));
                $productOnlyNormalized = $this->normalizeCatalogText($productName);

                $exactMatches = $candidates->filter(function (InventoryItem $candidate) use ($combinedNormalized, $productOnlyNormalized): bool {
                    $candidateNames = array_filter([
                        $this->normalizeCatalogText((string) $candidate->name),
                        $this->normalizeCatalogText(trim("{$candidate->name} {$candidate->dosage_form_strength}")),
                        $this->normalizeCatalogText(trim("{$candidate->generic_name} {$candidate->dosage_form_strength}")),
                    ]);

                    return in_array($combinedNormalized, $candidateNames, true)
                        || ($combinedNormalized === $productOnlyNormalized && in_array($productOnlyNormalized, $candidateNames, true));
                })->values();

                if ($exactMatches->count() === 1) {
                    return $exactMatches->first();
                }

                // Tier 3: order-independent token match (only when uniquely matched)
                $tokenMatches = $candidates->filter(function (InventoryItem $candidate) use ($queryTokens): bool {
                    $candidateTokens = $this->tokenizeCatalogText(implode(' ', array_filter([
                        $candidate->name,
                        $candidate->generic_name,
                        $candidate->brand_name,
                        $candidate->dosage_form_strength,
                    ])));

                    if ($candidateTokens === []) {
                        return false;
                    }

                    return array_diff($queryTokens, $candidateTokens) === [];
                })->values();

                if ($tokenMatches->count() === 1) {
                    return $tokenMatches->first();
                }

                if ($tokenMatches->count() > 1) {
                    $descriptor = $this->formatUnmatchedItemDescriptor($sku, $productName, $formStrength);
                    throw ValidationException::withMessages([
                        "items.{$index}.product_name" => [
                            "Multiple active catalog items matched {$descriptor}. Supply a specific catalog SKU or form/strength.",
                        ],
                    ]);
                }
            }
        }

        $errorKey = $sku !== '' ? "items.{$index}.sku" : "items.{$index}.product_name";
        $descriptor = $this->formatUnmatchedItemDescriptor($sku, $productName, $formStrength);

        throw ValidationException::withMessages([
            $errorKey => ["Active catalog item not found for {$descriptor}."],
        ]);
    }

    private function formatUnmatchedItemDescriptor(string $sku, string $productName, string $formStrength): string
    {
        $parts = [];
        if ($sku !== '') {
            $parts[] = "SKU '{$sku}'";
        }
        if ($productName !== '') {
            $label = $formStrength !== '' ? "{$productName} ({$formStrength})" : $productName;
            $parts[] = "'{$label}'";
        }

        return $parts !== [] ? implode(' / ', $parts) : 'the supplied SKU or item_id';
    }

    private function normalizeCatalogText(string $value): string
    {
        return implode(' ', $this->tokenizeCatalogText($value));
    }

    /** @return array<int, string> */
    private function tokenizeCatalogText(string $value): array
    {
        $normalized = mb_strtolower(trim($value));
        if ($normalized === '') {
            return [];
        }

        // Collapse whitespace between numeric strength and common dosage units (e.g., "500 mg" -> "500mg").
        $normalized = (string) preg_replace('/(\d+(?:\.\d+)?)\s+(mg|mcg|ug|g|kg|ml|l|iu|meq|%|cc)\b/i', '$1$2', $normalized);

        $parts = preg_split('/[^a-z0-9%]+/i', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($parts)) {
            return [];
        }

        $aliases = [
            'tab' => 'tablet',
            'tabs' => 'tablet',
            'tablets' => 'tablet',
            'cap' => 'capsule',
            'caps' => 'capsule',
            'capsules' => 'capsule',
            'vials' => 'vial',
            'amp' => 'ampule',
            'amps' => 'ampule',
            'ampoule' => 'ampule',
            'ampoules' => 'ampule',
            'ampules' => 'ampule',
            'bot' => 'bottle',
            'bottles' => 'bottle',
            'syrups' => 'syrup',
            'susp' => 'suspension',
            'suspensions' => 'suspension',
            'boxes' => 'box',
            'pcs' => 'piece',
            'pc' => 'piece',
            'pieces' => 'piece',
        ];

        $tokens = array_map(static fn (string $token): string => $aliases[$token] ?? $token, $parts);

        return array_values(array_unique($tokens));
    }

    private function normalizePriorityToUrgency(string $priority): string
    {
        return match (strtolower(trim($priority))) {
            'normal', 'low', 'routine' => 'routine',
            'high', 'urgent' => 'urgent',
            'emergency', 'stat', 'stat_emergency', 'critical' => 'stat_emergency',
            default => strtolower(trim($priority)),
        };
    }

    private function pharmacyRequisitionsQuery(): Builder
    {
        $pharmacyCostCenterId = CostCenter::resolveForDepartment('Pharmacy')?->id;

        return MaterialRequisition::query()->where(function (Builder $q) use ($pharmacyCostCenterId) {
            $q->whereIn('department', self::PHARMACY_DEPARTMENTS);
            if ($pharmacyCostCenterId) {
                $q->orWhere('cost_center_id', $pharmacyCostCenterId);
            }
        });
    }

    private function resolvePharmacyRequester(): ?User
    {
        return User::query()
            ->where('status', UserStatus::Active->value)
            ->where('role', UserRole::PharmacyStaff->value)
            ->orderBy('id')
            ->first()
            ?? User::query()
                ->where('status', UserStatus::Active->value)
                ->whereIn('role', [UserRole::InventoryManager->value, UserRole::Administrator->value, UserRole::SuperAdministrator->value])
                ->orderBy('id')
                ->first();
    }

    /** @return array<int, mixed> */
    private function catalogRelations(): array
    {
        return [
            'category:id,name',
            'batches' => fn ($q) => $q
                ->where('status', 'active')
                ->where(fn ($bq) => $bq->whereNull('expiry_date')->orWhere('expiry_date', '>=', today()))
                ->with('stockLevels:id,item_batch_id,quantity,reserved_quantity')
                ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END, expiry_date ASC'),
        ];
    }

    /** @return array<string, mixed> */
    private function catalogPayload(InventoryItem $item): array
    {
        $batches = $item->batches->map(function ($batch): array {
            $available = (int) $batch->stockLevels->sum(fn ($lvl) => max(0, (int) $lvl->quantity - (int) $lvl->reserved_quantity));

            return [
                'batch_number' => $batch->batch_number,
                'lot_number' => $batch->lot_number,
                'expiry_date' => $batch->expiry_date?->toDateString(),
                'available_quantity' => $available,
            ];
        })->filter(fn (array $b) => $b['available_quantity'] > 0)->values();

        return [
            'item_id' => $item->id,
            'sku' => $item->sku,
            'barcode_value' => $item->barcode_value,
            'gtin' => $item->gtin,
            'pndf_code' => $item->pndf_code,
            'name' => $item->name,
            'generic_name' => $item->generic_name,
            'brand_name' => $item->brand_name,
            'dosage_form_strength' => $item->dosage_form_strength,
            'unit' => $item->unit,
            'category' => $item->category?->name,
            'regulatory_category' => $item->regulatory_category,
            'lasa_group_code' => $item->lasa_group_code,
            'temperature_classification' => $item->temperature_classification,
            'storage_temp_min' => $item->storage_temp_min !== null ? (float) $item->storage_temp_min : null,
            'storage_temp_max' => $item->storage_temp_max !== null ? (float) $item->storage_temp_max : null,
            'quantity_on_hand' => (int) $item->quantity_on_hand,
            'reserved_quantity' => (int) $item->reserved_quantity,
            'available_quantity' => max(0, (int) $item->quantity_on_hand - (int) $item->reserved_quantity),
            'reorder_level' => (int) $item->reorder_level,
            'nearest_expiry_date' => $batches->first()['expiry_date'] ?? null,
            'batches' => $batches->all(),
            'updated_at' => $item->updated_at?->toISOString(),
        ];
    }

    /** @return array<int, string> */
    private function requisitionRelations(): array
    {
        return [
            'costCenter:id,code,name',
            'lines.item:id,sku,name,generic_name,unit',
            'lines.batch:id,batch_number,lot_number,expiry_date',
        ];
    }

    /** @return array<string, mixed> */
    private function requisitionPayload(MaterialRequisition $requisition): array
    {
        return [
            'requisition_number' => $requisition->requisition_number,
            'status' => $requisition->status,
            'department' => $requisition->department,
            'cost_center' => $requisition->costCenter ? [
                'code' => $requisition->costCenter->code,
                'name' => $requisition->costCenter->name,
            ] : null,
            'urgency' => $requisition->urgency,
            'required_date' => $requisition->required_date?->toDateString(),
            'delivery_method' => $requisition->delivery_method,
            'destination_location' => $requisition->destination_location,
            'justification' => $requisition->justification,
            'approved_at' => $requisition->approved_at?->toISOString(),
            'issued_at' => $requisition->issued_at?->toISOString(),
            'acknowledged_at' => $requisition->acknowledged_at?->toISOString(),
            'updated_at' => $requisition->updated_at?->toISOString(),
            'items' => $requisition->lines->map(fn ($line): array => [
                'sku' => $line->item?->sku,
                'name' => $line->item?->name,
                'generic_name' => $line->item?->generic_name,
                'unit' => $line->item?->unit,
                'requested_quantity' => (int) $line->requested_quantity,
                'reserved_quantity' => (int) $line->reserved_quantity,
                'issued_quantity' => (int) $line->issued_quantity,
                'allocation_strategy' => $line->allocation_strategy,
                'line_status' => $line->line_status,
                'batch' => $line->batch ? [
                    'batch_number' => $line->batch->batch_number,
                    'lot_number' => $line->batch->lot_number,
                    'expiry_date' => $line->batch->expiry_date?->toDateString(),
                ] : null,
            ])->values()->all(),
        ];
    }
}
