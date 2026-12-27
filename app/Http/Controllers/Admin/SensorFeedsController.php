<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Weather\Supplemental\JsonSensorPayloadParser;
use App\Services\Weather\Supplemental\SupplementalFeedPoller;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Admin UI for Additional Sensor Feeds beside the primary live source.
 */
class SensorFeedsController extends Controller
{
    /** @var list<string> */
    private const TYPES = [
        SupplementalFeeds::TYPE_JSON_PUSH,
        SupplementalFeeds::TYPE_JSON_PULL,
        SupplementalFeeds::TYPE_LOCAL_FILE,
        SupplementalFeeds::TYPE_WU_PUSH,
        SupplementalFeeds::TYPE_ECOWITT_PUSH,
        'netatmo',
        'AWapi',
        'wf',
        'wu',
        'DWL',
        'DWL_v2api',
        'wll_local',
        'ecowittAPI',
    ];

    public function __construct(
        private readonly SupplementalFeedStore $store,
        private readonly SupplementalFeedPoller $poller,
        private readonly JsonSensorPayloadParser $jsonParser,
    ) {}

    public function index(): View
    {
        $feeds = [];
        foreach (SupplementalFeeds::all() as $feed) {
            $feeds[] = array_merge($feed, [
                'health' => $this->store->health($feed),
                'push_url' => $this->pushUrlFor($feed),
            ]);
        }

        return view('admin.settings.sensor-feeds', [
            'feeds' => $feeds,
            'types' => $this->typeOptions(),
            'localFileFormats' => SupplementalFeeds::LOCAL_FILE_FORMATS,
            'occupancy' => SupplementalFeeds::primaryOccupancy(),
            'channels' => SupplementalFeeds::channelOccupancy(),
            'destinations' => [
                SupplementalFeeds::DESTINATION_PRIMARY_FILL => __('Fill main station slot'),
                SupplementalFeeds::DESTINATION_CHANNEL => __('Extra channel'),
                SupplementalFeeds::DESTINATION_MORE => __('More Sensors card'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(self::TYPES)],
        ]);

        $type = $validated['type'];
        $config = $this->defaultConfigFor($type);

        $feed = SupplementalFeeds::save([
            'id' => SupplementalFeeds::makeId(),
            'name' => $validated['name'],
            'enabled' => true,
            'type' => $type,
            'config' => $config,
            'stale_minutes' => SupplementalFeeds::defaultStaleMinutes($type),
            'mappings' => [],
        ]);

        return redirect()
            ->route('admin.settings.sensor-feeds')
            ->with('success', __('Additional feed “:name” created.', ['name' => $feed['name']]))
            ->with('focus_feed', $feed['id']);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $feed = SupplementalFeeds::find($id);
        if ($feed === null) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'enabled' => ['nullable', 'boolean'],
            'stale_minutes' => ['required', 'integer', 'min:1', 'max:240'],
            'config' => ['nullable', 'array'],
            'mappings' => ['nullable', 'array'],
            'mappings.*.enabled' => ['nullable', 'boolean'],
            'mappings.*.source_field' => ['required_with:mappings', 'string', 'max:120'],
            'mappings.*.destination' => ['required_with:mappings', Rule::in([
                SupplementalFeeds::DESTINATION_PRIMARY_FILL,
                SupplementalFeeds::DESTINATION_CHANNEL,
                SupplementalFeeds::DESTINATION_MORE,
            ])],
            'mappings.*.target' => ['nullable', 'required_if:mappings.*.destination,'.SupplementalFeeds::DESTINATION_CHANNEL, 'string', 'max:60'],
            'mappings.*.label' => ['nullable', 'string', 'max:80'],
            'mappings.*.kind' => ['nullable', 'string', 'max:20'],
            'mappings.*.unit' => ['nullable', 'string', 'max:20'],
            'regenerate_token' => ['nullable', 'boolean'],
        ], [
            'mappings.*.target.required_if' => __('Pick a channel for every sensor that goes to an extra channel.'),
        ]);

