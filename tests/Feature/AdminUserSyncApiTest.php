<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\NotificationDestination;
use App\Enums\NotificationPriority;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AdminAccountRequest;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\AccountCreated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminUserSyncApiTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_KEY = 'synthetic-admin-integration-key-for-tests';

    private const FLEET_KEY = 'synthetic-fleet-integration-key-for-tests';

    private const FINANCE_KEY = 'synthetic-finance-integration-key-for-tests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.admin_integration.api_key_sha256', hash('sha256', self::ADMIN_KEY));
        config()->set('services.fleet.api_key_sha256', hash('sha256', self::FLEET_KEY));
        config()->set('services.finance.api_key_sha256', hash('sha256', self::FINANCE_KEY));
    }

    public function test_admin_sync_endpoints_enforce_dedicated_api_key_and_fail_closed(): void
    {
        $this->getJson('/api/v1/integrations/admin/users')->assertUnauthorized();

        $this->withHeader('X-API-Key', self::FLEET_KEY)
            ->getJson('/api/v1/integrations/admin/users')
            ->assertUnauthorized();

        $this->withHeader('X-API-Key', self::FINANCE_KEY)
            ->getJson('/api/v1/integrations/admin/users')
            ->assertUnauthorized();

        config()->set('services.admin_integration.api_key_sha256', '');

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->getJson('/api/v1/integrations/admin/users')
            ->assertServiceUnavailable();
    }

    public function test_admin_can_list_internal_staff_merge_existing_account_and_provision_new_account(): void
    {
        Notification::fake();

        $existingStaff = User::factory()->warehouseStaff()->create([
            'email' => 'existing.staff@example.test',
            'first_name' => 'Juan',
            'surname' => 'Dela Cruz',
            'department' => 'Supply Chain',
            'status' => UserStatus::Active,
        ]);

        $supplier = Supplier::create([
            'name' => 'External Vendor Co.',
            'status' => 'active',
            'accreditation_status' => 'approved',
        ]);
        $vendorUser = User::factory()->create([
            'email' => 'vendor.user@example.test',
            'supplier_id' => $supplier->id,
            'role' => UserRole::VendorAdministrator,
            'status' => UserStatus::Active,
        ]);

        // 1. GET /users returns internal staff only and omits sensitive fields.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->getJson('/api/v1/integrations/admin/users')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.hims_user_id', $existingStaff->id)
            ->assertJsonPath('data.0.email', 'existing.staff@example.test')
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.authenticator_secret');

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->getJson("/api/v1/integrations/admin/users/{$vendorUser->email}")
            ->assertNotFound();

        // 2. POST /users merges/links existing staff by email without changing hims_user_id.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-001',
                'email' => 'existing.staff@example.test',
                'first_name' => 'Juan',
                'surname' => 'Dela Cruz',
                'department' => 'Supply Chain',
                'role' => UserRole::InventoryManager->value,
            ])
            ->assertOk()
            ->assertJsonPath('action', 'linked')
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('data.hims_user_id', $existingStaff->id)
            ->assertJsonPath('data.sas_user_id', 'SAS-001')
            ->assertJsonPath('data.role', UserRole::InventoryManager->value);

        // Idempotent retry on POST returns unchanged: true.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-001',
                'email' => 'existing.staff@example.test',
                'first_name' => 'Juan',
                'surname' => 'Dela Cruz',
                'department' => 'Supply Chain',
                'role' => UserRole::InventoryManager->value,
            ])
            ->assertOk()
            ->assertJsonPath('action', 'unchanged')
            ->assertJsonPath('unchanged', true);

        // 3. POST /users provisions a brand-new staff account in pending_activation with activation email.
        $created = $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-002',
                'email' => 'new.staff@example.test',
                'first_name' => 'Maria',
                'surname' => 'Santos',
                'department' => 'Pharmacy',
                'role' => UserRole::PharmacyStaff->value,
                'send_activation_email' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('action', 'created')
            ->assertJsonPath('data.sas_user_id', 'SAS-002')
            ->assertJsonPath('data.status', UserStatus::PendingActivation->value)
            ->assertJsonPath('data.role', UserRole::PharmacyStaff->value);

        $newUser = User::where('sas_user_id', 'SAS-002')->firstOrFail();
        Notification::assertSentTo($newUser, AccountCreated::class);
        $this->assertTrue(
            AuditLog::where('action', AuditAction::CreatedUser->value)
                ->where('target_id', $newUser->id)
                ->exists()
        );
        $this->assertNotEmpty($created->json('data.employee_id'));

        // Pending-activation account cannot be forced active without password activation.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson('/api/v1/integrations/admin/users/SAS-002', [
                'status' => UserStatus::Active->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // 4. PATCH /users/{sas_user_id} deactivates active account idempotently.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson('/api/v1/integrations/admin/users/SAS-001', [
                'status' => UserStatus::Inactive->value,
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('data.status', UserStatus::Inactive->value);

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson('/api/v1/integrations/admin/users/SAS-001', [
                'status' => UserStatus::Inactive->value,
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', true);

        // Verify Admin User Management UI displays SAS Linked badge and SAS ID.
        $this->withoutVite();
        $admin = User::factory()->administrator()->create();
        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('SAS Linked');

        $this->actingAs($admin)
            ->get(route('admin.users.show', $existingStaff))
            ->assertOk()
            ->assertSee('SAS Linked')
            ->assertSee('SAS-001');
    }

    public function test_admin_sync_protects_super_admin_last_admin_and_supplier_accounts(): void
    {
        $superAdmin = User::factory()->superAdministrator()->create([
            'email' => 'super.admin@example.test',
            'status' => UserStatus::Active,
        ]);

        // Cannot assign super_administrator role via API.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-BAD-SUPER',
                'email' => 'fake.super@example.test',
                'first_name' => 'Fake',
                'surname' => 'Super',
                'department' => 'IT',
                'role' => UserRole::SuperAdministrator->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        // Cannot modify or link an existing Super Administrator.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson("/api/v1/integrations/admin/users/{$superAdmin->email}", [
                'department' => 'Changed',
            ])
            ->assertForbidden();

        // Cannot deactivate the last remaining active administrator.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-ADMIN-1',
                'email' => 'sole.admin@example.test',
                'first_name' => 'Sole',
                'surname' => 'Admin',
                'department' => 'Administration',
                'role' => UserRole::Administrator->value,
                'send_activation_email' => false,
            ])
            ->assertCreated();

        $soleAdmin = User::where('sas_user_id', 'SAS-ADMIN-1')->firstOrFail();
        $soleAdmin->forceFill(['status' => UserStatus::Active, 'password' => bcrypt('TempPass!123')])->save();
        $superAdmin->forceFill(['status' => UserStatus::Inactive])->save();

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson('/api/v1/integrations/admin/users/SAS-ADMIN-1', [
                'status' => UserStatus::Inactive->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_new_administration_account_notifies_only_active_user_managers_without_duplicates(): void
    {
        $admin = User::factory()->administrator()->create();
        $superAdmin = User::factory()->superAdministrator()->create();
        $inventoryManager = User::factory()->inventoryManager()->create();
        $inactiveAdmin = User::factory()->administrator()->inactive()->create();

        $payload = [
            'sas_user_id' => 'SAS-NOTIFY-001',
            'email' => 'sync-notification@example.test',
            'first_name' => 'Integration',
            'surname' => 'Tester',
            'department' => 'Administration',
            'role' => UserRole::Viewer->value,
            'send_activation_email' => false,
        ];

        $created = $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', $payload)
            ->assertCreated()
            ->assertJsonPath('action', 'created');

        $createdUserId = (int) $created->json('data.hims_user_id');

        foreach ([$admin, $superAdmin] as $recipient) {
            $notification = $recipient->fresh()->notifications()->sole();

            $this->assertSame('New employee account received', $notification->data['title']);
            $this->assertSame(NotificationPriority::Info->value, $notification->data['priority']);
            $this->assertSame(NotificationDestination::UserManagement->value, $notification->data['destination']);
            $this->assertSame($createdUserId, $notification->data['route_parameters']['user']);
            $this->assertStringNotContainsString($payload['email'], $notification->data['message']);
        }

        $this->assertSame(0, $inventoryManager->fresh()->notifications()->count());
        $this->assertSame(0, $inactiveAdmin->fresh()->notifications()->count());

        $adminNotification = $admin->fresh()->notifications()->sole();
        $this->actingAs($admin)
            ->get(route('notifications.open', $adminNotification->id))
            ->assertRedirect(route('admin.users.show', $createdUserId));

        $superAdminNotification = $superAdmin->fresh()->notifications()->sole();
        $this->actingAs($superAdmin)
            ->get(route('notifications.open', $superAdminNotification->id))
            ->assertRedirect(route('super-admin.users.show', $createdUserId));

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', $payload)
            ->assertOk()
            ->assertJsonPath('action', 'unchanged')
            ->assertJsonPath('unchanged', true);

        $this->assertSame(1, $admin->fresh()->notifications()->count());
        $this->assertSame(1, $superAdmin->fresh()->notifications()->count());
    }

    public function test_hims_can_submit_account_requests_and_admin_can_pull_fulfill_or_reject_them(): void
    {
        Notification::fake();
        $this->withoutVite();

        $admin = User::factory()->administrator()->create();

        // 1. HIMS Admin submits a staff account request via web UI route.
        $this->actingAs($admin)
            ->post(route('admin.users.account-requests.store'), [
                'form_context' => 'request_admin_account',
                'first_name' => 'Elena',
                'middle_name' => 'Reyes',
                'surname' => 'Gomez',
                'email' => 'elena.gomez@example.test',
                'department' => 'Warehouse',
                'role' => UserRole::WarehouseStaff->value,
                'justification' => 'New receiving clerk for Central Supply',
            ])
            ->assertRedirect(route('admin.users.index'));

        $requestRecord = AdminAccountRequest::where('email', 'elena.gomez@example.test')->firstOrFail();
        $this->assertSame(AdminAccountRequest::STATUS_PENDING, $requestRecord->status);
        $this->assertStringStartsWith('AR-', $requestRecord->request_number);

        // SuperAdministrator role is rejected on account requests.
        $this->actingAs($admin)
            ->post(route('admin.users.account-requests.store'), [
                'form_context' => 'request_admin_account',
                'first_name' => 'Blocked',
                'surname' => 'Super',
                'email' => 'blocked.super@example.test',
                'department' => 'Administration',
                'role' => UserRole::SuperAdministrator->value,
            ])
            ->assertSessionHasErrors('role');

        // Duplicate pending email is rejected.
        $this->actingAs($admin)
            ->post(route('admin.users.account-requests.store'), [
                'form_context' => 'request_admin_account',
                'first_name' => 'Elena',
                'surname' => 'Gomez',
                'email' => 'elena.gomez@example.test',
                'department' => 'Warehouse',
                'role' => UserRole::WarehouseStaff->value,
            ])
            ->assertSessionHasErrors('email');

        // UI displays the queued request; normal Admin sees Request Account only, Super Admin keeps Add User (Local).
        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee($requestRecord->request_number)
            ->assertSee('Pending Admin Sync')
            ->assertSee('Request Account')
            ->assertDontSee('Add User (Local)');

        $superAdmin = User::factory()->superAdministrator()->create();
        $this->actingAs($superAdmin, 'super_admin')
            ->get(route('super-admin.users.index'))
            ->assertOk()
            ->assertSee('Request Account')
            ->assertSee('Add User (Local)');

        // 2. Admin (SAS) pulls pending requests via API.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->getJson('/api/v1/integrations/admin/account-requests')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.request_number', $requestRecord->request_number)
            ->assertJsonPath('data.0.email', 'elena.gomez@example.test')
            ->assertJsonPath('data.0.role', UserRole::WarehouseStaff->value)
            ->assertJsonPath('data.0.status', AdminAccountRequest::STATUS_PENDING);

        // 3. Admin approves and pushes the user via POST /users -> auto-fulfills the pending request.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->postJson('/api/v1/integrations/admin/users', [
                'sas_user_id' => 'SAS-REQ-001',
                'request_id' => $requestRecord->request_number,
                'email' => 'elena.gomez@example.test',
                'first_name' => 'Elena',
                'middle_name' => 'Reyes',
                'surname' => 'Gomez',
                'department' => 'Warehouse',
                'role' => UserRole::WarehouseStaff->value,
                'reviewed_by_name' => 'Jeric',
                'send_activation_email' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('action', 'created')
            ->assertJsonPath('fulfilled_request_number', $requestRecord->request_number);

        $requestRecord->refresh();
        $this->assertSame(AdminAccountRequest::STATUS_PROVISIONED, $requestRecord->status);
        $this->assertSame('SAS-REQ-001', $requestRecord->sas_user_id);
        $this->assertNotNull($requestRecord->provisioned_user_id);
        $this->assertSame('Jeric', $requestRecord->reviewed_by_name);

        // Already provisioned request cannot be rejected.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson("/api/v1/integrations/admin/account-requests/{$requestRecord->request_number}/reject", [
                'rejection_reason' => 'Too late',
            ])
            ->assertUnprocessable();

        // 4. Second request can be rejected by Admin (SAS) idempotently.
        $this->actingAs($admin)
            ->post(route('admin.users.account-requests.store'), [
                'form_context' => 'request_admin_account',
                'first_name' => 'Marco',
                'surname' => 'Diaz',
                'email' => 'marco.diaz@example.test',
                'department' => 'Pharmacy',
                'role' => UserRole::PharmacyStaff->value,
            ])
            ->assertRedirect(route('admin.users.index'));

        $secondRequest = AdminAccountRequest::where('email', 'marco.diaz@example.test')->firstOrFail();

        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson("/api/v1/integrations/admin/account-requests/{$secondRequest->request_number}/reject", [
                'rejection_reason' => 'Not yet onboarded in HR 1',
                'reviewed_by_name' => 'Jeric',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('data.status', AdminAccountRequest::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reason', 'Not yet onboarded in HR 1');

        // Idempotent retry on reject.
        $this->withHeader('X-API-Key', self::ADMIN_KEY)
            ->patchJson("/api/v1/integrations/admin/account-requests/{$secondRequest->request_number}/reject", [
                'rejection_reason' => 'Not yet onboarded in HR 1',
            ])
            ->assertOk()
            ->assertJsonPath('unchanged', true);

        // 5. Third pending request can be cancelled by HIMS admin.
        $this->actingAs($admin)
            ->post(route('admin.users.account-requests.store'), [
                'form_context' => 'request_admin_account',
                'first_name' => 'Liza',
                'surname' => 'Cruz',
                'email' => 'liza.cruz@example.test',
                'department' => 'Finance',
                'role' => UserRole::FinanceReviewer->value,
            ])
            ->assertRedirect(route('admin.users.index'));

        $thirdRequest = AdminAccountRequest::where('email', 'liza.cruz@example.test')->firstOrFail();

        $this->actingAs($admin)
            ->patch(route('admin.users.account-requests.cancel', $thirdRequest))
            ->assertRedirect(route('admin.users.index'));

        $this->assertSame(AdminAccountRequest::STATUS_CANCELLED, $thirdRequest->fresh()->status);
    }
}
