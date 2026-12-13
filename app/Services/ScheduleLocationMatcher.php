<?php

namespace App\Services;

use App\Models\Events;
use App\Models\Films;
use App\Models\FilmSiteCheck;
use App\Models\Location;
use Illuminate\Support\Collection;

/**
 * Turns a session just added on a film site into the WIN location it would
 * be, and finds what the event already has that looks like it.
 *
 * Two levels of "already there":
 *  - the same show: same name (town, state and venue), same date, same time.
 *    Nothing to add, and nothing to compare.
 *  - a look-alike: the same town, or the same venue on the same day. Shown
 *    side by side, and only added when someone says it is a different show.
 *
 * Reads only. Creating the location is the controller's job, after asking.
 */
class ScheduleLocationMatcher
{
    /** The categories the Locations page itself offers. */
    public const CATEGORIES = ['Theatrical', 'AE Tour Stop', 'Host a Show'];

    /** The countries the Locations page itself offers. */
    public const COUNTRIES = ['Australia', 'New Zealand', 'Canada', 'USA'];

    /** The film site's kind of show, as a WIN category. */
    private const KIND_CATEGORY = [
        'theatrical' => 'Theatrical',
        'national' => 'AE Tour Stop',
        'independent' => 'Host a Show',
    ];

    private const CANADIAN_PROVINCES = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];

    public function __construct(private readonly LocationValueParser $parser) {}

    /**
     * The location a session would become, named the way the master sheet
     * names it ("Driggs ID - Tributary"), so a later sheet sync finds it.
     *
     * @param  array{location?: ?string, venue?: ?string, area_name?: ?string, region_name?: ?string, tbc?: bool, date?: ?string, start?: ?string, kind?: ?string}  $s
     * @return array{name: string, date: string, time: string, state: string, country: string, category: string}
     */
    public function proposal(array $s): array
    {
        $state = $this->stateCode($s['area_name'] ?? null);
        $town = $this->town((string) ($s['location'] ?? ''), $state);
        $tbc = (bool) ($s['tbc'] ?? false);

        return [
            'name' => $this->parser->composeName($town, $state, trim((string) ($s['venue'] ?? ''))),
            'date' => $tbc || blank($s['date'] ?? null) ? 'TBA' : (string) $s['date'],
            'time' => $tbc || blank($s['start'] ?? null) ? 'TBA' : substr((string) $s['start'], 0, 5),
            'state' => $state,
            'country' => $this->country($s['region_name'] ?? null, $state),
            'category' => self::KIND_CATEGORY[$s['kind'] ?? ''] ?? '',
        ];
    }

    /**
     * Events to choose from, enabled and newest first.
     *
     * @return array<int, array{id: int, name: string, enabled: bool}>
     */
    public function events(): array
    {
        return Events::orderByDesc('is_enabled')->orderByDesc('event_date')->orderByDesc('id')
            ->get(['id', 'event_name', 'is_enabled'])
            ->map(fn (Events $e) => ['id' => $e->id, 'name' => (string) $e->event_name, 'enabled' => (bool) $e->is_enabled])
            ->all();
    }

    /**
     * The event this session most likely belongs to, or null when nothing is
     * a clear fit and someone has to choose.
     *
     * A Film Site Check already ties a site, region and season to an event, so
     * that wins. Otherwise: an event of the tour's film for that season's
     * year, in the right half of the world.
     */
    public function suggestEvent(?string $siteUrl, string $siteLabel, ?string $regionSlug, ?string $regionName, ?string $seasonName): ?int
    {
        $host = $this->host($siteUrl);
        $season = trim((string) $seasonName);
        $region = strtolower(trim((string) $regionSlug));

        if ($host !== '') {
            foreach (FilmSiteCheck::get(['event_id', 'site_url', 'region', 'season']) as $check) {
                $regions = array_filter(array_map('trim', explode(',', strtolower((string) $check->region))));
                if ($this->host($check->site_url) === $host
                    && ($check->season === null || $season === '' || strcasecmp((string) $check->season, $season) === 0)
                    && ($regions === [] || $region === '' || in_array($region, $regions, true))) {
                    return (int) $check->event_id;
                }
            }
        }

        $site = $this->squash($siteLabel);
        $films = Films::get(['id', 'name'])
            ->filter(function (Films $f) use ($site) {
                $film = $this->squash((string) $f->name);

                return $film !== '' && $site !== '' && (str_contains($site, $film) || str_contains($film, $site));
            })
            ->pluck('id');

        if ($films->isEmpty()) {
            return null;
        }

        $half = $this->hemisphere($regionName);

        $candidates = Events::whereIn('film_id', $films)
            ->when($season !== '', fn ($q) => $q->where('event_year', $season))
            ->orderByDesc('is_enabled')->orderByDesc('event_date')
            ->get(['id', 'event_country'])
            ->filter(fn (Events $e) => $half === null || $this->hemisphere((string) $e->event_country) === $half);

        return $candidates->count() === 1 || ($candidates->isNotEmpty() && $half !== null)
            ? (int) $candidates->first()->id
            : null;
    }

    /**
     * What the event already has for this show.
     *
     * @param  array{name: string, date: string, time: string, state?: ?string}  $p
     * @return array{exact: ?array<string, mixed>, similar: array<int, array<string, mixed>>}
     */
    public function matches(int $eventId, array $p): array
    {
        $locations = Location::where('event_id', $eventId)
            ->get(['id', 'name', 'date', 'time', 'state', 'country', 'category']);

        $name = $this->nameKey($p['name']);
        $date = $this->dateKey($p['date']);
        $time = $this->timeKey($p['time']);

        $exact = $locations->first(fn (Location $l) => $this->nameKey((string) $l->name) === $name
            && $this->dateKey($l->date) === $date
            && $this->timeKey($l->time) === $time);

        if ($exact) {
            return ['exact' => $this->present($exact), 'similar' => []];
        }

        $town = $this->townKey($p['name'], $p['state'] ?? null);
        $venue = $this->venueKey($p['name']);

        $similar = $locations->filter(function (Location $l) use ($name, $town, $venue, $date) {
            $theirTown = $this->townKey((string) $l->name, $l->state);

            return $this->nameKey((string) $l->name) === $name
                || ($town !== '' && $theirTown === $town)
                || ($town !== '' && in_array($town, FilmSiteComparisonService::alternativePlaceKeys((string) $l->name), true))
                || ($venue !== '' && $date !== 'TBA' && $this->venueKey((string) $l->name) === $venue && $this->dateKey($l->date) === $date);
        });

        return [
            'exact' => null,
            'similar' => $this->sorted($similar, $date)->map(fn (Location $l) => $this->present($l))->values()->all(),
        ];
    }

    /** Closest date first, so the likeliest twin is at the top. */
    private function sorted(Collection $locations, string $date): Collection
    {
        $day = $date === 'TBA' ? null : strtotime($date);

        return $locations->sortBy(function (Location $l) use ($day) {
            $theirs = $this->dateKey($l->date);

            return $day === null || $theirs === 'TBA' ? PHP_INT_MAX : abs(strtotime($theirs) - $day);
        })->take(8);
    }

    /** @return array<string, mixed> */
    private function present(Location $l): array
    {
        return [
            'id' => $l->id,
            'name' => (string) $l->name,
            'date' => $this->dateKey($l->date),
            'time' => $this->timeKey($l->time),
            'state' => (string) $l->state,
            'country' => (string) $l->country,
            'category' => (string) $l->category,
        ];
    }

    /** "ID" from the area term; "BC Canada" -> "BC"; a town or island name is not a state. */
    private function stateCode(?string $area): string
    {
        $area = trim(preg_replace('/\s+(Canada|USA|Australia)$/i', '', html_entity_decode((string) $area, ENT_QUOTES | ENT_HTML5)));

        return preg_match('/^[A-Za-z]{2,3}$/', $area) ? strtoupper($area) : '';
    }

    /** "Driggs, ID" -> "Driggs" when the state is ID; the state goes back on in composeName. */
    private function town(string $location, string $state): string
    {
        $town = trim(preg_replace('/\s+/', ' ', html_entity_decode($location, ENT_QUOTES | ENT_HTML5)));

        if ($state !== '') {
            $town = preg_replace('/[,\s]+'.preg_quote($state, '/').'$/i', '', $town);
        }

        return trim($town, ' ,');
    }

    private function country(?string $region, string $state): string
    {
        $region = strtolower(trim((string) $region));

        return match (true) {
            str_contains($region, 'australia') => 'Australia',
            str_contains($region, 'zealand') => 'New Zealand',
            str_contains($region, 'canada') => 'Canada',
            in_array($region, ['usa', 'us', 'united states', 'north america'], true) => in_array($state, self::CANADIAN_PROVINCES, true) ? 'Canada' : 'USA',
            default => '',
        };
    }

    /** 'anz' or 'na': which tour office an event or region belongs to. */
    private function hemisphere(?string $value): ?string
    {
        $v = strtolower((string) $value);

        return match (true) {
            str_contains($v, 'australia') || str_contains($v, 'zealand') => 'anz',
            str_contains($v, 'usa') || str_contains($v, 'canada') || str_contains($v, 'america') || $v === 'us' => 'na',
            default => null,
        };
    }

    /** Case, spacing, dashes and punctuation do not make a different name. */
    private function nameKey(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5);
        $name = str_replace(['–', '—', '’', '‘', '`'], ['-', '-', "'", "'", "'"], $name);
        $name = preg_replace('/[^\p{L}\p{N}\s\-]/u', '', mb_strtolower($name));
        $name = preg_replace('/\s*-\s*/', ' - ', $name);

        return trim(preg_replace('/\s+/', ' ', $name));
    }

    /** The town alone: "Driggs ID - Tributary" -> "driggs". */
    private function townKey(string $name, ?string $state): string
    {
        $town = FilmSiteComparisonService::placeKey($name);
        $state = strtolower(trim((string) $state));

        if ($state !== '') {
            $town = trim(preg_replace('/\s+/', ' ', preg_replace('/\b'.preg_quote($state, '/').'\b/', '', $town)));
        }

        return $town;
    }

    /** The venue alone: "Driggs ID - Tributary" -> "tributary". */
    private function venueKey(string $name): string
    {
        $parts = preg_split('/\s+[-–—]\s*|\s*[-–—]\s+/u', html_entity_decode($name, ENT_QUOTES | ENT_HTML5), 2);

        return isset($parts[1]) ? $this->nameKey($parts[1]) : '';
    }

    private function dateKey(mixed $date): string
    {
        $date = trim((string) $date);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : 'TBA';
    }

    private function timeKey(mixed $time): string
    {
        $time = trim((string) $time);

        return preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : 'TBA';
    }

    private function host(?string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url((string) $url, PHP_URL_HOST)));
    }

    private function squash(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(html_entity_decode($value, ENT_QUOTES | ENT_HTML5)));
    }
}