        $config = is_array($feed['config'] ?? null) ? $feed['config'] : [];
        foreach ($validated['config'] ?? [] as $key => $value) {
            if (is_string($value) || is_numeric($value) || is_bool($value) || $value === null) {
                $config[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        if (($feed['type'] ?? '') === SupplementalFeeds::TYPE_JSON_PUSH && ($validated['regenerate_token'] ?? false)) {
            $config['token'] = SupplementalFeeds::makeToken();
        }
        if (($feed['type'] ?? '') === SupplementalFeeds::TYPE_WU_PUSH && empty($config['station_key'])) {
            $config['station_key'] = SupplementalFeeds::makeToken();
        }

        $mappings = [];
        foreach ($validated['mappings'] ?? [] as $mapping) {
            if (! is_array($mapping) || empty($mapping['source_field'])) {
                continue;
            }
            $mappings[] = [
                'enabled' => (bool) ($mapping['enabled'] ?? false),
                'source_field' => (string) $mapping['source_field'],
                'destination' => (string) $mapping['destination'],
                'target' => isset($mapping['target']) && $mapping['target'] !== '' ? (string) $mapping['target'] : null,
                'label' => trim((string) ($mapping['label'] ?? '')),
                'kind' => (string) ($mapping['kind'] ?? 'number'),
                'unit' => (string) ($mapping['unit'] ?? ''),
            ];
        }

        if ($validated['enabled'] ?? false) {
            $this->rejectSharedChannels($mappings, $id);
        }

        // Values from the old address or file do not belong to the new one.
        if ($config !== $feed['config'] && in_array($feed['type'], [SupplementalFeeds::TYPE_JSON_PULL, SupplementalFeeds::TYPE_LOCAL_FILE], true)) {
            $this->store->forget($id);
        }

        SupplementalFeeds::save([
            ...$feed,
            'name' => $validated['name'],
            'enabled' => (bool) ($validated['enabled'] ?? false),
            'stale_minutes' => (int) $validated['stale_minutes'],
            'config' => $config,
            'mappings' => $mappings,
        ]);

        return redirect()
            ->route('admin.settings.sensor-feeds')
            ->with('success', __('Feed settings saved.'))
            ->with('focus_feed', $id);
    }

    /**
     * A channel holds one value per reading, so a second sensor on it would
     * never show up.
     *
     * @param  list<array<string, mixed>>  $mappings
     */
    private function rejectSharedChannels(array $mappings, string $id): void
    {
        $taken = [];
        foreach (SupplementalFeeds::enabled() as $other) {
            foreach ($other['id'] === $id ? [] : $other['mappings'] as $mapping) {
                if ($mapping['enabled'] && $mapping['destination'] === SupplementalFeeds::DESTINATION_CHANNEL) {
                    $taken[$mapping['target']] = true;
                }
            }
        }

        foreach ($mappings as $index => $mapping) {
            if (! $mapping['enabled'] || $mapping['destination'] !== SupplementalFeeds::DESTINATION_CHANNEL) {
                continue;
            }
            if (isset($taken[$mapping['target']])) {
                throw ValidationException::withMessages([
                    "mappings.{$index}.target" => __('Channel :channel is used by more than one sensor. Pick another channel for :field.', [
                        'channel' => $mapping['target'],
                        'field' => $mapping['source_field'],
                    ]),
                ]);
            }
            $taken[$mapping['target']] = true;
        }
    }

    public function destroy(string $id): RedirectResponse
    {
        if (! SupplementalFeeds::delete($id)) {
            abort(404);
        }
        $this->store->forget($id);

        return redirect()
            ->route('admin.settings.sensor-feeds')
            ->with('success', __('Additional feed removed.'));
    }

    public function discover(string $id): JsonResponse
    {
        $feed = SupplementalFeeds::find($id);
        if ($feed === null) {
            return response()->json(['success' => false, 'message' => __('Feed not found.')], 404);
        }

        $type = (string) ($feed['type'] ?? '');
        $fields = [];

        try {
            if (in_array($type, [
                SupplementalFeeds::TYPE_JSON_PUSH,
                SupplementalFeeds::TYPE_WU_PUSH,
                SupplementalFeeds::TYPE_ECOWITT_PUSH,
            ], true)) {
                $snapshot = $this->store->get($id);
                if ($snapshot === null) {
                    return response()->json([
                        'success' => false,
                        'message' => __('No push data received yet. Send a reading to the feed endpoint, then try again.'),
                    ]);
                }
                $fields = $snapshot['fields'];
            } else {
                $fields = $this->poller->fetchAndStage($feed);
            }
        } catch (\Throwable $e) {
            $this->store->recordError($id, $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        if ($fields === []) {
            return response()->json([
                'success' => false,
                'message' => __('The feed returned no sensor fields.'),
            ]);
        }

        $occupancy = SupplementalFeeds::primaryOccupancy();
        $channels = SupplementalFeeds::channelOccupancy();
        $discovered = [];
        $existingBySource = [];
        foreach ($feed['mappings'] ?? [] as $mapping) {
            $existingBySource[(string) ($mapping['source_field'] ?? '')] = $mapping;
        }

        // Prefer keys the user already mapped, then original payload keys, then
        // canonical columns; skip lowercase aliases that duplicate those.
        $preferredKeys = $this->preferredDiscoverKeys($fields, array_keys($existingBySource));

        // Hand out each channel once: two sensors on one channel would lose the second.
        foreach (SupplementalFeeds::all() as $otherFeed) {
            foreach ($otherFeed['mappings'] as $mapping) {
                $channels = $this->withoutChannel($channels, $mapping['destination'], $mapping['target']);
            }
        }

        foreach ($preferredKeys as $sourceField) {
            $value = $fields[$sourceField] ?? null;
            if ($value === null || is_array($value)) {
                continue;
            }

            $suggestion = SupplementalFeeds::suggestDestination((string) $sourceField, $value, $occupancy, $channels);
            $existing = $existingBySource[(string) $sourceField] ?? null;
            if ($existing === null) {
                $channels = $this->withoutChannel($channels, $suggestion['destination'], $suggestion['target']);
            }
            $discovered[] = [
                'source_field' => (string) $sourceField,
                'value' => $value,
                'enabled' => $existing ? (bool) ($existing['enabled'] ?? true) : true,
                'destination' => $existing['destination'] ?? $suggestion['destination'],
                'target' => $existing['target'] ?? $suggestion['target'],
                'label' => $existing['label'] ?? $suggestion['label'],
                'kind' => $existing['kind'] ?? $suggestion['kind'],
                'unit' => $existing['unit'] ?? $suggestion['unit'],
                'primary_occupied' => isset(SupplementalFeeds::PRIMARY_FILLABLE[(string) $sourceField])
                    && ! ($occupancy[(string) $sourceField]['available'] ?? true),
            ];
        }

        // A sensor without a value right now (a flat battery, a null from WeeWX)
        // keeps its saved mapping, or the next save would throw it away.
        $listed = array_map(fn ($key): string => $this->canonicalDiscoverKey((string) $key), $preferredKeys);
        foreach ($existingBySource as $sourceField => $mapping) {
            $canonical = $this->canonicalDiscoverKey((string) $sourceField);
            if (in_array($canonical, $listed, true)) {
                continue;
            }
            $listed[] = $canonical;
            $discovered[] = [...$mapping, 'value' => $fields[$sourceField] ?? null, 'primary_occupied' => false];
        }

        return response()->json([
            'success' => true,
            'fields' => $discovered,
            'health' => $this->store->health($feed),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function typeOptions(): array
    {
        return [
            SupplementalFeeds::TYPE_JSON_PUSH => __('JSON push (webhook)'),
            SupplementalFeeds::TYPE_JSON_PULL => __('JSON pull (URL)'),
            SupplementalFeeds::TYPE_LOCAL_FILE => __('Local file / realtime.txt'),
            SupplementalFeeds::TYPE_WU_PUSH => __('Wunderground upload (push)'),
            SupplementalFeeds::TYPE_ECOWITT_PUSH => __('Ecowitt push'),
            'ecowittAPI' => __('Ecowitt Cloud API'),
            'netatmo' => __('Netatmo'),
            'AWapi' => __('Ambient Weather API'),
            'wf' => __('WeatherFlow'),
            'wu' => __('Weather Underground'),
            'DWL' => __('WeatherLink Cloud v1'),
            'DWL_v2api' => __('WeatherLink Cloud v2'),
            'wll_local' => __('WeatherLink Live (local)'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultConfigFor(string $type): array
    {
        return match ($type) {
            SupplementalFeeds::TYPE_JSON_PUSH => ['token' => SupplementalFeeds::makeToken()],
            SupplementalFeeds::TYPE_WU_PUSH => ['station_key' => SupplementalFeeds::makeToken()],
            SupplementalFeeds::TYPE_JSON_PULL => ['url' => ''],
            SupplementalFeeds::TYPE_LOCAL_FILE => [
                'format' => 'weewx',
                'fetch_mode' => 'file',
                'file_path' => '',
                'api_url' => '',
            ],
            // Short enough for the path field of an Ecowitt console.
            SupplementalFeeds::TYPE_ECOWITT_PUSH => ['token' => Str::random(24)],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $feed
     */
    private function pushUrlFor(array $feed): ?string
    {
        $base = rtrim(SetupController::currentSiteAddress(), '/');
        $type = (string) ($feed['type'] ?? '');

        return match ($type) {
            SupplementalFeeds::TYPE_JSON_PUSH => $base.'/api/sensors/push/'.($feed['config']['token'] ?? ''),
            SupplementalFeeds::TYPE_WU_PUSH => $base.'/api/wu/receive',
            SupplementalFeeds::TYPE_ECOWITT_PUSH => $base.'/api/ecowitt/receive/'.($feed['config']['token'] ?? ''),
            default => null,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $channels
     * @return array<string, array<string, mixed>>
     */
    private function withoutChannel(array $channels, string $destination, ?string $target): array
    {
        if ($destination !== SupplementalFeeds::DESTINATION_CHANNEL || $target === null) {
            return $channels;
        }

        foreach ($channels as $family => $meta) {
            $channels[$family]['free'] = array_values(array_filter(
                $meta['free'],
                static fn (int $channel): bool => $target !== $meta['prefix'].$channel
            ));
        }

        return $channels;
    }

    private function looksLikeColumn(string $field): bool
    {
        foreach (SupplementalFeeds::CHANNEL_FAMILIES as $meta) {
            if (str_starts_with($field, $meta['prefix'])) {
                return true;
            }
        }

        return isset(SupplementalFeeds::PRIMARY_FILLABLE[$field]);
    }

    /**
     * Pick one display key per logical sensor value from a staged snapshot.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $mappedFields
     * @return list<string>
     */
    private function preferredDiscoverKeys(array $fields, array $mappedFields): array
    {
        $groups = [];
        foreach ($fields as $key => $value) {
            if ($value === null || is_array($value)) {
                continue;
            }
            $signature = $this->canonicalDiscoverKey((string) $key);
            $groups[$signature][] = (string) $key;
        }

        $mappedLookup = array_fill_keys($mappedFields, true);
        $chosen = [];
        foreach ($groups as $keys) {
            usort($keys, function (string $a, string $b) use ($mappedLookup): int {
                $score = fn (string $k): int => ($mappedLookup[$k] ?? false ? 400 : 0)
                    + ($this->looksLikeColumn($k) ? 200 : 0)
                    + (preg_match('/[A-Z]/', $k) ? 100 : 0)
                    + (isset(SupplementalFeeds::PRIMARY_FILLABLE[$k]) ? 50 : 0)
                    - (str_contains($k, '.') ? 25 : 0);

                return $score($b) <=> $score($a) ?: strlen($a) <=> strlen($b) ?: strcmp($a, $b);
            });
            $chosen[] = $keys[0];
        }

        return $chosen;
    }

    /**
     * One discover bucket per sensor: temp_1, extratemp1 and extraTemp1 are the
     * same value. Nested keys stay apart, so greenhouse.temp and shed.temp do
     * not become one row.
     */
    private function canonicalDiscoverKey(string $field): string
    {
        return str_contains($field, '.') ? strtolower($field) : $this->jsonParser->columnFor($field);
    }
}
