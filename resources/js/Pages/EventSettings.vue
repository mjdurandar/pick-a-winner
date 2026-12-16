<script setup>
/**
 * A film's own page, as steps: creating a new one (event is null) and editing one.
 *
 *   1 Details    the film itself (the old New film / Edit film pop-up's fields)
 *   2 Website    which film site it is on, and its region and season there
 *   3 Locations  the master sheet: every screening
 *   4 Schedule   the website's schedule, filled in from the master sheet
 *   5 Partners   the website's partners for this film
 *
 * The website connected in step 2 is what Partners and Schedules open on when
 * reached from here, so neither needs its filters chosen again. Steps 4 and 5
 * can be skipped with Not now.
 *
 * The website is optional. A film with none, or one whose website has no link
 * this app can write to, has only the Details and Locations tabs.
 */
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ScrollDatePicker from '@/Components/ScrollDatePicker.vue';
import MasterSheetGrid from '@/Components/MasterSheetGrid.vue';
import FilmStepper from '@/Components/FilmStepper.vue';
import Swal from 'sweetalert2';

const props = defineProps({
    event: { type: Object, default: null },
    step: { type: String, default: 'details' },
    // The film's website ({name, link, site, site_label, regions, season}):
    // its link says which film site, the Film Site Check row the region and season.
    website: { type: Object, default: null },
    films: { type: Array, default: () => [] },
    counts: { type: [Object, Array], default: () => ({}) },
    defaultCoordinatorPhone: { type: String, default: '' },
    maxImageKb: { type: Number, default: 2048 },
});

const isNew = computed(() => !props.event);
const page = usePage();
const flash = computed(() => page.props.flash ?? {});

const blank = {
    event_name: '',
    film_id: null,
    event_year: String(new Date().getFullYear()),
    event_date: '',
    event_end_date: '',
    event_country: '',
    instructions_password: '',
    event_coordinator: '',
    event_coordinator_email: '',
    event_coordinator_phone: '',
    is_enabled: false,
    show_all_locations: false,
    show_all_locations_draw: false,
};

const fromEvent = (e) => ({
    event_name: e.event_name ?? '',
    film_id: e.film_id ? Number(e.film_id) : null,
    event_year: e.event_year ? String(e.event_year) : '',
    event_date: e.event_date ?? '',
    event_end_date: e.event_end_date ?? '',
    event_country: e.event_country ?? '',
    instructions_password: e.instructions_password ?? '',
    event_coordinator: e.event_coordinator ?? '',
    event_coordinator_email: e.event_coordinator_email ?? '',
    event_coordinator_phone: e.event_coordinator_phone ?? '',
    is_enabled: !!e.is_enabled,
    show_all_locations: !!e.show_all_locations,
    show_all_locations_draw: !!e.show_all_locations_draw,
});

const form = ref(props.event ? fromEvent(props.event) : { ...blank });

// What "nothing changed" looks like. Reset after a save, so the page does not
// go on saying there are unsaved changes once they are saved.
const original = ref(JSON.stringify(form.value));

const newLogo = ref(null);
const newBanner = ref(null);
const logoPreview = ref(null);
const bannerPreview = ref(null);
const errors = ref({});
const saving = ref(false);

const dirty = computed(() => JSON.stringify(form.value) !== original.value || !!newLogo.value || !!newBanner.value);

// The countries the films use. A film saved with one that is no longer listed
// keeps it as an option, so opening the page never quietly changes it.
const COUNTRIES = ['AUSTRALIA & NEW ZEALAND', 'USA & CANADA', 'USA', 'Canada', 'UK', 'Australia', 'New Zealand', 'Germany'];
const countries = computed(() => {
    const current = props.event?.event_country;

    return current && !COUNTRIES.includes(current) ? [current, ...COUNTRIES] : COUNTRIES;
});

const thisYear = new Date().getFullYear();

/* ------------------------------------------------------------- images -- */

