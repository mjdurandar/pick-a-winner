<script setup>
/**
 * The master sheet against the website's schedule, for one film.
 *
 * Both ways round:
 *  - the film's upcoming locations the website does not list yet, each with
 *    the session that would list it, added to the website (as drafts unless
 *    asked otherwise);
 *  - the website's sessions the master sheet does not have, each with the
 *    location that would add it, added to the film's Locations.
 * Shown at the top of the Schedules screen when it is opened from a film,
 * above the film's sessions.
 */
import { ref, computed, onMounted } from 'vue';
import axios from 'axios';
import Swal from 'sweetalert2';

const props = defineProps({
    eventId: { type: Number, required: true },
    siteLabel: { type: String, default: 'the website' },
});

const emit = defineEmits(['added']);

const n = (v) => (v ?? 0).toLocaleString();

const plan = ref(null);
const planLoading = ref(false);
const planError = ref('');
const picked = ref([]);
const publish = ref(false);
const adding = ref(false);
const addResult = ref(null);

async function loadPlan() {
    planLoading.value = true;
    planError.value = '';
    try {
        const { data } = await axios.get(route('filmSetup.schedulePlan', { event: props.eventId }));
        plan.value = data;
        picked.value = data.missing.map((m) => m.location.id);
        // Upcoming shows are ticked; past ones and look-alikes wait to be asked for.
        lpicked.value = (data.not_in_locations ?? [])
            .filter((r) => !r.past && !r.exact && !r.similar.length)
            .map((r) => r.session.id);
    } catch (e) {
        planError.value = e.response?.data?.message || 'Could not read the schedule from the website.';
    } finally {
        planLoading.value = false;
    }
}

const allPicked = computed({
    get: () => !!plan.value?.missing.length && picked.value.length === plan.value.missing.length,
    set: (on) => { picked.value = on ? plan.value.missing.map((m) => m.location.id) : []; },
});

/* -------------------- the website's sessions, into Locations -- */

const lpicked = ref([]);
const ladding = ref(false);
const lresult = ref(null);
const toLocations = computed(() => (plan.value?.not_in_locations ?? []).filter((r) => !r.exact));
const pastCount = computed(() => toLocations.value.filter((r) => r.past).length);

const allLPicked = computed({
    get: () => !!toLocations.value.length && lpicked.value.length === toLocations.value.length,
    set: (on) => { lpicked.value = on ? toLocations.value.map((r) => r.session.id) : []; },
});
const tickUpcoming = () => { lpicked.value = toLocations.value.filter((r) => !r.past).map((r) => r.session.id); };

const shortDate = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '');

async function addToLocations() {
    const count = lpicked.value.length;
    const ok = await Swal.fire({
        icon: 'question',
        title: `Add ${count} location${count === 1 ? '' : 's'} to this film?`,
        html: 'They are added to the film\'s <b>Locations</b> (the master sheet in this app), so hosts and sign-ups can use them. Nothing changes on the website.',
        showCancelButton: true,
        confirmButtonText: 'Add them',
        confirmButtonColor: '#16C3D9',
    });
    if (!ok.isConfirmed) return;

    ladding.value = true;
    lresult.value = null;
    try {
        const { data } = await axios.post(route('filmSetup.addToLocations', { event: props.eventId }), {
            session_ids: lpicked.value,
        });
        lresult.value = data;
        await loadPlan();
    } catch (e) {
        Swal.fire('Nothing added', e.response?.data?.message || 'Could not add the locations.', 'error');
    } finally {
        ladding.value = false;
    }
}

const KIND_LABEL = { theatrical: 'Theatrical', national: 'AE Tour Stop', independent: 'Host a Show' };

const when = (s) => (s.tbc ? 'TBC' : [s.date, s.start].filter(Boolean).join(' '));

