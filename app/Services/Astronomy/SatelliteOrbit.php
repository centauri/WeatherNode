<?php

declare(strict_types=1);

namespace App\Services\Astronomy;

/**
 * Where a satellite in a low, nearly round orbit is, and when it passes over.
 *
 * Works from the orbital elements CelesTrak publishes. Leaves out corrections
 * of a few kilometres, which move a pass by a few seconds.
 */
final class SatelliteOrbit
{
    private const EARTH_RADIUS = 6378.137; // km

    private const FLATTENING = 1 / 298.257223563;

    private const GRAVITY = 398600.4418; // km3/s2

    /** Half of J2 times the squared radius of the earth: the pull of its bulge. */
    private const BULGE = 0.5 * 1.08262668e-3 * self::EARTH_RADIUS ** 2;

    /** A pass counts from 10 degrees up, as on NASA's Spot the Station. */
    private const MIN_ELEVATION = 10.0;

    private const MIN_DURATION = 60; // seconds

    /** The sky is dark enough when the sun is this far below the horizon. */
    private const DARK_SUN_ELEVATION = -6.0;

    private float $motion; // rad/s

    private float $axis; // km

    private float $perigeeRate; // rad/s

    private float $nodeRate; // rad/s

    private function __construct(
        public readonly float $epoch,
        private readonly float $eccentricity,
        private readonly float $inclination,
        private readonly float $node,
        private readonly float $perigee,
        private readonly float $anomaly,
        float $revolutionsPerDay,
        private readonly float $drag, // revolutions per day, per day, halved
    ) {
        $this->motion = $revolutionsPerDay * 2 * M_PI / 86400;
        $cos = cos($inclination);
        $flat = 1 - $eccentricity ** 2;

        // Published elements count the bulge in the motion. Take it out for the size of the orbit.
        $axis = (self::GRAVITY / $this->motion ** 2) ** (1 / 3);
        $this->axis = $axis * (1 - self::BULGE * (3 * $cos ** 2 - 1) / (2 * $axis ** 2 * $flat ** 1.5));

        $rate = 3 * self::BULGE * $this->motion / ($this->axis * $flat) ** 2;
        $this->perigeeRate = $rate * (5 * $cos ** 2 - 1) / 2;
        $this->nodeRate = -$rate * $cos;
    }

    /** @param  array<string, mixed>  $elements  One record of CelesTrak's JSON format. */
    public static function fromElements(array $elements): ?self
    {
        foreach (['MEAN_MOTION', 'ECCENTRICITY', 'INCLINATION', 'RA_OF_ASC_NODE', 'ARG_OF_PERICENTER', 'MEAN_ANOMALY', 'MEAN_MOTION_DOT'] as $key) {
            if (! is_numeric($elements[$key] ?? null)) {
                return null;
            }
        }

        // PHP reads an empty or relative date as now, which would make bad data look fresh.
        $epoch = $elements['EPOCH'] ?? null;
        if (! is_string($epoch) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $epoch) !== 1) {
            return null;
        }

