<?php

namespace App\Services\WordPress;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A film site's screening schedule, over the WordPress REST API.
 *
 * Each screening is a `session` post: a title ("Newstead - 2026"), region,
 * season and area terms, and ACF fields for the place, date, time zone, ticket
 * link and button. The site's schedule pages ("2026 Canada Schedule") list the
 * sessions for their region and season by themselves, so editing a session is
 * all it takes to change what the public schedule shows.
 *
 * The theme publishes the post but not its fields. The Win App Schedules
 * plugin (integrations/wordpress/win-app-schedules) adds them as
 * `win_app_fields`. Without it the schedule can still be read, but only from
 * the theme's own feed, which carries upcoming shows only, and nothing can be
 * written: isWritable() says which.
 */
class WordPressScheduleService
{
    public const POST_TYPE = 'session';

    /** The REST field the plugin adds. Its presence is how the plugin is detected. */
    private const FIELDS_KEY = 'win_app_fields';

    /** The fields the app writes. Must stay inside the plugin's own allowlist. */
    public const WRITABLE_FIELDS = [
        'location', 'venue', 'tbc', 'date_time_start_utc', 'date_time_end_utc',
        'date_time_zone', 'date_time_zone_manual', 'action_link', 'facebook_link',
        'kind', 'status', 'latitude', 'longitude',
    ];

    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 25;

    /** Remembered per instance: one request asks the site once. */
    private ?bool $writable = null;

    public function __construct(
        private readonly string $siteUrl,
        private readonly string $user,
        private readonly string $appPassword,
    ) {}

    /** Whether the plugin is installed, i.e. whether sessions can be edited from the app. */
    public function isWritable(): bool
    {
        if ($this->writable !== null) {
            return $this->writable;
        }

        $response = $this->request()->get($this->endpoint('/win-app/v1/session-fields'));

        return $this->writable = $response->successful() && is_array($response->json('fields'));
    }

    public function assertWritable(): void
    {
        if (! $this->isWritable()) {
            throw new RuntimeException(
                'This film site cannot be edited from the Win App yet: the Win App Schedules plugin is not installed on it '
                .'(integrations/wordpress/win-app-schedules). Nothing was written.'
            );
        }
    }

    /**
     * The sessions for a region and season, newest schedule first.
     *
     * @param  array{region?: ?int, season?: ?int, search?: ?string}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function sessions(array $filters = []): array
    {
        $query = array_filter([
            'region' => $filters['region'] ?? null,
            'season' => $filters['season'] ?? null,
            'search' => $filters['search'] ?? null,
            'context' => 'edit',
            // Drafts and scheduled posts too: an admin needs to see a session
            // that is not public yet, or it gets created twice.
            'status' => 'publish,draft,future,pending,private',
            '_fields' => 'id,title,status,link,region,season,area,modified,'.self::FIELDS_KEY,
        ]);

        $posts = $this->getAll('/wp/v2/'.self::POST_TYPE, $query);

        // No plugin: the date, venue and button exist only in the theme's feed,
        // and only for shows still to come. Past shows then list without them.
        $feed = [];
        if ($posts && ! array_key_exists(self::FIELDS_KEY, $posts[0])) {
            foreach ($this->get('/adv-film/get-sessions')['data'] ?? [] as $row) {
                $feed[(int) ($row['ID'] ?? 0)] = $row['fields'] ?? [];
            }
        }

        $sessions = array_map(fn (array $post) => $this->present($post, $feed), $posts);

        // Soonest first, then anything without a date (TBC, or past with no
        // plugin to read it), so the list reads like the public schedule.
        usort($sessions, function (array $a, array $b) {
            $ad = $a['date'] ?? null;
            $bd = $b['date'] ?? null;
            if ($ad === $bd) {
                return strcasecmp($a['location'] ?? '', $b['location'] ?? '');
            }
            if ($ad === null) {
                return 1;
            }
            if ($bd === null) {
                return -1;
            }

            return strcmp($ad.' '.($a['start'] ?? ''), $bd.' '.($b['start'] ?? ''));
        });

        return $sessions;
    }

    /** @return array<string, mixed>|null */
    public function session(int $id): ?array
    {
        $response = $this->request()->get($this->endpoint('/wp/v2/'.self::POST_TYPE.'/'.$id), ['context' => 'edit']);

        return $response->successful() ? $this->present($response->json(), []) : null;
    }

