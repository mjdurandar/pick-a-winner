<?php

namespace App\Services;

use App\Models\Events;
use App\Models\FilmSiteCheck;
use App\Models\Location;
use App\Services\WordPress\FilmSites;
use App\Services\WordPress\WordPressScheduleService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * From a film's master sheet to its website's schedule.
 *
 * A film's locations are what the master sheet says; its website lists the
 * same shows as sessions. This pairs the two (with the Film Site Check's own
 * matching, so both screens agree on what "already listed" means) and, for
 * each location the website does not list yet, builds the session that would
 * list it.
 *
 * It reads sessions through the authenticated schedule API, drafts included,
 * so a session added a minute ago as a draft is never recommended twice.
 * Nothing is written unless add() is called with the locations to add.
 */
class FilmSchedulePlanner
{
    /** The website's show kinds, by the master sheet's show type. */
    public const CATEGORY_KIND = [
        'theatrical' => 'theatrical',
        'ae tour stop' => 'national',
        'host a show' => 'independent',
        'host a show (ip)' => 'independent',
    ];

    /**
     * The film site's time zone for a show, by country then state. Every
     * public session has one (the theme works the local time out from it), so
     * a session that cannot be given one is only ever added as a draft. A
     * state that spans two zones gets its main one; the plan shows it.
     */
    private const TIME_ZONES = [
        'AU' => [
            'NSW' => 'Australia/Sydney', 'ACT' => 'Australia/Sydney', 'VIC' => 'Australia/Sydney',
            'QLD' => 'Australia/Brisbane', 'SA' => 'Australia/Adelaide', 'TAS' => 'Australia/Hobart',
            'WA' => 'Australia/Perth', 'NT' => 'Australia/Darwin',
        ],
        'NZ' => ['*' => 'Pacific/Auckland'],
        'UK' => ['*' => 'Europe/London'],
        'IE' => ['*' => 'Europe/Dublin'],
        'US' => [
            'CA' => 'America/Los_Angeles', 'WA' => 'America/Los_Angeles', 'OR' => 'America/Los_Angeles', 'NV' => 'America/Los_Angeles',
            'CO' => 'America/Denver', 'MT' => 'America/Denver', 'WY' => 'America/Denver', 'UT' => 'America/Denver',
            'NM' => 'America/Denver', 'ID' => 'America/Denver', 'AZ' => 'America/Dawson_Creek',
            'TX' => 'America/Chicago', 'OK' => 'America/Chicago', 'KS' => 'America/Chicago', 'NE' => 'America/Chicago',
            'SD' => 'America/Chicago', 'ND' => 'America/Chicago', 'MN' => 'America/Chicago', 'IA' => 'America/Chicago',
            'MO' => 'America/Chicago', 'AR' => 'America/Chicago', 'LA' => 'America/Chicago', 'MS' => 'America/Chicago',
            'AL' => 'America/Chicago', 'WI' => 'America/Chicago', 'IL' => 'America/Chicago', 'TN' => 'America/Chicago',
            'NY' => 'America/New_York', 'NJ' => 'America/New_York', 'PA' => 'America/New_York', 'MA' => 'America/New_York',
            'CT' => 'America/New_York', 'RI' => 'America/New_York', 'VT' => 'America/New_York', 'NH' => 'America/New_York',
            'ME' => 'America/New_York', 'DE' => 'America/New_York', 'MD' => 'America/New_York', 'DC' => 'America/New_York',
            'VA' => 'America/New_York', 'WV' => 'America/New_York', 'NC' => 'America/New_York', 'SC' => 'America/New_York',
            'GA' => 'America/New_York', 'FL' => 'America/New_York', 'OH' => 'America/New_York', 'MI' => 'America/New_York',
            'IN' => 'America/New_York', 'KY' => 'America/New_York',
            'AK' => 'America/Anchorage', 'HI' => 'Etc/GMT+10',
        ],
        'CA' => [
            'BC' => 'America/Los_Angeles', 'AB' => 'America/Denver', 'MB' => 'America/Chicago',
            'ON' => 'America/New_York', 'QC' => 'America/New_York',
            'NS' => 'America/Glace_Bay', 'NB' => 'America/Glace_Bay', 'PE' => 'America/Glace_Bay', 'NL' => 'America/St_Johns',
        ],
    ];

