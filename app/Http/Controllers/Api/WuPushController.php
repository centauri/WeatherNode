<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Weather\Normalization\WeatherReadingWriter;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Services\Weather\WuPushParser;
use App\Support\SupplementalFeeds;
use App\Support\WuPush;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receives uploads in the Weather Underground format.
 *
 * Answers the way Wunderground does: "success" when it worked. WeeWX stops
 * retrying when a reply starts with ERROR, so a wrong key does not keep
 * hammering the site.
 *
 * When WU Push is not the primary live source, matching Additional Sensor
 * Feeds of type wu_push stage the reading instead of creating a row.
 */
class WuPushController extends Controller
{
    public function receive(
        Request $request,
        WuPushParser $parser,
        WeatherReadingWriter $writer,
        SupplementalFeedStore $store,
    ) {
        $password = trim((string) $request->input('PASSWORD', ''));

        if (! WuPush::active()) {
            return $this->receiveAsSupplemental($request, $parser, $store, $password);
        }

        $key = WuPush::stationKey();
        if ($key === '') {
            return $this->reply('ERROR: no station key in WeatherNode yet, save the Live Data Source page first', 503);
        }

        if ($password === '' || ! hash_equals($key, $password)) {
            Log::warning('Wunderground upload: wrong station key', ['ip' => $request->ip()]);

            return $this->reply('ERROR: wrong station key', 401);
        }

        WuPush::markReceived();

        $data = $parser->parse($request->all());
        if (! isset($data['temperature'])) {
            return $this->reply('invalid data: no tempf', 400);
        }

        // Rapidfire sends every few seconds: answer them all, store one a minute.
        if (! Cache::add(WuPush::SAVE_LOCK, true, WuPush::MIN_SECONDS_BETWEEN_SAVES)) {
            return $this->reply('success');
        }

        try {
            $writer->store($data);
        } catch (\Exception $e) {
            Cache::forget(WuPush::SAVE_LOCK);
            Log::error('Wunderground upload: could not store the reading', ['error' => $e->getMessage()]);

            return $this->reply('ERROR: could not store the reading', 500);
        }

        return $this->reply('success');
    }

    private function receiveAsSupplemental(
        Request $request,
        WuPushParser $parser,
        SupplementalFeedStore $store,
        string $password,
    ) {
        $feed = $this->matchingSupplementalFeed($password);
        if ($feed === null) {
            return $this->reply('ERROR: Wunderground upload is not the live data source in WeatherNode', 403);
        }

        $fields = SupplementalFeeds::sensorFields($parser->parse($request->all()));
        if ($fields === []) {
            $store->recordError((string) $feed['id'], 'The upload had no sensor values.');

            return $this->reply('invalid data', 400);
        }

        $store->put((string) $feed['id'], $fields);

        return $this->reply('success');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function matchingSupplementalFeed(string $password): ?array
    {
        if ($password === '') {
            return null;
        }

        foreach (SupplementalFeeds::enabled() as $feed) {
            if (($feed['type'] ?? '') !== SupplementalFeeds::TYPE_WU_PUSH) {
                continue;
            }
            $expected = trim((string) ($feed['config']['station_key'] ?? ''));
            if ($expected !== '' && hash_equals($expected, $password)) {
                return $feed;
            }
        }

        return null;
    }

    private function reply(string $text, int $status = 200)
    {
        return response($text . "\n", $status)->header('Content-Type', 'text/plain');
    }
}
