<script setup>
/**
 * A film's tabs: Details, Website, Locations, Schedule, Partners.
 *
 * Shown on the film's own page, and on the Schedules and Partners screens
 * when they are opened from a film, so editing a film's schedule or partners
 * is one of its tabs rather than a trip elsewhere. Opened from the main menu
 * they have no tabs: those are for every site, region and season.
 *
 * Website, Schedule and Partners need a connected website (its link is a film
 * site this app can write to). Without one only Details and Locations show.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    eventId: { type: Number, default: null },
    current: { type: String, required: true },
    // {details: true, website: false, ..., connected: true}
    done: { type: Object, default: () => ({}) },
    // A film not created yet has only its details.
    locked: { type: Boolean, default: false },
});

const ALL = [
    { key: 'details', label: 'Details' },
    { key: 'website', label: 'Website', needsSite: true },
    { key: 'locations', label: 'Locations' },
    { key: 'schedule', label: 'Schedule', needsSite: true },
    { key: 'partners', label: 'Partners', needsSite: true },
];

const tabs = computed(() => ALL.filter((t) => !t.needsSite || props.done.connected !== false));

const href = (key) => {
    if (key === 'partners') return route('sponsorDashboard.index', { film: props.eventId });
    if (key === 'schedule') return route('schedules.index', { film: props.eventId });
    return route('events.show', { event: props.eventId, step: key });
};

const off = (key) => props.locked && key !== 'details';
</script>

<template>
    <nav aria-label="Film tabs" class="rounded-xl bg-white px-2 shadow-card">
        <ul class="flex gap-1 overflow-x-auto">
            <li v-for="t in tabs" :key="t.key">
                <component
                    :is="off(t.key) || t.key === current ? 'span' : Link"
                    :href="off(t.key) || t.key === current ? undefined : href(t.key)"
                    :aria-current="t.key === current ? 'page' : undefined"
                    :aria-disabled="off(t.key) ? 'true' : undefined"
                    :title="off(t.key) ? 'Create the film first' : ''"
                    class="-mb-px flex items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-3.5 text-sm font-bold transition"
                    :class="t.key === current
                        ? 'border-[#16C3D9] text-gray-900'
                        : off(t.key)
                            ? 'cursor-not-allowed border-transparent text-gray-300'
                            : 'border-transparent text-gray-500 hover:border-gray-200 hover:text-gray-900'"
                >
                    {{ t.label }}
                    <svg
                        v-if="done[t.key] && !off(t.key)" class="h-3.5 w-3.5 text-emerald-600" viewBox="0 0 24 24" fill="none"
                        stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-label="done"
                    ><path d="M5 12.5 10 17.5 19 7" /></svg>
                </component>
            </li>
        </ul>
    </nav>
</template>