    private const COUNTRY_CODES = [
        'AU' => 'AU', 'AUS' => 'AU', 'AUSTRALIA' => 'AU',
        'NZ' => 'NZ', 'NEW ZEALAND' => 'NZ', 'AOTEAROA' => 'NZ',
        'US' => 'US', 'USA' => 'US', 'UNITED STATES' => 'US', 'UNITED STATES OF AMERICA' => 'US', 'NORTH AMERICA' => 'US',
        'CA' => 'CA', 'CANADA' => 'CA',
        'UK' => 'UK', 'GB' => 'UK', 'UNITED KINGDOM' => 'UK', 'ENGLAND' => 'UK', 'SCOTLAND' => 'UK', 'WALES' => 'UK',
        'IE' => 'IE', 'IRELAND' => 'IE',
    ];

    public function __construct(
        private readonly FilmSites $sites,
        private readonly FilmSiteComparisonService $comparison,
        private readonly ScheduleLocationMatcher $matcher,
        private readonly LocationValueParser $parser,
    ) {}

    /** The film's connected website: its Film Site Check row, oldest first. */
    public function check(Events $event): ?FilmSiteCheck
    {
        return FilmSiteCheck::where('event_id', $event->id)->orderBy('id')->first();
    }

    /**
     * The configured site the film publishes to, or null: its website's link,
     * else (a website with no link yet) the check's own address.
     */
    public function siteKey(Events $event, ?FilmSiteCheck $check = null): ?string
    {
        return $this->sites->forUrl($event->film?->website_url)
            ?? ($check ? $this->sites->forUrl($check->site_url) : null);
    }

    /**
     * Which of the film's locations the website lists, and a session for each
     * one it does not.
     *
     * @return array{site: string, site_label: string, matched: int, on_site_only: int, past_missing: int, missing: array<int, array<string, mixed>>}
     *
     * @throws RuntimeException when the film has no usable website
     */
    public function plan(Events $event): array
    {
        [$check, $key, $schedule, $terms] = $this->context($event);

        $regionIds = $this->termIds($terms['region'] ?? [], $check->region);
        $seasonIds = $this->termIds($terms['season'] ?? [], $check->season);

        $sessions = $schedule->sessions(array_filter([
            'region' => $regionIds ? implode(',', $regionIds) : null,
            'season' => $seasonIds ? implode(',', $seasonIds) : null,
        ]));

        // In the shape the Film Site Check pairs on.
        $theirs = array_map(fn (array $s) => [
            'id' => $s['id'],
            'title' => (string) ($s['location'] ?: $s['title']),
            'date' => $s['tbc'] ? null : $s['date'],
            'time' => $s['tbc'] ? null : $s['start'],
            'tbc' => (bool) $s['tbc'],
            'upcoming' => true,
            'venue' => $s['venue'],
            'status' => $s['post_status'],
        ], $sessions);

        $ours = Location::where('event_id', $event->id)->orderBy('date')
            ->get(['id', 'name', 'date', 'time', 'status', 'state', 'country', 'category']);

        $items = $this->comparison->diff($ours, $theirs);
        $today = now()->toDateString();
        $byId = collect($sessions)->keyBy('id');

        $missing = [];
        $pastMissing = 0;

        foreach ($items as $item) {
            if ($item['type'] !== FilmSiteComparisonService::TYPE_NOT_ON_SITE) {
                continue;
            }

            $location = $ours->firstWhere('id', $item['app']['id']);
            $day = $this->day($location->date);

            // A show that has already happened is not worth listing now.
            if ($day !== null && $day < $today) {
                $pastMissing++;

                continue;
            }

            $missing[] = [
                'location' => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'date' => $location->date,
                    'time' => $location->time,
                    'category' => $location->category,
                ],
                'session' => $this->proposal($location, $check, $terms),
            ];
        }

