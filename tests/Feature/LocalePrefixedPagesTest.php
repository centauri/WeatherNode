<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pages also exist with a locale in the URL (/de-de/forecast). The locale used
 * to be handed to controllers as their first argument, and route name checks
 * only knew the names without the locale.
 */
class LocalePrefixedPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('metar.primary_icao', 'EHAM', 'string', 'metar');
        Setting::setValue('metar.enabled', false, 'boolean', 'metar');
    }

    public function test_aviation_opens_the_primary_airport(): void
    {
        $this->get('/en-us/aviation')->assertOk()->assertViewHas('activeIcao', 'EHAM');
    }

    public function test_aviation_opens_the_airport_from_the_url(): void
    {
        $this->get('/en-us/aviation/egll')->assertOk()->assertViewHas('activeIcao', 'EGLL');
    }

    public function test_history_opens_the_day_from_the_url(): void
    {
        $expected = $this->get('/history/2026-07-01')->assertOk()->viewData('date');

        $this->assertEquals($expected, $this->get('/en-us/history/2026-07-01')->assertOk()->viewData('date'));
    }

    public function test_the_locale_still_sets_the_language(): void
    {
        $this->get('/nl-nl/aviation')->assertOk();

        $this->assertSame('nl-nl', app()->getLocale());
    }

    /** @return array<string, array{string, string}> */
    public static function airTabs(): array
    {
        return [
            'air quality' => ['air-quality', 'airquality'],
            'noise' => ['noise', 'noise'],
            'pollen' => ['pollen', 'pollen'],
        ];
    }

    #[DataProvider('airTabs')]
    public function test_air_pages_open_their_own_tab(string $path, string $tab): void
    {
        $this->get("/{$path}")->assertOk()->assertViewHas('activeTab', $tab);
        $this->get("/en-us/{$path}")->assertOk()->assertViewHas('activeTab', $tab);
    }

    /** @return array<string, array{string, string}> */
    public static function menuItems(): array
    {
        return [
            'home' => ['/en-us', 'home'],
            'forecast' => ['/en-us/forecast', 'forecast'],
            'history day' => ['/en-us/history/2026-07-01', 'history'],
            'pollen' => ['/en-us/pollen', 'airquality'],
            'aviation' => ['/en-us/aviation', 'aviation'],
            'without locale' => ['/forecast', 'forecast'],
        ];
    }

    #[DataProvider('menuItems')]
    public function test_the_menu_highlights_the_current_page(string $path, string $route): void
    {
        $html = (string) $this->get($path)->assertOk()->getContent();
        $nav = substr($html, (int) strpos($html, 'id="site-nav"'));
        $nav = substr($nav, 0, (int) strpos($nav, '</nav>'));

        preg_match_all('/<a href="([^"]+)" class="[^"]*bg-ui-accent-strong/', $nav, $active);

        $this->assertSame([route($route)], $active[1]);
    }
}
