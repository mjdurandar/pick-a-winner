<script setup>
import { ref, reactive, computed, watch, onUnmounted } from 'vue';
import { Head, Link, router, usePage, useForm } from '@inertiajs/vue3';
import FilmStepper from '@/Components/FilmStepper.vue';
import SchedulePlanPanel from '@/Components/SchedulePlanPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import MapPinPicker from '@/Components/MapPinPicker.vue';
import WordPressLoading from '@/Components/WordPressLoading.vue';
import Swal from 'sweetalert2';

/**
 * A film site's screening schedule, read and edited in place.
 *
 * Each row is a `session` on the tour's WordPress. The site's schedule pages
 * list sessions by region and season themselves, so saving here is what the
 * public schedule shows. Nothing is stored in this app.
 */
const props = defineProps({
    connections: { type: Array, default: () => [] },
    site: { type: String, default: null },
    siteError: { type: String, default: null },
    siteUrl: { type: String, default: null },
    filters: { type: Object, default: () => ({ region: null, season: null, search: null }) },
    // Opened from a film: its website, region and season are fixed to it.
    film: { type: Object, default: null },
    taxonomies: { type: Object, default: () => ({ region: [], season: [], area: [] }) },
    writable: { type: Boolean, default: false },
    fields: { type: [Object, Array], default: () => ({}) },
    sessions: { type: Array, default: () => [] },
    // The site's public schedule pages, each {link, regions[], seasons[]}.
    schedulePages: { type: Array, default: () => [] },
    loadError: { type: String, default: null },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});

// The sessions arrive in a second request (the film site is slow), so until
// then the prop is absent — the only way to tell "loading" from "none".
const loaded = computed(() => page.props.sessions !== undefined);

// -- which film site ----------------------------------------------------------

const connected = computed(() => props.connections.filter((c) => c.configured));
const currentSite = computed(() => props.site ?? '');
const siteLabel = computed(() => props.connections.find((c) => c.key === currentSite.value)?.label ?? '');

// Every write names the site, so nothing can land on another tour's schedule.
const r = (name, params = {}) => route(name, { ...params, site: currentSite.value });

function switchSite(key) {
    if (key === currentSite.value) return;
    // Region and season ids belong to the site being left; they are dropped.
    router.get(route('schedules.index'), { site: key }, { preserveScroll: true });
}

// -- filters ------------------------------------------------------------------

const region = ref(props.filters.region ?? '');
const season = ref(props.filters.season ?? '');
const search = ref(props.filters.search ?? '');

function reload() {
    loadingWhat.value = 'Loading the schedule…';
    router.get(route('schedules.index'), {
        // A film's schedule stays the film's: the server re-reads its
        // website, region and season from the film every time.
        film: props.film?.event_id || undefined,
        site: currentSite.value || undefined,
        region: region.value || undefined,
        // Sent even when empty: "All seasons" is a choice, not a missing value.
        season: season.value || '',
        search: search.value || undefined,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['sessions', 'filters', 'flash', 'errors', 'loadError'],
    });
}

watch([region, season], () => reload());

let searchTimer = null;
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => reload(), 350);
});

// -- loading overlay ----------------------------------------------------------

const loading = ref(false);
const loadingWhat = ref('Working…');

const stopStart = router.on('start', (e) => {
    if (e.detail.visit.async) return; // The deferred fetch has its own spinner.
    loading.value = true;
});
const stopFinish = router.on('finish', (e) => {
    if (e.detail.visit.async) return;
    loading.value = false;
    loadingWhat.value = 'Working…';
});
onUnmounted(() => { stopStart(); stopFinish(); });

// -- reading --------------------------------------------------------------------

const termName = (tax, id) => props.taxonomies?.[tax]?.find((t) => t.id === id)?.name ?? '';
const sortedTerms = (tax) => [...(props.taxonomies?.[tax] ?? [])].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
// Opened from a film, a session's region is one of the film's own regions (the
// ones ticked on its Website tab), plus the one it already has, if different.
const regionChoices = (current) => sortedTerms('region').filter((t) => !props.film?.region_ids?.length
    || props.film.region_ids.includes(t.id) || t.id === Number(current));
const seasons = computed(() => [...(props.taxonomies?.season ?? [])].sort((a, b) => b.name.localeCompare(a.name, undefined, { numeric: true })));

// -- a film's filters ---------------------------------------------------------
// The same as a film's Partners. The public sees a session only when it is
// published AND the site has a schedule page for its region and season:
//   Published    published and on a schedule page: live (the default)
//   Unpublished  published, but no page lists its region and season
//   Draft        a draft in WordPress: never shown
// Region narrows to one of the film's regions; Season asks the site again.
const SHOW = [
    { key: 'live', label: 'Published', hint: 'live on the website' },
    { key: 'unplaced', label: 'Unpublished', hint: 'no schedule page lists it' },
    { key: 'draft', label: 'Draft', hint: 'draft in WordPress' },
    { key: 'all', label: 'All', hint: '' },
];
const showFilter = ref('live');
const regionFilter = ref('');
const showLabel = computed(() => SHOW.find((o) => o.key === showFilter.value));
const filmRegions = computed(() => (props.film?.region_ids ?? []).map((id) => ({ id, name: termName('region', id) })));

const shownSessions = computed(() => {
    if (!props.film) return props.sessions;
    return props.sessions.filter((s) => {
        const onPage = !!schedulePageFor(s);
        if (showFilter.value === 'live' && !(s.published && onPage)) return false;
        if (showFilter.value === 'unplaced' && !(s.published && !onPage)) return false;
        if (showFilter.value === 'draft' && s.published) return false;
        if (regionFilter.value && s.region !== Number(regionFilter.value)) return false;
        return true;
    });
});

const today = new Date().toISOString().slice(0, 10);
const upcoming = computed(() => shownSessions.value.filter((s) => s.tbc || !s.date || s.date >= today));
const past = computed(() => shownSessions.value.filter((s) => !s.tbc && s.date && s.date < today).reverse());
const missingDetails = computed(() => props.sessions.filter((s) => !s.has_details).length);

