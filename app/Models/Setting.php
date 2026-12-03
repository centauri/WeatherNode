<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use WeakMap;

class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'value',
        'type',
        'group',
        'description',
        'options',
    ];

    /**
     * Rows already loaded for the request that is rendering the page.
     *
     * Keyed by the request so the map dies with it. A static array would
     * survive in a php-fpm worker and serve the previous request's values.
     *
     * @var WeakMap<Request, array<string, self|null>>|null
     */
    private static ?WeakMap $resolved = null;

    /**
     * Get a setting value by key
     */
    public static function getValue(string $key, mixed $default = null): mixed
    {
        $setting = static::findFresh($key);

        if (! $setting) {
            return $default;
        }

        $value = $setting->getCastedValue();

        // An encrypted row reads back as null when it is empty or cannot be
        // decrypted, which happens when APP_KEY changes. Callers that asked for
        // a default want that default, not a null they were not expecting: it
        // used to reach typed string properties and throw.
        if ($value === null && $default !== null) {
            return $default;
        }

        return $value;
    }

    /**
     * Set a setting value
     */
    public static function setValue(string $key, mixed $value, string $type = 'string', string $group = 'general'): void
    {
        $stringValue = match ($type) {
            'boolean' => $value ? '1' : '0',
            'json' => json_encode($value),
            'encrypted' => Crypt::encryptString($value),
            default => (string) $value,
        };

        static::updateOrCreate(
            ['key' => $key],
            ['value' => $stringValue, 'type' => $type, 'group' => $group]
        );

        static::forgetCached($key);
    }

    /**
     * Drop a cached value after a write that did not go through setValue(),
     * such as a firstOrCreate.
     *
     * Reads no longer use this cache. The forget stays so an entry written by
     * an older version, which php-fpm may not be allowed to delete, does not
     * sit in the file cache until the hour is up.
     */
    public static function forgetCached(string $key): void
    {
        static::dropMemo($key);
        Cache::forget("setting.{$key}");
    }

    /**
     * The row, not the file cache.
     *
     * This used to remember the row for an hour and forget it on write. In
     * Docker that forget fails when root wrote the cache file and the web
     * server is www-data: the failure is silent, and the admin keeps the old
     * value until the hour is up. The saved row is the value.
     */
    private static function findFresh(string $key): ?self
    {
        $request = static::memoRequest();
        if ($request === null) {
            return static::find($key);
        }

        self::$resolved ??= new WeakMap;
        $bag = self::$resolved[$request] ?? [];
        if (! array_key_exists($key, $bag)) {
            $bag[$key] = static::find($key);
            self::$resolved[$request] = $bag;
        }

        return $bag[$key];
    }

    private static function memoRequest(): ?Request
    {
        if (app()->runningInConsole() || ! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }

    private static function dropMemo(string $key): void
    {
        if (self::$resolved === null) {
            return;
        }

        $entries = [];
        foreach (self::$resolved as $request => $bag) {
            $entries[] = [$request, $bag];
        }

        foreach ($entries as [$request, $bag]) {
            unset($bag[$key]);
            self::$resolved[$request] = $bag;
        }
    }

    /**
     * Get all settings by group
     */
    public static function getByGroup(string $group): array
    {
        return static::where('group', $group)
            ->get()
            ->mapWithKeys(fn ($setting) => [$setting->key => $setting->getCastedValue()])
            ->toArray();
    }

    /**
     * Get casted value based on type
     */
    public function getCastedValue(): mixed
    {
        return match ($this->type) {
            'integer' => (int) $this->value,
            'boolean' => $this->value === '1' || $this->value === 'true',
            'json' => $this->decodeJsonSafely($this->value),
            'encrypted' => $this->value ? $this->decryptSafely($this->value) : null,
            'float' => (float) $this->value,
            default => $this->value,
        };
    }

    /**
     * Safely decode JSON, returning empty array if decoding fails
     */
    private function decodeJsonSafely(string $value): array
    {
        if (empty($value) || $value === '[]') {
            return [];
        }

        $decoded = json_decode($value, true);

        // If decoding failed or didn't return an array, return empty array
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            \Log::warning('Failed to decode JSON setting value', [
                'key' => $this->key,
                'value' => $value,
                'error' => json_last_error_msg(),
            ]);

            return [];
        }

        return $decoded;
    }

    /**
     * Safely decrypt a value, returning null if decryption fails
     */
    private function decryptSafely(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Exception $e) {
            // If decryption fails (e.g., corrupted data or wrong APP_KEY), return null
            // This prevents the entire page from crashing
            \Log::warning('Failed to decrypt setting value', [
                'key' => $this->key,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Get options as array (for select fields)
     */
    public function getOptionsArray(): array
    {
        if (empty($this->options)) {
            return [];
        }

        $result = [];
        $pairs = explode(',', $this->options);
        foreach ($pairs as $pair) {
            $parts = explode(':', $pair, 2);
            if (count($parts) === 2) {
                $result[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $result;
    }

    /**
     * Helper methods for common settings
     */
    public static function stationName(): string
    {
        return static::getValue('station.name', 'WeatherNode');
    }

    /**
     * Where the station sits when nobody has said yet.
     *
     * Greenwich, because it reads as the origin of the coordinate system rather
     * than as a place somebody chose, and because it is on land: every card
     * still renders while the owner is working through setup. Null Island would
     * hand marine APIs plausible ocean data and land APIs nothing, which looks
     * like a broken install rather than an unconfigured one.
     */
    public const DEFAULT_LATITUDE = 51.4779;

    public const DEFAULT_LONGITUDE = -0.0015;

    public static function stationLocation(): string
    {
        return (string) static::getValue('station.location', '');
    }

    public static function latitude(): float
    {
        return static::coordinate('station.latitude', self::DEFAULT_LATITUDE);
    }

    public static function longitude(): float
    {
        return static::coordinate('station.longitude', self::DEFAULT_LONGITUDE);
    }

    /**
     * A float row holding '' casts to 0.0 long before getValue() could fall
     * back, so an admin who cleared the field moved the station to the Gulf of
     * Guinea without being told. Read the stored text instead of the cast.
     */
    private static function coordinate(string $key, float $default): float
    {
        $setting = static::findFresh($key);

        $raw = trim((string) ($setting->value ?? ''));

        return $raw === '' ? $default : (float) $raw;
    }

    /**
     * Where marine data is fetched for: waves, sea temperature and the tide
     * sources that look up a grid cell rather than a named station.
     *
     * Falls back to the station. These APIs only cover ocean cells, so an
     * inland station gets nothing back, and moving the station coordinates is
     * not an option because every other reading uses them.
     */
    public static function marineLatitude(): float
    {
        $value = trim((string) (static::getValue('marine.latitude', '') ?? ''));

        return $value !== '' ? (float) $value : static::latitude();
    }

    public static function marineLongitude(): float
    {
        $value = trim((string) (static::getValue('marine.longitude', '') ?? ''));

        return $value !== '' ? (float) $value : static::longitude();
    }

    /**
     * A blank timezone is not survivable: new DateTimeZone('') throws, and the
     * dashboard builds its date label from this with no guard.
     */
    public static function timezone(): string
    {
        $value = trim((string) (static::getValue('station.timezone', '') ?? ''));

        if ($value === '') {
            return (string) config('app.timezone', 'UTC');
        }

        return $value;
    }

    public static function defaultUnit(): string
    {
        return static::getValue('display.unit_system', 'metric');
    }

    public static function defaultLanguage(): string
    {
        return static::getValue('display.language', 'auto');
    }

    public static function defaultTheme(): string
    {
        return static::getValue('display.theme', 'dark');
    }

    /**
     * Check if station coordinates are within Netherlands bounds
     */
    public static function isStationInNetherlands(): bool
    {
        $lat = static::latitude();
        $lon = static::longitude();

        // Netherlands approximate bounds
        // Latitude: ~50.75° to ~53.7° (south to north)
        // Longitude: ~3.2° to ~7.2° (west to east)
        return $lat >= 50.75 && $lat <= 53.7 && $lon >= 3.2 && $lon <= 7.2;
    }

    /**
     * Check if station is in a specific region (extensible for other providers)
     */
    public static function isStationInRegion(string $providerKey): bool
    {
        return match ($providerKey) {
            'knmi' => static::isStationInNetherlands(),
            // Add other regions as providers are implemented
            default => false,
        };
    }
}