    /**
     * What each field is and which values it takes, from the site's own ACF.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public function fieldDefinitions(): array
    {
        if (! $this->isWritable()) {
            return [];
        }

        return $this->get('/win-app/v1/session-fields')['fields'] ?? [];
    }

    /**
     * region, season and area terms, as {id, name, slug, parent}.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function taxonomies(): array
    {
        $out = [];
        foreach (['region', 'season', 'area'] as $tax) {
            $out[$tax] = array_map(fn (array $t) => [
                'id' => (int) $t['id'],
                'name' => html_entity_decode((string) $t['name'], ENT_QUOTES),
                'slug' => (string) $t['slug'],
                'parent' => (int) ($t['parent'] ?? 0),
            ], $this->getAll('/wp/v2/'.$tax, ['_fields' => 'id,name,slug,parent']));
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data  as built by toPost() */
    public function create(array $data): array
    {
        $this->assertWritable();

        return $this->present($this->send('post', '/wp/v2/'.self::POST_TYPE, $data), []);
    }

    /** @param  array<string, mixed>  $data  as built by toPost() */
    public function update(int $id, array $data): array
    {
        $this->assertWritable();

        return $this->present($this->send('post', '/wp/v2/'.self::POST_TYPE.'/'.$id, $data), []);
    }

    /** To the bin, never deleted outright: WordPress keeps it 30 days and it can be restored there. */
    public function trash(int $id): void
    {
        $this->assertWritable();
        $this->send('delete', '/wp/v2/'.self::POST_TYPE.'/'.$id, ['force' => false]);
    }

