<?php

namespace Tests\Feature;

use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_navigation_defers_notification_feed_until_opened(): void
    {
        $user = User::factory()->inventoryManager()->create();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, '"notifications"')) $queries[] = $query->sql;
        });
        $this->actingAs($user)->get(route('inventory.items'))->assertOk();
        $this->assertCount(1, $queries);
    }

    public function test_report_tab_returns_only_authorized_section_without_full_layout(): void
    {
        $user = User::factory()->inventoryManager()->create();
        $full = $this->actingAs($user)
            ->get(route('inventory.reports', ['section' => 'expiry']))
            ->assertOk();
        $fragment = $this->actingAs($user)
            ->withHeader('X-Report-Section', '1')
            ->get(route('inventory.reports', ['section' => 'expiry']))
            ->assertOk();

        $this->assertStringContainsString('id="report-sections"', $fragment->getContent());
        $this->assertStringContainsString('id="report-panel-expiry"', $fragment->getContent());
        $this->assertStringNotContainsString('<html', $fragment->getContent());
        $this->assertLessThan(strlen($full->getContent()) / 5, strlen($fragment->getContent()));
        $this->assertStringContainsString('no-store', $fragment->headers->get('Cache-Control'));

        $this->actingAs(User::factory()->viewer()->create())
            ->withHeader('X-Report-Section', '1')
            ->get(route('inventory.reports', ['section' => 'procurement']))
            ->assertForbidden();
    }

    public function test_storage_location_page_counts_pending_inbound_work_without_per_row_queries(): void
    {
        $user = User::factory()->warehouseStaff()->create();

        foreach (range(1, 8) as $index) {
            StorageLocation::create([
                'name' => "Performance Location {$index}",
                'code' => "PERF-{$index}",
                'type' => 'bin',
                'status' => 'active',
            ]);
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($user)
            ->get(route('inventory.warehousing.locations'))
            ->assertOk();

        $pendingInboundQueries = collect($queries)->filter(
            fn (string $sql) => str_contains($sql, 'stock_transfers')
                || str_contains($sql, 'warehouse_tasks')
        );

        $this->assertCount(1, $pendingInboundQueries);
    }

    public function test_camera_scanner_is_loaded_as_a_page_scoped_chunk(): void
    {
        $appScript = file_get_contents(resource_path('js/app.js'));
        $scannerComponent = file_get_contents(resource_path('views/components/ui/camera-scanner.blade.php'));

        $this->assertStringNotContainsString("from './scanner'", $appScript);
        $this->assertStringContainsString("await import('./scanner')", $appScript);
        $this->assertStringContainsString('data-hims-camera-scanner', $scannerComponent);
    }

    public function test_navigation_requests_are_not_held_behind_animation_frames(): void
    {
        $appScript = file_get_contents(resource_path('js/app.js'));
        $earlyNavigationScript = file_get_contents(resource_path('views/layouts/partials/navigation-loading-state.blade.php'));

        $this->assertStringContainsString('window.location.assign(url.href);', $appScript);
        $this->assertStringNotContainsString('requestAnimationFrame', $earlyNavigationScript);
    }

    public function test_required_mutation_forms_use_the_shared_submit_guard(): void
    {
        $appScript = file_get_contents(resource_path('js/app.js'));
        $appStyles = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('const startRequiredSubmitGuards = () =>', $appScript);
        $this->assertStringContainsString("form.method.toLowerCase() === 'get'", $appScript);
        $this->assertStringContainsString("form.matches(':valid')", $appScript);
        $this->assertStringContainsString('startRequiredSubmitGuards();', $appScript);
        $this->assertStringContainsString('form[data-required-submit-guard]', $appStyles);
        $this->assertStringContainsString("form[method='POST' i]:has(:required:invalid)", $appStyles);
    }
}
