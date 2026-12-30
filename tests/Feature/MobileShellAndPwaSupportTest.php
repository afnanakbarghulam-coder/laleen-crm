<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileShellAndPwaSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_layouts_and_login_include_mobile_shell_safe_area_and_pwa_tags(): void
    {
        // 1. Guest Login view carries PWA meta & safe-area viewport
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('name="apple-mobile-web-app-title" content="Laleen Ops"', false);

        $admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        // 2. Authenticated Dashboard (main layouts.app shell)
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('name="theme-color" content="#140E0E"', false)
            ->assertSee('name="apple-mobile-web-app-capable" content="yes"', false)
            ->assertSee('name="apple-mobile-web-app-status-bar-style" content="black-translucent"', false)
            ->assertSee('name="apple-mobile-web-app-title" content="Laleen Ops"', false)
            ->assertSee('icons/apple-touch-icon.png', false)
            ->assertSee('sw.js', false)
            ->assertSee('id="mobileMenuOpenBtn"', false)
            ->assertSee('id="mobileHeaderBrand"', false)
            ->assertSee('id="mobileSidebarCloseBtn"', false)
            ->assertSee('id="laleenMobileDrawerBackdrop"', false);

        // 3. Authenticated AI Chief of Staff Command Center
        $this->actingAs($admin)
            ->get(route('command-center.index'))
            ->assertOk()
            ->assertSee('id="mobileMenuOpenBtn"', false)
            ->assertSee('manifest.webmanifest', false);
    }

    public function test_pwa_manifest_icons_and_network_first_service_worker_are_valid(): void
    {
        $manifestPath = public_path('manifest.webmanifest');
        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertSame('Laleen Ops', $manifest['name'] ?? null);
        $this->assertSame('Laleen Ops', $manifest['short_name'] ?? null);
        $this->assertSame('standalone', $manifest['display'] ?? null);
        $this->assertSame('#140E0E', $manifest['background_color'] ?? null);
        $this->assertSame('#140E0E', $manifest['theme_color'] ?? null);
        $this->assertSame('/dashboard', $manifest['start_url'] ?? null);

        $icons = collect($manifest['icons'] ?? []);
        $this->assertTrue($icons->contains(fn ($i) => ($i['sizes'] ?? '') === '192x192' && ($i['src'] ?? '') === '/icons/icon-192.png'));
        $this->assertTrue($icons->contains(fn ($i) => ($i['sizes'] ?? '') === '512x512' && ($i['src'] ?? '') === '/icons/icon-512.png'));

        // Verify generated PNG files exist with exact required dimensions
        $expectedDims = [
            public_path('icons/icon-192.png') => [192, 192],
            public_path('icons/icon-512.png') => [512, 512],
            public_path('icons/apple-touch-icon.png') => [180, 180],
        ];
        foreach ($expectedDims as $path => [$w, $h]) {
            $this->assertFileExists($path);
            $info = @getimagesize($path);
            $this->assertIsArray($info, "Invalid PNG icon at {$path}");
            $this->assertSame($w, $info[0]);
            $this->assertSame($h, $info[1]);
        }

        // Verify lightweight network-first Service Worker exists and never caches authenticated navigations
        $swPath = public_path('sw.js');
        $this->assertFileExists($swPath);
        $sw = (string) file_get_contents($swPath);
        $this->assertStringContainsString("request.mode === 'navigate'", $sw);
        $this->assertStringContainsString('fetch(request)', $sw);
        $this->assertStringContainsString("request.method !== 'GET'", $sw);
    }
}
