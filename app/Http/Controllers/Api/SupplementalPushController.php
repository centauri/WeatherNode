<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Weather\Supplemental\JsonSensorPayloadParser;
use App\Services\Weather\Supplemental\SupplementalFeedStore;
use App\Support\SupplementalFeeds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives JSON sensor payloads for Additional Sensor Feeds.
 *
 * Stages readings in cache; they are merged into the next primary
 * WeatherReading write. Does not create rows on its own.
 */
class SupplementalPushController extends Controller
{
    public function receive(
        Request $request,
        string $token,
        JsonSensorPayloadParser $parser,
        SupplementalFeedStore $store,
    ) {
        $token = trim($token);
        if ($token === '') {
            return response('Missing token', 403);
        }

        $feed = $this->matchingFeed($token);
        if ($feed === null) {
            Log::warning('Supplemental JSON push: invalid token', ['ip' => $request->ip()]);

            return response('Invalid token', 403);
        }

        $payload = $request->all();
        if ($payload === []) {
            $json = $request->json()->all();
            $payload = is_array($json) ? $json : [];
        }

        if ($payload === []) {
            return response('Empty payload', 400);
        }

        try {
            $fields = $parser->parse($payload);
        } catch (\Throwable $e) {
            $store->recordError((string) $feed['id'], 'Parse failed: '.$e->getMessage());
            Log::error('Supplemental JSON push: parse failed', [
                'feed' => $feed['id'],
                'error' => $e->getMessage(),
            ]);

            return response('Parse error', 400);
        }

        if ($fields === []) {
            $store->recordError((string) $feed['id'], 'No numeric sensor fields in payload');

            return response('No sensor fields', 400);
        }

        $store->put((string) $feed['id'], $fields, $parser->measuredAt($payload));

        return response('OK', 200);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function matchingFeed(string $token): ?array
    {
        foreach (SupplementalFeeds::enabled() as $feed) {
            if (($feed['type'] ?? '') !== SupplementalFeeds::TYPE_JSON_PUSH) {
                continue;
            }
            $expected = trim((string) ($feed['config']['token'] ?? ''));
            if ($expected !== '' && hash_equals($expected, $token)) {
                return $feed;
            }
        }

        return null;
    }
}
