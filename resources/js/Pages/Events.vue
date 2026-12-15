<script setup>
import Swal from 'sweetalert2';
import { ref, computed, watch } from 'vue';
import { router, usePage, Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import Dropdown from '@/Components/Dropdown.vue';
import MasterSheetGrid from '@/Components/MasterSheetGrid.vue';

// Props from Laravel
const props = defineProps({
    events: Array,
    films: Array
});

const page = usePage();
const user = computed(() => page.props.auth.user || null);
const userRole = computed(() => user.value?.role);

// Filters
const selectedFilmFilter = ref(null);
const search = ref('');
const onlyLive = ref(false);

// film_id arrives as a string from some rows and a number from others, so it
// is compared as text.
const sameFilm = (a, b) => String(a ?? '') === String(b ?? '');

const filteredEvents = computed(() => {
    const q = search.value.trim().toLowerCase();

    return props.events.filter((event) => {
        if (selectedFilmFilter.value && !sameFilm(event.film_id, selectedFilmFilter.value)) return false;
        if (onlyLive.value && !event.is_enabled) return false;
        if (q && !`${event.event_name ?? ''} ${event.event_country ?? ''} ${event.event_coordinator ?? ''}`
            .toLowerCase().includes(q)) return false;

        return true;
    });
});

const totalScreenings = computed(() =>
    props.events.reduce((n, e) => n + (e.locations_count ?? 0), 0));

// Twelve fills a row evenly at two, three and four columns.
const perPage = 12;

// Shown when a film has no banner of its own, and swapped in if the one it has
// fails to load — a broken-image icon tells nobody anything.
const DEFAULT_BANNER = '/images/default-film-banner.svg';

const useDefaultBanner = (event) => {
    if (! event.target.src.endsWith(DEFAULT_BANNER)) {
        event.target.src = DEFAULT_BANNER;
    }
};
const currentPage = ref(1);

const totalPages = computed(() => Math.max(1, Math.ceil(filteredEvents.value.length / perPage)));

const paginatedEvents = computed(() => {
    const start = (currentPage.value - 1) * perPage;
    return filteredEvents.value.slice(start, start + perPage);
});

// Jump back to the first page whenever the filters change
watch([selectedFilmFilter, search, onlyLive], () => {
    currentPage.value = 1;
});

// Clamp the current page if the number of pages shrinks
watch(totalPages, () => {
    if (currentPage.value > totalPages.value) {
        currentPage.value = totalPages.value;
    }
});

const goToPage = (page) => {
    if (page < 1 || page > totalPages.value) return;
    currentPage.value = page;
};

// New film and Edit open a page of their own (EventSettings), so the Created
// message arrives here as a flash after the redirect.
watch(
    () => page.props.flash?.success,
    (msg) => {
        if (msg) Swal.fire({ icon: 'success', title: msg, toast: true, position: 'top-end', showConfirmButton: false, timer: 2200 });
    },
    { immediate: true },
);


const goToLocationPage = (event) => {
    router.get(route('location.locationpage', { eventId: event.id }));
};

// Share the public host instruction guide (how to run a draw + passwords).
const shareHostGuide = (event) => {
    const url = route('pickawinner.hostguide', { event_uuid: event.event_uuid });
    const pwd = event.instructions_password || '';
    Swal.fire({
        title: 'Host instruction link',
        html: `<div style="text-align:left;">
                 <p style="font-size:14px;color:#555;margin:0 0 16px;">Share this link with your host. It explains how to open Pick a Winner, run a draw and record the winner — and lists the passwords for this event.</p>
                 <label style="display:block;font-size:12px;font-weight:600;color:#555;margin:0 0 4px;">Link</label>
                 <input id="hostGuideUrl" readonly value="${url}" style="display:block;width:100%;box-sizing:border-box;font-size:13px;padding:9px 11px;border:1px solid #d9d9d9;border-radius:6px;color:#333;">
                 <label style="display:block;font-size:12px;font-weight:600;color:#555;margin:14px 0 4px;">Guide password</label>
                 <input id="hostGuidePwd" readonly value="${pwd}" style="display:block;width:100%;box-sizing:border-box;font-size:15px;font-weight:700;letter-spacing:1px;padding:9px 11px;border:1px solid #d9d9d9;border-radius:6px;color:#333;">
                 <p style="font-size:12px;color:#888;margin:10px 0 0;">The host needs both the link and this password to view the guide.</p>
               </div>`,
        showDenyButton: true,
        showCancelButton: true,
        confirmButtonText: 'Copy link',
        denyButtonText: 'Open',
        cancelButtonText: 'Close',
        confirmButtonColor: '#16C3D9',
        denyButtonColor: '#6c757d',
        didOpen: () => {
            const input = document.getElementById('hostGuideUrl');
            if (input) input.select();
        },
    }).then((result) => {
        if (result.isConfirmed) {
            const done = () => Swal.fire({
                icon: 'success',
                title: 'Copied!',
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 1500,
            });
            if (navigator.clipboard) {
                navigator.clipboard.writeText(url).then(done).catch(done);
            } else {
                const input = document.getElementById('hostGuideUrl');
                if (input) { input.select(); document.execCommand('copy'); }
                done();
            }
        } else if (result.isDenied) {
            window.open(url, '_blank');
        }
    });
};

// Format date to "Saturday, September 20, 2025" format
const formatEventDate = (dateString) => {
    if (!dateString) return '';
    
    try {
        const date = new Date(dateString);
        if (isNaN(date.getTime())) return dateString; // Return original if invalid
        
        return date.toLocaleDateString('en-US', {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    } catch (e) {
        console.error("Error formatting date:", e);
        return dateString;
    }
};

// Deleting a film was disabled here long ago — the button was commented out, so
// the handler had nothing to call. Removed with it. The events.destroy route is
// still there if it should come back.

// The master sheet pop-up. The grid itself is shared with the film page's
// Locations step (Components/MasterSheetGrid.vue).
const sheetsFilm = ref(null);
const openSheetsModal = (event) => { sheetsFilm.value = event; };

const goToSignUpForm = (eventId) => {
    router.get(route('signup.index', { eventId }));
};


</script>

<template>
    <Head title="Films" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-end gap-4">
                <div class="min-w-0 flex-1">
                    <p class="text-xs font-semibold text-gray-500">
                        {{ events.length }} {{ events.length === 1 ? 'film' : 'films' }} ·
                        {{ totalScreenings.toLocaleString() }} screenings
                    </p>
                    <h2 class="truncate text-2xl font-extrabold tracking-tight text-gray-900">Films</h2>
                </div>
                <Link
                    v-if="userRole === 'admin'"
                    :href="route('events.create')"
                    class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold leading-10 text-[#06242A] hover:brightness-105"
                >
                    New film
                </Link>
            </div>
        </template>

        <div class="mx-auto max-w-full px-4 py-6 sm:px-6 lg:px-8">
            <!-- Filters -->
            <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white p-4 shadow-card">
                <label class="flex h-10 min-w-[220px] flex-1 items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 sm:max-w-xs">
                    <svg class="h-4 w-4 shrink-0 text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
                    <span class="sr-only">Search films</span>
                    <input v-model="search" type="search" placeholder="Film, country or coordinator" class="w-full border-0 bg-transparent p-0 text-sm focus:ring-0" />
                </label>

                <select
                    v-model="selectedFilmFilter"
                    class="h-10 rounded-lg border-gray-200 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                    aria-label="Filter by website"
                >
                    <option :value="null">All websites</option>
                    <option v-for="film in films" :key="film.id" :value="film.id">{{ film.name }}</option>
                </select>

                <button
                    type="button" @click="onlyLive = !onlyLive"
                    class="h-10 rounded-full border px-4 text-sm font-semibold"
                    :class="onlyLive
                        ? 'border-[#16C3D9] bg-[#ECFAFD] text-[#0B7A8A]'
                        : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'"
                >
                    Running only
                </button>

                <span class="flex-1"></span>
                <p class="text-xs text-gray-500">
                    Showing {{ paginatedEvents.length }} of {{ filteredEvents.length }}
                </p>
            </div>


            <!-- The films, one card each -->
            <div class="mt-5 grid gap-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                <!-- Not overflow-hidden: the card's own menu has to be able to
                     drop below it. The banner carries the rounded top instead. -->
                <article
                    v-for="event in paginatedEvents" :key="event.id"
                    class="flex flex-col rounded-xl bg-white shadow-card"
                >
                    <div class="relative">
                        <img
                            :src="event.event_banner_url || DEFAULT_BANNER"
                            @error="useDefaultBanner"
                            :alt="`${event.event_name} banner`"
                            class="h-40 w-full rounded-t-xl object-cover"
                        />
                        <span
                            class="absolute left-3 top-3 inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11.5px] font-bold shadow"
                            :class="event.is_enabled ? 'bg-emerald-600 text-white' : 'bg-gray-800 text-gray-200'"
                        >
                            <span class="h-1.5 w-1.5 rounded-full bg-current"></span>
                            {{ event.is_enabled ? 'Running' : 'Not running' }}
                        </span>
                    </div>

                    <div class="flex flex-1 flex-col gap-3 p-4">
                        <div class="min-w-0">
                            <h3 class="truncate text-base font-extrabold tracking-tight text-gray-900">{{ event.event_name }}</h3>
                            <p class="truncate text-xs text-gray-500">
                                {{ event.event_country }}<span v-if="event.event_year"> · {{ event.event_year }}</span>
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-700">
                                {{ event.locations_count }} location{{ event.locations_count === 1 ? '' : 's' }}
                            </span>
                            <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-gray-700">
                                {{ event.prizes_count }} prize{{ event.prizes_count === 1 ? '' : 's' }}
                            </span>
                            <span v-if="!event.locations_count" class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-bold text-amber-800">
                                no locations yet
                            </span>
                        </div>

                        <p class="text-xs text-gray-500">
                            First show {{ formatEventDate(event.event_date) }}
                            <span v-if="event.event_end_date" class="block">
                                Sign-ups close after {{ formatEventDate(event.event_end_date) }}
                            </span>
                        </p>

                        <div class="mt-auto flex items-center gap-2 pt-1">
                            <!-- Admins reach the master sheet through Edit (its Locations
                                 step). Hosts can't open the film page, so they keep this. -->
                            <button
                                v-if="userRole !== 'admin'"
                                type="button" @click="openSheetsModal(event)"
                                class="h-10 flex-1 rounded-lg bg-[#16C3D9] px-3 text-sm font-bold text-[#06242A] hover:brightness-105"
                            >Master Sheet</button>
                            <!-- Admin only: editing a film is, on the server. -->
                            <Link
                                v-else
                                :href="route('events.show', { event: event.id })"
                                class="h-10 flex-1 rounded-lg bg-[#16C3D9] px-3 text-center text-sm font-bold leading-10 text-[#06242A] hover:brightness-105"
                            >Edit</Link>

                            <Dropdown align="right" width="56">
                                <template #trigger>
                                    <button
                                        type="button"
                                        class="grid h-10 w-10 place-items-center rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50 hover:text-gray-900"
                                        :aria-label="`More for ${event.event_name}`"
                                    >
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"><circle cx="5" cy="12" r="1.5" /><circle cx="12" cy="12" r="1.5" /><circle cx="19" cy="12" r="1.5" /></svg>
                                    </button>
                                </template>
                                <template #content>
                                    <button type="button" @click="goToLocationPage(event)" class="block w-full px-4 py-2 text-start text-sm text-gray-700 hover:bg-gray-100">Locations</button>
                                    <button type="button" @click="goToSignUpForm(event.id)" class="block w-full px-4 py-2 text-start text-sm text-gray-700 hover:bg-gray-100">Sign-up form</button>
                                    <button type="button" @click="shareHostGuide(event)" class="block w-full px-4 py-2 text-start text-sm text-gray-700 hover:bg-gray-100">Share host guide</button>
                                </template>
                            </Dropdown>
                        </div>
                    </div>
                </article>
            </div>

            <p v-if="!paginatedEvents.length" class="mt-5 rounded-xl bg-white px-4 py-14 text-center text-sm text-gray-400 shadow-card">
                No films match these filters.
            </p>

            <!-- Pagination, only when there is more than one page -->
            <div v-if="totalPages > 1" class="mt-6 flex flex-wrap items-center justify-center gap-1.5">
                <button
                    type="button" @click="goToPage(currentPage - 1)" :disabled="currentPage === 1"
                    class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 disabled:opacity-40 hover:enabled:bg-gray-50"
                >Previous</button>
                <button
                    v-for="p in totalPages" :key="p" type="button" @click="goToPage(p)"
                    class="min-w-[34px] rounded-lg border px-2.5 py-1.5 text-xs font-semibold"
                    :class="p === currentPage
                        ? 'border-[#16C3D9] bg-[#ECFAFD] text-[#0B7A8A]'
                        : 'border-gray-200 text-gray-700 hover:bg-gray-50'"
                >{{ p }}</button>
                <button
                    type="button" @click="goToPage(currentPage + 1)" :disabled="currentPage === totalPages"
                    class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 disabled:opacity-40 hover:enabled:bg-gray-50"
                >Next</button>
            </div>
        </div>

        <!-- ============================================================
             The master sheet — a grid on a full-width panel, not a
             spreadsheet squeezed into a dialog box.
             ============================================================ -->
        <Modal :show="!!sheetsFilm" max-width="7xl" @close="sheetsFilm = null">
            <template #header>
                <div class="min-w-0">
                    <p class="text-xs font-semibold text-gray-500">{{ sheetsFilm?.event_name }}</p>
                    <h2 class="truncate text-lg font-extrabold tracking-tight text-gray-900">Master Sheet</h2>
                </div>
            </template>

            <MasterSheetGrid
                v-if="sheetsFilm" :event-id="sheetsFilm.id" max-height="60vh"
                @saved="(n, message) => Swal.fire('Saved', message, 'success')"
            >
                <template #actions>
                    <button type="button" @click="sheetsFilm = null" class="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Close</button>
                </template>
            </MasterSheetGrid>
        </Modal>
    </AuthenticatedLayout>
</template>
