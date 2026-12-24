<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Appli installable du back-office : manifeste, service worker, icônes. */
class AdminPwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_panel_declare_le_manifeste_et_le_service_worker(): void
    {
        // Dès la page de connexion : l'appli s'installe avant même d'être connecté
        $this->get('/admin/login')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('admin.webmanifest', false)
            ->assertSee('apple-touch-icon', false);

        $this->actingAs(User::factory()->create());
        $this->get('/admin/budget')->assertOk()
            ->assertSee('admin-sw.js', false)
            ->assertSee('serviceWorker', false);
    }

    public function test_manifeste_valide_et_fichiers_presents(): void
    {
        $manifest = json_decode(file_get_contents(public_path('admin.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('admin/budget', $manifest['start_url']);
        $this->assertSame('admin/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertStringStartsWith($manifest['scope'], $manifest['start_url']);

        $icons = collect($manifest['icons'])->concat(collect($manifest['shortcuts'])->flatMap(fn ($s) => $s['icons']));
        foreach ($icons as $icon) {
            $path = public_path($icon['src']);
            $this->assertFileExists($path);
            [$w, $h] = getimagesize($path);
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
        }
        $this->assertTrue(collect($manifest['icons'])->contains('purpose', 'maskable'));

        $this->assertFileExists(public_path('admin-sw.js'));
        $this->assertFileExists(public_path('admin-offline.html'));
        $this->assertFileExists(public_path('img/pwa/apple-touch-icon.png'));
    }
}
