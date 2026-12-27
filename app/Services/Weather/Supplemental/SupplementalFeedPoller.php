<?php

declare(strict_types=1);

namespace App\Services\Weather\Supplemental;

use App\Services\Weather\EcowittCloudParser;
use App\Services\Weather\EcowittService;
use App\Services\Weather\LocalFiles\LocalFileSourceService;
use App\Services\Weather\Sources\AmbientWeatherAdapter;
use App\Services\Weather\Sources\NetatmoAdapter;
use App\Services\Weather\Sources\WeatherFlowAdapter;
use App\Services\Weather\Sources\WeatherLinkAdapter;
use App\Services\Weather\Sources\WeatherLinkLiveLocalAdapter;
use App\Services\Weather\Sources\WeatherLinkV1Adapter;
use App\Services\Weather\Sources\WundergroundAdapter;
use App\Support\SupplementalFeeds;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pulls enabled Additional Sensor Feeds that are not push-only and stages them.
 */
final class SupplementalFeedPoller
{
    public function __construct(
        private readonly SupplementalFeedStore $store,
        private readonly LocalFileSourceService $localFiles,
        private readonly JsonSensorPayloadParser $jsonParser,
    ) {}

    /**
     * @return array{polled: int, failed: int}
     */
    public function pollAll(): array
    {
        $polled = 0;
        $failed = 0;

        foreach (SupplementalFeeds::enabled() as $feed) {
            $type = (string) ($feed['type'] ?? '');
            if (in_array($type, [
                SupplementalFeeds::TYPE_JSON_PUSH,
                SupplementalFeeds::TYPE_WU_PUSH,
                SupplementalFeeds::TYPE_ECOWITT_PUSH,
            ], true)) {
                continue;
            }

            try {
                if ($this->fetchAndStage($feed) === []) {
                    $this->store->recordError((string) $feed['id'], 'The feed returned no data.');
                    $failed++;

                    continue;
                }
                $polled++;
            } catch (\Throwable $e) {
                $this->store->recordError((string) $feed['id'], $e->getMessage());
                Log::warning('Supplemental feed poll failed', [
                    'feed' => $feed['id'] ?? null,
                    'type' => $type,
                    'error' => $e->getMessage(),
                ]);
                $failed++;
            }
        }

        return ['polled' => $polled, 'failed' => $failed];
    }

    /**
     * Fetch one feed and stage it with the time it was measured, so values the
     * source no longer updates go stale. Returns the staged fields.
     *
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public function fetchAndStage(array $feed): array
    {
        $data = $this->fetchFeed($feed) ?? [];
        $measuredAt = MeasuredAt::parse($data['recorded_at'] ?? null);
        unset($data['recorded_at'], $data['__from_db'], $data['__reading']);

        if ($data !== []) {
            $this->store->put((string) $feed['id'], $data, $measuredAt);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>|null
     */
    private function fetchFeed(array $feed): ?array
    {
        $type = (string) ($feed['type'] ?? '');
        $config = is_array($feed['config'] ?? null) ? $feed['config'] : [];

        return match ($type) {
            SupplementalFeeds::TYPE_LOCAL_FILE => $this->fetchLocalFile($config),
            SupplementalFeeds::TYPE_JSON_PULL => $this->fetchJsonPull($config),
            'netatmo' => app(NetatmoAdapter::class)->fetch(),
            'AWapi' => app(AmbientWeatherAdapter::class)->fetch(),
            'wf' => app(WeatherFlowAdapter::class)->fetch(),
            'wu' => app(WundergroundAdapter::class)->fetch(),
            'DWL' => app(WeatherLinkV1Adapter::class)->fetch(),
            'DWL_v2api' => app(WeatherLinkAdapter::class)->fetch(),
            'wll_local' => app(WeatherLinkLiveLocalAdapter::class)->fetch(),
            'ecowittAPI' => $this->fetchEcowittCloud(),
            default => throw new \InvalidArgumentException("Unsupported supplemental feed type: {$type}"),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function fetchLocalFile(array $config): ?array
    {
        $format = (string) ($config['format'] ?? 'weewx');
        if (! in_array($format, SupplementalFeeds::LOCAL_FILE_FORMATS, true)) {
            throw new \InvalidArgumentException("Unsupported local file format: {$format}");
        }

        $fetchMode = (string) ($config['fetch_mode'] ?? 'file');
        $filePath = (string) ($config['file_path'] ?? '');
        $apiUrl = (string) ($config['api_url'] ?? '');

        return $this->localFiles->fetchFromConfig($format, $fetchMode, $filePath, $apiUrl);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function fetchJsonPull(array $config): ?array
    {
        $url = trim((string) ($config['url'] ?? ''));
        if ($url === '' || ! $this->isSafeUrl($url)) {
            throw new \InvalidArgumentException('A valid http(s) URL is required for JSON pull feeds.');
        }

        $response = Http::timeout(10)->acceptJson()->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$response->status().' from JSON pull URL');
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            $decoded = json_decode($response->body(), true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (! is_array($payload)) {
            throw new \RuntimeException('JSON pull URL did not return a JSON object');
        }

        $fields = $this->jsonParser->parse($payload);
        if ($fields === []) {
            return null;
        }

        // Without a time in the JSON, the file date from the web server still
        // shows when the file was last written.
        $fields['recorded_at'] = $this->jsonParser->measuredAt($payload)
            ?? MeasuredAt::parse($response->header('Last-Modified'));

        return $fields;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchEcowittCloud(): ?array
    {
        $data = app(EcowittService::class)->fetchRealTimeData();
        if ($data === null) {
            return null;
        }

        // Cloud responses are grouped; saveReading's parser path is heavy. Prefer
        // the cloud parser so fields match WeatherNode columns.
        return app(EcowittCloudParser::class)->parse($data);
    }

    private function isSafeUrl(string $url): bool
    {
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $host = strtolower((string) $parts['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        // Allow private LAN hosts for home setups (same idea as WLL local).
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ipLong = ip2long($host);
            if ($ipLong === false) {
                return false;
            }
            $isPrivate = (
                ($ipLong >= ip2long('10.0.0.0') && $ipLong <= ip2long('10.255.255.255'))
                || ($ipLong >= ip2long('172.16.0.0') && $ipLong <= ip2long('172.31.255.255'))
                || ($ipLong >= ip2long('192.168.0.0') && $ipLong <= ip2long('192.168.255.255'))
            );

            return $isPrivate;
        }

        return (bool) preg_match('/^[a-z0-9.-]+$/i', $host);
    }
}