        try {
            $epoch = new \DateTimeImmutable($epoch, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        // More than 11 orbits a day is a low orbit. Others need a different model.
        if ($elements['MEAN_MOTION'] < 11 || $elements['MEAN_MOTION'] > 17 || $elements['ECCENTRICITY'] < 0 || $elements['ECCENTRICITY'] > 0.05) {
            return null;
        }

        return new self(
            (float) $epoch->format('U.u'),
            (float) $elements['ECCENTRICITY'],
            deg2rad((float) $elements['INCLINATION']),
            deg2rad((float) $elements['RA_OF_ASC_NODE']),
            deg2rad((float) $elements['ARG_OF_PERICENTER']),
            deg2rad((float) $elements['MEAN_ANOMALY']),
            (float) $elements['MEAN_MOTION'],
            (float) $elements['MEAN_MOTION_DOT'],
        );
    }

    /** @return array{latitude: float, longitude: float, altitude: float} The point below the satellite, and its height in km. */
    public function positionAt(float $time): array
    {
        [$x, $y, $z] = $this->turnWithEarth($this->inSpace($time), $time);
        $flat = hypot($x, $y);
        $e2 = self::FLATTENING * (2 - self::FLATTENING);
        $latitude = atan2($z, $flat);
        $curve = self::EARTH_RADIUS;
        for ($i = 0; $i < 4; $i++) {
            $curve = self::EARTH_RADIUS / sqrt(1 - $e2 * sin($latitude) ** 2);
            $latitude = atan2($z + $curve * $e2 * sin($latitude), $flat);
        }

        return [
            'latitude' => rad2deg($latitude),
            'longitude' => rad2deg(atan2($y, $x)),
            'altitude' => $flat * cos($latitude) + $z * sin($latitude) - self::EARTH_RADIUS ** 2 / $curve,
        ];
    }

    /**
     * Passes that start in the given period. Of a visible pass only the part
     * you can see counts: the sky is dark and the sun still lights the satellite.
     *
     * @return list<array{start: int, duration: int, max_elevation: float, visible: bool}>
     */
    public function passes(float $latitude, float $longitude, int $from, int $until): array
    {
        $place = $this->place($latitude, $longitude);
        $passes = [];

        for ($time = $from; $time < $until; $time += 30) {
            if ($this->elevation($place, $time) < self::MIN_ELEVATION) {
                continue;
            }

            $all = [];
            $seen = [];
            for ($second = max($from, $time - 30); ; $second++) {
                $elevation = $this->elevation($place, $second);
                if ($elevation >= self::MIN_ELEVATION) {
                    $all[$second] = $elevation;
                    if ($this->canBeSeen($place, $second)) {
                        $seen[$second] = $elevation;
                    }
                } elseif ($all !== []) {
                    break;
                }
            }

            $visible = count($seen) >= self::MIN_DURATION;
            $part = $visible ? $seen : $all;
            if (count($part) >= self::MIN_DURATION) {
                $passes[] = [
                    'start' => array_key_first($part),
                    'duration' => count($part),
                    'max_elevation' => round(max($part), 1),
                    'visible' => $visible,
                ];
            }
            $time = $second;
        }

        return $passes;
    }

    /** @return array{float, float, float} km from the centre of the earth, not turning with it */
    private function inSpace(float $time): array
    {
        $seconds = $time - $this->epoch;
        $days = $seconds / 86400;
        $anomaly = $this->anomaly + $this->motion * $seconds + 2 * M_PI * $this->drag * $days ** 2;
        $perigee = $this->perigee + $this->perigeeRate * $seconds;
        $node = $this->node + $this->nodeRate * $seconds;

        // For a nearly round orbit the first two terms are within a few metres.
        $e = $this->eccentricity;
        $along = $perigee + $anomaly + 2 * $e * sin($anomaly) + 1.25 * $e ** 2 * sin(2 * $anomaly);
        $distance = $this->axis * (1 - $e ** 2) / (1 + $e * cos($along - $perigee));

        return [
            $distance * (cos($node) * cos($along) - sin($node) * sin($along) * cos($this->inclination)),
            $distance * (sin($node) * cos($along) + cos($node) * sin($along) * cos($this->inclination)),
            $distance * sin($along) * sin($this->inclination),
        ];
    }

    /**
     * @param  array{float, float, float}  $point
     * @return array{float, float, float}
     */
    private function turnWithEarth(array $point, float $time): array
    {
        $turn = deg2rad(fmod(280.46061837 + 360.98564736629 * $this->daysSince2000($time), 360));

        return [
            cos($turn) * $point[0] + sin($turn) * $point[1],
            cos($turn) * $point[1] - sin($turn) * $point[0],
            $point[2],
        ];
    }

    /** @return array{point: array{float, float, float}, up: array{float, float, float}} */
    private function place(float $latitude, float $longitude): array
    {
        $lat = deg2rad($latitude);
        $lon = deg2rad($longitude);
        $e2 = self::FLATTENING * (2 - self::FLATTENING);
        $curve = self::EARTH_RADIUS / sqrt(1 - $e2 * sin($lat) ** 2);
        $up = [cos($lat) * cos($lon), cos($lat) * sin($lon), sin($lat)];

        return ['point' => [$curve * $up[0], $curve * $up[1], $curve * (1 - $e2) * $up[2]], 'up' => $up];
    }

    /** @param  array{point: array{float, float, float}, up: array{float, float, float}}  $place */
    private function elevation(array $place, float $time): float
    {
        $point = $this->turnWithEarth($this->inSpace($time), $time);
        $line = [$point[0] - $place['point'][0], $point[1] - $place['point'][1], $point[2] - $place['point'][2]];

        return rad2deg(asin($this->dot($line, $place['up']) / sqrt($this->dot($line, $line))));
    }

    /** @param  array{point: array{float, float, float}, up: array{float, float, float}}  $place */
    private function canBeSeen(array $place, float $time): bool
    {
        $sun = $this->sun($time);
        if (rad2deg(asin($this->dot($this->turnWithEarth($sun, $time), $place['up']))) > self::DARK_SUN_ELEVATION) {
            return false;
        }

        // In the shadow when behind the earth and closer to the middle of the shadow than its edge.
        $point = $this->inSpace($time);
        $towardsSun = $this->dot($point, $sun);

        return $towardsSun > 0 || $this->dot($point, $point) - $towardsSun ** 2 > self::EARTH_RADIUS ** 2;
    }

    /** @return array{float, float, float} direction of the sun, length 1 */
    private function sun(float $time): array
    {
        $days = $this->daysSince2000($time);
        $anomaly = deg2rad(357.528 + 0.9856003 * $days);
        $longitude = deg2rad(280.460 + 0.9856474 * $days + 1.915 * sin($anomaly) + 0.020 * sin(2 * $anomaly));
        $tilt = deg2rad(23.439 - 0.0000004 * $days);

        return [cos($longitude), cos($tilt) * sin($longitude), sin($tilt) * sin($longitude)];
    }

    private function daysSince2000(float $time): float
    {
        return ($time - 946728000) / 86400;
    }

    /**
     * @param  array{float, float, float}  $a
     * @param  array{float, float, float}  $b
     */
    private function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];
    }
}
