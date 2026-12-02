<script setup>
import { ref, computed, watch, onUnmounted } from 'vue';
import { Head, router, usePage, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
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
    taxonomies: { type: Object, default: () => ({ region: [], season: [], area: [] }) },
    writable: { type: Boolean, default: false },
    fields: { type: [Object, Array], default: () => ({}) },
    sessions: { type: Array, default: () => [] },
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
const seasons = computed(() => [...(props.taxonomies?.season ?? [])].sort((a, b) => b.name.localeCompare(a.name, undefined, { numeric: true })));

const today = new Date().toISOString().slice(0, 10);
const upcoming = computed(() => props.sessions.filter((s) => s.tbc || !s.date || s.date >= today));
const past = computed(() => props.sessions.filter((s) => !s.tbc && s.date && s.date < today).reverse());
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
});

function openNew() {
    editing.value = null;
    titleTouched.value = false;
    form.reset();
    form.clearErrors();
    // Start from what is being looked at: a new 2026 Australia show most likely.
    form.region = region.value || '';
    form.season = season.value || '';
    form.published = true;
    showForm.value = true;
}

function openEdit(s) {
    editing.value = s;
    titleTouched.value = true;
    form.clearErrors();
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
    });
    showForm.value = true;
}

// The site names sessions "Town - 2026". Kept in step with the town and the
// season until the title is typed in by hand.
watch(() => [form.location, form.season], () => {
    if (titleTouched.value || editing.value) return;
    const yr = termName('season', Number(form.season));
    form.title = [form.location.trim(), yr].filter(Boolean).join(' - ');
});