// Caught here as well as on the server, so an oversized image is refused the
// moment it is chosen rather than after a slow upload that then fails.
const fileErrors = ref({ logo: null, banner: null });
const maxImageMb = computed(() => (props.maxImageKb / 1024).toFixed(1).replace(/\.0$/, ''));
const sizeLabel = (bytes) => bytes >= 1048576
    ? `${(bytes / 1048576).toFixed(1)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`;

const setPreview = (which, file) => {
    const previewRef = which === 'logo' ? logoPreview : bannerPreview;
    if (previewRef.value) URL.revokeObjectURL(previewRef.value);
    previewRef.value = file ? URL.createObjectURL(file) : null;
};

function pickFile(e, which) {
    const file = e.target.files[0] ?? null;
    fileErrors.value[which] = null;

    if (file && file.size > props.maxImageKb * 1024) {
        fileErrors.value[which] = `That image is ${sizeLabel(file.size)}. The limit is ${maxImageMb.value} MB — try resizing or exporting it at a lower quality.`;
        e.target.value = '';
        if (which === 'logo') newLogo.value = null;
        else newBanner.value = null;
        setPreview(which, null);

        return;
    }

    if (which === 'logo') newLogo.value = file;
    else newBanner.value = file;
    setPreview(which, file);
}

const logoSrc = computed(() => logoPreview.value || props.event?.event_logo_url || null);
const bannerSrc = computed(() => bannerPreview.value || props.event?.event_banner_url || null);

onUnmounted(() => {
    setPreview('logo', null);
    setPreview('banner', null);
});

/* --------------------------------------------------------------- save -- */

function save() {
    errors.value = {};

    if (!form.value.event_date) {
        errors.value = { event_date: 'Choose the start date.' };
        Swal.fire('Not saved', errors.value.event_date, 'error');

        return;
    }

    const f = form.value;
    const data = new FormData();
    data.append('event_name', f.event_name);
    // Blank is "no website yet".
    data.append('film_id', f.film_id ? String(f.film_id) : '');
    data.append('event_year', f.event_year);
    data.append('event_date', f.event_date);
    // Always sent, even blank: blank means "no end date", so sign-ups stay open.
    data.append('event_end_date', f.event_end_date ?? '');
    data.append('event_country', f.event_country);
    if (f.instructions_password) data.append('instructions_password', f.instructions_password);
    data.append('event_coordinator', f.event_coordinator);
    data.append('event_coordinator_email', f.event_coordinator_email);
    // Always sent, even blank, so clearing it clears the stored number.
    data.append('event_coordinator_phone', f.event_coordinator_phone ?? '');
    data.append('is_enabled', f.is_enabled ? '1' : '0');
    data.append('show_all_locations', f.show_all_locations ? '1' : '0');
    data.append('show_all_locations_draw', f.show_all_locations_draw ? '1' : '0');
    if (newLogo.value) data.append('event_logo', newLogo.value);
    if (newBanner.value) data.append('event_banner', newBanner.value);

    const url = isNew.value ? route('events.store') : route('events.update', { event: props.event.id });
    if (!isNew.value) data.append('_method', 'patch');

    router.post(url, data, {
        forceFormData: true,
        preserveScroll: true,
        onStart: () => { saving.value = true; },
        onFinish: () => { saving.value = false; },
        onError: (e) => {
            errors.value = e;
            // Name the first problem: the field can be below the fold, so
            // "check the highlighted fields" alone is no help.
            const first = Object.values(e ?? {}).find((m) => typeof m === 'string' && m);
            Swal.fire('Not saved', first || 'Check the highlighted fields.', 'error');
        },
        onSuccess: () => {
            if (isNew.value) return; // The Films screen says it was created.

            original.value = JSON.stringify(form.value);
            newLogo.value = null;
            newBanner.value = null;
            setPreview('logo', null);
            setPreview('banner', null);
            document.querySelectorAll('input[type=file]').forEach((i) => { i.value = ''; });
            Swal.fire({ icon: 'success', title: 'Saved', timer: 1300, showConfirmButton: false });
        },
    });
}

