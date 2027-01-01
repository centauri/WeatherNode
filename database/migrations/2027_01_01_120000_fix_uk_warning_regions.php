<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The list of Met Office regions had codes the feed does not know, and two
 * codes with the name of another region (#205). Move a saved choice to the
 * region the admin meant.
 */
return new class extends Migration
{
    private const KEY = 'alerts.uk_region';

    /** Codes that always gave a 404, and the region they were named after. */
    private const RENAMED = [
        'gc' => 'gr', // Grampian
        'hm' => 'se', // Hampshire & Isle of Wight
        'ke' => 'se', // Kent, Surrey & Sussex
        'ln' => 'se', // London
        'or' => 'os', // Orkney & Shetland
        'sh' => 'st', // Strathclyde
        'ss' => 'ta', // Central, Tayside & Fife
    ];

    public function up(): void
    {
        $saved = strtolower(trim((string) DB::table('settings')->where('key', self::KEY)->value('value')));

        $region = self::RENAMED[$saved] ?? match ($saved) {
            // Was called "South Wales".
            'sw' => $this->stationIsInSouthWales() ? 'wl' : 'sw',
            // Was called "South West England", but it is also the default, and
            // the choice that worked for people in the South East.
            'se' => $this->stationIsInSouthWestEngland() ? 'sw' : 'se',
            default => $saved,
        };

        if ($region === $saved) {
            return;
        }

        DB::table('settings')->where('key', self::KEY)->update([
            'value' => $region,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The old codes do not work, so there is nothing to go back to.
    }

    private function stationIsInSouthWales(): bool
    {
        [$latitude, $longitude] = $this->station();

        if ($latitude === null || $latitude > 52.6 || $longitude < -5.5) {
            return false;
        }

        // West of Cardiff Bay the Bristol Channel is the border, and from
        // there to Chepstow the Severn is.
        return ($latitude >= 51.37 && $longitude <= -3.0)
            || ($latitude >= 51.53 && $longitude <= -2.67);
    }

    private function stationIsInSouthWestEngland(): bool
    {
        [$latitude, $longitude] = $this->station();

        return $latitude !== null
            && $latitude >= 49.8 && $latitude <= 52.08
            && $longitude >= -6.5 && $longitude <= -1.75
            && ! $this->stationIsInSouthWales();
    }

    /** @return array{float, float}|array{null, null} */
    private function station(): array
    {
        $saved = DB::table('settings')
            ->whereIn('key', ['station.latitude', 'station.longitude'])
            ->pluck('value', 'key');

        $latitude = $saved['station.latitude'] ?? null;
        $longitude = $saved['station.longitude'] ?? null;

        return is_numeric($latitude) && is_numeric($longitude)
            ? [(float) $latitude, (float) $longitude]
            : [null, null];
    }
};
