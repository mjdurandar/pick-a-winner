<?php

namespace App\Http\Controllers;

use App\Services\WordPress\FilmSites;
use App\Services\WordPress\WordPressScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
        $hasSite = $this->useSite($request, orDefault: true);

        $filters = [
            'region' => $request->integer('region') ?: null,
            'season' => $request->integer('season') ?: null,
            'search' => trim((string) $request->query('search', '')) ?: null,
        ];

        // Without a season the list is every show the tour has ever run. Start
        // on this year's season when the site has one.
        if (! $request->has('season') && $hasSite) {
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
            // Each is a slow round trip to WordPress, so the page opens at once
            // and these arrive in a second request behind a spinner.
            'taxonomies' => Inertia::defer(fn () => $guard(fn () => $this->cachedTaxonomies(), ['region' => [], 'season' => [], 'area' => []]), 'wordpress'),
            'writable' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->isWritable(), false), 'wordpress'),
            'fields' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->fieldDefinitions(), []), 'wordpress'),
            'sessions' => Inertia::defer(fn () => $guard(fn () => $this->schedule()->sessions($filters), []), 'wordpress'),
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
            'time_zone' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_\/+\-. ]+$/'],
            'time_zone_manual' => ['nullable', 'string', 'max:100'],
            'ticket_link' => ['nullable', 'url:http,https', 'max:2000'],
            'facebook_link' => ['nullable', 'url:http,https', 'max:2000'],
            'kind' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_\-]+$/'],
            'button' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_\-]+$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ], [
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
