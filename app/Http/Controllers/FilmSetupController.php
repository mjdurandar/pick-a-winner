<?php

namespace App\Http\Controllers;

use App\Exceptions\FilmSiteException;
use App\Models\Events;
use App\Models\ExportLog;
use App\Models\FilmSiteCheck;
use App\Services\FilmSchedulePlanner;
use App\Services\FilmSiteComparisonService;
use App\Services\WordPress\FilmSites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The steps after a film's details: its website, its schedule.
 *
 * A film's website is its Film Site Check row (site, region, season). That is
 * the record Partners already reads to know which tour, region and season a
 * film is, so connecting it here is what lets Partners and Schedules open on
 * the film without anyone choosing filters again.
 */
class FilmSetupController extends Controller
{
    public function __construct(
        private readonly FilmSites $sites,
        private readonly FilmSiteComparisonService $comparison,
        private readonly FilmSchedulePlanner $planner,
    ) {}

    /** The regions and seasons on the film's website, for the Website step. */
    public function terms(Events $event): JsonResponse
    {
        $key = $this->planner->siteKey($event);

        if (! $key) {
            return response()->json(['message' => $this->noSite($event)], 422);
        }

        try {
            $terms = Cache::remember('film_site_terms:'.$key, now()->addMinutes(30),
                fn () => $this->comparison->taxonomies((string) $this->sites->url($key)));
        } catch (FilmSiteException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['regions' => $terms['regions'], 'seasons' => $terms['seasons']]);
    }

    /**
     * Record the film's region and season on its website.
     *
     * Which site is not asked: it is the link of the website the film belongs
     * to (Websites screen). Updates the film's existing Film Site Check rather
     * than adding a second, so there is one answer to "where is this film". A
     * new one starts paused: the daily site check is turned on from Film Site
     * Check once the schedule is filled in, not while it is being set up.
     */
    public function website(Request $request, Events $event): JsonResponse
    {
        $validated = $request->validate([
            'regions' => ['required', 'array', 'min:1'],
            'regions.*' => ['string', 'max:40', 'regex:/^[a-z0-9\-]+$/'],
            'season' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9\-]+$/'],
        ], [
            'regions.required' => 'Choose at least one region.',
            'season.required' => 'Choose the season.',
        ]);

        $key = $this->planner->siteKey($event);

        if (! $key) {
            return response()->json(['message' => $this->noSite($event)], 422);
        }

        $siteUrl = $this->comparison->normaliseSiteUrl((string) $this->sites->url($key));
        $region = collect($validated['regions'])->filter()->unique()->sort()->implode(',');

        $check = $this->planner->check($event);

        if ($check) {
            $check->update(['site_url' => $siteUrl, 'region' => $region, 'season' => $validated['season']]);
        } else {
            $check = FilmSiteCheck::create([
                'event_id' => $event->id,
                'site_url' => $siteUrl,
                'region' => $region,
                'season' => $validated['season'],
                'enabled' => false,
            ]);
        }

        ExportLog::recordActivity('update', [
            'target_type' => 'Events',
            'target_id' => (string) $event->id,
            'params' => [
                'model' => 'Events',
                'label' => "Set {$event->event_name} on {$this->sites->label($key)} to {$region} / {$validated['season']}",
            ],
        ]);

        return response()->json([
            'message' => 'Saved.',
            'website' => self::present($event, $check, $this->sites),
        ]);
    }

    private function noSite(Events $event): string
    {
        $website = $event->film;

        return match (true) {
            ! $website => 'Choose the website this film belongs to first (Details).',
            blank($website->website_url) => "{$website->name} has no link yet. Add it on the Websites screen.",
            default => "{$website->website_url} is not a film site this app can reach yet — its application password is not set on the server.",
        };
    }

    /** Which master-sheet locations the website does not list yet. */
    public function schedulePlan(Events $event): JsonResponse
    {
        try {
            return response()->json($this->planner->plan($event));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Add sessions for the chosen locations to the website's schedule. */
    public function addToSchedule(Request $request, Events $event): JsonResponse
    {
        $validated = $request->validate([
            'location_ids' => ['required', 'array', 'min:1', 'max:200'],
            'location_ids.*' => ['integer'],
            'publish' => ['required', 'boolean'],
        ], ['location_ids.required' => 'Tick at least one location to add.']);

        try {
            $result = $this->planner->add($event, $validated['location_ids'], (bool) $validated['publish']);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        ExportLog::recordActivity('create', [
            'target_type' => 'Events',
            'target_id' => (string) $event->id,
            'params' => [
                'model' => 'Events',
                'label' => sprintf('Added %d session(s) to the %s schedule from the master sheet', count($result['added']), $event->event_name),
                'sessions' => array_column($result['added'], 'title'),
            ],
        ]);

        return response()->json($result);
    }

    /** Add website sessions the master sheet does not have to the film's locations. */
    public function addToLocations(Request $request, Events $event): JsonResponse
    {
        $validated = $request->validate([
            'session_ids' => ['required', 'array', 'min:1', 'max:300'],
            'session_ids.*' => ['integer'],
        ], ['session_ids.required' => 'Tick at least one session to add.']);

        try {
            $result = $this->planner->addToLocations($event, $validated['session_ids']);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        ExportLog::recordActivity('create', [
            'target_type' => 'Events',
            'target_id' => (string) $event->id,
            'params' => [
                'model' => 'Events',
                'label' => sprintf('Added %d location(s) to %s from its website schedule', count($result['added']), $event->event_name),
                'locations' => $result['added'],
            ],
        ]);

        return response()->json($result);
    }

    /**
     * A film's website, for the page: the website it belongs to and its link,
     * whether this app can reach that site, and the region and season there.
     *
     * @return array<string, mixed>
     */
    /**
     * The film site a film's website is connected to, or null.
     *
     * Only the website's own link counts. A film with no website, or one whose
     * link is not a site this app can write to, has no Website, Schedule or
     * Partners step.
     */
    public static function connectedSite(Events $event, FilmSites $sites): ?string
    {
        return $sites->forUrl($event->film?->website_url);
    }

    public static function present(Events $event, ?FilmSiteCheck $check, FilmSites $sites): array
    {
        $website = $event->film;
        $key = $sites->forUrl($website?->website_url) ?? ($check ? $sites->forUrl($check->site_url) : null);

        return [
            'name' => $website?->name,
            'link' => $website?->website_url,
            'site' => $key,
            'site_label' => $key ? $sites->label($key) : null,
            'regions' => $check ? array_values(array_filter(explode(',', (string) $check->region))) : [],
            'season' => $check?->season,
            'check_enabled' => (bool) $check?->enabled,
            'connected' => self::connectedSite($event, $sites) !== null,
        ];
    }

    /**
     * Which of the film page's steps are done, for the stepper on every page
     * of it (the film page, and Partners opened from a film).
     *
     * @return array<string, bool>
     */
    public static function stepsDone(Events $event, FilmSites $sites): array
    {
        $check = FilmSiteCheck::where('event_id', $event->id)->orderBy('id')->first();
        $website = self::present($event, $check, $sites);

        return [
            'details' => true,
            'website' => $website['site'] !== null && filled($website['season']),
            'locations' => $event->locations()->exists(),
            'schedule' => false,
            'partners' => false,
            // Not a step: whether the Website, Schedule and Partners steps show.
            'connected' => $website['connected'],
        ];
    }
}