// Leaving with unsaved changes asks first. Only page visits are checked; the
// save itself is a POST and always goes through.
const removeGuard = router.on('before', (e) => {
    if (saving.value || !dirty.value || e.detail.visit.method !== 'get') return;

    return window.confirm('Leave this page? Your changes have not been saved.');
});
onUnmounted(removeGuard);

const n = (v) => (v ?? 0).toLocaleString();

/* -------------------------------------------------------------- steps -- */


const step = computed(() => (isNew.value ? 'details' : props.step));

// Whether the film's website is connected (its link is a film site this app
// can write to). Without it there is no Website, Schedule or Partners tab. A new
// film goes by the website picked so far.
const connected = computed(() => (isNew.value
    ? !!props.films.find((f) => f.id === form.value.film_id)?.connected
    : !!props.website?.connected));

const done = computed(() => ({
    details: !isNew.value,
    website: !!(props.website?.site && props.website?.season),
    locations: (props.counts?.locations ?? 0) > 0,
    schedule: false,
    partners: false,
    connected: connected.value,
}));

const chosenWebsite = computed(() => props.films.find((f) => f.id === form.value.film_id) ?? null);

function goTo(key) {
    if (isNew.value || key === step.value) return;
    // Schedule and Partners are edited on their own screens, opened on this
    // film with the same steps above them.
    if (key === 'partners' || key === 'schedule') {
        router.get(route(key === 'partners' ? 'sponsorDashboard.index' : 'schedules.index', { film: props.event.id }));
        return;
    }
    router.get(route('events.show', { event: props.event.id, step: key }), {}, {
        preserveScroll: false,
        only: ['step', 'website', 'counts'],
    });
}


/* ------------------------------------------------------- 2. website -- */

const terms = ref({ regions: [], seasons: [] });
const termsLoading = ref(false);
const termsError = ref('');
const pickedRegions = ref([]);
const pickedSeason = ref('');
const savingWebsite = ref(false);
const websiteErrors = ref({});
let termsLoaded = false;

async function loadTerms() {
    if (!props.website?.site) return;
    termsLoaded = true;
    termsLoading.value = true;
    termsError.value = '';
    try {
        const { data } = await axios.get(route('filmSetup.terms', { event: props.event.id }));
        terms.value = data;
        pickedRegions.value = [...(props.website.regions ?? [])];
        // A film not set up yet starts on its year's season.
        const year = String(props.event?.event_year ?? '');
        pickedSeason.value = props.website.season
            || (data.seasons.find((t) => t.slug === year || t.name === year)?.slug ?? '');
    } catch (e) {
        termsError.value = e.response?.data?.message || 'Could not read the regions and seasons from the website.';
    } finally {
        termsLoading.value = false;
    }
}

async function saveWebsite() {
    websiteErrors.value = {};
    savingWebsite.value = true;
    try {
        await axios.put(route('filmSetup.website', { event: props.event.id }), {
            regions: pickedRegions.value,
            season: pickedSeason.value,
        });
        Swal.fire({ icon: 'success', title: 'Saved', toast: true, position: 'top-end', showConfirmButton: false, timer: 1800 });
        goTo('locations');
    } catch (e) {
        websiteErrors.value = Object.fromEntries(Object.entries(e.response?.data?.errors ?? {}).map(([k, v]) => [k.split('.')[0], v[0]]));
        Swal.fire('Not saved', Object.values(websiteErrors.value)[0] || e.response?.data?.message || 'Could not connect the website.', 'error');
    } finally {
        savingWebsite.value = false;
    }
}

const websiteChanged = computed(() => !props.website?.season
    || props.website.season !== pickedSeason.value
    || [...props.website.regions].sort().join(',') !== [...pickedRegions.value].sort().join(','));