async function addToSchedule() {
    const count = picked.value.length;
    const ok = await Swal.fire({
        icon: 'question',
        title: `Add ${count} session${count === 1 ? '' : 's'} to ${plan.value.site_label}?`,
        html: publish.value
            ? 'They go <b>live on the public schedule</b> straight away (any without a show type or time zone stay as drafts).'
            : 'They are added as <b>drafts</b>, so nothing shows publicly until you publish them in the list below.',
        showCancelButton: true,
        confirmButtonText: 'Add them',
        confirmButtonColor: '#16C3D9',
    });
    if (!ok.isConfirmed) return;

    adding.value = true;
    addResult.value = null;
    try {
        const { data } = await axios.post(route('filmSetup.addToSchedule', { event: props.eventId }), {
            location_ids: picked.value,
            publish: publish.value,
        });
        addResult.value = data;
        emit('added', data);
        await loadPlan();
    } catch (e) {
        Swal.fire('Nothing added', e.response?.data?.message || 'Could not add the sessions.', 'error');
    } finally {
        adding.value = false;
    }
}

onMounted(loadPlan);
</script>

<template>
    <section class="rounded-xl bg-white p-5 shadow-card">
        <div class="flex flex-wrap items-start gap-3">
            <div class="min-w-0 flex-1">
                <h3 class="text-base font-extrabold tracking-tight text-gray-900">From the master sheet</h3>
                <p class="mt-1 text-sm text-gray-500">
                    The locations on the master sheet that {{ siteLabel }} does not list yet, each with the session that would list it.
                </p>
            </div>
            <button v-if="plan && !planLoading" type="button" @click="loadPlan" class="text-xs font-semibold text-[#0B7A8A] underline">Compare again</button>
        </div>

                <div v-if="planLoading" role="status" class="mt-4 flex items-center gap-3 rounded-lg bg-gray-50 px-4 py-6 text-sm text-gray-600">
                    <svg class="h-5 w-5 animate-spin text-[#16C3D9]" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                    Comparing the master sheet with {{ siteLabel }}…
                </div>

                <div v-else-if="planError" class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ planError }}
                    <button type="button" @click="loadPlan" class="ml-2 font-semibold underline">Try again</button>
                </div>

                <template v-else-if="plan">
                    <div class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div class="rounded-lg border border-gray-200 p-3">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500">Already listed</p>
                            <p class="mt-0.5 text-2xl font-extrabold text-gray-900">{{ n(plan.matched) }}</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 p-3">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500">Not listed yet</p>
                            <p class="mt-0.5 text-2xl font-extrabold text-gray-900">{{ n(plan.missing.length) }}</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 p-3">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500">On the website, not in Locations</p>
                            <p class="mt-0.5 text-2xl font-extrabold text-gray-900">{{ n(plan.on_site_only) }}</p>
                        </div>
                    </div>
                    <p v-if="plan.past_missing" class="mt-2 text-xs text-gray-500">
                        {{ plan.past_missing }} past location{{ plan.past_missing === 1 ? ' is' : 's are' }} not listed either; left out, as {{ plan.past_missing === 1 ? 'it has' : 'they have' }} already happened.
                    </p>

                    <div v-if="addResult" class="mt-4 rounded-lg border px-4 py-3 text-sm" :class="addResult.failed.length ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-800'">
                        Added {{ addResult.added.length }} session{{ addResult.added.length === 1 ? '' : 's' }}
                        ({{ addResult.added.filter((a) => a.published).length }} live, {{ addResult.added.filter((a) => !a.published).length }} draft).
                        <ul v-if="addResult.failed.length" class="mt-1 list-disc pl-5">
                            <li v-for="f in addResult.failed" :key="f.name"><b>{{ f.name }}</b>: {{ f.message }}</li>
                        </ul>
                    </div>

                    <p v-if="!plan.missing.length" class="mt-4 rounded-lg bg-gray-50 px-4 py-6 text-center text-sm text-gray-600">
                        Every upcoming location on the master sheet is already on the {{ plan.site_label }} schedule.
                    </p>

                    <template v-else>
                        <div class="mt-4 overflow-x-auto rounded-lg border border-gray-200">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 text-left text-[10.5px] font-bold uppercase tracking-wider text-gray-500">
                                    <tr>
                                        <th class="w-10 px-3 py-2"><input v-model="allPicked" type="checkbox" aria-label="Pick all" class="h-4 w-4 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" /></th>
                                        <th class="px-3 py-2">On the master sheet</th>
                                        <th class="px-3 py-2">Session to add</th>
                                        <th class="px-3 py-2">When</th>
                                        <th class="px-3 py-2">Region / area</th>
                                        <th class="px-3 py-2">Show type / time zone</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <tr v-for="m in plan.missing" :key="m.location.id" class="align-top hover:bg-gray-50">
                                        <td class="px-3 py-2"><input v-model="picked" type="checkbox" :value="m.location.id" :aria-label="`Add ${m.location.name}`" class="h-4 w-4 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" /></td>
                                        <td class="px-3 py-2">
                                            <p class="font-semibold text-gray-900">{{ m.location.name }}</p>
                                            <p class="text-xs text-gray-500">{{ m.location.category || 'No show type' }}</p>
                                        </td>
                                        <td class="px-3 py-2">
                                            <p class="font-semibold text-gray-900">{{ m.session.title }}</p>
                                            <p class="text-xs text-gray-500">{{ m.session.location }}<template v-if="m.session.venue"> · {{ m.session.venue }}</template></p>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-2 tabular-nums text-gray-700">{{ when(m.session) }}</td>
                                        <td class="px-3 py-2 text-gray-700">
                                            {{ m.session.region_name || '—' }}
                                            <span class="block text-xs" :class="m.session.area_name ? 'text-gray-500' : 'text-amber-700'">{{ m.session.area_name || 'No area matched' }}</span>
                                        </td>
                                        <td class="px-3 py-2">
                                            <span v-if="m.session.kind" class="text-gray-700">{{ KIND_LABEL[m.session.kind] }}</span>
                                            <span v-else class="text-xs font-semibold text-amber-700">No show type — added as a draft</span>
                                            <span v-if="m.session.time_zone" class="block text-xs text-gray-500">{{ m.session.time_zone.replace(/_/g, ' ') }}</span>
                                            <span v-else class="block text-xs font-semibold text-amber-700" title="Give the location a state (and country) on the master sheet, or set the time zone on the website after adding.">No time zone — added as a draft</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-4 flex flex-wrap items-center gap-4">
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input v-model="publish" type="radio" :value="false" class="text-[#16C3D9] focus:ring-[#16C3D9]" />
                                Add as drafts <span class="text-xs text-gray-500">(check them in the list below, then publish)</span>
                            </label>
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input v-model="publish" type="radio" :value="true" class="text-[#16C3D9] focus:ring-[#16C3D9]" />
                                Publish straight away
                            </label>
                            <span class="flex-1"></span>
                            <button
                                type="button" @click="addToSchedule" :disabled="adding || !picked.length"
                                class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-40"
                            >{{ adding ? 'Adding…' : `Add ${picked.length} to ${plan.site_label}` }}</button>
                        </div>
                    </template>

                    <!-- The other way round: the website's sessions, into Locations -->
                    <div class="mt-6 border-t border-gray-100 pt-5">
                        <h4 class="text-sm font-extrabold tracking-tight text-gray-900">From the website, into Locations</h4>
                        <p class="mt-1 text-sm text-gray-500">
                            Sessions on {{ plan.site_label }} that this film's Locations do not have yet, each with the location row that would add them.
                        </p>

                        <div v-if="lresult" class="mt-3 rounded-lg border px-4 py-3 text-sm" :class="lresult.skipped.length ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-800'">
                            Added {{ lresult.added.length }} location{{ lresult.added.length === 1 ? '' : 's' }} to this film.
                            <template v-if="lresult.skipped.length">Skipped {{ lresult.skipped.length }} already there: {{ lresult.skipped.join(', ') }}.</template>
                        </div>

                        <p v-if="!toLocations.length" class="mt-3 rounded-lg bg-gray-50 px-4 py-6 text-center text-sm text-gray-600">
                            Every session on the {{ plan.site_label }} schedule is already in this film's Locations.
                        </p>

                        <template v-else>
                            <div class="mt-3 max-h-[28rem] overflow-auto rounded-lg border border-gray-200">
                                <table class="w-full text-sm">
                                    <thead class="sticky top-0 bg-gray-50 text-left text-[10.5px] font-bold uppercase tracking-wider text-gray-500">
                                        <tr>
                                            <th class="w-10 px-3 py-2"><input v-model="allLPicked" type="checkbox" aria-label="Pick all" class="h-4 w-4 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" /></th>
                                            <th class="px-3 py-2">On the website</th>
                                            <th class="px-3 py-2">When</th>
                                            <th class="px-3 py-2">Location to add</th>
                                            <th class="px-3 py-2">State / country</th>
                                            <th class="px-3 py-2">Category</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <tr v-for="r in toLocations" :key="r.session.id" class="align-top hover:bg-gray-50" :class="r.past ? 'text-gray-500' : ''">
                                            <td class="px-3 py-2"><input v-model="lpicked" type="checkbox" :value="r.session.id" :aria-label="`Add ${r.location.name}`" class="h-4 w-4 rounded border-gray-300 text-[#16C3D9] focus:ring-[#16C3D9]" /></td>
                                            <td class="px-3 py-2">
                                                <p class="font-semibold" :class="r.past ? 'text-gray-600' : 'text-gray-900'">{{ r.session.location || r.session.title }}</p>
                                                <p class="text-xs text-gray-500">{{ r.session.venue || 'No venue' }}<template v-if="!r.session.published"> · draft</template></p>
                                            </td>
                                            <td class="whitespace-nowrap px-3 py-2 tabular-nums">
                                                <template v-if="r.session.tbc || !r.session.date">To be confirmed</template>
                                                <template v-else>{{ shortDate(r.session.date) }}<span v-if="r.session.start" class="block text-xs text-gray-500">{{ r.session.start }}</span></template>
                                                <span v-if="r.past" class="mt-0.5 inline-block rounded bg-gray-100 px-1.5 py-0.5 text-[10.5px] font-bold uppercase text-gray-500">Past</span>
                                            </td>
                                            <td class="px-3 py-2">
                                                <p class="font-semibold" :class="r.past ? 'text-gray-600' : 'text-gray-900'">{{ r.location.name }}</p>
                                                <p v-if="r.similar.length" class="text-xs font-semibold text-amber-700">Looks like {{ r.similar.join(', ') }} — tick only if it is a different show</p>
                                            </td>
                                            <td class="px-3 py-2">
                                                {{ r.location.state || '—' }}
                                                <span class="block text-xs" :class="r.location.country ? 'text-gray-500' : 'text-amber-700'">{{ r.location.country || 'No country' }}</span>
                                            </td>
                                            <td class="px-3 py-2">{{ r.location.category || '—' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <p class="text-xs text-gray-500">
                                    {{ toLocations.length - pastCount }} upcoming<template v-if="pastCount">, {{ pastCount }} past (not ticked)</template>.
                                </p>
                                <button v-if="pastCount" type="button" @click="tickUpcoming" class="text-xs font-semibold text-[#0B7A8A] underline">Tick upcoming only</button>
                                <span class="flex-1"></span>
                                <button
                                    type="button" @click="addToLocations" :disabled="ladding || !lpicked.length"
                                    class="h-10 rounded-lg bg-[#16C3D9] px-4 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-40"
                                >{{ ladding ? 'Adding…' : `Add ${lpicked.length} to Locations` }}</button>
                            </div>
                        </template>
                    </div>
                </template>
    </section>
</template>
