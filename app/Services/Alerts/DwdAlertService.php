<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\Setting;
use App\Services\UserAgentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Deutscher Wetterdienst (DWD) Weather Warnings Service
 *
 * Uses DWD's open WarnWetter warnings feed (no API key required):
 * https://www.dwd.de/DWD/warnungen/warnapp/json/warnings.json
 */
class DwdAlertService implements AlertServiceInterface
{
    public const FEED_URL = 'https://www.dwd.de/DWD/warnungen/warnapp/json/warnings.json';

    public const INFO_URL = 'https://www.dwd.de/DE/wetter/warnungen_gemeinden/warnWetter_node.html';

    public const FEED_CACHE_KEY = 'dwd_warnings_feed';

    private const CACHE_MAX_AGE_SECONDS = 900; // 15 minutes

    /**
     * German federal states keyed by DWD `stateShort` code.
     *
     * @var array<string, string>
     */
    public const STATES = [
        'BW' => 'Baden-Württemberg',
        'BY' => 'Bayern',
        'BE' => 'Berlin',
        'BB' => 'Brandenburg',
        'HB' => 'Bremen',
        'HH' => 'Hamburg',
        'HE' => 'Hessen',
        'MV' => 'Mecklenburg-Vorpommern',
        'NS' => 'Niedersachsen',
        'NRW' => 'Nordrhein-Westfalen',
        'RP' => 'Rheinland-Pfalz',
        'SL' => 'Saarland',
        'SN' => 'Sachsen',
        'SA' => 'Sachsen-Anhalt',
        'SH' => 'Schleswig-Holstein',
        'TH' => 'Thüringen',
    ];

    /**
     * DWD integer warning `type` codes mapped to WeatherNode warning_type slugs.
     *
     * @var array<int, string>
     */
    private const WARNING_TYPES = [
        0 => 'thunderstorm',
        1 => 'wind',
        2 => 'rain',
        3 => 'snow-ice',
        4 => 'fog',
        5 => 'low-temperature',
        6 => 'snow-ice',
        7 => 'rain-flood',
        8 => 'high-temperature',
        9 => 'high-temperature',
        10 => 'coastal-event',
        11 => 'marine-hazard',
    ];

    /**
     * Severity colors aligned with MeteoalarmService and dashboard alert cards.
     *
     * @var array<int, string>
     */
    private const SEVERITY_COLORS = [
        0 => 'transparent',
        1 => 'transparent',
        2 => '#FBEA55', // Yellow - Wetterwarnung
        3 => '#F19E39', // Orange - Markantes Wetter
        4 => '#BB2739', // Red - Unwetter / Extremes Unwetter
    ];

    /**
     * @var array<int, string>
     */
    private const SEVERITY_NAMES = [
        0 => 'Unknown',
        1 => 'Minor',
        2 => 'Moderate',
        3 => 'Severe',
        4 => 'Extreme',
    ];

    private string $state;

    private string $region;

    public function __construct(?string $state = null, ?string $region = null)
    {
        $configuredState = $state ?? (string) Setting::getValue('alerts.dwd_state', 'BY');
        $configuredRegion = $region ?? (string) Setting::getValue('alerts.dwd_region', '');

        $this->state = strtoupper(trim($configuredState));
        $this->region = trim($configuredRegion);
    }

    /**
     * Fetch and filter DWD weather warnings for the configured state/region.
     *
     * Returns null when the upstream feed cannot be fetched or parsed so admin
     * health checks distinguish upstream failures from "no active warnings".
     */
    public function fetchAlerts(): ?array
    {
        $payload = $this->fetchFeedPayload();
        if ($payload === null) {
            return null;
        }

        return $this->extractAlerts($payload);
    }

    /**
     * Get active alerts with severity >= 2 (official weather warnings and above).
     */
    public function getActiveAlerts(): array
    {
        $alerts = $this->fetchAlerts();
        if (! is_array($alerts)) {
            return [];
        }

        return array_values(array_filter(
            $alerts,
            static fn (array $alert): bool => ($alert['severity'] ?? 0) >= 2
        ));
    }

    /**
     * Get the highest severity active alert.
     */
    public function getHighestSeverityAlert(): ?array
    {
        $alerts = $this->getActiveAlerts();
        if ($alerts === []) {
            return null;
        }

        usort($alerts, static fn (array $a, array $b): int => ($b['severity'] ?? 0) <=> ($a['severity'] ?? 0));

        return $alerts[0];
    }

    /**
     * Check if there are any active warnings.
     */
    public function hasActiveWarnings(): bool
    {
        return $this->getActiveAlerts() !== [];
    }

    /**
     * Return a clean display label for the currently configured DWD region.
     */
    public static function configuredRegionLabel(): string
    {
        $region = trim((string) Setting::getValue('alerts.dwd_region', ''));
        if ($region !== '') {
            return $region;
        }

        $state = strtoupper(trim((string) Setting::getValue('alerts.dwd_state', '')));

        return self::STATES[$state] ?? $state;
    }