/* ----------------------------------------------------- 3. locations -- */

const justSaved = ref(null);

function sheetSaved(count, message) {
    justSaved.value = count;
    Swal.fire({ icon: 'success', title: message || 'Saved', toast: true, position: 'top-end', showConfirmButton: false, timer: 2200 });
    router.reload({ only: ['counts'] });
}

/* ---------------------------------------------------------- per step -- */

function enterStep(key) {
    if (key === 'website' && !termsLoaded) loadTerms();
}

onMounted(() => enterStep(step.value));
watch(step, enterStep);

const input = 'mt-1 w-full rounded-lg text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]';
const field = (key) => [input, errors.value[key] ? 'border-red-400' : 'border-gray-300'];
</script>

<template>
    <Head :title="isNew ? 'New film' : event.event_name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div class="min-w-0">
                    <Link :href="route('events.index')" class="text-xs font-semibold text-gray-500 hover:text-gray-700">&larr; Films</Link>
                    <h2 class="truncate text-2xl font-extrabold tracking-tight text-gray-900">
                        {{ isNew ? 'New film' : event.event_name }}
                    </h2>
                </div>
                <div v-if="step === 'details'" class="flex items-center gap-3">
                    <span v-if="dirty && !isNew" class="text-xs font-semibold text-amber-700">Unsaved changes</span>
                    <span v-else-if="!isNew && event.is_enabled" class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800">Running</span>
                    <span v-else-if="!isNew" class="rounded-full bg-gray-100 px-3 py-1 text-xs font-bold text-gray-600">Not running</span>
                    <Link :href="route('events.index')" class="h-10 rounded-lg border border-gray-200 bg-white px-4 text-sm font-semibold leading-10 text-gray-700 hover:bg-gray-50">Cancel</Link>
                    <button
                        type="submit" form="film-form" :disabled="saving || (!isNew && !dirty)"
                        class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-40"
                    >
                        {{ saving ? 'Saving…' : (isNew ? 'Create film' : 'Save changes') }}
                    </button>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-full space-y-5 px-4 py-6 sm:px-6 lg:px-8">
            <div v-if="flash.error" class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-800">{{ flash.error }}</div>

            <!-- The steps. A new film has only its details until it is created. -->
            <FilmStepper :event-id="event?.id ?? null" :current="step" :done="done" :locked="isNew" />

            <template v-if="step === 'details'">
            <!-- A saved film's numbers -->
            <div v-if="!isNew" class="grid gap-4 sm:grid-cols-3">
                <div
                    v-for="s in [
                        { label: 'Screenings', value: counts.locations },
                        { label: 'Prizes', value: counts.prizes },
                        { label: 'Winners drawn', value: counts.winners },
                    ]" :key="s.label"
                    class="rounded-xl border-t-2 border-t-[#16C3D9] bg-white p-5 shadow-card"
                >
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500">{{ s.label }}</p>
                    <p class="mt-1 text-4xl font-extrabold tracking-tight text-gray-900">{{ n(s.value) }}</p>
                </div>
            </div>

            <!-- The buttons in the header reach this form by id, so required
                 fields are still checked when they are pressed. -->
            <form id="film-form" @submit.prevent="save" class="space-y-5">
                <!-- Details -->
                <section class="rounded-xl bg-white p-5 shadow-card">
                    <h3 class="text-base font-extrabold tracking-tight text-gray-900">Details</h3>
                    <p class="mt-1 text-sm text-gray-500">What the film is and when it runs.</p>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <label class="block">
                            <span class="text-xs font-bold text-gray-600">Event name <span class="text-red-600">*</span></span>
                            <input v-model="form.event_name" type="text" required maxlength="255" :class="field('event_name')" />
                            <span v-if="errors.event_name" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_name }}</span>
                        </label>

                        <label class="block">
                            <span class="text-xs font-bold text-gray-600">Website</span>
                            <select v-model="form.film_id" :class="field('film_id')">
                                <option :value="null">No website yet</option>
                                <option v-for="f in films" :key="f.id" :value="f.id">{{ f.name }}</option>
                            </select>
                            <span v-if="errors.film_id" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.film_id }}</span>
                            <span v-else-if="!chosenWebsite" class="mt-1 block text-xs text-gray-500">Optional. Without one, the film has no Website, Schedule or Partners tab.</span>
                            <span v-else-if="chosenWebsite.connected" class="mt-1 block text-xs font-semibold text-emerald-700">Connected — Website, Schedule and Partners tabs available.</span>
                            <span v-else class="mt-1 block text-xs text-amber-700">Not connected yet: add its link on Websites to get the Website, Schedule and Partners tabs.</span>
                        </label>

                        <label class="block">
                            <span class="text-xs font-bold text-gray-600">Event year <span class="text-red-600">*</span></span>
                            <input v-model="form.event_year" type="text" inputmode="numeric" maxlength="4" pattern="\d{4}" required :class="field('event_year')" />
                            <span v-if="errors.event_year" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_year }}</span>
                        </label>

                        <div>
                            <span class="text-xs font-bold text-gray-600">Start date <span class="text-red-600">*</span></span>
                            <ScrollDatePicker v-model="form.event_date" :min-year="2015" :max-year="thisYear + 5" />
                            <span v-if="errors.event_date" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_date }}</span>
                        </div>

                        <div>
                            <span class="text-xs font-bold text-gray-600">End date</span>
                            <ScrollDatePicker v-model="form.event_end_date" :min-year="2015" :max-year="thisYear + 5" />
                            <span v-if="errors.event_end_date" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_end_date }}</span>
                            <span v-else class="mt-1 block text-xs text-gray-500">Last day people can sign up. After this date the sign-up form closes. Leave blank to keep it open.</span>
                        </div>

                        <label class="block">
                            <span class="text-xs font-bold text-gray-600">Country <span class="text-red-600">*</span></span>
                            <select v-model="form.event_country" required :class="field('event_country')">
                                <option value="" disabled>Choose a country</option>
                                <option v-for="c in countries" :key="c" :value="c">{{ c }}</option>
                            </select>
                            <span v-if="errors.event_country" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_country }}</span>
                        </label>
                    </div>
                </section>

                <div class="grid gap-5 lg:grid-cols-2">
                    <!-- Host and coordinator -->
                    <section class="rounded-xl bg-white p-5 shadow-card">
                        <h3 class="text-base font-extrabold tracking-tight text-gray-900">Host and coordinator</h3>
                        <p class="mt-1 text-sm text-gray-500">Shown on the shared host guide.</p>

                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <label class="block sm:col-span-2">
                                <span class="text-xs font-bold text-gray-600">Host guide password</span>
                                <input v-model="form.instructions_password" type="text" maxlength="255" placeholder="Auto-generated if left blank" :class="field('instructions_password')" />
                                <span class="mt-1 block text-xs text-gray-500">Password hosts enter to open the shared instruction guide.</span>
                            </label>
                            <label class="block">
                                <span class="text-xs font-bold text-gray-600">Coordinator name <span class="text-red-600">*</span></span>
                                <input v-model="form.event_coordinator" type="text" required :class="field('event_coordinator')" />
                                <span v-if="errors.event_coordinator" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_coordinator }}</span>
                            </label>
                            <label class="block">
                                <span class="text-xs font-bold text-gray-600">Coordinator email <span class="text-red-600">*</span></span>
                                <input v-model="form.event_coordinator_email" type="email" required :class="field('event_coordinator_email')" />
                                <span v-if="errors.event_coordinator_email" class="mt-1 block text-xs font-semibold text-red-700">{{ errors.event_coordinator_email }}</span>
                            </label>
                            <label class="block sm:col-span-2">
                                <span class="text-xs font-bold text-gray-600">Coordinator phone</span>
                                <input v-model="form.event_coordinator_phone" type="tel" maxlength="50" :placeholder="defaultCoordinatorPhone" :class="field('event_coordinator_phone')" />
                                <span class="mt-1 block text-xs text-gray-500">Leave blank to use the default support number.</span>
                            </label>
                        </div>
                    </section>

                    <!-- Branding -->
                    <section class="rounded-xl bg-white p-5 shadow-card">
                        <h3 class="text-base font-extrabold tracking-tight text-gray-900">Branding</h3>
                        <p class="mt-1 text-sm text-gray-500">{{ isNew ? 'Both are optional.' : 'Leave a field empty to keep the current image.' }}</p>

                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <div>
                                <span class="text-xs font-bold text-gray-600">Event logo</span>
                                <div class="mt-1 flex h-28 items-center justify-center overflow-hidden rounded-lg border border-dashed border-gray-300 bg-gray-50">
                                    <img v-if="logoSrc" :src="logoSrc" alt="Event logo" class="max-h-full max-w-full object-contain" />
                                    <span v-else class="text-xs text-gray-400">No logo yet</span>
                                </div>
                                <input
                                    type="file" accept="image/png,image/jpeg,image/gif" @change="pickFile($event, 'logo')" aria-label="Choose a logo"
                                    class="mt-2 w-full text-sm text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-gray-700"
                                />
                                <span v-if="fileErrors.logo || errors.event_logo" class="mt-1 block text-xs font-semibold text-red-700">{{ fileErrors.logo || errors.event_logo }}</span>
                                <span v-else-if="logoPreview && !isNew" class="mt-1 block text-xs text-amber-700">New logo, not saved until you press Save changes.</span>
                                <span v-else class="mt-1 block text-xs text-gray-500">JPG, PNG or GIF, up to {{ maxImageMb }} MB.</span>
                            </div>
                            <div>
                                <span class="text-xs font-bold text-gray-600">Event banner</span>
                                <div class="mt-1 flex h-28 items-center justify-center overflow-hidden rounded-lg border border-dashed border-gray-300 bg-gray-50">
                                    <img v-if="bannerSrc" :src="bannerSrc" alt="Event banner" class="max-h-full max-w-full object-contain" />
                                    <span v-else class="text-xs text-gray-400">No banner yet</span>
                                </div>
                                <input
                                    type="file" accept="image/png,image/jpeg,image/gif" @change="pickFile($event, 'banner')" aria-label="Choose a banner"
                                    class="mt-2 w-full text-sm text-gray-600 file:mr-3 file:rounded-md file:border-0 file:bg-gray-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-gray-700"
                                />
                                <span v-if="fileErrors.banner || errors.event_banner" class="mt-1 block text-xs font-semibold text-red-700">{{ fileErrors.banner || errors.event_banner }}</span>
                                <span v-else-if="bannerPreview && !isNew" class="mt-1 block text-xs text-amber-700">New banner, not saved until you press Save changes.</span>
                                <span v-else class="mt-1 block text-xs text-gray-500">JPG, PNG or GIF, up to {{ maxImageMb }} MB. A wide picture fits best.</span>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Visibility -->
                <section class="rounded-xl bg-white p-5 shadow-card">
                    <h3 class="text-base font-extrabold tracking-tight text-gray-900">Visibility</h3>
                    <p class="mt-1 text-sm text-gray-500">Where this film and its locations appear.</p>

                    <div class="mt-4 grid gap-3 lg:grid-cols-3">
                        <label class="flex gap-3 rounded-xl border border-gray-200 p-3">
                            <input v-model="form.is_enabled" type="checkbox" class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-gray-900">Show this in the Pick a Winner dropdown</span>
                                <span class="mt-0.5 block text-xs text-gray-500">Controls the event list, not the locations. When off, this event is hidden from the Pick a Winner login and no one can open its draw. Does not affect the sign-up form.</span>
                            </span>
                        </label>
                        <label class="flex gap-3 rounded-xl border border-gray-200 p-3">
                            <input v-model="form.show_all_locations" type="checkbox" class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-gray-900">Show all locations on the sign-up form</span>
                                <span class="mt-0.5 block text-xs text-gray-500">Includes finished locations. When off, the sign-up form only lists locations from 2 days ago to 3 weeks ahead.</span>
                            </span>
                        </label>
                        <label class="flex gap-3 rounded-xl border border-gray-200 p-3">
                            <input v-model="form.show_all_locations_draw" type="checkbox" class="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" />
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-gray-900">Show all locations on the Pick a Winner login</span>
                                <span class="mt-0.5 block text-xs text-gray-500">Includes finished locations. When off, the draw only lists locations from 7 days ago onwards.</span>
                            </span>
                        </label>
                    </div>
                </section>

                <div class="flex justify-end gap-3">
                    <Link :href="route('events.index')" class="h-10 rounded-lg border border-gray-200 bg-white px-4 text-sm font-semibold leading-10 text-gray-700 hover:bg-gray-50">Cancel</Link>
                    <button
                        v-if="!isNew" type="button" @click="goTo(connected ? 'website' : 'locations')" :disabled="dirty"
                        :title="dirty ? 'Save your changes first' : ''"
                        class="h-10 rounded-lg border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 hover:enabled:bg-gray-50 disabled:opacity-40"
                    >Next: {{ connected ? 'Website' : 'Locations' }} &rarr;</button>
                    <button
                        type="submit" :disabled="saving || (!isNew && !dirty)"
                        class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-40"
                    >
                        {{ saving ? 'Saving…' : (isNew ? 'Create film and continue' : 'Save changes') }}
                    </button>
                </div>
            </form>

            </template>

            <!-- ============================================ 2. Website -->
            <section v-if="step === 'website'" class="rounded-xl bg-white p-5 shadow-card">
                <h3 class="text-base font-extrabold tracking-tight text-gray-900">Website</h3>
                <p class="mt-1 text-sm text-gray-500">
                    Where this film is listed. Its website's link is what Schedules and Partners match on, so they open
                    straight on this film's site, region and season — no filters to choose.
                </p>

                <!-- The website and its link, from the Websites screen -->
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-bold text-gray-900">{{ website?.name || 'No website chosen' }}</p>
                        <a v-if="website?.link" :href="website.link" target="_blank" rel="noopener" class="block truncate text-xs font-semibold text-[#0B7A8A] underline">{{ website.link }}</a>
                        <p v-else-if="website?.name" class="text-xs font-semibold text-amber-700">No link yet</p>
                    </div>
                    <span v-if="website?.site" class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800">Connected</span>
                    <Link
                        v-if="website?.name && route().has('films.index')" :href="route('films.index')"
                        class="text-xs font-semibold text-gray-600 underline"
                    >{{ website?.link ? 'Change the link' : 'Add the link' }} on Websites</Link>
                    <button v-if="!website?.name" type="button" @click="goTo('details')" class="text-xs font-semibold text-gray-600 underline">Choose it in Details</button>
                </div>

                <p v-if="website?.link && !website?.site" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    This app cannot reach {{ website.link }} yet — the site's application password is not set on the
                    server — so its regions, schedule and partners cannot be read here.
                </p>

                <div v-if="website?.site" class="mt-4 grid gap-4 lg:grid-cols-2">
                    <div>
                        <span class="text-xs font-bold text-gray-600">Region <span class="text-red-600">*</span></span>
                        <div class="mt-1 max-h-44 overflow-y-auto rounded-lg border p-2" :class="websiteErrors.regions ? 'border-red-400' : 'border-gray-300'">
                            <p v-if="termsLoading" class="px-1 py-2 text-xs text-gray-400">Reading the website…</p>
                            <label v-for="t in terms.regions" v-else :key="t.slug" class="flex items-center gap-2 rounded px-1 py-1 text-sm hover:bg-gray-50">
                                <input v-model="pickedRegions" type="checkbox" :value="t.slug" class="h-4 w-4 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" />
                                {{ t.name }}
                            </label>
                        </div>
                        <span class="mt-1 block text-xs text-gray-500">Tick more than one for a tour across regions (Australia and New Zealand).</span>
                    </div>

                    <label class="block">
                        <span class="text-xs font-bold text-gray-600">Season <span class="text-red-600">*</span></span>
                        <select v-model="pickedSeason" :disabled="termsLoading" :class="[input, websiteErrors.season ? 'border-red-400' : 'border-gray-300']">
                            <option value="" disabled>Choose a season</option>
                            <option v-for="t in terms.seasons" :key="t.slug" :value="t.slug">{{ t.name }}</option>
                        </select>
                    </label>

                    <p v-if="termsError" class="text-sm font-semibold text-red-700 lg:col-span-2">{{ termsError }}</p>
                </div>

                <div class="mt-5 flex flex-wrap items-center justify-end gap-3 border-t border-gray-100 pt-4">
                    <button type="button" @click="goTo('details')" class="mr-auto text-sm font-semibold text-gray-600 hover:text-gray-900">&larr; Details</button>
                    <button type="button" @click="goTo('locations')" class="h-10 rounded-lg border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                        {{ website?.season && !websiteChanged ? 'Next: Locations →' : 'Not now' }}
                    </button>
                    <button
                        type="button" @click="saveWebsite"
                        :disabled="savingWebsite || termsLoading || !website?.site || !pickedRegions.length || !pickedSeason || !websiteChanged"
                        class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-40"
                    >{{ savingWebsite ? 'Saving…' : 'Save and continue' }}</button>
                </div>
            </section>

            <!-- ========================================== 3. Locations -->
            <template v-if="step === 'locations'">
                <section class="overflow-hidden rounded-xl bg-white shadow-card">
                    <div class="p-5 pb-3">
                        <h3 class="text-base font-extrabold tracking-tight text-gray-900">Locations — the master sheet</h3>
                        <p class="mt-1 text-sm text-gray-500">
                            Every screening of this film. Type them in, or copy the rows from the Google master sheet
                            (Location, Cinema, State, Country, Date, Time, Category) and paste them into the first cell.
                        </p>
                    </div>
                    <MasterSheetGrid :event-id="event.id" max-height="60vh" :show-sheet-columns="connected" @saved="sheetSaved" />
                </section>

                <!-- After the master sheet: the schedule is the natural next stop. -->
                <div
                    v-if="connected && (justSaved || counts.locations)"
                    class="flex flex-wrap items-center gap-3 rounded-xl border border-[#BFEAF2] bg-[#ECFAFD] px-4 py-3"
                >
                    <p class="min-w-0 flex-1 text-sm text-[#0B5563]">
                        <b>Recommended next:</b> fill in the {{ website.site_label }} schedule from these
                        {{ n(justSaved ?? counts.locations) }} locations. The Schedule tab shows which ones the website does not list yet.
                    </p>
                </div>

                <div class="flex flex-wrap items-center justify-end gap-3">
                    <button type="button" @click="goTo(connected ? 'website' : 'details')" class="mr-auto text-sm font-semibold text-gray-600 hover:text-gray-900">&larr; {{ connected ? 'Website' : 'Details' }}</button>
                    <button v-if="connected" type="button" @click="goTo('schedule')" class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105">Next: Schedule &rarr;</button>
                    <Link v-else :href="route('events.index')" class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold leading-10 text-[#06242A] hover:brightness-105">Done — back to Films</Link>
                </div>
            </template>


        </div>
    </AuthenticatedLayout>
</template>