    /**
     * The app's form values, as the body WordPress expects.
     *
     * The date and time are the show's local wall time. The theme stores them
     * in date_time_start_utc despite the name (a 7pm show reads 19:00:00), and
     * keeps the zone beside them, so no conversion happens here.
     *
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    public static function toPost(array $v): array
    {
        $tbc = (bool) ($v['tbc'] ?? false);
        $date = $v['date'] ?? null;

        $start = $date ? $date.' '.(($v['start'] ?? null) ?: '00:00').':00' : '';
        $end = $date && ! empty($v['end']) ? $date.' '.$v['end'].':00' : '';

        return array_filter([
            'title' => $v['title'],
            'status' => $v['published'] ? 'publish' : 'draft',
            'region' => isset($v['region']) ? [(int) $v['region']] : null,
            'season' => isset($v['season']) ? [(int) $v['season']] : null,
            'area' => isset($v['area']) ? [(int) $v['area']] : [],
            self::FIELDS_KEY => [
                'location' => (string) $v['location'],
                'venue' => (string) ($v['venue'] ?? ''),
                'tbc' => $tbc ? 1 : 0,
                'date_time_start_utc' => $start,
                'date_time_end_utc' => $end,
                'date_time_zone' => (string) ($v['time_zone'] ?? ''),
                'date_time_zone_manual' => (string) ($v['time_zone_manual'] ?? ''),
                'action_link' => (string) ($v['ticket_link'] ?? ''),
                'facebook_link' => (string) ($v['facebook_link'] ?? ''),
                'kind' => (string) ($v['kind'] ?? ''),
                'status' => (string) ($v['button'] ?? ''),
                'latitude' => isset($v['latitude']) ? (string) $v['latitude'] : '',
                'longitude' => isset($v['longitude']) ? (string) $v['longitude'] : '',
            ],
        ], fn ($x) => $x !== null);
    }

    /**
     * One session in the shape the screen uses.
     *
     * @param  array<string, mixed>  $post
     * @param  array<int, array<string, mixed>>  $feed  the theme feed's fields by id, when there is no plugin
     * @return array<string, mixed>
     */
    private function present(array $post, array $feed): array
    {
        $id = (int) $post['id'];
        $fromPlugin = array_key_exists(self::FIELDS_KEY, $post);
        $f = $fromPlugin ? (array) ($post[self::FIELDS_KEY] ?? []) : ($feed[$id] ?? null);

        $start = (string) ($f['date_time_start_utc'] ?? '');
        $end = (string) ($f['date_time_end_utc'] ?? '');
        // The feed formats selects as {value|key, label}; the plugin gives the stored key.
        $pick = fn ($x, string $k) => is_array($x) ? ($x[$k] ?? null) : ($x === '' ? null : $x);

        return [
            'id' => $id,
            'title' => html_entity_decode((string) ($post['title']['raw'] ?? $post['title']['rendered'] ?? ''), ENT_QUOTES),
            'published' => ($post['status'] ?? '') === 'publish',
            'post_status' => $post['status'] ?? null,
            'link' => $post['link'] ?? null,
            'modified' => $post['modified'] ?? null,
            'region' => (int) (($post['region'] ?? [])[0] ?? 0) ?: null,
            'season' => (int) (($post['season'] ?? [])[0] ?? 0) ?: null,
            'area' => (int) (($post['area'] ?? [])[0] ?? 0) ?: null,
            // Null when the fields could not be read (past show, no plugin).
            'has_details' => $f !== null,
            'editable' => $fromPlugin,
            'location' => $f ? html_entity_decode((string) ($f['location'] ?? ''), ENT_QUOTES) : null,
            'venue' => $f ? html_entity_decode((string) ($f['venue'] ?? ''), ENT_QUOTES) : null,
            'tbc' => (bool) ($f['tbc'] ?? false),
            'date' => strlen($start) >= 10 ? substr($start, 0, 10) : null,
            'start' => strlen($start) >= 16 ? substr($start, 11, 5) : null,
            'end' => strlen($end) >= 16 ? substr($end, 11, 5) : null,
            'time_zone' => $f ? $pick($f['date_time_zone'] ?? null, 'value') : null,
            'time_zone_label' => is_array($f['date_time_zone'] ?? null) ? ($f['date_time_zone']['label'] ?? null) : null,
            'time_zone_manual' => $f['date_time_zone_manual'] ?? null,
            'ticket_link' => $f['action_link'] ?? null,
            'facebook_link' => $f['facebook_link'] ?? null,
            'kind' => $f ? $pick($f['kind'] ?? null, 'key') : null,
            'kind_label' => is_array($f['kind'] ?? null) ? ($f['kind']['label'] ?? null) : null,
            'button' => $f ? $pick($f['status'] ?? null, 'key') : null,
            'button_label' => is_array($f['status'] ?? null) ? ($f['status']['label'] ?? null) : null,
            // As text, to seven places: a float goes out as -27.469799999999999
            // on a server whose JSON precision is not the default.
            'latitude' => self::coordinate($f['latitude'] ?? null),
            'longitude' => self::coordinate($f['longitude'] ?? null),
        ];
    }

    private static function coordinate($value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $text = rtrim(rtrim(number_format((float) $value, 7, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    private function endpoint(string $path): string
    {
        return rtrim($this->siteUrl, '/').'/wp-json'.$path;
    }

    private function request(int $timeout = 40): PendingRequest
    {
        return Http::withBasicAuth($this->user, $this->appPassword)->acceptJson()->timeout($timeout);
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $query = []): array
    {
        $response = $this->request()->get($this->endpoint($path), $query);

        if ($response->failed()) {
            throw new RuntimeException($this->reason($response->json(), $response->status()));
        }

        return $response->json() ?? [];
    }

    /** Every page of a collection; WordPress caps a page at 100. */
    private function getAll(string $path, array $query = []): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request()->get($this->endpoint($path), $query + ['per_page' => self::PAGE_SIZE, 'page' => $page]);

            if ($response->failed()) {
                throw new RuntimeException($this->reason($response->json(), $response->status()));
            }

            $items = array_merge($items, $response->json() ?? []);
            $totalPages = max(1, (int) $response->header('X-WP-TotalPages'));
            $page++;
        } while ($page <= $totalPages && $page <= self::MAX_PAGES);

        return $items;
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $body): array
    {
        $response = $this->request(60)->{$method}($this->endpoint($path), $body);

        if ($response->failed()) {
            throw new RuntimeException($this->reason($response->json(), $response->status()));
        }

        return $response->json() ?? [];
    }

    private function reason(?array $body, int $status): string
    {
        return 'The film site returned '.$status.': '.($body['message'] ?? $body['code'] ?? 'no detail given');
    }
}
