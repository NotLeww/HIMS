<?php

namespace Tests\Feature;

use App\Enums\SupplierAccreditationStatus;
use App\Enums\SupplierStatus;
use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficialPaletteThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_compiled_stylesheet_exposes_all_official_light_and_dark_palette_tokens(): void
    {
        $sourceCss = file_get_contents(resource_path('css/app.css'));
        $this->assertIsString($sourceCss);

        $expectedTokens = [
            '--hims-primary: #15803d',
            '--hims-secondary: #166534',
            '--hims-page: #f3f8f4',
            '--hims-card: #ffffff',
            '--hims-sidebar: #ffffff',
            '--hims-header: #ffffff',
            '--hims-ink: #173b2a',
            '--hims-muted: #748579',
            '--hims-border: #dbe8de',
            '--hims-wash: #eaf7ef',
            '--hims-pale: #f7faf8',
            '--hims-primary: #71d692',
            '--hims-secondary: #178448',
            '--hims-page: #101b17',
            '--hims-card: #1c2d23',
            '--hims-sidebar: #15241b',
            '--hims-header: #16241d',
            '--hims-ink: #e6f3e9',
            '--hims-muted: #a6baad',
            '--hims-border: #34483b',
            '--hims-wash: #243c2e',
            '--hims-pale: #1a3024',
        ];

        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString($token, $sourceCss);
        }

        $this->assertStringNotContainsString('#1c75f5', $sourceCss);
        $this->assertStringNotContainsString('#145ee1', $sourceCss);

        $builtCssFiles = glob(public_path('build/assets/*.css')) ?: [];
        $this->assertNotEmpty($builtCssFiles, 'Expected built Vite CSS assets in public/build/assets.');

        $builtCss = implode("\n", array_map('file_get_contents', $builtCssFiles));
        foreach ([
            '#15803d', '#166534', '#f3f8f4', '#173b2a', '#748579', '#dbe8de', '#eaf7ef', '#f7faf8',
            '#71d692', '#178448', '#101b17', '#1c2d23', '#15241b', '#16241d', '#e6f3e9', '#a6baad',
            '#34483b', '#243c2e', '#1a3024',
        ] as $hex) {
            $this->assertStringContainsStringIgnoringCase($hex, $builtCss);
        }

        $this->assertStringNotContainsStringIgnoringCase('#145ee1', $builtCss);
        $this->assertStringNotContainsStringIgnoringCase('#1c75f5', $builtCss);
    }

    public function test_authenticated_panels_render_palette_shell_and_theme_controls(): void
    {
        $superAdmin = User::factory()->superAdministrator()->create();

        $this->actingAs($superAdmin)->get(route('super-admin.dashboard'))
            ->assertOk()
            ->assertSee('bg-[var(--hims-page)] text-[var(--hims-ink)]', false)
            ->assertSee('hims-sidebar', false)
            ->assertSee('hims-topbar', false)
            ->assertSee('data-theme-toggle', false)
            ->assertDontSee('#1c75f5', false);

        $supplier = Supplier::create([
            'name' => 'Palette Verification Supplier',
            'business_structure' => 'corporation',
            'address' => 'Manila',
            'email' => 'palette@supplier.test',
            'status' => SupplierStatus::Active,
            'accreditation_status' => SupplierAccreditationStatus::Approved,
        ]);

        $supplierUser = User::factory()->role(UserRole::VendorAdministrator)->create([
            'supplier_id' => $supplier->id,
        ]);

        $this->actingAs($supplierUser)->get(route('supplier.dashboard'))
            ->assertOk()
            ->assertSee('bg-[var(--hims-page)]', false)
            ->assertSee('hims-sidebar', false)
            ->assertSee('hims-topbar', false)
            ->assertDontSee('to-cyan-50/60', false);
    }
}
