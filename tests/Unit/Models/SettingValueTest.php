<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Issue #120. A setting saved in the admin could keep reading back the old
 * value for an hour when the file cache could not be deleted.
 */
class SettingValueTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $running = new ReflectionProperty(app(), 'isRunningInConsole');
        $running->setValue(app(), null);
        parent::tearDown();
    }

    public function test_a_cached_copy_cannot_hide_the_saved_value(): void
    {
        Setting::setValue('station.name', 'Saved', 'string', 'station');
        Cache::put('setting.station.name', new Setting([
            'key' => 'station.name',
            'value' => 'Stale',
            'type' => 'string',
        ]), 3600);

        $this->assertSame('Saved', Setting::getValue('station.name'));
    }

    public function test_a_cached_copy_cannot_hide_the_saved_coordinates(): void
    {
        Setting::setValue('station.latitude', '52.51', 'float', 'station');
        Cache::put('setting.station.latitude', new Setting([
            'key' => 'station.latitude',
            'value' => '0',
            'type' => 'float',
        ]), 3600);

        $this->assertSame(52.51, Setting::latitude());
    }

    public function test_a_request_reuses_the_row_until_it_is_saved_again(): void
    {
        Setting::setValue('station.name', 'Alpha', 'string', 'station');
        $this->pretendHttp();

        $this->assertSame('Alpha', Setting::getValue('station.name'));

        Setting::where('key', 'station.name')->update(['value' => 'Beta']);
        $this->assertSame('Alpha', Setting::getValue('station.name'));

        Setting::setValue('station.name', 'Gamma', 'string', 'station');
        $this->assertSame('Gamma', Setting::getValue('station.name'));

        $this->pretendHttp();
        $this->assertSame('Gamma', Setting::getValue('station.name'));
    }

    private function pretendHttp(): void
    {
        $running = new ReflectionProperty(app(), 'isRunningInConsole');
        $running->setValue(app(), false);
        app()->instance('request', Request::create('/'));
    }
}
