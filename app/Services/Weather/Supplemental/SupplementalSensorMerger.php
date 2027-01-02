<?php

declare(strict_types=1);

namespace App\Services\Weather\Supplemental;

use App\Support\SupplementalFeeds;
use Carbon\CarbonInterface;

/**
 * Merges fresh Additional Sensor Feed snapshots into a primary reading array
 * before it is stored. Never overwrites a non-null primary value.
 */
final class SupplementalSensorMerger
{
    public function __construct(
        private readonly SupplementalFeedStore $store,
    ) {}

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function merge(array $reading): array
    {
        foreach (SupplementalFeeds::enabled() as $feed) {
            $reading = $this->mergeFeed($reading, $feed);
        }

        return $reading;
    }

    /**
     * @param  array<string, mixed>  $reading
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    private function mergeFeed(array $reading, array $feed): array
    {
        $feedId = (string) ($feed['id'] ?? '');
        if ($feedId === '') {
            return $reading;
        }

        $snapshot = $this->store->get($feedId);
        if ($snapshot === null) {
            return $reading;
        }

        // Fresh now, and measured around the same time as the reading: a station
        // that sends yesterday's data late must not get today's feed values.
        $staleMinutes = max(1, (int) ($feed['stale_minutes'] ?? 15));
        $recordedAt = ($reading['recorded_at'] ?? null) instanceof CarbonInterface ? $reading['recorded_at'] : now();
        foreach ([now(), $recordedAt] as $moment) {
            if ((int) round(abs($moment->diffInMinutes($snapshot['received_at']))) >= $staleMinutes) {
                return $reading;
            }
        }

        $fields = $snapshot['fields'];
        $supplemental = is_array($reading['extra_sensors'] ?? null) ? $reading['extra_sensors'] : [];
        $supplementalList = is_array($supplemental['supplemental'] ?? null) ? $supplemental['supplemental'] : [];

        $channelSources = is_array($supplemental['supplemental_channels'] ?? null) ? $supplemental['supplemental_channels'] : [];

        // Distance, time and count describe the same strikes, so they all come
        // from one sensor: the primary's own, or that of the first feed.
        $hasLightning = false;
        foreach ($reading as $column => $value) {
            $hasLightning = $hasLightning || ($value !== null && str_starts_with((string) $column, 'lightning_'));
        }

        foreach ($feed['mappings'] ?? [] as $mapping) {
            if (! is_array($mapping) || ! ($mapping['enabled'] ?? true)) {
                continue;
            }

            $sourceField = (string) ($mapping['source_field'] ?? '');
            if ($sourceField === '' || ! array_key_exists($sourceField, $fields)) {
                // Also accept the normalized alias used when discovering.
                $alt = $this->alternateKeys($sourceField, $fields);
                if ($alt === null) {
                    continue;
                }
                $value = $fields[$alt];
            } else {
                $value = $fields[$sourceField];
            }

            if ($value === null) {
                continue;
            }

            $destination = (string) ($mapping['destination'] ?? SupplementalFeeds::DESTINATION_MORE);
            $target = $mapping['target'] ?? null;
            $label = trim((string) ($mapping['label'] ?? '')) ?: $sourceField;
            $kind = (string) ($mapping['kind'] ?? 'number');
            $unit = (string) ($mapping['unit'] ?? '');

            if ($destination === SupplementalFeeds::DESTINATION_PRIMARY_FILL) {
                $column = is_string($target) && $target !== '' ? $target : $sourceField;
                if (! isset(SupplementalFeeds::PRIMARY_FILLABLE[$column])) {
                    continue;
                }
                if (str_starts_with($column, 'lightning_')) {
                    if ($hasLightning) {
                        continue;
                    }
                    $value = match (true) {
                        $column === 'lightning_time' => MeasuredAt::parse($value),
                        is_float($value) => (int) round($value),
                        default => $value,
                    };
                }
                if ($this->isFilled($reading, $column) || ! SupplementalFeeds::accepts($column, $value)) {
                    continue;
                }
                $reading[$column] = $value;
                if ($column === 'temperature_indoor' && ! $this->isFilled($reading, 'indoor_temperature')) {
                    $reading['indoor_temperature'] = $value;
                }
                if ($column === 'humidity_indoor' && ! $this->isFilled($reading, 'indoor_humidity')) {
                    $reading['indoor_humidity'] = $value;
                }

                continue;
            }

            if ($destination === SupplementalFeeds::DESTINATION_CHANNEL) {
                $column = is_string($target) ? $target : '';
                if ($column === '' || ! $this->isChannelColumn($column)) {
                    continue;
                }
                if ($this->isFilled($reading, $column) || ! SupplementalFeeds::accepts($column, $value)) {
                    continue;
                }
                $reading[$column] = $value;
                $channelSources[$column] = ['feed' => $feedId, 'field' => $sourceField];

                continue;
            }

            // more_sensors: labeled entry in extra_sensors.supplemental
            $id = $feedId.':'.$sourceField;
            $entry = [
                'id' => $id,
                'label' => $label,
                'value' => $value,
                'unit' => $unit,
                'kind' => $kind,
            ];

            $replaced = false;
            foreach ($supplementalList as $index => $existing) {
                if (is_array($existing) && ($existing['id'] ?? '') === $id) {
                    $supplementalList[$index] = $entry;
                    $replaced = true;
                    break;
                }
            }
            if (! $replaced) {
                $supplementalList[] = $entry;
            }
        }

        if ($supplementalList !== []) {
            $supplemental['supplemental'] = array_values($supplementalList);
        }
        if ($channelSources !== []) {
            $supplemental['supplemental_channels'] = $channelSources;
        }
        if ($supplemental !== []) {
            $reading['extra_sensors'] = $supplemental;
        }

        return $reading;
    }

    /**
     * @param  array<string, mixed>  $reading
     */
    private function isFilled(array $reading, string $column): bool
    {
        return array_key_exists($column, $reading) && $reading[$column] !== null;
    }

    private function isChannelColumn(string $column): bool
    {
        foreach (SupplementalFeeds::CHANNEL_FAMILIES as $meta) {
            $prefix = $meta['prefix'];
            if (str_starts_with($column, $prefix) && preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $column, $m)) {
                $channel = (int) $m[1];

                return $channel >= 1 && $channel <= $meta['max'];
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function alternateKeys(string $sourceField, array $fields): ?string
    {
        if (array_key_exists($sourceField, $fields)) {
            return $sourceField;
        }

        $lower = strtolower($sourceField);
        foreach ($fields as $key => $_) {
            if (strtolower((string) $key) === $lower) {
                return (string) $key;
            }
        }

        return null;
    }
}
