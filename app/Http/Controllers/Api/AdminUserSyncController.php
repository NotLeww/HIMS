<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\AdminAccountRequest;
use App\Models\User;
use App\Notifications\AccountCreated;
use App\Services\AuditLogger;
use App\Services\HimsNotificationWorkflowService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminUserSyncController extends Controller
{
    /**
     * Internal staff roles that Administration (SAS) may assign through the sync API.
     * SuperAdministrator and external Supplier Portal roles are intentionally excluded.
     *
     * @var array<int, string>
     */
    public const ASSIGNABLE_ROLES = [
        UserRole::Administrator->value,
        UserRole::InventoryManager->value,
        UserRole::WarehouseStaff->value,
        UserRole::PharmacyStaff->value,
        UserRole::FinanceReviewer->value,
        UserRole::Auditor->value,
        UserRole::Viewer->value,
    ];

    /** @var array<int, string> */
    private const SUPPLIER_ROLES = [
        UserRole::VendorAdministrator->value,
        UserRole::VendorOperations->value,
        UserRole::VendorFinance->value,
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'updated_since' => ['nullable', 'date'],
            'status' => ['nullable', 'string', Rule::in(array_map(fn (UserStatus $s) => $s->value, UserStatus::cases()))],
            'role' => ['nullable', 'string', Rule::in([...self::ASSIGNABLE_ROLES, UserRole::SuperAdministrator->value])],
            'department' => ['nullable', 'string', 'max:100'],
        ]);

        $query = $this->internalStaffQuery()
            ->orderBy('updated_at')
            ->orderBy('id');

        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['role'])) {
            $query->where('role', $validated['role']);
        }
        if (! empty($validated['department'])) {
            $query->where('department', $validated['department']);
        }

        $users = $query->paginate((int) ($validated['per_page'] ?? 25));
        $users->getCollection()->transform(fn (User $user): array => $this->payload($user));

        return response()->json($users);
    }

    public function show(string $identifier): JsonResponse
    {
        $user = $this->findInternalStaff($identifier);

        return response()->json(['data' => $this->payload($user)]);
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        HimsNotificationWorkflowService $notifications,
    ): JsonResponse {
        $validated = $request->validate([
            'sas_user_id' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'first_name' => ['required_without:name', 'nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'surname' => ['required_without:name', 'nullable', 'string', 'max:100'],
            'name' => ['required_without_all:first_name,surname', 'nullable', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:100'],
            'role' => ['required', 'string', Rule::in(self::ASSIGNABLE_ROLES)],
            'employee_id' => ['nullable', 'string', 'max:50'],
            'send_activation_email' => ['nullable', 'boolean'],
            'request_id' => ['nullable', 'string', 'max:64'],
            'reviewed_by_name' => ['nullable', 'string', 'max:150'],
        ]);

        $email = strtolower(trim($validated['email']));
        $sasUserId = trim($validated['sas_user_id']);
        $sendActivationEmail = (bool) ($validated['send_activation_email'] ?? true);

        $result = DB::transaction(function () use ($validated, $email, $sasUserId, $audit): array {
            $existingBySas = User::query()->where('sas_user_id', $sasUserId)->lockForUpdate()->first();
            $existingByEmail = User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();

            if ($existingBySas && $existingByEmail && ! $existingBySas->is($existingByEmail)) {
                throw ValidationException::withMessages([
                    'email' => ['This email belongs to a different HIMS user than the provided sas_user_id.'],
                ]);
            }

            $existing = $existingBySas ?? $existingByEmail;

            if ($existing) {
                $this->assertExternalMutable($existing);

                $oldSnapshot = $this->auditSnapshot($existing);
                $wasLinked = $existing->sas_user_id === $sasUserId;
                $updates = $this->buildProfileUpdates($existing, $validated, $email, $sasUserId);

                if ($updates === []) {
                    $fulfilledRequest = $this->fulfillPendingAccountRequest($existing, $sasUserId, $validated);

                    return [
                        'user' => $existing,
                        'action' => 'unchanged',
                        'status_code' => 200,
                        'fulfilled_request' => $fulfilledRequest,
                    ];
                }

                $existing->fill($updates);
                $existing->save();
                $fulfilledRequest = $this->fulfillPendingAccountRequest($existing, $sasUserId, $validated);

                $audit->record(
                    action: AuditAction::UpdatedUser,
                    target: $existing,
                    description: "Administration synced HIMS staff account {$existing->employee_id} ({$existing->email}).",
                    targetName: $existing->name,
                    oldValues: $oldSnapshot,
                    newValues: $this->auditSnapshot($existing),
                    source: 'admin_integration',
                );

                return [
                    'user' => $existing->fresh(),
                    'action' => $wasLinked ? 'updated' : 'linked',
                    'status_code' => 200,
                    'fulfilled_request' => $fulfilledRequest,
                ];
            }

            $employeeId = filled($validated['employee_id'] ?? null)
                ? trim((string) $validated['employee_id'])
                : $this->nextEmployeeId();

            if (User::query()->where('employee_id', $employeeId)->exists()) {
                throw ValidationException::withMessages([
                    'employee_id' => ['The specified employee_id is already assigned to another account.'],
                ]);
            }

            $nameFields = $this->resolveNameFields($validated);
            $user = new User([
                ...$nameFields,
                'email' => $email,
                'password' => null,
                'role' => UserRole::from($validated['role']),
                'status' => UserStatus::PendingActivation,
                'employee_id' => $employeeId,
                'sas_user_id' => $sasUserId,
                'department' => trim($validated['department']),
            ]);
            $user->save();
            $fulfilledRequest = $this->fulfillPendingAccountRequest($user, $sasUserId, $validated);

            $audit->record(
                action: AuditAction::CreatedUser,
                target: $user,
                description: "Administration provisioned new HIMS staff account {$user->employee_id} ({$user->email}).",
                targetName: $user->name,
                newValues: $this->auditSnapshot($user),
                source: 'admin_integration',
            );

            return [
                'user' => $user->fresh(),
                'action' => 'created',
                'status_code' => 201,
                'fulfilled_request' => $fulfilledRequest,
            ];
        });

        if ($result['action'] === 'created') {
            $notifications->administrationAccountProvisioned($result['user']);

            if ($sendActivationEmail) {
                $result['user']->notify(new AccountCreated);
            }
        }

        return response()->json([
            'data' => $this->payload($result['user']),
            'action' => $result['action'],
            'unchanged' => $result['action'] === 'unchanged',
            'fulfilled_request_number' => $result['fulfilled_request']?->request_number,
        ], $result['status_code']);
    }

    public function update(Request $request, string $identifier, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'sas_user_id' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'surname' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', Rule::in(self::ASSIGNABLE_ROLES)],
            'status' => ['nullable', 'string', Rule::in([UserStatus::Active->value, UserStatus::Inactive->value])],
        ]);

        $result = DB::transaction(function () use ($identifier, $validated, $audit): array {
            $user = $this->findInternalStaff($identifier, lock: true);
            $this->assertExternalMutable($user);

            if (filled($validated['sas_user_id'] ?? null)) {
                $sasId = trim((string) $validated['sas_user_id']);
                $conflict = User::query()->where('sas_user_id', $sasId)->whereKeyNot($user->id)->exists();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'sas_user_id' => ['This sas_user_id is already linked to another HIMS user.'],
                    ]);
                }
            }

            if (filled($validated['email'] ?? null)) {
                $newEmail = strtolower(trim((string) $validated['email']));
                $conflict = User::query()->whereRaw('LOWER(email) = ?', [$newEmail])->whereKeyNot($user->id)->exists();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'email' => ['This email is already assigned to another HIMS user.'],
                    ]);
                }
            }

            if (isset($validated['status'])) {
                $targetStatus = UserStatus::from($validated['status']);
                if ($targetStatus === UserStatus::Active && $user->status === UserStatus::PendingActivation && empty($user->password)) {
                    throw ValidationException::withMessages([
                        'status' => ['Pending-activation accounts must complete password activation before becoming active.'],
                    ]);
                }
            }

            $newRole = isset($validated['role']) ? UserRole::from($validated['role']) : $user->role;
            $newStatus = isset($validated['status']) ? UserStatus::from($validated['status']) : $user->status;
            if ($user->isAdministrator() && (! $newRole->isAdministrator() || ! $newStatus->isActive())) {
                $remainingAdmins = User::query()
                    ->administrators()
                    ->active()
                    ->whereKeyNot($user->id)
                    ->count();
                if ($remainingAdmins === 0) {
                    throw ValidationException::withMessages([
                        'status' => ['Cannot demote or deactivate the last remaining active administrator.'],
                    ]);
                }
            }

            $oldSnapshot = $this->auditSnapshot($user);
            $updates = $this->buildProfileUpdates(
                $user,
                $validated,
                filled($validated['email'] ?? null) ? strtolower(trim((string) $validated['email'])) : null,
                filled($validated['sas_user_id'] ?? null) ? trim((string) $validated['sas_user_id']) : null,
            );

            if (isset($validated['status']) && $user->status?->value !== $validated['status']) {
                $updates['status'] = UserStatus::from($validated['status']);
            }

            if ($updates === []) {
                return ['user' => $user, 'unchanged' => true];
            }

            $user->fill($updates);
            $user->save();

            $audit->record(
                action: AuditAction::UpdatedUser,
                target: $user,
                description: "Administration updated HIMS staff account {$user->employee_id} ({$user->email}).",
                targetName: $user->name,
                oldValues: $oldSnapshot,
                newValues: $this->auditSnapshot($user),
                source: 'admin_integration',
            );

            return ['user' => $user->fresh(), 'unchanged' => false];
        });

        return response()->json([
            'data' => $this->payload($result['user']),
            'unchanged' => $result['unchanged'],
        ]);
    }

    private function internalStaffQuery(): Builder
    {
        return User::query()
            ->whereNull('supplier_id')
            ->whereNotIn('role', self::SUPPLIER_ROLES);
    }

    private function findInternalStaff(string $identifier, bool $lock = false): User
    {
        $trimmed = trim($identifier);
        $query = $this->internalStaffQuery()->where(function (Builder $q) use ($trimmed) {
            $q->where('sas_user_id', $trimmed)
                ->orWhere('employee_id', $trimmed)
                ->orWhereRaw('LOWER(email) = ?', [strtolower($trimmed)]);

            if (ctype_digit($trimmed)) {
                $q->orWhere('id', (int) $trimmed);
            }
        });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function assertExternalMutable(User $user): void
    {
        if ($user->supplier_id !== null || $user->role?->isSupplier()) {
            throw ValidationException::withMessages([
                'email' => ['External supplier portal accounts cannot be managed through the Administration staff sync API.'],
            ]);
        }

        if ($user->isSuperAdministrator() || $user->isProtected()) {
            abort(403, 'Protected and Super Administrator accounts cannot be modified through external Administration sync.');
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildProfileUpdates(User $user, array $validated, ?string $email, ?string $sasUserId): array
    {
        $updates = [];

        if ($sasUserId !== null && $user->sas_user_id !== $sasUserId) {
            $updates['sas_user_id'] = $sasUserId;
        }
        if ($email !== null && strtolower((string) $user->email) !== $email) {
            $updates['email'] = $email;
        }
        if (filled($validated['department'] ?? null) && $user->department !== trim((string) $validated['department'])) {
            $updates['department'] = trim((string) $validated['department']);
        }
        if (filled($validated['role'] ?? null) && $user->role?->value !== $validated['role']) {
            $updates['role'] = UserRole::from($validated['role']);
        }

        $nameFields = $this->resolveNameFields($validated, allowEmpty: true);
        foreach ($nameFields as $key => $value) {
            if ($user->{$key} !== $value) {
                $updates[$key] = $value;
            }
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolveNameFields(array $validated, bool $allowEmpty = false): array
    {
        if (filled($validated['first_name'] ?? null) || filled($validated['surname'] ?? null)) {
            $fields = [];
            if (filled($validated['first_name'] ?? null)) {
                $fields['first_name'] = trim((string) $validated['first_name']);
            }
            if (array_key_exists('middle_name', $validated)) {
                $fields['middle_name'] = filled($validated['middle_name']) ? trim((string) $validated['middle_name']) : null;
            }
            if (filled($validated['surname'] ?? null)) {
                $fields['surname'] = trim((string) $validated['surname']);
            }

            return $fields;
        }

        if (filled($validated['name'] ?? null)) {
            return ['name' => trim((string) $validated['name'])];
        }

        return $allowEmpty ? [] : ['name' => ''];
    }

    private function nextEmployeeId(): string
    {
        $sequence = DB::table('employee_id_sequences')->where('id', 1)->lockForUpdate()->first();
        $number = $sequence ? (int) $sequence->next_value : 1;

        do {
            $employeeId = 'EMP-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            $number++;
        } while (User::query()->where('employee_id', $employeeId)->exists());

        if ($sequence) {
            DB::table('employee_id_sequences')->where('id', 1)->update(['next_value' => $number]);
        }

        return $employeeId;
    }

    /** @return array<string, mixed> */
    private function payload(User $user): array
    {
        return [
            'hims_user_id' => $user->id,
            'sas_user_id' => $user->sas_user_id,
            'employee_id' => $user->employee_id,
            'email' => $user->email,
            'name' => $user->name,
            'first_name' => $user->first_name,
            'middle_name' => $user->middle_name,
            'surname' => $user->surname,
            'department' => $user->department,
            'role' => $user->role?->value,
            'role_label' => $user->role?->label(),
            'status' => $user->status?->value,
            'is_protected' => $user->isProtected(),
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'last_login_at' => $user->last_login_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private function auditSnapshot(User $user): array
    {
        return [
            'sas_user_id' => $user->sas_user_id,
            'employee_id' => $user->employee_id,
            'email' => $user->email,
            'name' => $user->name,
            'department' => $user->department,
            'role' => $user->role?->value,
            'status' => $user->status?->value,
        ];
    }

    public function accountRequests(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', Rule::in([...AdminAccountRequest::STATUSES, 'all'])],
            'updated_since' => ['nullable', 'date'],
        ]);

        $status = $validated['status'] ?? AdminAccountRequest::STATUS_PENDING;

        $query = AdminAccountRequest::query()
            ->with(['requestedBy:id,name,employee_id,email', 'provisionedUser:id,employee_id,status'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if (! empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since']));
        }

        $requests = $query->paginate((int) ($validated['per_page'] ?? 25));
        $requests->getCollection()->transform(fn (AdminAccountRequest $item): array => $this->accountRequestPayload($item));

        return response()->json($requests);
    }

    public function showAccountRequest(string $identifier): JsonResponse
    {
        $accountRequest = $this->findAccountRequest($identifier);
        $accountRequest->loadMissing(['requestedBy:id,name,employee_id,email', 'provisionedUser:id,employee_id,status']);

        return response()->json(['data' => $this->accountRequestPayload($accountRequest)]);
    }

    public function rejectAccountRequest(Request $request, string $identifier, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:500'],
            'reviewed_by_name' => ['nullable', 'string', 'max:150'],
        ]);

        $reason = trim($validated['rejection_reason']);
        $reviewer = filled($validated['reviewed_by_name'] ?? null)
            ? trim((string) $validated['reviewed_by_name'])
            : 'Administration (SAS)';

        $result = DB::transaction(function () use ($identifier, $reason, $reviewer, $audit): array {
            $accountRequest = $this->findAccountRequest($identifier, lock: true);

            if ($accountRequest->status === AdminAccountRequest::STATUS_REJECTED && $accountRequest->rejection_reason === $reason) {
                return ['request' => $accountRequest, 'unchanged' => true];
            }

            if (! $accountRequest->isPending()) {
                throw ValidationException::withMessages([
                    'status' => ["Account request {$accountRequest->request_number} is already {$accountRequest->status} and cannot be rejected."],
                ]);
            }

            $old = [
                'status' => $accountRequest->status,
                'rejection_reason' => $accountRequest->rejection_reason,
            ];

            $accountRequest->update([
                'status' => AdminAccountRequest::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'reviewed_by_name' => $reviewer,
                'reviewed_at' => now(),
            ]);

            $audit->record(
                action: AuditAction::RejectedAdminAccountRequest,
                target: $accountRequest,
                description: "Administration rejected staff account request {$accountRequest->request_number} ({$accountRequest->email}).",
                targetName: $accountRequest->fullName(),
                oldValues: $old,
                newValues: [
                    'status' => $accountRequest->status,
                    'rejection_reason' => $accountRequest->rejection_reason,
                    'reviewed_by_name' => $accountRequest->reviewed_by_name,
                ],
                source: 'admin_integration',
            );

            return ['request' => $accountRequest->fresh(['requestedBy:id,name,employee_id,email', 'provisionedUser:id,employee_id,status']), 'unchanged' => false];
        });

        return response()->json([
            'data' => $this->accountRequestPayload($result['request']),
            'unchanged' => $result['unchanged'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function fulfillPendingAccountRequest(User $user, string $sasUserId, array $validated): ?AdminAccountRequest
    {
        $requestId = filled($validated['request_id'] ?? null) ? trim((string) $validated['request_id']) : null;

        $query = AdminAccountRequest::query()
            ->where('status', AdminAccountRequest::STATUS_PENDING)
            ->lockForUpdate();

        $pending = null;
        if ($requestId !== null) {
            $pending = (clone $query)
                ->where(function (Builder $q) use ($requestId): void {
                    $q->where('request_number', $requestId);
                    if (ctype_digit($requestId)) {
                        $q->orWhere('id', (int) $requestId);
                    }
                })
                ->first();
        }

        if (! $pending) {
            $pending = (clone $query)
                ->whereRaw('LOWER(email) = ?', [strtolower($user->email)])
                ->orderByDesc('id')
                ->first();
        }

        if (! $pending) {
            return null;
        }

        $pending->update([
            'status' => AdminAccountRequest::STATUS_PROVISIONED,
            'provisioned_user_id' => $user->id,
            'sas_user_id' => $sasUserId,
            'reviewed_by_name' => filled($validated['reviewed_by_name'] ?? null)
                ? trim((string) $validated['reviewed_by_name'])
                : 'Administration (SAS)',
            'reviewed_at' => now(),
        ]);

        return $pending;
    }

    private function findAccountRequest(string $identifier, bool $lock = false): AdminAccountRequest
    {
        $trimmed = trim($identifier);
        $query = AdminAccountRequest::query()->where(function (Builder $q) use ($trimmed): void {
            $q->where('request_number', $trimmed);
            if (ctype_digit($trimmed)) {
                $q->orWhere('id', (int) $trimmed);
            }
        });

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function accountRequestPayload(AdminAccountRequest $item): array
    {
        return [
            'id' => $item->id,
            'request_number' => $item->request_number,
            'status' => $item->status,
            'first_name' => $item->first_name,
            'middle_name' => $item->middle_name,
            'surname' => $item->surname,
            'full_name' => $item->fullName(),
            'email' => $item->email,
            'department' => $item->department,
            'role' => $item->role,
            'role_label' => $item->roleLabel(),
            'justification' => $item->justification,
            'requested_by' => $item->requestedBy ? [
                'name' => $item->requestedBy->name,
                'employee_id' => $item->requestedBy->employee_id,
                'email' => $item->requestedBy->email,
            ] : null,
            'sas_user_id' => $item->sas_user_id,
            'provisioned_hims_user_id' => $item->provisioned_user_id,
            'provisioned_employee_id' => $item->provisionedUser?->employee_id,
            'reviewed_by_name' => $item->reviewed_by_name,
            'rejection_reason' => $item->rejection_reason,
            'reviewed_at' => $item->reviewed_at?->toISOString(),
            'created_at' => $item->created_at?->toISOString(),
            'updated_at' => $item->updated_at?->toISOString(),
        ];
    }
}
