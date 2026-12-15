<script setup>
/**
 * The master sheet against the website's schedule, for one film.
 *
 * Lists the film's upcoming locations the website does not list yet, each
 * with the session that would list it, and adds the ticked ones (as drafts
 * unless asked otherwise). Shown at the top of the Schedules screen when it is
 * opened from a film, above the film's sessions.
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

const KIND_LABEL = { theatrical: 'Theatrical', national: 'AE Tour Stop', independent: 'Host a Show' };

const when = (s) => (s.tbc ? 'TBC' : [s.date, s.start].filter(Boolean).join(' '));

async function addToSchedule() {
    const count = picked.value.length;
    const ok = await Swal.fire({
        icon: 'question',
        title: `Add ${count} session${count === 1 ? '' : 's'} to ${plan.value.site_label}?`,
        html: publish.value
            ? 'They go <b>live on the public schedule</b> straight away (any without a show type stay as drafts).'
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
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500">On the website only</p>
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
                                        <th class="px-3 py-2">Show type</th>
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
                                            <span v-else class="text-xs font-semibold text-amber-700">None — added as a draft</span>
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
                </template>
    </section>
</template>
