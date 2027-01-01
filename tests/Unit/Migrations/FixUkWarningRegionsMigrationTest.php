<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use App\Models\Setting;
use App\Services\Alerts\AlertServiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Issue #205. */
class FixUkWarningRegionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const KENT = ['51.28', '1.08'];
    private const LONDON = ['51.4779', '-0.0015'];
    private const SOUTHAMPTON = ['50.90', '-1.40'];
    private const EXETER = ['50.72', '-3.53'];
    private const PENZANCE = ['50.12', '-5.54'];
    private const BRISTOL = ['51.45', '-2.59'];
    private const WESTON_SUPER_MARE = ['51.35', '-2.98'];
    private const SWINDON = ['51.56', '-1.78'];
    private const CARDIFF = ['51.48', '-3.18'];
    private const NEWPORT = ['51.58', '-2.99'];
    private const CHEPSTOW = ['51.64', '-2.675'];
    private const SWANSEA = ['51.62', '-3.94'];
    private const UITGEEST = ['52.53', '4.71'];

    private function migrate(): void
    {
        (require database_path('migrations/2027_01_01_120000_fix_uk_warning_regions.php'))->up();
    }

    /** @return array<string, array{string, array{string, string}, string}> */
    public static function savedRegions(): array
    {
        return [
            'Grampian' => ['gc', ['57.15', '-2.09'], 'gr'],
            'Hampshire' => ['hm', self::SOUTHAMPTON, 'se'],
            'Kent, Surrey & Sussex' => ['ke', self::KENT, 'se'],
            'London' => ['ln', self::LONDON, 'se'],
            'Orkney & Shetland' => ['or', ['58.98', '-2.96'], 'os'],
            'Strathclyde' => ['sh', ['55.86', '-4.25'], 'st'],
            'Central, Tayside & Fife' => ['ss', ['56.46', '-2.97'], 'ta'],
            'saved in capitals' => ['KE', self::KENT, 'se'],

            'workaround in Kent' => ['se', self::KENT, 'se'],
            'workaround in Southampton' => ['se', self::SOUTHAMPTON, 'se'],
            'default in London' => ['se', self::LONDON, 'se'],
            'South West England in Exeter' => ['se', self::EXETER, 'sw'],
            'South West England in Penzance' => ['se', self::PENZANCE, 'sw'],
            'South West England in Bristol' => ['se', self::BRISTOL, 'sw'],
            'South West England in Weston-super-Mare' => ['se', self::WESTON_SUPER_MARE, 'sw'],
            'South West England in Swindon' => ['se', self::SWINDON, 'sw'],
            'default in Cardiff' => ['se', self::CARDIFF, 'se'],
            'default outside the UK' => ['se', self::UITGEEST, 'se'],

            'South Wales in Cardiff' => ['sw', self::CARDIFF, 'wl'],
            'South Wales in Newport' => ['sw', self::NEWPORT, 'wl'],
            'South Wales in Chepstow' => ['sw', self::CHEPSTOW, 'wl'],
            'South Wales in Swansea' => ['sw', self::SWANSEA, 'wl'],
            'workaround in Exeter' => ['sw', self::EXETER, 'sw'],
            'workaround in Bristol' => ['sw', self::BRISTOL, 'sw'],
            'workaround in Weston-super-Mare' => ['sw', self::WESTON_SUPER_MARE, 'sw'],

            'a code that was right' => ['nw', ['53.48', '-2.24'], 'nw'],
            'no region' => ['', self::EXETER, ''],
        ];
    }

    /** @param array{string, string} $station */
    #[DataProvider('savedRegions')]
    public function test_it_moves_a_saved_region_to_the_right_one(string $saved, array $station, string $expected): void
    {
        Setting::setValue('alerts.uk_region', $saved, 'string', 'alerts');
        Setting::setValue('station.latitude', $station[0], 'float', 'station');
        Setting::setValue('station.longitude', $station[1], 'float', 'station');

        $this->migrate();
        $this->assertSame($expected, $this->savedRegion());

        // A second run must not move it again.
        $this->migrate();
        $this->assertSame($expected, $this->savedRegion());
    }

    public function test_it_keeps_the_unclear_codes_without_a_station_location(): void
    {
        foreach (['se', 'sw'] as $code) {
            Setting::setValue('alerts.uk_region', $code, 'string', 'alerts');
            Setting::setValue('station.latitude', '', 'float', 'station');
            DB::table('settings')->where('key', 'station.longitude')->delete();

            $this->migrate();

            $this->assertSame($code, $this->savedRegion());
        }
    }

    public function test_it_adds_nothing_to_a_new_install(): void
    {
        DB::table('settings')->where('key', 'alerts.uk_region')->delete();

        $this->migrate();

        $this->assertFalse(DB::table('settings')->where('key', 'alerts.uk_region')->exists());
    }

    /** Every outcome must be a region the admin can see in the list. */
    public function test_every_new_region_is_in_the_list(): void
    {
        $regions = AlertServiceFactory::getSources()['uk']['regions'];

        foreach (self::savedRegions() as [, , $expected]) {
            if ($expected !== '') {
                $this->assertArrayHasKey($expected, $regions);
            }
        }
    }

    private function savedRegion(): string
    {
        return (string) DB::table('settings')->where('key', 'alerts.uk_region')->value('value');
    }
}
