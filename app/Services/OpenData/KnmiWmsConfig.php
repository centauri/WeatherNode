<?php

declare(strict_types=1);

namespace App\Services\OpenData;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

final class KnmiWmsConfig
{
    public const SETTING_KEY = 'opendata.knmi.wms_api_key';

    public const ANONYMOUS_HOST = 'anonymous.api.dataplatform.knmi.nl';

    public const AUTHENTICATED_HOST = 'api.dataplatform.knmi.nl';

    public const ANONYMOUS_BASE_URL = 'https://anonymous.api.dataplatform.knmi.nl/wms/adaguc-server';

    public const AUTHENTICATED_BASE_URL = 'https://api.dataplatform.knmi.nl/wms/adaguc-server';

    public static function apiKey(): ?string
    {
        $raw = Setting::getValue(self::SETTING_KEY, '');
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    public static function hasApiKey(): bool
    {
        return self::apiKey() !== null;
    }

    public static function baseUrl(): string
    {
        return self::hasApiKey()
            ? self::AUTHENTICATED_BASE_URL
            : self::ANONYMOUS_BASE_URL;
    }

    /**
     * KNMI Data Platform expects the WMS API key directly in the Authorization
     * header (without a "Bearer " prefix), and only for the authenticated host.
     *
     * @return array<string, string>
     */
    public static function headersForUrl(string $url): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host !== self::AUTHENTICATED_HOST) {
            return [];
        }

        $apiKey = self::apiKey();

        return $apiKey !== null ? ['Authorization' => $apiKey] : [];
    }

    public static function saveApiKey(?string $apiKey): void
    {
        $trimmed = is_string($apiKey) ? trim($apiKey) : '';

        if ($trimmed === '') {
            Setting::where('key', self::SETTING_KEY)->delete();
            Setting::forgetCached(self::SETTING_KEY);
        } else {
            Setting::setValue(self::SETTING_KEY, $trimmed, 'encrypted', 'opendata');
        }

        self::forgetCaches();
    }

    public static function forgetCaches(): void
    {
        Cache::forget('knmi_nowcast_metadata');
        Cache::forget('knmi_nowcast_capabilities_v2');
        Cache::forget('radar_future_frames_knmi');
        Cache::forget('knmi_wms_capabilities');
        Cache::forget('future_image_backoff_'.self::ANONYMOUS_HOST);
        Cache::forget('future_image_backoff_'.self::AUTHENTICATED_HOST);
        Cache::forget('future_image_rate_'.self::ANONYMOUS_HOST);
    }
}
