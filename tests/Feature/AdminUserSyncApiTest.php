<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\NotificationDestination;
use App\Enums\NotificationPriority;
use App\Enums\UserRole;
use App\Enums\UserStatus;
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
}
