<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use App\Support\PublicAppearance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppearanceSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_and_invalid_stored_values_are_safe(): void
    {
        $this->assertSame(['palette' => 'weathernode', 'mode' => 'dark', 'layout' => 'standard'], PublicAppearance::settings());
        Setting::setValue('appearance.palette', ['unexpected'], 'json', 'appearance');
        Setting::setValue('appearance.color_mode', 'invalid', 'string', 'appearance');
        $this->assertSame(['palette' => 'weathernode', 'mode' => 'dark', 'layout' => 'standard'], PublicAppearance::settings());
    }

    public function test_admin_can_save_every_palette_and_mode_independently_of_effects(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Setting::setValue('display.theme', 'light');
        foreach (array_keys(PublicAppearance::PALETTES) as $palette) {
            foreach (PublicAppearance::MODES as $mode) {
                $this->post(route('admin.settings.appearance.update'), [
                    'appearance_theme' => 'flat',
                    'appearance_palette' => $palette,
                    'appearance_color_mode' => $mode,
                ])->assertRedirect(route('admin.settings.appearance'))->assertSessionHasNoErrors();
                $this->assertSame(['palette' => $palette, 'mode' => $mode, 'layout' => 'standard'], PublicAppearance::settings());
                $this->assertSame('flat', Setting::getValue('appearance.theme'));
                $this->assertSame('light', Setting::getValue('display.theme'));
            }
        }
    }

    public function test_legacy_fx_only_update_preserves_colours(): void
    {
        Setting::setValue('appearance.palette', 'forest');
        Setting::setValue('appearance.color_mode', 'system');
        Setting::setValue('appearance.layout', 'compact');
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.settings.appearance.update'), ['appearance_theme' => 'fx'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['palette' => 'forest', 'mode' => 'system', 'layout' => 'compact'], PublicAppearance::settings());
    }

    public function test_station_layout_default_accepts_standard_and_compact_only(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (PublicAppearance::STATION_LAYOUTS as $layout) {
            $this->post(route('admin.settings.appearance.update'), ['appearance_theme' => 'fx', 'appearance_layout' => $layout])
                ->assertRedirect(route('admin.settings.appearance'))->assertSessionHasNoErrors();
            $this->assertSame($layout, PublicAppearance::settings()['layout']);
        }
        // Dashboard hides the header and menus, so it is a per-device choice, never the station default.
        $this->post(route('admin.settings.appearance.update'), ['appearance_theme' => 'fx', 'appearance_layout' => 'dashboard'])
            ->assertSessionHasErrors(['appearance_layout']);
        $this->assertSame('compact', PublicAppearance::settings()['layout']);
        Setting::setValue('appearance.layout', 'dashboard');
        $this->assertSame('standard', PublicAppearance::settings()['layout']);
    }

    public function test_invalid_input_does_not_partially_save(): void
    {
        Setting::setValue('appearance.theme', 'flat');
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post(route('admin.settings.appearance.update'), [
                'appearance_theme' => 'fx',
                'appearance_palette' => '<script>alert(1)</script>',
                'appearance_color_mode' => 'invalid',
            ])->assertSessionHasErrors(['appearance_palette', 'appearance_color_mode']);
        $this->assertSame('flat', Setting::getValue('appearance.theme'));
    }

    public function test_non_admin_cannot_change_appearance(): void
    {
        $payload = ['appearance_theme' => 'flat', 'appearance_palette' => 'forest', 'appearance_color_mode' => 'light'];
        $this->postJson(route('admin.settings.appearance.update'), $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->post(route('admin.settings.appearance.update'), $payload)->assertRedirect(route('dashboard'));
        $this->assertSame('fx', Setting::getValue('appearance.theme', 'fx'));
        $this->assertSame('weathernode', PublicAppearance::settings()['palette']);
    }

    public function test_admin_form_shows_saved_preferences_without_public_bootstrap(): void
    {
        Setting::setValue('appearance.palette', 'ocean');
        Setting::setValue('appearance.color_mode', 'system');
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.settings.appearance'))->assertOk()
            ->assertSee('appearance_palette')->assertSee('Ocean')->assertSee('appearance_color_mode')
            ->assertSee('appearance_layout')
            ->assertDontSee('js/public-theme.js', false);
    }

    public function test_guest_pages_render_owner_settings_and_mode_controls(): void
    {
        Setting::setValue('appearance.palette', 'ocean');
        Setting::setValue('appearance.color_mode', 'light');
        foreach (['/', '/forecast', '/login'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-public-theme="ocean"', false)
                ->assertSee('data-color-mode="light"', false)
                ->assertSee('data-public-theme-select', false)
                ->assertSee('src="/js/public-theme.js?', false)
                ->assertDontSee('http://localhost/js/public-theme.js', false);
        }
        $this->get('/missing-theme-test')->assertNotFound()
            ->assertSee('data-public-theme="ocean"', false)
            ->assertSee('data-color-mode="light"', false);
    }

    public function test_public_shells_render_the_station_layout_and_only_the_dashboard_supports_kiosk(): void
    {
        Setting::setValue('appearance.layout', 'compact');
        $this->get('/')->assertOk()
            ->assertSee('data-default-layout="compact"', false)
            ->assertSee('data-layout="compact"', false)
            ->assertSee('data-layout-dashboard', false)
            ->assertSee('data-public-layout-select', false);
        $this->get('/forecast')->assertOk()
            ->assertSee('data-default-layout="compact"', false)
            ->assertSee('data-layout="compact"', false)
            ->assertDontSee('data-layout-dashboard', false)
            ->assertSee('data-public-layout-select', false);
        // Login, embed and error pages keep their own layout and never persist a visitor choice.
        $this->get('/login')->assertOk()
            ->assertDontSee('data-default-layout', false)
            ->assertDontSee('data-public-layout-select', false);
        $this->get('/missing-theme-test')->assertNotFound()
            ->assertDontSee('data-default-layout', false);
    }

    public function test_admin_can_save_a_dashboard_layout_and_publish_it_for_visitors(): void
    {
        $this->assertTrue(PublicAppearance::visitorsMayArrangeDashboard());
        $this->assertFalse(PublicAppearance::dashboardPublished());
        $this->assertNull(PublicAppearance::storedDashboardLayout());

        $admin = User::factory()->create(['is_admin' => true]);
        $payload = [
            'cols' => 8,
            'items' => [
                'current' => ['x' => 2, 'y' => 1, 'w' => 2, 'h' => 6, 'auto' => false],
            ],
            'hidden' => ['pollen'],
        ];
        $this->postJson(route('admin.settings.dashboard-layout.update'), $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->postJson(route('admin.settings.dashboard-layout.update'), $payload)
            ->assertForbidden();
        $this->assertNull(PublicAppearance::storedDashboardLayout());

        $this->actingAs($admin)->postJson(route('admin.settings.dashboard-layout.update'), $payload)
            ->assertOk()
            ->assertJson(['ok' => true]);
        $this->assertSame($payload, PublicAppearance::storedDashboardLayout());

        $this->actingAs($admin)->postJson(route('admin.settings.dashboard-layout.update'), [
            'cols' => 8,
            'items' => ['current' => ['x' => 7, 'y' => 0, 'w' => 2, 'h' => 6, 'auto' => true]],
            'hidden' => [],
        ])->assertJsonValidationErrors(['items']);
        $this->assertSame($payload, PublicAppearance::storedDashboardLayout());
        $this->assertTrue(PublicAppearance::dashboardPublished());

        auth()->logout();
        $this->get('/')->assertOk()
            ->assertSee('id="kiosk-station-layout"', false)
            ->assertSee('"arrange":true', false)
            ->assertSee('"hidden":["pollen"]', false)
            ->assertSee('"current":{"x":2,"y":1,"w":2,"h":6,"auto":false}', false)
            ->assertDontSee('data-kiosk-station-save', false);
        $this->get('/forecast')->assertOk()->assertDontSee('kiosk-station-layout', false);

        $this->actingAs($admin)->post(route('admin.settings.appearance.update'), [
            'appearance_theme' => 'fx',
            'appearance_dashboard_published' => '1',
            'appearance_dashboard_visitor_arrange' => '0',
        ])->assertRedirect(route('admin.settings.appearance'))->assertSessionHasNoErrors();
        $this->assertTrue(PublicAppearance::dashboardPublished());
        $this->assertFalse(PublicAppearance::visitorsMayArrangeDashboard());

        auth()->logout();
        $this->get('/')->assertOk()
            ->assertSee('"arrange":false', false)
            ->assertSee('"hidden":["pollen"]', false)
            ->assertSee('"current":{"x":2,"y":1,"w":2,"h":6,"auto":false}', false);
        $this->actingAs($admin)->get('/')->assertOk()->assertSee('data-kiosk-station-save', false);
        $this->actingAs($admin)->get(route('admin.settings.appearance'))->assertOk()
            ->assertSee('name="appearance_dashboard_published"', false)
            ->assertSee('name="appearance_dashboard_visitor_arrange"', false)
            ->assertSee('Tiles saved', false)
            ->assertSee('Columns', false);

        $this->actingAs($admin)->post(route('admin.settings.appearance.update'), ['appearance_theme' => 'fx'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(PublicAppearance::dashboardPublished());
        $this->assertFalse(PublicAppearance::visitorsMayArrangeDashboard());
    }
}
