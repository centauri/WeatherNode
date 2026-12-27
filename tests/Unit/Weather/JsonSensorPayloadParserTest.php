<?php

declare(strict_types=1);

namespace Tests\Unit\Weather;

use App\Services\Weather\Supplemental\JsonSensorPayloadParser;
use Tests\TestCase;

class JsonSensorPayloadParserTest extends TestCase
{
    private JsonSensorPayloadParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new JsonSensorPayloadParser;
    }

    public function test_flat_metric_payload(): void
    {
        $fields = $this->parser->parse([
            'units' => 'metric',
            'outTemp' => 18.4,
            'outHumidity' => 62,
            'extraTemp1' => 21.0,
            'extraHumid1' => 55,
        ]);

        $this->assertSame(18.4, $fields['temperature']);
        $this->assertSame(62, $fields['humidity']);
        $this->assertSame(21.0, $fields['temp_1']);
        $this->assertSame(55, $fields['humidity_1']);
    }

    public function test_us_units_are_converted(): void
    {
        $fields = $this->parser->parse([
            'units' => 'us',
            'outTemp' => 64.4,
            'barometer' => 29.92,
            'windSpeed' => 10,
            'dailyRain' => 0.1,
        ]);

        $this->assertEqualsWithDelta(18.0, $fields['temperature'], 0.1);
        $this->assertEqualsWithDelta(1013.2, $fields['pressure_rel'], 0.5);
        $this->assertEqualsWithDelta(16.1, $fields['wind_speed'], 0.2);
        $this->assertEqualsWithDelta(2.54, $fields['rain_daily'], 0.01);
    }

    public function test_wunderground_style_keys_are_read_as_us_units_without_a_units_field(): void
    {
        $fields = $this->parser->parse([
            'tempf' => 68,
            'baromin' => 29.92,
            'windspeedmph' => 10,
            'dailyrainin' => 0.1,
            'humidity' => 55,
        ]);

        $this->assertEqualsWithDelta(20.0, $fields['temperature'], 0.01);
        $this->assertEqualsWithDelta(1013.2, $fields['pressure_rel'], 0.5);
        $this->assertEqualsWithDelta(16.1, $fields['wind_speed'], 0.2);
        $this->assertEqualsWithDelta(2.54, $fields['rain_daily'], 0.01);
        $this->assertSame(55, $fields['humidity']);
    }

    public function test_a_field_unit_still_wins_over_a_us_key_name(): void
    {
        $fields = $this->parser->parse([
            'tempf' => ['value' => 20, 'unit' => 'c'],
        ]);

        $this->assertSame(20.0, $fields['temperature']);
    }

    public function test_nested_payload_is_flattened(): void
    {
        $fields = $this->parser->parse([
            'units' => 'metric',
            'sensors' => [
                'greenhouse' => ['temp' => 21.4, 'humidity' => 58],
            ],
        ]);

        $this->assertArrayHasKey('sensors.greenhouse.temp', $fields);
        $this->assertSame(21.4, $fields['sensors.greenhouse.temp']);
        $this->assertSame(21.4, $fields['temperature']);
    }

    public function test_value_unit_objects(): void
    {
        $fields = $this->parser->parse([
            'outTemp' => ['value' => 68.0, 'unit' => 'F'],
        ]);

        $this->assertEqualsWithDelta(20.0, $fields['temperature'], 0.1);
    }
}