        $count = fn (string $type) => count(array_filter($items, fn ($i) => $i['type'] === $type));

        // The other way round: sessions on the website the master sheet does
        // not have, each with the location that would add it.
        $notInLocations = [];
        foreach ($items as $item) {
            if ($item['type'] !== FilmSiteComparisonService::TYPE_NOT_IN_APP
                || ! ($session = $byId->get($item['site']['id'] ?? null))) {
                continue;
            }

            $notInLocations[] = $this->locationFor($event, $session, $terms, $today);
        }
        usort($notInLocations, fn ($a, $b) => [$a['past'], $a['session']['date'] ?? '9999'] <=> [$b['past'], $b['session']['date'] ?? '9999']);

        return [
            'site' => $key,
            'site_label' => $this->sites->label($key),
            'matched' => $count(FilmSiteComparisonService::TYPE_MATCHED)
                + $count(FilmSiteComparisonService::TYPE_DATE_MISMATCH)
                + $count(FilmSiteComparisonService::TYPE_NO_SITE_DATE),
            'on_site_only' => $count(FilmSiteComparisonService::TYPE_NOT_IN_APP),
            'past_missing' => $pastMissing,
            'missing' => $missing,
            'not_in_locations' => $notInLocations,
        ];
    }

    /**
     * Add sessions for these locations to the film's website.
     *
     * The sessions are rebuilt here from the locations, never taken from the
     * request, so what lands on the public site is what the plan showed.
     *
     * @param  array<int, int>  $locationIds
     * @return array{added: array<int, array<string, mixed>>, failed: array<int, array<string, string>>}
     */
    /**
     * A website session as the film's location it would become, named the way
     * the master sheet names it, with any location already like it.
     */
    private function locationFor(Events $event, array $session, array $terms, string $today): array
    {
        $name = fn (string $tax, $id) => collect($terms[$tax] ?? [])->firstWhere('id', $id)['name'] ?? null;

        // A past show the site no longer details still has its title ("Town - 2026").
        $town = $session['location'] ?: preg_replace('/\s*-\s*\d{4}\s*$/', '', (string) $session['title']);

        $location = $this->matcher->proposal([
            'location' => $town,
            'venue' => $session['venue'],
            'area_name' => $name('area', $session['area']),
            'region_name' => $name('region', $session['region']),
            'tbc' => $session['tbc'],
            'date' => $session['date'],
            'start' => $session['start'],
            'kind' => $session['kind'],
        ]);

        $found = $this->matcher->matches($event->id, $location);

        return [
            'session' => [
                'id' => $session['id'],
                'title' => $session['title'],
                'location' => $town,
                'venue' => $session['venue'],
                'date' => $session['tbc'] ? null : $session['date'],
                'start' => $session['tbc'] ? null : $session['start'],
                'tbc' => (bool) $session['tbc'],
                'published' => (bool) $session['published'],
            ],
            'location' => $location,
            'past' => ! $session['tbc'] && $session['date'] && $session['date'] < $today,
            'exact' => $found['exact'] !== null,
            'similar' => array_map(fn ($l) => $l['name'] ?? '', $found['similar']),
        ];
    }

    /**
     * Add website sessions to the film's locations. The rows are built again
     * here from the website, never taken from the browser, and a session that
     * is already a location (same name, date and time) is skipped.
     *
     * @param  array<int, int>  $sessionIds
     * @return array{added: array<int, string>, skipped: array<int, string>}
     */
    public function addToLocations(Events $event, array $sessionIds): array
    {
        $plan = $this->plan($event);
        $wanted = array_flip(array_map('intval', $sessionIds));

        $added = [];
        $skipped = [];
        $password = null;

        foreach ($plan['not_in_locations'] as $row) {
            if (! isset($wanted[$row['session']['id']])) {
                continue;
            }

            $p = $row['location'];
            if (blank($p['name']) || $this->matcher->matches($event->id, $p)['exact']) {
                $skipped[] = $p['name'] ?: $row['session']['title'];

                continue;
            }

            // Hosts of one film are told one password; every new stop joins it.
            $password ??= $this->parser->passwordForNewLocation($event->id);

            Location::create([
                'name' => $p['name'],
                'event_id' => $event->id,
                'date' => $p['date'],
                'time' => $p['time'],
                'state' => $p['state'] ?: null,
                'country' => $p['country'] ?: null,
                'category' => $p['category'] ?: null,
                'password' => $password,
            ]);
            $added[] = $p['name'];
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    public function add(Events $event, array $locationIds, bool $publish): array
    {
        [$check, , $schedule, $terms] = $this->context($event);

        $locations = Location::where('event_id', $event->id)->whereIn('id', $locationIds)->get();

        $added = [];
        $failed = [];

        foreach ($locations as $location) {
            $session = $this->proposal($location, $check, $terms);
            // The site breaks on a public session with no kind (the map) or no
            // time zone (the local time), so one missing either is only ever
            // added as a draft.
            $session['published'] = $publish && filled($session['kind']) && filled($session['time_zone']);

            try {
                $saved = $schedule->create(WordPressScheduleService::toPost($session));
                $added[] = ['location_id' => $location->id, 'title' => $saved['title'], 'published' => $saved['published']];
            } catch (\Throwable $e) {
                $failed[] = ['name' => (string) $location->name, 'message' => $e->getMessage()];
            }
        }

        return ['added' => $added, 'failed' => $failed];
    }

    /**
     * The session that would list this location, in the schedule form's shape.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $terms
     * @return array<string, mixed>
     */
    public function proposal(Location $location, FilmSiteCheck $check, array $terms): array
    {
        [$town, $venue] = $this->townAndVenue((string) $location->name, $location->state);
        $state = strtoupper(trim((string) $location->state));

        $day = $this->day($location->date);
        $time = preg_match('/^\d{1,2}:\d{2}/', (string) $location->time) ? substr((string) $location->time, 0, 5) : null;
        $tbc = $day === null || $time === null;

        $seasonTerm = $this->firstTerm($terms['season'] ?? [], $check->season);
        $year = $seasonTerm['name'] ?? ($day ? substr($day, 0, 4) : now()->format('Y'));

        return [
            'title' => $town.' - '.$year,
            'published' => false,
            'region' => $this->regionFor($terms['region'] ?? [], $check->region, $location->country)['id'] ?? null,
            'region_name' => $this->regionFor($terms['region'] ?? [], $check->region, $location->country)['name'] ?? null,
            'season' => $seasonTerm['id'] ?? null,
            'season_name' => $seasonTerm['name'] ?? null,
            'area' => $this->areaFor($terms['area'] ?? [], $state)['id'] ?? null,
            'area_name' => $this->areaFor($terms['area'] ?? [], $state)['name'] ?? null,
            'location' => $state !== '' ? "{$town}, {$state}" : $town,
            'venue' => $venue,
            'tbc' => $tbc,
            'date' => $tbc ? null : $day,
            'start' => $tbc ? null : $time,
            'kind' => self::CATEGORY_KIND[mb_strtolower(trim((string) $location->category))] ?? null,
            'time_zone' => $this->timeZoneFor(
                $state,
                (string) ($location->country ?: ($this->regionFor($terms['region'] ?? [], $check->region, $location->country)['name'] ?? '')),
            ),
            // No ticket link yet. The site's schedule page breaks on a public
            // session with no button, and every film site offers this one.
            'button' => 'coming-soon',
        ];
    }

    /** The film site's time zone for a state and country, or null when it cannot be told. */
    private function timeZoneFor(string $state, string $country): ?string
    {
        $code = self::COUNTRY_CODES[strtoupper(trim($country))] ?? null;
        $zones = $code ? self::TIME_ZONES[$code] : [];

        return $zones[strtoupper(trim($state))] ?? $zones['*'] ?? null;
    }

    /**
     * The film's check, site key, schedule client and the site's terms.
     *
     * @return array{0: FilmSiteCheck, 1: string, 2: WordPressScheduleService, 3: array<string, array<int, array<string, mixed>>>}
     */
    private function context(Events $event): array
    {
        $check = $this->check($event);

        if (! $check) {
            throw new RuntimeException("Choose this film's region and season on the Website step first.");
        }

        $key = $this->siteKey($event, $check);

        if (! $key) {
            throw new RuntimeException("This film's website link is not one of the film sites this app can write to yet.");
        }

        $schedule = $this->sites->schedules($key);

        // Shared with the Schedules screen's own cache, so the two agree.
        $terms = Cache::remember('schedule_taxonomies:'.$key, now()->addMinutes(30), fn () => $schedule->taxonomies());

        return [$check, $key, $schedule, $terms];
    }

    /** "Huskisson NSW - Huskie Cinemas" -> ["Huskisson", "Huskie Cinemas"]. */
    private function townAndVenue(string $name, ?string $state): array
    {
        $parts = preg_split('/\s+[-–—]\s+/u', trim($name), 2);
        $town = trim($parts[0] ?? '');
        $venue = trim($parts[1] ?? '');

        $state = trim((string) $state);
        if ($state !== '' && preg_match('/\s+'.preg_quote($state, '/').'$/i', $town)) {
            $town = trim(preg_replace('/\s+'.preg_quote($state, '/').'$/i', '', $town));
        }

        return [$town, $venue];
    }

    /** @return array<int, int> */
    private function termIds(array $terms, ?string $slugs): array
    {
        $ids = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $slugs))) as $slug) {
            if ($term = $this->firstTerm($terms, $slug)) {
                $ids[] = (int) $term['id'];
            }
        }

        return $ids;
    }

    private function firstTerm(array $terms, ?string $value): ?array
    {
        $value = trim(explode(',', (string) $value)[0]);

        if ($value === '') {
            return null;
        }

        foreach ($terms as $term) {
            if (strcasecmp($term['slug'], $value) === 0 || strcasecmp($term['name'], $value) === 0) {
                return $term;
            }
        }

        return null;
    }

    /**
     * The film's region for this location. A film can span several (WAFT ANZ
     * is 'au' and 'new-zealand'); the location's country picks between them.
     */
    private function regionFor(array $terms, ?string $slugs, ?string $country): ?array
    {
        $candidates = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $slugs))) as $slug) {
            if ($term = $this->firstTerm($terms, $slug)) {
                $candidates[] = $term;
            }
        }

        if (count($candidates) > 1 && filled($country)) {
            $want = $this->squash((string) $country);
            foreach ($candidates as $term) {
                if (in_array($want, [$this->squash($term['name']), $this->squash($term['slug'])], true)
                    || ($want === 'newzealand' && $this->squash($term['slug']) === 'nz')
                    || ($want === 'australia' && $this->squash($term['slug']) === 'au')) {
                    return $term;
                }
            }
        }

        return $candidates[0] ?? null;
    }

    /** The area term for a state code: "VIC", or "AB Canada" for AB. */
    private function areaFor(array $terms, string $state): ?array
    {
        if ($state === '') {
            return null;
        }

        foreach ($terms as $term) {
            if (strcasecmp($term['name'], $state) === 0 || strcasecmp($term['slug'], $state) === 0) {
                return $term;
            }
        }

        foreach ($terms as $term) {
            if (preg_match('/^'.preg_quote($state, '/').'\b/i', $term['name'])) {
                return $term;
            }
        }

        return null;
    }

    private function squash(string $s): string
    {
        return preg_replace('/[^a-z]/', '', mb_strtolower($s));
    }

    private function day($date): ?string
    {
        $date = (string) $date;

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : null;
    }
}
