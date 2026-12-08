<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Turns a venue and town into map coordinates, for a screening's map pin.
 *
 * Uses OpenStreetMap's Nominatim, which needs no key. Its rules: identify the
 * application, at most one request a second, cache the answers, no
 * search-as-you-type. So this runs only when someone presses "Find on map",
 * from the server (never the browser), and remembers each answer for a month.
 * Only the place typed into the form is sent: a venue name and a town.
 */
class PlaceSearch
{
    private const ENDPOINT = 'https://nominatim.openstreetmap.org/search';

    private const CACHE_DAYS = 30;

    /**
     * @return array<int, array{label: string, latitude: string, longitude: string}>
     */
    public function find(string $query, int $limit = 5): array
    {
        $query = trim(preg_replace('/\s+/', ' ', $query));

        if ($query === '') {
            return [];
        }

        return Cache::remember('place_search:'.md5(mb_strtolower($query)), now()->addDays(self::CACHE_DAYS), function () use ($query, $limit) {
            $response = Http::withHeaders([
                'User-Agent' => config('app.name', 'Laravel').' schedule editor ('.config('app.url').')',
                'Accept-Language' => 'en',
            ])->timeout(20)->get(self::ENDPOINT, [
                'q' => $query,
                'format' => 'jsonv2',
                'limit' => $limit,
            ]);

            if ($response->failed()) {
                throw new RuntimeException('The map search did not answer ('.$response->status().'). Try again in a moment, or click the map to place the pin.');
            }

            return array_values(array_map(fn (array $r) => [
                'label' => (string) ($r['display_name'] ?? ''),
                'latitude' => self::coordinate($r['lat'] ?? 0),
                'longitude' => self::coordinate($r['lon'] ?? 0),
            ], array_filter($response->json() ?? [], 'is_array')));
        });
    }

    /** Seven places is about a centimetre; more is noise. */
    private static function coordinate($value): string
    {
        $text = rtrim(rtrim(number_format((float) $value, 7, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