function save() {
    const payload = (data) => ({
        ...data,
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
    const opts = {
        preserveScroll: true,
        only: ['sessions', 'flash', 'errors', 'loadError'],
        onSuccess: () => {
            if (!page.props.flash?.error) showForm.value = false;
        },
    };

    if (editing.value) {
        form.transform(payload).post(r('schedules.update', { session: editing.value.id }), opts);
    } else {
        form.transform(payload).post(r('schedules.store'), opts);
    }
}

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
    router.delete(r('schedules.destroy', { session: s.id }), {
        preserveScroll: true,
        only: ['sessions', 'flash', 'errors', 'loadError'],
        onSuccess: () => {
            if (!page.props.flash?.error) showForm.value = false;
        },
    });
}
</script>

<template>
    <Head title="Schedules" />

    <Teleport to="body">
        <div v-if="loading" class="fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/30">
            <div class="flex items-center gap-3 rounded-lg bg-white px-5 py-4 shadow-lg">
                <svg class="h-5 w-5 animate-spin text-[#0B7A8A]" viewBox="0 0 24 24" fill="none">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                </svg>
                <span class="text-sm font-medium text-gray-800">{{ loadingWhat }}</span>
            </div>
        </div>
    </Teleport>

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-end gap-4">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-xs font-semibold text-gray-500">
                        <span v-if="siteLabel">{{ siteLabel }} · </span>
                        <template v-if="loaded">{{ sessions.length }} session{{ sessions.length === 1 ? '' : 's' }}</template>
                        <template v-else-if="!siteError">loading…</template>
                    </p>
                    <h2 class="truncate text-2xl font-extrabold tracking-tight text-gray-900">Schedules</h2>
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
            <div v-if="flash.success" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                {{ flash.error }}
            </div>

            <!-- Site and filters -->
            <div class="grid gap-3 rounded-xl bg-white p-4 shadow-card sm:grid-cols-2 lg:grid-cols-4">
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
            <div v-if="!loaded && !siteError" role="status" class="flex items-center gap-3 rounded-xl bg-white p-6 shadow-card">
                <svg class="h-5 w-5 animate-spin text-[#0B7A8A]" viewBox="0 0 24 24" fill="none">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                </svg>
                <p class="text-sm text-gray-600">
                    Loading the schedule from {{ siteLabel || 'the film site' }}… It is read live from the site, so this
                    can take a few seconds.
                </p>
            </div>

            <template v-if="loaded && !siteError && !loadError">
                <div v-if="!sessions.length" class="rounded-xl bg-white p-10 text-center text-sm text-gray-500 shadow-card">
                    No sessions match these filters.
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
                                        v-if="s.link && s.published" :href="s.link" target="_blank" rel="noopener"
                                        class="h-9 rounded-lg px-3 text-sm font-semibold leading-9 text-[#0B7A8A] hover:bg-[#ECFAFD]"
                                    >View</a>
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
        </div>

        <!-- New / edit -->
        <Modal :show="showForm" max-width="3xl" :title="editing ? `Edit ${editing.title}` : 'New session'" @close="showForm = false">
            <form id="session-form" @submit.prevent="save" class="space-y-5 px-6 py-5">
                <p class="rounded-lg bg-[#ECFAFD] px-3 py-2 text-xs text-[#0B5563]">
                    Saves straight to <strong>{{ siteLabel }}</strong>. The schedule page for this region and season lists
                    it automatically.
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
                            <option v-for="t in sortedTerms('region')" :key="t.id" :value="t.id">{{ t.name }}</option>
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
                            <span class="mb-1 block text-xs font-bold text-gray-600">Time zone</span>
                            <select v-model="form.time_zone" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                                <option value="">Not set</option>
                                <option v-for="z in withCurrent(timeZones, form.time_zone)" :key="z.value" :value="z.value">{{ z.label }}</option>
                            </select>
                        </label>
                        <p class="self-end pb-2 text-xs text-gray-500">The time is the venue's local time, as the audience sees it.</p>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Button on the schedule</span>
                        <select v-model="form.button" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Not set</option>
                            <option v-for="b in withCurrent(buttons, form.button)" :key="b.value" :value="b.value">{{ b.label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-xs font-bold text-gray-600">Kind of show</span>
                        <select v-model="form.kind" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]">
                            <option value="">Not set</option>
                            <option v-for="k in withCurrent(kinds, form.kind)" :key="k.value" :value="k.value">{{ k.label }}</option>
                        </select>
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

                <details class="rounded-xl border border-gray-200 px-4 py-3">
                    <summary class="cursor-pointer text-sm font-semibold text-gray-700">Title, map pin and visibility</summary>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <label class="block sm:col-span-2">
                            <span class="mb-1 block text-xs font-bold text-gray-600">Title in WordPress *</span>
                            <input v-model="form.title" @input="titleTouched = true" type="text" class="h-10 w-full rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span class="mt-1 block text-xs text-gray-500">The site names sessions "Town - Season". Filled in for you.</span>
                            <span v-if="form.errors.title" class="mt-1 block text-xs text-red-600">{{ form.errors.title }}</span>
                        </label>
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
                        <label class="flex items-center gap-2 text-sm font-semibold text-gray-800 sm:col-span-2">
                            <input v-model="form.published" type="checkbox" class="rounded border-gray-300 text-[#0B7A8A] focus:ring-[#16C3D9]" />
                            Published (untick to save as a draft the public cannot see)
                        </label>
                    </div>
                </details>
            </form>

            <template #footer>
                <button
                    v-if="editing" type="button" @click="trash"
                    class="mr-auto h-10 rounded-lg px-3 text-sm font-semibold text-red-600 hover:bg-red-50"
                >Move to bin</button>
                <button type="button" @click="showForm = false" class="h-10 rounded-lg px-4 text-sm font-semibold text-gray-600 hover:bg-gray-100">
                    Cancel
                </button>
                <button
                    type="submit" form="session-form" :disabled="form.processing"
                    class="h-10 rounded-lg bg-[#16C3D9] px-5 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-50"
                >
                    {{ editing ? 'Save changes' : 'Add to schedule' }}
                </button>
            </template>
        </Modal>
    </AuthenticatedLayout>
</template>
