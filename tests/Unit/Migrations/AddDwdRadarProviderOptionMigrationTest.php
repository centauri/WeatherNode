<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AddDwdRadarProviderOptionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_03_020000_add_dwd_radar_provider_option.php');
    }

    public function test_it_appends_dwd_option_once_to_provider_and_widget_provider(): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => 'radar.provider'],
            [
                'value' => 'rainviewer',
                'type' => 'select',
                'group' => 'radar',
                'description' => 'Radar provider',
                'options' => 'knmi:KNMI,buienradar:Buienradar,rainviewer:RainViewer',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        DB::table('settings')->updateOrInsert(
            ['key' => 'radar.widget_provider'],
            [
                'value' => '',
                'type' => 'select',
                'group' => 'radar',
                'description' => 'Widget radar provider',
                'options' => ':Use main provider,knmi:KNMI,buienradar:Buienradar,rainviewer:RainViewer',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $providerOptions = (string) DB::table('settings')->where('key', 'radar.provider')->value('options');
        $widgetOptions = (string) DB::table('settings')->where('key', 'radar.widget_provider')->value('options');

        $this->assertSame(1, substr_count($providerOptions, 'dwd:DWD'));
        $this->assertSame(1, substr_count($widgetOptions, 'dwd:DWD'));

        $migration->down();

        $this->assertSame(
            'knmi:KNMI,buienradar:Buienradar,rainviewer:RainViewer',
            DB::table('settings')->where('key', 'radar.provider')->value('options')
        );
        $this->assertSame(
            ':Use main provider,knmi:KNMI,buienradar:Buienradar,rainviewer:RainViewer',
            DB::table('settings')->where('key', 'radar.widget_provider')->value('options')
        );
    }
}
