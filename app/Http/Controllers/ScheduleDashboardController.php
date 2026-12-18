<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\LocationValueParser;
use App\Services\PlaceSearch;
use App\Services\ScheduleLocationMatcher;
use App\Services\WordPress\FilmSites;
use App\Services\WordPress\WordPressScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Schedules screen: a thin, authenticated proxy onto a film site's own
 * screening sessions.
 *
 * Nothing is stored here. Every read and write goes to the chosen film site,
 * whose schedule pages list sessions by region and season on their own, so a
 * session edited here is what the public schedule shows. Credentials never
 * reach the browser: it talks to these routes and only these talk to WordPress.
 *
 * Same rules as Partners: a site is named on every request, and a write to an
 * unknown or unconnected site is refused rather than sent to a default, since
 * a screening landing on the wrong tour's public schedule is the worst outcome.
 */
class ScheduleDashboardController extends Controller
{
    /** Region, season and area terms change about once a year; reading them is slow. */
    private const TAXONOMY_CACHE_MINUTES = 30;

    private ?string $siteKey = null;

    private ?WordPressScheduleService $schedule = null;

    public function __construct(private readonly FilmSites $sites) {}

    public function index(Request $request): Response
    {
        // Opened from a film: its connected website (the Film Site Check row)
        // says which site, region and season, so nothing has to be chosen.
        $film = null;
        if ($request->filled('film')) {
            $event = \App\Models\Events::find($request->integer('film'));
            $check = $event ? \App\Models\FilmSiteCheck::where('event_id', $event->id)->orderBy('id')->first() : null;
            // The film's website link decides; the check's own address is only
            // for films whose website has no link yet.
            $filmSite = $check ? ($this->sites->forUrl($event->film?->website_url) ?? $this->sites->forUrl($check->site_url)) : null;

            if ($filmSite) {
                $film = ['event_id' => $event->id, 'event_name' => $event->event_name, 'regions' => $check->region, 'season' => $check->season];
                $request->merge(['site' => $filmSite]);
            }
        }

        $hasSite = $this->useSite($request, orDefault: true);

        $filters = [
            'region' => $request->integer('region') ?: null,
            'season' => $request->integer('season') ?: null,
            'search' => trim((string) $request->query('search', '')) ?: null,
        ];

        if ($film && $hasSite) {
            // A film across several regions (WAFT ANZ: 'au,new-zealand') lists
            // the sessions in any of them.
            $regions = array_values(array_filter(array_map('trim', explode(',', (string) $film['regions']))));
            $film['region_ids'] = array_values(array_filter(array_map(fn ($r) => $this->termId('region', $r), $regions)));
            $filters['region'] = $film['region_ids'] ? implode(',', $film['region_ids']) : null;
            $film['season_id'] = $this->termId('season', $film['season']);
            // The film's season to start with; the page's Season filter can
            // then ask for another one, or any ('').
            $filters['season'] = $request->has('season') ? ($request->integer('season') ?: null) : $film['season_id'];
            $film['steps'] = FilmSetupController::stepsDone($event, $this->sites);
        } elseif (! $request->has('season') && $hasSite) {
            // Without a season the list is every show the tour has ever run.
            // Start on this year's season when the site has one.
            $filters['season'] = $this->termId('season', now()->format('Y'));
        }

        $failed = null;
        $guard = function (callable $fetch, $fallback) use (&$failed, $hasSite) {
            if (! $hasSite) {
                return $fallback;
            }

            try {
                return $fetch();
            } catch (Throwable $e) {
                $failed ??= $e->getMessage();

                return $fallback;
            }
        };

        return Inertia::render('ScheduleDashboard', [
            'connections' => array_values($this->sites->all()),
            'site' => $this->siteKey,
            'siteError' => $hasSite ? null : $this->siteProblem($request, 'so there is nothing to show'),
            'siteUrl' => $hasSite ? $this->sites->url((string) $this->siteKey) : null,
            'filters' => $filters,
            // The film this was opened from, if any: the site, region and
            // season are then fixed to it and the choosers are hidden.
            'film' => $film,
            // Each is a slow round trip to WordPress, so the page opens at once
            // and these arrive in a second request behind a spinner.
            'taxonomies' => Inertia::defer(fn () => $guard(fn () => $this->cachedTaxonomies(), ['region' => [], 'season' => [], 'area' => []]), 'wordpress'),
            'writable' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->isWritable(), false), 'wordpress'),
            'fields' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->fieldDefinitions(), []), 'wordpress'),
            'sessions' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->sessions($filters), []), 'wordpress'),
            // Where each session shows on the site: its region and season's
            // schedule page. Cached like the terms; they change once a season.
            'schedulePages' => Inertia::defer(fn () => $guard(fn () => Cache::remember(
                'schedule_pages:'.$this->siteKey,
                now()->addMinutes(self::TAXONOMY_CACHE_MINUTES),
                fn () => $this->schedule()->schedulePages(),
            ), []), 'wordpress'),
            // Declared last so it sees whether any of the above failed.
            'loadError' => Inertia::defer(fn () => $failed, 'wordpress'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->onSite($request, function () use ($data) {
            $session = $this->schedule()->create(WordPressScheduleService::toPost($data));

            return "Added {$session['title']} to the {$this->sites->label((string) $this->siteKey)} schedule"
                .($session['published'] ? '.' : ' as a draft.');
        });
    }

    public function update(Request $request, int $session): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->onSite($request, function () use ($session, $data) {
            $saved = $this->schedule()->update($session, WordPressScheduleService::toPost($data));

            return "Saved {$saved['title']}.";
        });
    }

    public function destroy(Request $request, int $session): RedirectResponse
    {
        return $this->onSite($request, function () use ($session) {
            $this->schedule()->trash($session);

            return 'Moved to the bin on the film site. It can be restored from wp-admin for 30 days.';
        });
    }

    /**
     * Images in the film site's media library, for choosing a host logo that
     * is already there. Read straight from the site; nothing is kept here.
     */
    public function media(Request $request): JsonResponse
    {
        return $this->onSiteJson($request, fn () => $this->schedule()->media(
            trim((string) $request->query('search', '')) ?: null,
            max(1, $request->integer('page', 1)),
        ));
    }

    /**
     * A new host logo, sent on to the film site's media library and returned
     * so the form can point the session at it. The app keeps no copy: PHP
     * deletes the uploaded temporary file when this request ends.
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            // Raster images only. An SVG is a script-capable document and the
            // film sites would then serve it from their own domain.
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
        ], [
            'file.required' => 'Choose an image to upload.',
            'file.image' => 'The logo has to be an image (JPG, PNG, GIF or WebP).',
            'file.mimes' => 'The logo has to be a JPG, PNG, GIF or WebP image.',
            'file.max' => 'The logo can be at most 5 MB.',
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'host-logo';

        return $this->onSiteJson($request, fn () => $this->schedule()->uploadMedia(
            $file->getRealPath(),
            Str::limit($name, 80, '').'.'.$extension,
            (string) $file->getMimeType(),
        ));
    }

    /** Map coordinates for a venue and town, for the session's map pin. */
    public function geocode(Request $request, PlaceSearch $places): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:300']]);

        try {
            return response()->json(['results' => $places->find(strip_tags($data['q']))]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * After a session is added: the WIN location it would be, the event it
     * most likely belongs to, and what that event already has like it.
     * Reads only; nothing is created until addWinLocation().
     */
    public function winLocation(Request $request, ScheduleLocationMatcher $matcher): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'location' => ['nullable', 'string', 'max:200'],
            'venue' => ['nullable', 'string', 'max:200'],
            'area_name' => ['nullable', 'string', 'max:100'],
            'region_name' => ['nullable', 'string', 'max:100'],
            'region_slug' => ['nullable', 'string', 'max:100'],
            'season_name' => ['nullable', 'string', 'max:100'],
            'tbc' => ['nullable', 'boolean'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'start' => ['nullable', 'date_format:H:i'],
            'kind' => ['nullable', 'string', 'max:100'],
        ]);

        $this->useSite($request);
        $siteKey = (string) $this->siteKey;

        $proposal = $matcher->proposal($data);
        $eventId = $data['event_id'] ?? ($siteKey !== '' ? $matcher->suggestEvent(
            $this->sites->url($siteKey),
            $this->sites->label($siteKey),
            $data['region_slug'] ?? null,
            $data['region_name'] ?? null,
            $data['season_name'] ?? null,
        ) : null);

        return response()->json([
            'proposal' => $proposal,
            'events' => $matcher->events(),
            'event_id' => $eventId,
            'suggested' => ! isset($data['event_id']) && $eventId !== null,
            'categories' => ScheduleLocationMatcher::CATEGORIES,
            'countries' => ScheduleLocationMatcher::COUNTRIES,
        ] + ($eventId ? $matcher->matches($eventId, $proposal) : ['exact' => null, 'similar' => []]));
    }

    /**
     * Add the session to the event's WIN locations, as confirmed on screen.
     *
     * Checked again here: the same show is never added twice, and a
     * look-alike only when the person has seen it and said it is different.
     */
    public function addWinLocation(Request $request, ScheduleLocationMatcher $matcher, LocationValueParser $parser): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'integer', 'exists:events,id'],
            'name' => ['required', 'string', 'max:255'],
            'date' => ['required', 'string', function ($attribute, $value, $fail) {
                if ($value !== 'TBA' && (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                    $fail('The date must be a valid date, or TBA if it is not set yet.');
                }
            }],
            'time' => ['required', 'string', 'regex:/^(TBA|([01]\d|2[0-3]):[0-5]\d)$/'],
            'state' => ['nullable', 'string', 'max:3'],
            'country' => ['required', 'string', Rule::in(ScheduleLocationMatcher::COUNTRIES)],
            'category' => ['required', 'string', Rule::in(ScheduleLocationMatcher::CATEGORIES)],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ], [
            'event_id.required' => 'Choose which WIN event this show belongs to.',
            'time.regex' => 'The time has to look like 18:30, or be TBA.',
            'country.required' => 'Choose the country.',
            'category.required' => 'Choose the category.',
        ]);

        $data['name'] = trim(preg_replace('/\s+/', ' ', strip_tags($data['name'])));
        $data['state'] = strtoupper(trim((string) ($data['state'] ?? ''))) ?: null;

        $found = $matcher->matches((int) $data['event_id'], $data);

        if ($found['exact']) {
            return response()->json([
                'message' => 'This show is already in WIN locations, so nothing was added.',
            ] + $found, 409);
        }

        if ($found['similar'] && ! $request->boolean('confirm_duplicate')) {
            return response()->json([
                'message' => 'The event already has a location like this one. Compare them, then add it only if it is a different show.',
            ] + $found, 409);
        }

        $location = Location::create([
            'name' => $data['name'],
            'event_id' => (int) $data['event_id'],
            'date' => $data['date'],
            'time' => $data['time'],
            'state' => $data['state'],
            'country' => $data['country'],
            'category' => $data['category'],
            // Hosts of one event are told one password; a new stop joins it.
            'password' => $parser->passwordForNewLocation((int) $data['event_id']),
        ]);

        return response()->json([
            'message' => "Added {$location->name} to WIN locations.",
            'location' => ['id' => $location->id, 'name' => $location->name],
            'url' => route('location.locationpage', $location->event_id),
        ]);
    }

    /**
     * The form, checked before anything is sent to WordPress.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'published' => ['required', 'boolean'],
            'region' => ['required', 'integer', 'min:1'],
            'season' => ['required', 'integer', 'min:1'],
            'area' => ['nullable', 'integer', 'min:1'],
            'location' => ['required', 'string', 'max:200'],
            'venue' => ['nullable', 'string', 'max:200'],
            'tbc' => ['required', 'boolean'],
            'date' => ['nullable', 'required_unless:tbc,true', 'date_format:Y-m-d'],
            'start' => ['nullable', 'required_unless:tbc,true', 'date_format:H:i'],
            'end' => ['nullable', 'date_format:H:i'],
            // Keys the film site defines (America/New_York, buy-tickets). The
            // site itself refuses one it does not offer; this only keeps
            // anything that is not shaped like a key from being sent at all.
            // Every public session on every film site has one; the theme
            // works the local time out from it.
            'time_zone' => ['nullable', 'required_if_accepted:published', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\/+\-. ]+$/'],
            'time_zone_manual' => ['nullable', 'string', 'max:100'],
            'ticket_link' => ['nullable', 'url:http,https', 'max:2000'],
            'facebook_link' => ['nullable', 'url:http,https', 'max:2000'],
            // The film site's map colours each pin by kind and breaks when a
            // published session has none, so a public session must have one.
            'kind' => ['nullable', 'required_if_accepted:published', 'string', 'max:100', 'regex:/^[a-z0-9_\-]+$/'],
            // The film site's schedule labels the session's button from this
            // and crashes the whole page when a public one has none.
            'button' => ['nullable', 'required_if_accepted:published', 'string', 'max:100', 'regex:/^[a-z0-9_\-]+$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            // An image in the film site's media library, by its id. The site
            // itself refuses anything that is not an image it holds.
            'hosted_by' => ['nullable', 'integer', 'min:1'],
        ], [
            'kind.required_if_accepted' => 'Choose the kind of show. The film site\'s map needs it to colour the pin.',
            'time_zone.required_if_accepted' => 'Choose the time zone. The film site works out the show\'s local time from it.',
            'button.required_if_accepted' => 'Choose the button on the schedule. The film site\'s schedule page breaks on a public session without one.',
            'date.required_unless' => 'Give the date, or tick "Date to be confirmed".',
            'start.required_unless' => 'Give the start time, or tick "Date to be confirmed".',
            'ticket_link.url' => 'The ticket link has to be a full web address, starting https://',
            'facebook_link.url' => 'The Facebook link has to be a full web address, starting https://',
        ]);

        // These land on a public page. Plain text only, whatever was typed or
        // pasted; the film site strips markup again on its side.
        foreach (['title', 'location', 'venue', 'time_zone_manual'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(preg_replace('/\s+/', ' ', strip_tags((string) $data[$field])));
            }
        }

        if ($data['title'] === '' || $data['location'] === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $data['location'] === '' ? 'location' : 'title' => 'This has to contain some plain text.',
            ]);
        }

        if ($data['tbc']) {
            // A show to be confirmed carries no date, so an old one cannot linger.
            $data['date'] = $data['start'] = $data['end'] = null;
        }

        return $data;
    }

    /**
     * Settle which film site this request is for. Cleared first, so a site left
     * over from an earlier request can never be the one written to.
     */
    private function useSite(Request $request, bool $orDefault = false): bool
    {
        $this->siteKey = null;
        $this->schedule = null;

        $asked = trim((string) $request->input('site', ''));

        if ($asked !== '' && $this->sites->has($asked)) {
            $this->siteKey = $asked;

            return true;
        }

        if ($orDefault && $asked === '') {
            $this->siteKey = $this->sites->default();

            return $this->siteKey !== null;
        }

        return false;
    }

    private function schedule(): WordPressScheduleService
    {
        return $this->schedule ??= $this->sites->schedules((string) $this->siteKey);
    }

    private function onSite(Request $request, callable $work): RedirectResponse
    {
        if (! $this->useSite($request)) {
            return back()->with('error', $this->siteProblem($request));
        }

        try {
            $message = $work();
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }

    /** onSite() for the chooser's JSON calls: the answer, or a message and an error status. */
    private function onSiteJson(Request $request, callable $work): JsonResponse
    {
        if (! $this->useSite($request)) {
            return response()->json(['message' => $this->siteProblem($request, 'so nothing was done')], 422);
        }

        try {
            return response()->json($work());
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    private function siteProblem(Request $request, string $consequence = 'so nothing was written'): string
    {
        $asked = trim((string) $request->input('site', ''));

        if ($asked === '') {
            return $this->sites->configured() === []
                ? 'No film site is connected yet, so there is nothing to show or save.'
                : 'That request did not say which film site it was for, '.$consequence.'. Reload the page and try again.';
        }

        if (isset($this->sites->all()[$asked])) {
            return $this->sites->label($asked).' is not connected yet — its address and application password '
                .'are not set on the server — '.$consequence.'.';
        }

        return "'{$asked}' is not a film site this app knows about, ".$consequence.'.';
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function cachedTaxonomies(): array
    {
        return Cache::remember(
            'schedule_taxonomies:'.$this->siteKey,
            now()->addMinutes(self::TAXONOMY_CACHE_MINUTES),
            fn () => $this->schedule()->taxonomies(),
        );
    }

    private function termId(string $taxonomy, ?string $value): ?int
    {
        if (blank($value)) {
            return null;
        }

        try {
            $terms = $this->cachedTaxonomies()[$taxonomy] ?? [];
        } catch (Throwable) {
            return null; // Reported by the deferred props; not worth failing the page here.
        }

        foreach ($terms as $term) {
            if (strcasecmp($term['slug'], $value) === 0 || strcasecmp($term['name'], $value) === 0) {
                return (int) $term['id'];
            }
        }

        return null;
    }
}