    /**
     * Strip the DWD JSONP wrapper (`warnWetter.loadWarnings({...});`) and decode.
     *
     * @return array<string, mixed>|null
     */
    public static function decodeJsonpPayload(string $body): ?array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^warnWetter\.loadWarnings\s*\((.*)\)\s*;?$/s', $trimmed, $matches)) {
            $trimmed = trim($matches[1]);
        }

        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded) || ! isset($decoded['warnings']) || ! is_array($decoded['warnings'])) {
            return null;
        }

        return $decoded;
    }

    /**
     * Fetch and cache the decoded DWD warnings feed.
     *
     * Failed or malformed responses are never cached so transient errors recover immediately.
     *
     * @return array<string, mixed>|null
     */
    private function fetchFeedPayload(): ?array
    {
        $cached = Cache::get(self::FEED_CACHE_KEY);
        if (is_array($cached) && isset($cached['warnings']) && is_array($cached['warnings'])) {
            return $cached;
        }

        try {
            $http = Http::timeout(15);
            if (! app()->environment('production') && env('HTTP_SKIP_TLS_VERIFY')) {
                $http = $http->withoutVerifying();
            }

            $response = $http
                ->withHeaders([
                    'User-Agent' => UserAgentService::forExternalApi(),
                ])
                ->get(self::FEED_URL);

            if (! $response->successful()) {
                Log::warning('DWD warnings feed request failed', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $decoded = self::decodeJsonpPayload($response->body());
            if ($decoded === null) {
                Log::warning('DWD warnings feed returned unparseable payload');

                return null;
            }

            Cache::put(self::FEED_CACHE_KEY, $decoded, self::CACHE_MAX_AGE_SECONDS);

            return $decoded;
        } catch (\Throwable $e) {
            Log::warning('DWD warnings feed exception', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Filter, normalize, and deduplicate warnings from the decoded DWD payload.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function extractAlerts(array $payload): array
    {
        $warningsByCell = $payload['warnings'] ?? [];
        if (! is_array($warningsByCell)) {
            return [];
        }

        $nowTimestamp = Carbon::now('UTC')->timestamp;
        $isExactCellFilter = $this->region !== '' && preg_match('/^\d{9}$/', $this->region) === 1;
        $grouped = [];

        foreach ($warningsByCell as $warnCellId => $cellWarnings) {
            if (! is_array($cellWarnings)) {
                continue;
            }

            $cellIdStr = (string) $warnCellId;

            if ($isExactCellFilter && $cellIdStr !== $this->region) {
                continue;
            }

            foreach ($cellWarnings as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                if (! $isExactCellFilter && ! $this->matchesConfiguredFilter($cellIdStr, $raw)) {
                    continue;
                }

                $endMs = is_numeric($raw['end'] ?? null) ? (int) $raw['end'] : 0;
                if ($endMs > 0 && ($endMs / 1000) < $nowTimestamp) {
                    continue;
                }

                $severity = $this->mapLevel((int) ($raw['level'] ?? 0));
                $warningType = $this->mapWarningType(
                    is_numeric($raw['type'] ?? null) ? (int) $raw['type'] : null,
                    (string) ($raw['event'] ?? '')
                );
                $event = trim((string) ($raw['event'] ?? ''));
                $headline = trim((string) ($raw['headline'] ?? ''));
                $description = trim((string) ($raw['description'] ?? ''));
                $instruction = trim((string) ($raw['instruction'] ?? ''));
                $regionName = trim((string) ($raw['regionName'] ?? ''));
                $startIso = $this->formatMillis($raw['start'] ?? null);
                $endIso = $this->formatMillis($raw['end'] ?? null);

                // Deduplicate identical warnings across multiple WarnCells in the same state,
                // keeping alerts with materially different descriptions or instructions separate.
                $dedupeKey = implode('|', [
                    $warningType,
                    mb_strtolower($event),
                    mb_strtolower($headline),
                    mb_strtolower(preg_replace('/\s+/', ' ', $description) ?? $description),
                    mb_strtolower(preg_replace('/\s+/', ' ', $instruction) ?? $instruction),
                    (string) $severity,
                ]);

                if (! isset($grouped[$dedupeKey])) {
                    $grouped[$dedupeKey] = [
                        'id' => 'dwd-'.$cellIdStr.'-'.substr(md5($dedupeKey.'|'.($startIso ?? '')), 0, 10),
                        'title' => $headline !== '' ? $headline : ($event !== '' ? $event : 'DWD Weather Warning'),
                        'event' => $event !== '' ? $event : 'Weather Warning',
                        'description' => $description !== '' ? $description : ($headline !== '' ? $headline : $event),
                        'instruction' => $instruction,
                        'link' => self::INFO_URL,
                        'severity' => $severity,
                        'severity_name' => self::SEVERITY_NAMES[$severity] ?? 'Unknown',
                        'severity_color' => self::SEVERITY_COLORS[$severity] ?? 'transparent',
                        'effective' => $startIso,
                        'expires' => $endIso,
                        'warning_type' => $warningType,
                        'warning_type_label' => __(ucfirst(str_replace('-', ' ', $warningType))),
                        'region' => $regionName !== '' ? $regionName : self::configuredRegionLabel(),
                        'source' => 'dwd',
                        'source_label' => 'DWD',
                        '_regions' => $regionName !== '' ? [$regionName] : [],
                    ];
                } else {
                    if ($regionName !== '' && ! in_array($regionName, $grouped[$dedupeKey]['_regions'], true)) {
                        $grouped[$dedupeKey]['_regions'][] = $regionName;
                    }
                    // Extend expiration window if another matching cell runs later.
                    if ($endIso !== null && ($grouped[$dedupeKey]['expires'] === null || $endIso > $grouped[$dedupeKey]['expires'])) {
                        $grouped[$dedupeKey]['expires'] = $endIso;
                    }
                }
            }
        }

        $alerts = [];
        foreach ($grouped as $item) {
            $regions = $item['_regions'];
            unset($item['_regions']);

            if (count($regions) > 3) {
                $item['areas'] = implode(', ', array_slice($regions, 0, 3)).' (+'.(count($regions) - 3).')';
            } else {
                $item['areas'] = implode(', ', $regions);
            }

            if ($item['areas'] !== '') {
                $item['region'] = $item['areas'];
            }

            $alerts[] = $item;
        }

        usort($alerts, static fn (array $a, array $b): int => ($b['severity'] ?? 0) <=> ($a['severity'] ?? 0));

        return $alerts;
    }

    /**
     * Check whether a warning matches the configured state and optional region filter.
     *
     * @param  array<string, mixed>  $warning
     */
    private function matchesConfiguredFilter(string $warnCellId, array $warning): bool
    {
        if ($this->region !== '') {
            $regionName = (string) ($warning['regionName'] ?? '');
            if ($regionName === '' || mb_stripos($regionName, $this->region) === false) {
                return false;
            }
        }

        if ($this->state === '' || $this->state === 'ALL') {
            return true;
        }

        $stateShort = strtoupper(trim((string) ($warning['stateShort'] ?? '')));
        if ($stateShort === $this->state) {
            return true;
        }

        $stateName = trim((string) ($warning['state'] ?? ''));
        $expectedStateName = self::STATES[$this->state] ?? null;
        if ($expectedStateName !== null && $stateName !== '' && strcasecmp($stateName, $expectedStateName) === 0) {
            return true;
        }

        // DWD sometimes tags Berlin cells (WarnCell prefix 111) with stateShort "BB".
        if ($this->state === 'BE' && str_starts_with($warnCellId, '111')) {
            return true;
        }

        return false;
    }

    private function mapLevel(int $dwdLevel): int
    {
        return match (true) {
            $dwdLevel >= 4 => 4,
            $dwdLevel === 3 => 3,
            $dwdLevel === 2 => 2,
            $dwdLevel === 1 => 1,
            default => 0,
        };
    }

    private function mapWarningType(?int $dwdType, string $event): string
    {
        if ($dwdType !== null && isset(self::WARNING_TYPES[$dwdType])) {
            return self::WARNING_TYPES[$dwdType];
        }

        $lower = mb_strtolower($event);
        if (str_contains($lower, 'gewitter') || str_contains($lower, 'thunderstorm')) {
            return 'thunderstorm';
        }
        if (str_contains($lower, 'sturm') || str_contains($lower, 'wind') || str_contains($lower, 'böen') || str_contains($lower, 'orkan')) {
            return 'wind';
        }
        if (str_contains($lower, 'starkregen') || str_contains($lower, 'dauerregen') || str_contains($lower, 'regen')) {
            return 'rain';
        }
        if (str_contains($lower, 'schnee') || str_contains($lower, 'glätte') || str_contains($lower, 'glatteis') || str_contains($lower, 'eis')) {
            return 'snow-ice';
        }
        if (str_contains($lower, 'frost')) {
            return 'low-temperature';
        }
        if (str_contains($lower, 'nebel')) {
            return 'fog';
        }
        if (str_contains($lower, 'hitze')) {
            return 'high-temperature';
        }
        if (str_contains($lower, 'tauwetter') || str_contains($lower, 'hochwasser')) {
            return 'rain-flood';
        }

        return 'general';
    }

    private function formatMillis(mixed $millis): ?string
    {
        if (! is_numeric($millis)) {
            return null;
        }

        $seconds = (int) floor(((float) $millis) / 1000);
        if ($seconds <= 0) {
            return null;
        }

        return Carbon::createFromTimestampUTC($seconds)->toIso8601String();
    }
}
