<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Alerts\AlertServiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #205. Codes and names as the Met Office feed gave them on 1 January
 * 2027: https://www.metoffice.gov.uk/public/data/PWSCache/WarningsRSS/Region/se
 */
class UkWarningRegionsTest extends TestCase
{
    use RefreshDatabase;

    private const FEED_REGIONS = [
        'dg' => 'Dumfries, Galloway, Lothian & Borders',
        'ee' => 'East of England',
        'em' => 'East Midlands',
        'gr' => 'Grampian',
        'he' => 'Highlands & Eilean Siar',
        'ne' => 'North East England',
        'ni' => 'Northern Ireland',
        'nw' => 'North West England',
        'os' => 'Orkney & Shetland',
        'se' => 'London & South East England',
        'st' => 'Strathclyde',
        'sw' => 'South West England',
        'ta' => 'Central, Tayside & Fife',
        'uk' => 'UK Overview',
        'wl' => 'Wales',
        'wm' => 'West Midlands',
        'yh' => 'Yorkshire & Humber',
    ];

    public function test_the_list_has_the_regions_of_the_met_office_feed(): void
    {
        $regions = AlertServiceFactory::getSources()['uk']['regions'];
        ksort($regions);

        $this->assertSame(self::FEED_REGIONS, $regions);
    }

    public function test_the_settings_page_shows_the_saved_region_by_its_real_name(): void
    {
        Setting::setValue('alerts.uk_region', 'se', 'string', 'alerts');

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('admin.settings.alerts'))
            ->assertOk()
            ->assertSee('<option value="se" selected>London &amp; South East England</option>', false);
    }
}