function formatDate(d) {
    if (!d) return '';
    const [y, m, day] = d.split('-').map(Number);
    return new Date(y, m - 1, day).toLocaleDateString('en-AU', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
}

function formatTime(t) {
    if (!t) return '';
    const [h, m] = t.split(':').map(Number);
    return new Date(2000, 0, 1, h, m).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
}

// The site's own choices (from the plugin), falling back to whatever labels
// the sessions themselves carry when the plugin is not there to say.
function choicesFor(field, valueKey, labelKey) {
    const fromSite = props.fields?.[field]?.choices;
    if (fromSite && typeof fromSite === 'object' && Object.keys(fromSite).length) {
        return Object.entries(fromSite).map(([value, label]) => ({ value, label }));
    }
    const seen = new Map();
    props.sessions.forEach((s) => {
        if (s[valueKey]) seen.set(s[valueKey], s[labelKey] || s[valueKey]);
    });
    return [...seen].map(([value, label]) => ({ value, label }));
}

const timeZones = computed(() => choicesFor('date_time_zone', 'time_zone', 'time_zone_label'));
const kinds = computed(() => choicesFor('kind', 'kind', 'kind_label'));
const buttons = computed(() => choicesFor('status', 'button', 'button_label'));

const labelOf = (list, value) => list.find((c) => c.value === value)?.label ?? value ?? '';

// A session saved before the site's list changed can hold a value the list no
// longer offers (an old "AEST" time zone). Offered as-is, so opening and saving
// it does not quietly blank the field.
const withCurrent = (list, value) => (value && !list.some((c) => c.value === value)
    ? [{ value, label: `${value} (current)` }, ...list]
    : list);

const buttonTone = (key) => ({
    'buy-tickets': 'bg-emerald-50 text-emerald-800',
    'coming-soon': 'bg-amber-50 text-amber-800',
    'contact-host': 'bg-sky-50 text-sky-800',
}[key] ?? 'bg-gray-100 text-gray-700');

// Where a session shows on the site: the schedule page for its region and
// season. (A session's own address only redirects to the home page.)
const schedulePageFor = (s) => props.schedulePages.find((pg) => pg.regions.includes(s.region) && pg.seasons.includes(s.season)) ?? null;

// Opened with a throwaway query, so the site's page cache serves the page as it
// is now, straight after a save, not a copy from before it.
const openFresh = (url) => window.open(`${url}${url.includes('?') ? '&' : '?'}win=${Date.now()}`, '_blank', 'noopener');

const adminUrl = (s) => (props.siteUrl ? `${props.siteUrl}/wp-admin/post.php?post=${s.id}&action=edit` : null);

// -- editing ----------------------------------------------------------------------

const showForm = ref(false);
const editing = ref(null); // the session being edited, or null for a new one
const titleTouched = ref(false);

const form = useForm({
    title: '',
    published: true,
    region: '',
    season: '',
    area: '',
    location: '',
    venue: '',
    tbc: false,
    date: '',
    start: '',
    end: '',
    time_zone: '',
    time_zone_manual: '',
    ticket_link: '',
    facebook_link: '',
    kind: '',
    button: '',
    latitude: '',
    longitude: '',
    hosted_by: null,
});

// -- host logo --------------------------------------------------------------------
//
// The logo lives in the film site's media library, never here: an upload goes
// straight on to WordPress, and the session stores only which image it is.

// Plugin 0.2.0 and later. An older copy shows the logo but would ignore a new one.
const logoWritable = computed(() => props.fields?.hosted_by?.read_only === false);
const logoUrl = ref(null);
const logoBusy = ref(false);
const logoError = ref('');
const logoInput = ref(null);

function errorText(e, fallback) {
    const data = e?.response?.data;
    return data?.errors ? Object.values(data.errors).flat()[0] : data?.message || fallback;
}

async function uploadLogo(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;

    logoBusy.value = true;
    logoError.value = '';
    try {
        const body = new FormData();
        body.append('file', file);
        const { data } = await window.axios.post(r('schedules.media.upload'), body);
        form.hosted_by = data.id;
        logoUrl.value = data.url;
        library.items = [data, ...library.items.filter((m) => m.id !== data.id)];
    } catch (e) {
        logoError.value = errorText(e, 'The logo could not be uploaded.');
    } finally {
        logoBusy.value = false;
    }
}

function removeLogo() {
    form.hosted_by = null;
    logoUrl.value = null;
}

// The site's media library, a page at a time.
const library = ref({ open: false, items: [], page: 0, pages: 0, search: '', loading: false, error: '' }).value;

async function loadLibrary(reset = false) {
    if (library.loading) return;
    library.loading = true;
    library.error = '';
    try {
        const page = reset ? 1 : library.page + 1;
        const { data } = await window.axios.get(r('schedules.media', { search: library.search || undefined, page }));
        library.items = reset ? data.items : [...library.items, ...data.items];
        library.page = data.page;
        library.pages = data.pages;
    } catch (e) {
        library.error = errorText(e, 'The media library could not be read.');
    } finally {
        library.loading = false;
    }
}

function toggleLibrary() {
    library.open = !library.open;
    if (library.open && !library.items.length) loadLibrary(true);
}

let librarySearchTimer = null;
function searchLibrary() {
    clearTimeout(librarySearchTimer);
    librarySearchTimer = setTimeout(() => loadLibrary(true), 350);
}

function chooseLogo(m) {
    form.hosted_by = m.id;
    logoUrl.value = m.url;
    library.open = false;
}

// -- map pin ------------------------------------------------------------------------
//
// The film site's schedule map puts each session at these coordinates.

const place = ref({ busy: false, error: '', results: [] }).value;

const placeQuery = computed(() => [form.venue, form.location, termName('region', Number(form.region))]
    .map((x) => (x ?? '').toString().trim())
    .filter(Boolean)
    .join(', '));

async function findPlace() {
    if (!placeQuery.value) {
        place.error = 'Type the town (and venue) first.';
        return;
    }
    place.busy = true;
    place.error = '';
    place.results = [];
    try {
        let { data } = await window.axios.get(route('schedules.geocode', { q: placeQuery.value }));
        // A venue the map does not know: fall back to the town.
        if (!data.results.length && form.venue) {
            const town = [form.location, termName('region', Number(form.region))].filter(Boolean).join(', ');
            ({ data } = await window.axios.get(route('schedules.geocode', { q: town })));
            if (data.results.length) place.error = 'The venue is not on the map, so these are for the town. Click the map to place the pin on the venue.';
        }
        if (!data.results.length) {
            place.error = 'Nothing found. Click the spot on the map instead.';
        } else if (data.results.length === 1) {
            pickPlace(data.results[0]);
        } else {
            place.results = data.results;
        }
    } catch (e) {
        place.error = errorText(e, 'The map search did not answer. Click the spot on the map instead.');
    } finally {
        place.busy = false;
    }
}

function pickPlace(p) {
    form.latitude = p.latitude;
    form.longitude = p.longitude;
    place.results = [];
}

function clearPin() {
    form.latitude = '';
    form.longitude = '';
}

function resetExtras(s = null) {
    logoUrl.value = s?.hosted_by_url ?? null;
    logoError.value = '';
    library.open = false;
    place.error = '';
    place.results = [];
}

function openNew() {
    editing.value = null;
    copyOf.value = null;
    titleTouched.value = false;
    form.reset();
    form.clearErrors();
    // Start from what is being looked at: a new 2026 Australia show most likely.
    // From a film: its (first) region. A film across several regions filters
    // on all of them, which is not one a session can be in.
    form.region = props.film ? (props.film.region_ids?.[0] ?? '') : (region.value || '');
    form.season = season.value || '';
    form.published = true;
    resetExtras();
    showForm.value = true;
}

function openEdit(s) {
    editing.value = s;
    copyOf.value = null;
    titleTouched.value = true;
    form.clearErrors();
    fill(s);
    resetExtras(s);
    showForm.value = true;
}

// A new session that starts as a copy of another: the same tour stop run by
// another host, or the same venue on another night. Nothing is written until
// "Add to schedule", and the original is never touched.
const copyOf = ref(null);

function openDuplicate(s) {
    editing.value = null;
    copyOf.value = s;
    // The title follows the town again, so a new town renames the copy.
    titleTouched.value = false;
    form.clearErrors();
    fill(s);
    resetExtras(s);
    showForm.value = true;
}

const same = (a, b) => (a ?? '').toString().trim() === (b ?? '').toString().trim();

// The copy has a new town or venue but the pin is still the original's.
const pinIsTheOriginals = computed(() => {
    const o = copyOf.value;
    return !!o && form.latitude !== '' && same(form.latitude, o.latitude) && same(form.longitude, o.longitude)
        && (!same(form.location, o.location) || !same(form.venue, o.venue));
});

// Saved as it stands, the copy would be the same show listed twice.
const copyUnchanged = computed(() => {
    const o = copyOf.value;
    return !!o && same(form.location, o.location) && same(form.venue, o.venue)
        && form.tbc === o.tbc && same(form.date, o.date) && same(form.start, o.start)
        && same(form.region, o.region) && same(form.season, o.season);
});

function fill(s) {
    Object.assign(form, {
        title: s.title ?? '',
        published: s.published,
        region: s.region ?? '',
        season: s.season ?? '',
        area: s.area ?? '',
        location: s.location ?? '',
        venue: s.venue ?? '',
        tbc: s.tbc,
        date: s.date ?? '',
        start: s.start ?? '',
        end: s.end ?? '',
        time_zone: s.time_zone ?? '',
        time_zone_manual: s.time_zone_manual ?? '',
        ticket_link: s.ticket_link ?? '',
        facebook_link: s.facebook_link ?? '',
        kind: s.kind ?? '',
        button: s.button ?? '',
        latitude: s.latitude ?? '',
        longitude: s.longitude ?? '',
        hosted_by: s.hosted_by ?? null,
    });
}

// The site names sessions "Town - 2026". Kept in step with the town and the
// season until the title is typed in by hand.
watch(() => [form.location, form.season], () => {
    if (titleTouched.value || editing.value) return;
    const yr = termName('season', Number(form.season));
    form.title = [form.location.trim(), yr].filter(Boolean).join(' - ');
});

// What the film site needs before a session can be public. WordPress marks
// none of these required, but the theme expects every public session to have
// them (every live one does), and a missing button or time zone has taken a
// whole schedule page down. Checked here so the admin is told in plain words
// before anything is sent; the server checks the same again.
const neededForPublic = computed(() => [
    [!form.region, 'Region'],
    [!form.season, 'Season'],
    [!String(form.location ?? '').trim(), 'Town'],
    [!form.tbc && !form.date, 'Date (or tick "Date to be confirmed")'],
    [!form.tbc && !form.start, 'Start time (or tick "Date to be confirmed")'],
    [!form.time_zone, 'Time zone'],
    [!form.kind, 'Kind of show'],
    [!form.button, 'Button on the schedule'],
].filter(([missing]) => missing).map(([, label]) => label));

const noPin = computed(() => form.latitude === '' || form.latitude === null || form.longitude === '' || form.longitude === null);

async function checkBeforeSave() {
    if (form.published && neededForPublic.value.length) {
        const res = await Swal.fire({
            title: 'Not ready for the public schedule',
            html: 'The film site needs these before this show can be public:<ul style="text-align:left;margin:12px auto 0;max-width:22rem;list-style:disc;padding-left:1.25rem">'
                + neededForPublic.value.map((l) => `<li>${l}</li>`).join('')
                + '</ul><p style="margin-top:12px;font-size:13px;color:#6b7280">Fill them in, or save it as a draft the public cannot see and finish it later.</p>',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Save as a draft',
            cancelButtonText: 'Go back and fill them in',
            confirmButtonColor: '#111827',
        });
        if (!res.isConfirmed) return false;
        form.published = false;
    }

    if (form.published && noPin.value) {
        const res = await Swal.fire({
            title: 'No map pin',
            text: 'Every show on the film site has a pin on the schedule map. Without one this show will not appear on the map. Use "Find on map" to add it, or save without a pin.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Save without a pin',
            cancelButtonText: 'Go back and add a pin',
        });
        if (!res.isConfirmed) return false;
    }

    return true;
}

async function save() {
    if (!(await checkBeforeSave())) return;

    if (copyUnchanged.value) {
        const ok = await Swal.fire({
            title: 'Same as the original',
            text: `This copy has the same town, venue and date as ${copyOf.value.title}, so the schedule would list that show twice. Add it anyway?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Add anyway',
            cancelButtonText: 'Go back and change it',
        });
        if (!ok.isConfirmed) return;
    }

    const payload = ({ hosted_by, ...data }) => ({
        ...data,
        // Sent only where the site can take it, so an older plugin's sessions
        // keep their logo rather than having it cleared.
        ...(logoWritable.value ? { hosted_by: hosted_by || null } : {}),
        region: data.region || null,
        season: data.season || null,
        area: data.area || null,
        date: data.tbc ? null : data.date || null,
        start: data.tbc ? null : data.start || null,
        end: data.tbc ? null : data.end || null,
        latitude: data.latitude === '' ? null : data.latitude,
        longitude: data.longitude === '' ? null : data.longitude,
    });

    loadingWhat.value = editing.value ? 'Saving to the film site…' : 'Adding to the film site…';
    // Taken now: what was added, for the WIN locations question afterwards.
    const added = editing.value ? null : { title: form.title, ...winQuery() };
    const opts = {
        preserveScroll: true,
        only: ['sessions', 'flash', 'errors', 'loadError'],
        onSuccess: () => {
            if (page.props.flash?.error) return;
            showForm.value = false;
            if (added) openWin(added);
        },
        // Some fields sit in a folded section, so list every problem at once
        // rather than leave a red line where nobody is looking.
        onError: (errors) => {
            const list = [...new Set(Object.values(errors))];
            Swal.fire({
                title: 'Not saved',
                html: '<ul style="text-align:left;margin:0 auto;max-width:26rem;list-style:disc;padding-left:1.25rem">'
                    + list.map((m) => `<li>${String(m).replace(/</g, '&lt;')}</li>`).join('') + '</ul>',
                icon: 'error',
            });
        },
    };

    if (editing.value) {
        form.transform(payload).post(r('schedules.update', { session: editing.value.id }), opts);
    } else {
        form.transform(payload).post(r('schedules.store'), opts);
    }
}

// -- WIN locations ------------------------------------------------------------------
//
// A show just added to the film site can also be a location in WIN. The app
// checks the event first: the same show (name, date and time all the same)
// is never added twice, and a look-alike is shown side by side so someone
// decides whether it is really a different show.

const termSlug = (tax, id) => props.taxonomies?.[tax]?.find((t) => t.id === Number(id))?.slug ?? '';

function winQuery() {
    return {
        location: form.location,
        venue: form.venue,
        area_name: termName('area', Number(form.area)),
        region_name: termName('region', Number(form.region)),
        region_slug: termSlug('region', form.region),
        season_name: termName('season', Number(form.season)),
        tbc: form.tbc ? 1 : 0,
        date: form.tbc ? '' : form.date,
        start: form.tbc ? '' : form.start,
        kind: form.kind,
    };
}

const win = reactive({
    open: false,
    loading: false,
    saving: false,
    error: '',
    title: '',
    query: {},
    events: [],
    eventId: '',
    suggested: false,
    categories: [],
    countries: [],
    exact: null,
    similar: [],
    fields: { name: '', date: '', time: '', state: '', country: '', category: '' },
    dateTba: false,
    timeTba: false,
});

async function openWin(added) {
    const { title, ...query } = added;
    Object.assign(win, { open: true, title, query, error: '', exact: null, similar: [], eventId: '', suggested: false });
    await checkWin();
}

async function checkWin(eventId = null) {
    win.loading = true;
    win.error = '';
    try {
        const { data } = await window.axios.get(r('schedules.win-location'), {
            params: { ...win.query, ...(eventId ? { event_id: eventId } : {}) },
        });
        Object.assign(win, {
            events: data.events,
            eventId: data.event_id ?? '',
            suggested: data.suggested,
            categories: data.categories,
            countries: data.countries,
            exact: data.exact,
            similar: data.similar,
        });
        win.fields = { ...data.proposal };
        win.dateTba = data.proposal.date === 'TBA';
        win.timeTba = data.proposal.time === 'TBA';
    } catch (e) {
        win.error = errorText(e, 'WIN locations could not be checked.');
    } finally {
        win.loading = false;
    }
}

function chooseWinEvent(id) {
    win.eventId = id;
    if (id) checkWin(id);
    else Object.assign(win, { exact: null, similar: [], suggested: false });
}

const winEventName = computed(() => win.events.find((e) => e.id === Number(win.eventId))?.name ?? '');

// A cell of an existing location that differs from the new one.
const differs = (loc, key) => (loc[key] ?? '').toString().trim().toLowerCase() !== (win.fields[key] ?? '').toString().trim().toLowerCase();

async function addWin() {
    win.saving = true;
    win.error = '';
    try {
        const { data } = await window.axios.post(r('schedules.win-location.store'), {
            event_id: win.eventId || null,
            ...win.fields,
            date: win.dateTba ? 'TBA' : win.fields.date,
            time: win.timeTba ? 'TBA' : win.fields.time,
            // Only once the look-alikes have been on screen.
            confirm_duplicate: win.similar.length > 0,
        });
        win.saving = false;
        // Shown while this box is still open: a closing dialog takes its
        // pop-up down with it.
        const next = await Swal.fire({
            title: 'Added to WIN locations',
            text: `${data.location.name} is now a location in ${winEventName.value}.`,
            icon: 'success',
            showCancelButton: true,
            confirmButtonText: 'Done',
            cancelButtonText: 'Open the locations',
        });
        win.open = false;
        if (next.dismiss === Swal.DismissReason.cancel) router.visit(data.url);
    } catch (e) {
        const data = e?.response?.data;
        if (e?.response?.status === 409) {
            // Someone added it meanwhile, or the edited name now matches one.
            win.exact = data.exact ?? null;
            win.similar = data.similar ?? [];
        }
        win.error = errorText(e, 'The location could not be added.');
    } finally {
        win.saving = false;
    }
}

// The edit form is a native dialog, which sits above the page's loading
// overlay, so the bin button shows its own spinner while the site works.
const trashing = ref(false);

async function trash() {
    const s = editing.value;
    if (!s) return;
    const ok = await Swal.fire({
        title: `Remove ${s.title}?`,
        text: 'It comes off the public schedule and goes to the bin on the film site, where it can be restored for 30 days.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Move to bin',
        confirmButtonColor: '#dc2626',
    });
    if (!ok.isConfirmed) return;

    loadingWhat.value = 'Removing from the film site…';
    trashing.value = true;
    router.delete(r('schedules.destroy', { session: s.id }), {
        preserveScroll: true,
        only: ['sessions', 'flash', 'errors', 'loadError'],
        onSuccess: () => {
            if (!page.props.flash?.error) showForm.value = false;
        },
        onFinish: () => { trashing.value = false; },
    });
}
</script>

<template>
    <Head title="Schedules" />

    <Teleport to="body">
        <WordPressLoading v-if="loading" overlay :title="loadingWhat" />
    </Teleport>

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-end gap-4">
                <div class="min-w-0 flex-1">
                    <Link v-if="film" :href="route('events.index')" class="text-xs font-semibold text-gray-500 hover:text-gray-700">&larr; Films</Link>
                    <p v-else class="truncate text-xs font-semibold text-gray-500">
                        <span v-if="siteLabel">{{ siteLabel }} · </span>
                        <template v-if="loaded">{{ sessions.length }} session{{ sessions.length === 1 ? '' : 's' }}</template>
                        <template v-else-if="!siteError">loading…</template>
                    </p>
                    <h2 class="truncate text-2xl font-extrabold tracking-tight text-gray-900">{{ film ? film.event_name : 'Schedules' }}</h2>
                </div>

                <span
                    v-if="loaded && !siteError && !loadError"
                    class="rounded-full px-3 py-1 text-xs font-bold"
                    :class="writable ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'"
                >
                    {{ writable ? 'Live — saves go to the film site' : 'Read only on this site' }}
                </span>

                <button
                    v-if="loaded && writable && !loadError && !siteError"
                    type="button" @click="openNew"
                    class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105"
                >
                    New session
                </button>
            </div>
        </template>

        <div class="mx-auto max-w-full space-y-4 px-4 py-6 sm:px-6 lg:px-8">
            <!-- Opened from a film: this is its Schedule step. -->
            <FilmStepper v-if="film" :event-id="film.event_id" current="schedule" :done="film.steps ?? {}" />

            <div v-if="flash.success" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                {{ flash.error }}
            </div>

            <!-- Opened from a film: no choosing, the film says which -->
            <div v-if="film" class="space-y-3 rounded-xl bg-white p-4 shadow-card">
                <div class="flex flex-wrap items-center gap-3">
                    <p class="min-w-0 flex-1 text-sm text-gray-700">
                        Sessions on <b>{{ siteLabel || 'the website' }}</b>:
                        <b>{{ showLabel.label.toLowerCase() }}</b><template v-if="showLabel.hint"> ({{ showLabel.hint }})</template>, in
                        <b>{{ regionFilter ? termName('region', Number(regionFilter)) : (filmRegions.map((r) => r.name).filter(Boolean).join(', ') || film.regions) }}</b>,
                        <b>{{ season ? termName('season', Number(season)) || film.season : 'any season' }}</b>
                        <span v-if="loaded" class="text-gray-500">· {{ shownSessions.length }} of {{ sessions.length }} session{{ sessions.length === 1 ? '' : 's' }}</span>
                    </p>
                    <Link :href="route('schedules.index')" class="text-xs font-semibold text-[#0B7A8A] underline">See every schedule</Link>
                </div>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    <select v-model="showFilter" aria-label="Show" class="h-10 w-full rounded-lg border-gray-200 text-sm font-semibold focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                        <option v-for="o in SHOW" :key="o.key" :value="o.key">{{ o.label }}{{ o.hint ? ` — ${o.hint}` : '' }}</option>
                    </select>
                    <select v-model="regionFilter" aria-label="Region" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                        <option value="">All film regions</option>
                        <option v-for="r in filmRegions" :key="r.id" :value="r.id">{{ r.name || `Region ${r.id}` }}</option>
                    </select>
                    <select v-model="season" aria-label="Season" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                        <option value="">Any season</option>
                        <option v-for="t in seasons" :key="t.id" :value="t.id">{{ t.name }}{{ t.id === film.season_id ? ' (this film)' : '' }}</option>
                    </select>
                    <input
                        v-model="search" type="search" placeholder="Town or venue…" aria-label="Search sessions"
                        class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                    />
                </div>
            </div>

            <!-- The master sheet against this schedule, from the film page. -->
            <SchedulePlanPanel
                v-if="film && loaded && writable && !siteError && !loadError"
                :event-id="film.event_id" :site-label="siteLabel || 'the website'"
                @added="router.reload({ only: ['sessions', 'loadError'] })"
            />

            <!-- Site and filters -->
            <div v-else-if="!film" class="grid gap-3 rounded-xl bg-white p-4 shadow-card sm:grid-cols-2 lg:grid-cols-4">
                <label class="block">
                    <span class="mb-1 block text-xs font-bold text-gray-600">Film site</span>
                    <select
                        :value="currentSite" @change="switchSite($event.target.value)"
                        class="h-10 w-full rounded-lg border-gray-200 text-sm font-semibold text-gray-900 focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                    >
                        <option v-if="!currentSite" value="" disabled>Choose a film site</option>
                        <option v-for="c in connections" :key="c.key" :value="c.key" :disabled="!c.configured">
                            {{ c.label }}{{ c.configured ? '' : ' — not connected' }}
                        </option>
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-bold text-gray-600">Region</span>
                    <select v-model="region" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                        <option value="">All regions</option>
                        <option v-for="t in sortedTerms('region')" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-bold text-gray-600">Season</span>
                    <select v-model="season" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                        <option value="">All seasons</option>
                        <option v-for="t in seasons" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block text-xs font-bold text-gray-600">Search</span>
                    <input
                        v-model="search" type="search" placeholder="Town or venue…"
                        class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                    />
                </label>
                <p v-if="connected.length < connections.length" class="text-xs text-gray-500 sm:col-span-2 lg:col-span-4">
                    A site shows as not connected until its address and application password are set on the server.
                </p>
            </div>

            <div v-if="siteError" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">{{ siteError }}</p>
            </div>

            <div v-if="loadError" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">Could not read the schedule from the film site.</p>
                <p class="mt-1">{{ loadError }}</p>
            </div>

            <!-- Read only: the plugin is what lets the app see and save the fields. -->
            <div v-if="loaded && !writable && !loadError && !siteError" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <p class="font-semibold">This site can be read but not edited from here yet.</p>
                <p class="mt-1">
                    The Win App Schedules plugin is not installed on {{ siteLabel || 'this site' }}. Until it is, only
                    upcoming shows carry their date and venue<template v-if="missingDetails">, so
                    {{ missingDetails }} of these show their name only</template>. Installing it (Plugins → Add New →
                    Upload Plugin, file in <code class="rounded bg-amber-100 px-1">integrations/wordpress/win-app-schedules</code>)
                    switches on full details and editing.
                </p>
            </div>

            <!-- Loading -->
            <WordPressLoading v-if="!loaded && !siteError" :title="`Loading the schedule from ${siteLabel || 'the film site'}…`" />

            <template v-if="loaded && !siteError && !loadError">
                <div v-if="!shownSessions.length" class="rounded-xl bg-white p-10 text-center text-sm text-gray-500 shadow-card">
                    No sessions match these filters.
                    <button v-if="film && showFilter !== 'all'" type="button" @click="showFilter = 'all'" class="mt-1 block w-full font-semibold text-[#0B7A8A] underline">Show all sessions</button>
                </div>

                <!-- Upcoming, then past -->
                <section v-for="block in [{ key: 'up', title: 'Upcoming and to be confirmed', list: upcoming }, { key: 'past', title: 'Past', list: past }]" :key="block.key">
                    <template v-if="block.list.length">
                        <h3 class="mb-2 mt-2 text-xs font-bold uppercase tracking-wider text-gray-500">
                            {{ block.title }} · {{ block.list.length }}
                        </h3>
                        <div class="overflow-hidden rounded-xl bg-white shadow-card">
                            <div
                                v-for="s in block.list" :key="s.id"
                                class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-gray-100 px-4 py-3 last:border-b-0"
                            >
                                <!-- When -->
                                <div class="w-full shrink-0 sm:w-48">
                                    <template v-if="s.tbc">
                                        <p class="text-sm font-bold text-gray-900">Date to be confirmed</p>
                                    </template>
                                    <template v-else-if="s.date">
                                        <p class="text-sm font-bold text-gray-900">{{ formatDate(s.date) }}</p>
                                        <p class="text-xs text-gray-500">
                                            {{ formatTime(s.start) }}<template v-if="s.end"> – {{ formatTime(s.end) }}</template>
                                            <template v-if="s.time_zone_label || s.time_zone"> · {{ s.time_zone_label || labelOf(timeZones, s.time_zone) }}</template>
                                        </p>
                                    </template>
                                    <p v-else class="text-sm text-gray-400">No date{{ s.has_details ? '' : ' (needs the plugin)' }}</p>
                                </div>

                                <!-- Where -->
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-bold text-gray-900">
                                        {{ s.location || s.title }}
                                        <span v-if="!s.published" class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-bold text-gray-600">{{ s.post_status === 'future' ? 'Scheduled' : 'Draft' }}</span>
                                    </p>
                                    <p class="truncate text-xs text-gray-500">
                                        {{ s.venue || '—' }}
                                        <template v-if="termName('area', s.area)"> · {{ termName('area', s.area) }}</template>
                                        <template v-if="!region && termName('region', s.region)"> · {{ termName('region', s.region) }}</template>
                                    </p>
                                </div>

                                <!-- Button the public sees -->
                                <span
                                    v-if="s.button"
                                    class="shrink-0 rounded-full px-2.5 py-1 text-xs font-bold"
                                    :class="buttonTone(s.button)"
                                >{{ s.button_label || labelOf(buttons, s.button) }}</span>

                                <div class="flex shrink-0 items-center gap-2">
                                    <a
                                        v-if="s.published && schedulePageFor(s)" :href="schedulePageFor(s).link" target="_blank" rel="noopener"
                                        @click.prevent="openFresh(schedulePageFor(s).link)"
                                        :title="`Open ${schedulePageFor(s).title} on the website`"
                                        class="h-9 rounded-lg px-3 text-sm font-semibold leading-9 text-[#0B7A8A] hover:bg-[#ECFAFD]"
                                    >View on site</a>
                                    <span
                                        v-else-if="!s.published" title="A draft is not on the website. Publish it to see it there."
                                        class="h-9 px-3 text-sm font-semibold leading-9 text-gray-300"
                                    >View on site</span>
                                    <button
                                        v-if="writable && s.has_details" type="button" @click="openDuplicate(s)"
                                        title="Start a new session from a copy of this one"
                                        class="h-9 rounded-lg border border-gray-200 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50"
                                    >Duplicate</button>
                                    <button
                                        v-if="writable" type="button" @click="openEdit(s)"
                                        class="h-9 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105"
                                    >Edit</button>
                                    <a
                                        v-else-if="adminUrl(s)" :href="adminUrl(s)" target="_blank" rel="noopener"
                                        class="h-9 rounded-lg border border-gray-200 px-3 text-sm font-semibold leading-9 text-gray-700 hover:bg-gray-50"
                                    >Edit in WordPress</a>
                                </div>
                            </div>
                        </div>
                    </template>
                </section>
            </template>

            <!-- A film's steps: back to its master sheet, on to its partners. -->
            <div v-if="film" class="flex flex-wrap items-center justify-end gap-3">
                <Link :href="route('events.show', { event: film.event_id, step: 'locations' })" class="mr-auto text-sm font-semibold text-gray-600 hover:text-gray-900">&larr; Locations</Link>
                <Link :href="route('sponsorDashboard.index', { film: film.event_id })" class="h-10 rounded-lg border border-gray-200 bg-white px-4 text-sm font-semibold leading-10 text-gray-700 hover:bg-gray-50">Not now</Link>
                <Link :href="route('sponsorDashboard.index', { film: film.event_id })" class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold leading-10 text-[#06242A] hover:brightness-105">Next: Partners &rarr;</Link>
            </div>
        </div>

        <!-- New / edit -->
        <Modal :show="showForm" max-width="3xl" :title="editing ? `Edit ${editing.title}` : copyOf ? `New session, copied from ${copyOf.title}` : 'New session'" @close="showForm = false">
            <form id="session-form" @submit.prevent="save" class="space-y-5 px-6 py-5">
                <p class="rounded-lg bg-[#ECFAFD] px-3 py-2 text-xs text-[#0B5563]">
                    Saves straight to <strong>{{ siteLabel }}</strong>. The schedule page for this region and season lists
                    it automatically.
                </p>
                <p v-if="copyOf" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    Everything below is copied from <strong>{{ copyOf.title }}</strong>. Change what is different for this
                    show (town, venue, date, ticket link, map pin, host logo), then press Add to schedule. The original is
                    not changed.
                </p>

                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Town or city *</span>
                        <input v-model="form.location" type="text" placeholder="e.g. Newstead" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                        <span v-if="form.errors.location" class="mt-1 block text-xs text-red-600">{{ form.errors.location }}</span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Venue</span>
                        <input v-model="form.venue" type="text" placeholder="e.g. Newstead Brewing" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                        <span v-if="form.errors.venue" class="mt-1 block text-xs text-red-600">{{ form.errors.venue }}</span>
                    </label>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Region *</span>
                        <select v-model="form.region" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Choose…</option>
                            <option v-for="t in regionChoices(form.region)" :key="t.id" :value="t.id">{{ t.name }}</option>
                        </select>
                        <span v-if="form.errors.region" class="mt-1 block text-xs text-red-600">{{ form.errors.region }}</span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Season *</span>
                        <select v-model="form.season" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Choose…</option>
                            <option v-for="t in seasons" :key="t.id" :value="t.id">{{ t.name }}</option>
                        </select>
                        <span v-if="form.errors.season" class="mt-1 block text-xs text-red-600">{{ form.errors.season }}</span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">State / area</span>
                        <select v-model="form.area" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">None</option>
                            <option v-for="t in sortedTerms('area')" :key="t.id" :value="t.id">{{ t.name }}</option>
                        </select>
                    </label>
                </div>

                <div class="rounded-xl border border-gray-200 p-4">
                    <label class="flex items-center gap-2 text-sm font-semibold text-gray-800">
                        <input v-model="form.tbc" type="checkbox" class="rounded border-gray-300 text-[#0B7A8A] focus:ring-[#16C3D9]" />
                        Date to be confirmed
                    </label>
                    <div v-if="!form.tbc" class="mt-3 grid gap-4 sm:grid-cols-3">
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Date *</span>
                            <input v-model="form.date" type="date" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span v-if="form.errors.date" class="mt-1 block text-xs text-red-600">{{ form.errors.date }}</span>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Starts *</span>
                            <input v-model="form.start" type="time" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span v-if="form.errors.start" class="mt-1 block text-xs text-red-600">{{ form.errors.start }}</span>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Ends</span>
                            <input v-model="form.end" type="time" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                        </label>
                    </div>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Time zone{{ form.published ? ' *' : '' }}</span>
                            <select v-model="form.time_zone" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                                <option value="">Not set</option>
                                <option v-for="z in withCurrent(timeZones, form.time_zone)" :key="z.value" :value="z.value">{{ z.label }}</option>
                            </select>
                            <span v-if="form.errors.time_zone" class="mt-1 block text-xs text-red-600">{{ form.errors.time_zone }}</span>
                        </label>
                        <p class="self-end pb-2 text-xs text-gray-500">The time is the venue's local time, as the audience sees it.</p>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Button on the schedule{{ form.published ? ' *' : '' }}</span>
                        <select v-model="form.button" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Not set</option>
                            <option v-for="b in withCurrent(buttons, form.button)" :key="b.value" :value="b.value">{{ b.label }}</option>
                        </select>
                        <span v-if="form.errors.button" class="mt-1 block text-xs text-red-600">{{ form.errors.button }}</span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Kind of show{{ form.published ? ' *' : '' }}</span>
                        <select v-model="form.kind" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Not set</option>
                            <option v-for="k in withCurrent(kinds, form.kind)" :key="k.value" :value="k.value">{{ k.label }}</option>
                        </select>
                        <span v-if="form.errors.kind" class="mt-1 block text-xs text-red-600">{{ form.errors.kind }}</span>
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Ticket / booking link</span>
                        <input v-model="form.ticket_link" type="url" placeholder="https://" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                        <span v-if="form.errors.ticket_link" class="mt-1 block text-xs text-red-600">{{ form.errors.ticket_link }}</span>
                    </label>
                    <label class="block sm:col-span-2">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Facebook event link</span>
                        <input v-model="form.facebook_link" type="url" placeholder="https://" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                        <span v-if="form.errors.facebook_link" class="mt-1 block text-xs text-red-600">{{ form.errors.facebook_link }}</span>
                    </label>
                </div>

                <!-- Host logo -->
                <div class="rounded-xl border border-gray-200 p-4">
                    <div class="flex flex-wrap items-start gap-4">
                        <div class="flex h-20 w-32 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-dashed border-gray-300 bg-gray-50">
                            <img v-if="logoUrl" :src="logoUrl" alt="Host logo" class="max-h-full max-w-full object-contain" />
                            <span v-else class="px-2 text-center text-xs text-gray-400">{{ form.hosted_by ? 'Logo chosen' : 'No logo' }}</span>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-gray-800">Hosted by (logo)</p>
                            <template v-if="logoWritable">
                                <p class="mt-0.5 text-xs text-gray-500">Saved in the film site's WordPress media library, not in this app.</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <input ref="logoInput" type="file" accept="image/png,image/jpeg,image/gif,image/webp" class="hidden" @change="uploadLogo" />
                                    <button
                                        type="button" :disabled="logoBusy" @click="logoInput?.click()"
                                        class="h-9 rounded-lg border border-gray-200 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                    >{{ logoBusy ? 'Uploading…' : 'Upload a logo' }}</button>
                                    <button
                                        type="button" @click="toggleLibrary"
                                        class="h-9 rounded-lg border border-gray-200 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50"
                                    >{{ library.open ? 'Close media library' : 'Choose from media library' }}</button>
                                    <button
                                        v-if="form.hosted_by" type="button" @click="removeLogo"
                                        class="h-9 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50"
                                    >Remove logo</button>
                                </div>
                                <p v-if="logoError" class="mt-2 text-xs text-red-600">{{ logoError }}</p>
                                <p v-if="form.errors.hosted_by" class="mt-2 text-xs text-red-600">{{ form.errors.hosted_by }}</p>
                            </template>
                            <p v-else class="mt-0.5 text-xs text-gray-500">
                                The plugin on this film site is too old to change logos here. Update it to 0.2.0, or change the logo in WordPress.
                            </p>
                        </div>
                    </div>

                    <div v-if="library.open" class="mt-4 border-t border-gray-100 pt-4">
                        <input
                            v-model="library.search" @input="searchLibrary" type="search" placeholder="Search the media library"
                            class="h-9 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                        />
                        <p v-if="library.error" class="mt-2 text-xs text-red-600">{{ library.error }}</p>
                        <div class="mt-3 grid max-h-72 grid-cols-3 gap-2 overflow-y-auto sm:grid-cols-5">
                            <button
                                v-for="m in library.items" :key="m.id" type="button" @click="chooseLogo(m)" :title="m.title"
                                class="flex aspect-square items-center justify-center overflow-hidden rounded-lg border bg-gray-50 p-1 hover:border-[#16C3D9]"
                                :class="form.hosted_by === m.id ? 'border-[#16C3D9] ring-2 ring-[#16C3D9]' : 'border-gray-200'"
                            >
                                <img :src="m.thumb" :alt="m.title" loading="lazy" class="h-full w-full object-contain" />
                            </button>
                        </div>
                        <p v-if="!library.loading && !library.items.length && !library.error" class="mt-2 text-xs text-gray-500">No images found.</p>
                        <div class="mt-3 flex items-center gap-3">
                            <button
                                v-if="library.page < library.pages" type="button" :disabled="library.loading" @click="loadLibrary()"
                                class="h-9 rounded-lg border border-gray-200 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                            >Load more</button>
                            <span v-if="library.loading" class="text-xs text-gray-500">Loading…</span>
                        </div>
                    </div>
                </div>

                <!-- Map pin -->
                <div class="rounded-xl border border-gray-200 p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-gray-800">Map pin</p>
                            <p class="text-xs text-gray-500">Where this show sits on the film site's schedule map. Find the venue, or click the spot.</p>
                            <p v-if="form.published && noPin" class="mt-1 text-xs font-semibold text-amber-700">No pin yet — this show will not appear on the map.</p>
                        </div>
                        <button
                            type="button" :disabled="place.busy" @click="findPlace"
                            class="h-9 rounded-lg bg-gray-900 px-3 text-sm font-semibold text-white hover:bg-gray-700 disabled:opacity-50"
                        >{{ place.busy ? 'Searching…' : 'Find on map' }}</button>
                        <button
                            v-if="form.latitude || form.longitude" type="button" @click="clearPin"
                            class="h-9 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50"
                        >Remove pin</button>
                    </div>
                    <p v-if="placeQuery" class="mt-1 text-xs text-gray-400">Searches for: {{ placeQuery }}</p>
                    <p v-if="place.error" class="mt-2 text-xs text-amber-700">{{ place.error }}</p>
                    <ul v-if="place.results.length" class="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                        <li v-for="(p, i) in place.results" :key="i">
                            <button type="button" @click="pickPlace(p)" class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-[#ECFAFD]">
                                {{ p.label }}
                            </button>
                        </li>
                    </ul>
                    <p v-if="pinIsTheOriginals" class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        The pin is still where {{ copyOf.title }} is. Press Find on map, or click the new spot.
                    </p>
                    <div class="mt-3">
                        <MapPinPicker :latitude="form.latitude" :longitude="form.longitude" @pick="pickPlace" />
                    </div>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Latitude</span>
                            <input v-model="form.latitude" type="text" inputmode="decimal" placeholder="-27.47" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span v-if="form.errors.latitude" class="mt-1 block text-xs text-red-600">{{ form.errors.latitude }}</span>
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Longitude</span>
                            <input v-model="form.longitude" type="text" inputmode="decimal" placeholder="153.02" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span v-if="form.errors.longitude" class="mt-1 block text-xs text-red-600">{{ form.errors.longitude }}</span>
                        </label>
                    </div>
                </div>

                <details class="rounded-xl border border-gray-200 px-4 py-3">
                    <summary class="cursor-pointer text-sm font-semibold text-gray-700">Title and visibility</summary>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <label class="block sm:col-span-2">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Title in WordPress *</span>
                            <input v-model="form.title" @input="titleTouched = true" type="text" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span class="mt-1 block text-xs text-gray-500">The site names sessions "Town - Season". Filled in for you.</span>
                            <span v-if="form.errors.title" class="mt-1 block text-xs text-red-600">{{ form.errors.title }}</span>
                        </label>
                        <label class="flex items-center gap-2 text-sm font-semibold text-gray-800 sm:col-span-2">
                            <input v-model="form.published" type="checkbox" class="rounded border-gray-300 text-[#0B7A8A] focus:ring-[#16C3D9]" />
                            Published (untick to save as a draft the public cannot see)
                        </label>
                    </div>
                </details>
            </form>

            <template #footer>
                <button
                    v-if="editing" type="button" @click="trash" :disabled="trashing || form.processing"
                    class="mr-auto flex h-10 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50 disabled:cursor-wait disabled:opacity-70"
                >
                    <svg v-if="trashing" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" /></svg>
                    {{ trashing ? 'Moving to bin…' : 'Move to bin' }}
                </button>
                <button type="button" :disabled="trashing" @click="showForm = false" class="h-10 rounded-lg px-4 text-sm font-semibold text-gray-600 hover:bg-gray-100 disabled:opacity-50">
                    Cancel
                </button>
                <button
                    type="submit" form="session-form" :disabled="form.processing || trashing"
                    class="flex h-10 items-center gap-2 rounded-lg bg-[#16C3D9] px-5 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:cursor-wait disabled:opacity-70"
                >
                    <svg v-if="form.processing" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" /></svg>
                    {{ form.processing ? 'Saving to WordPress…' : editing ? 'Save changes' : 'Add to schedule' }}
                </button>
                <!-- The form is a native dialog, above the page's overlay, so the wait is said here. -->
                <p v-if="form.processing || trashing" class="basis-full text-right text-xs text-gray-500">
                    Talking to the film's WordPress website. This can take 5–20 seconds; please keep this window open.
                </p>
            </template>
        </Modal>

        <!-- After adding: also a WIN location? -->
        <Modal :show="win.open" max-width="3xl" title="Also add to WIN locations?" @close="win.open = false">
            <div class="space-y-5 px-6 py-5">
                <p class="text-sm text-gray-700">
                    <strong>{{ win.title }}</strong> is on the {{ siteLabel }} schedule. Should it also be a location in
                    WIN, with the event's other locations?
                </p>

                <label class="block">
                    <span class="mb-1 block text-xs font-bold text-gray-600">WIN event *</span>
                    <select
                        :value="win.eventId" @change="chooseWinEvent($event.target.value ? Number($event.target.value) : '')"
                        :disabled="win.loading || win.saving"
                        class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                    >
                        <option value="">Choose the event…</option>
                        <option v-for="e in win.events" :key="e.id" :value="e.id">{{ e.name }}{{ e.enabled ? '' : ' (closed)' }}</option>
                    </select>
                    <span v-if="win.suggested" class="mt-1 block text-xs text-gray-500">
                        Picked from the tour, region and season. Change it if it is wrong.
                    </span>
                </label>

                <p v-if="win.loading" class="text-sm text-gray-500">Checking WIN locations…</p>

                <template v-else-if="win.eventId">
                    <!-- The same show: nothing to compare, nothing to add. -->
                    <div v-if="win.exact" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                        <p class="font-bold">Already in WIN locations</p>
                        <p class="mt-1">
                            {{ win.exact.name }} · {{ win.exact.date === 'TBA' ? 'Date TBA' : formatDate(win.exact.date) }}
                            · {{ win.exact.time === 'TBA' ? 'Time TBA' : formatTime(win.exact.time) }}
                        </p>
                        <p class="mt-1 text-xs">Same name, venue, date and time, so there is nothing to add.</p>
                    </div>

                    <template v-else>
                        <!-- Look-alikes, side by side with the new one. -->
                        <div v-if="win.similar.length" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3">
                            <p class="text-sm font-bold text-amber-900">{{ winEventName }} already has a location like this</p>
                            <p class="mt-1 text-xs text-amber-900">
                                Compare them. Differences are highlighted. Add it only if it is a different show.
                            </p>
                            <div class="mt-3 overflow-x-auto rounded-lg border border-amber-200 bg-white">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-gray-50 text-gray-600">
                                        <tr>
                                            <th class="px-3 py-2 font-bold"></th>
                                            <th class="px-3 py-2 font-bold">Name (town, state, venue)</th>
                                            <th class="px-3 py-2 font-bold">Date</th>
                                            <th class="px-3 py-2 font-bold">Time</th>
                                            <th class="px-3 py-2 font-bold">Category</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr class="border-t border-gray-100 font-semibold text-gray-900">
                                            <td class="px-3 py-2 text-[#0B7A8A]">New</td>
                                            <td class="px-3 py-2">{{ win.fields.name }}</td>
                                            <td class="px-3 py-2">{{ win.dateTba ? 'TBA' : formatDate(win.fields.date) }}</td>
                                            <td class="px-3 py-2">{{ win.timeTba ? 'TBA' : formatTime(win.fields.time) }}</td>
                                            <td class="px-3 py-2">{{ win.fields.category }}</td>
                                        </tr>
                                        <tr v-for="loc in win.similar" :key="loc.id" class="border-t border-gray-100 text-gray-700">
                                            <td class="px-3 py-2 text-gray-500">In WIN</td>
                                            <td class="px-3 py-2" :class="differs(loc, 'name') && 'bg-amber-100'">{{ loc.name }}</td>
                                            <td class="px-3 py-2" :class="differs(loc, 'date') && 'bg-amber-100'">{{ loc.date === 'TBA' ? 'TBA' : formatDate(loc.date) }}</td>
                                            <td class="px-3 py-2" :class="differs(loc, 'time') && 'bg-amber-100'">{{ loc.time === 'TBA' ? 'TBA' : formatTime(loc.time) }}</td>
                                            <td class="px-3 py-2" :class="differs(loc, 'category') && 'bg-amber-100'">{{ loc.category || '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <p v-else class="rounded-lg bg-[#ECFAFD] px-3 py-2 text-xs text-[#0B5563]">
                            Not in {{ winEventName }} yet. Check the details below, then add it.
                        </p>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block sm:col-span-2">
                                <span class="mb-1 block text-xs font-bold text-gray-600">Location name *</span>
                                <input v-model="win.fields.name" type="text" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                                <span class="mt-1 block text-xs text-gray-500">"Town STATE - Venue", the way the master sheet names it.</span>
                            </label>
                            <div>
                                <span class="mb-1 block text-xs font-bold text-gray-600">Date *</span>
                                <input v-model="win.fields.date" :disabled="win.dateTba" type="date" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9] disabled:bg-gray-50" />
                                <label class="mt-1 flex items-center gap-2 text-xs text-gray-600">
                                    <input v-model="win.dateTba" type="checkbox" class="rounded border-gray-300 text-[#0B7A8A] focus:ring-[#16C3D9]" /> TBA
                                </label>
                            </div>
                            <div>
                                <span class="mb-1 block text-xs font-bold text-gray-600">Time *</span>
                                <input v-model="win.fields.time" :disabled="win.timeTba" type="time" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9] disabled:bg-gray-50" />
                                <label class="mt-1 flex items-center gap-2 text-xs text-gray-600">
                                    <input v-model="win.timeTba" type="checkbox" class="rounded border-gray-300 text-[#0B7A8A] focus:ring-[#16C3D9]" /> TBA
                                </label>
                            </div>
                            <label class="block">
                                <span class="mb-1 block text-xs font-bold text-gray-600">State</span>
                                <input v-model="win.fields.state" type="text" maxlength="3" class="h-10 w-full rounded-lg border-gray-200 text-sm uppercase focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-xs font-bold text-gray-600">Country *</span>
                                <select v-model="win.fields.country" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                                    <option value="">Choose…</option>
                                    <option v-for="c in win.countries" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="mb-1 block text-xs font-bold text-gray-600">Category *</span>
                                <select v-model="win.fields.category" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                                    <option value="">Choose…</option>
                                    <option v-for="c in win.categories" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </label>
                        </div>
                    </template>
                </template>

                <p v-if="win.error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ win.error }}</p>
            </div>

            <template #footer>
                <template v-if="win.exact">
                    <button type="button" @click="win.open = false" class="h-10 rounded-lg bg-[#16C3D9] px-5 text-sm font-bold text-[#06242A] hover:brightness-105">
                        Done
                    </button>
                </template>
                <template v-else>
                    <button type="button" @click="win.open = false" class="h-10 rounded-lg px-4 text-sm font-semibold text-gray-600 hover:bg-gray-100">
                        {{ win.similar.length ? "Don't add" : 'Not now' }}
                    </button>
                    <button
                        type="button" @click="addWin" :disabled="win.loading || win.saving || !win.eventId"
                        class="h-10 rounded-lg bg-[#16C3D9] px-5 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-50"
                    >
                        {{ win.saving ? 'Adding…' : win.similar.length ? 'Add anyway, it is a different show' : 'Add to WIN locations' }}
                    </button>
                </template>
            </template>
        </Modal>
    </AuthenticatedLayout>
</template>
