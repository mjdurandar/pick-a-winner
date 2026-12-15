<script setup>
/**
 * A film's steps: Details, Website, Locations, Schedule, Partners.
 *
 * Shown on the film's own page, and on the Schedules and Partners screens
 * when they are opened from a film, so editing a film's schedule or partners
 * is one of its steps rather than a trip elsewhere. Opened from the main menu
 * they have no steps: those are for every site, region and season.
 */
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    eventId: { type: Number, default: null },
    current: { type: String, required: true },
    // {details: true, website: false, ...}
    done: { type: Object, default: () => ({}) },
    // A film not created yet has only its details.
    locked: { type: Boolean, default: false },
});

const STEPS = [
    { key: 'details', label: 'Details', hint: 'The film' },
    { key: 'website', label: 'Website', hint: 'Where it is listed' },
    { key: 'locations', label: 'Locations', hint: 'The master sheet' },
    { key: 'schedule', label: 'Schedule', hint: 'On the website' },
    { key: 'partners', label: 'Partners', hint: 'On the website' },
];

const href = (key) => {
    if (key === 'partners') return route('sponsorDashboard.index', { film: props.eventId });
    if (key === 'schedule') return route('schedules.index', { film: props.eventId });
    return route('events.show', { event: props.eventId, step: key });
};
</script>

<template>
    <nav aria-label="Film setup steps" class="rounded-xl bg-white p-2 shadow-card">
        <ol class="grid gap-1 sm:grid-cols-5">
            <li v-for="(s, i) in STEPS" :key="s.key">
                <component
                    :is="locked && s.key !== 'details' ? 'span' : (s.key === current ? 'span' : Link)"
                    :href="locked || s.key === current ? undefined : href(s.key)"
                    :aria-current="s.key === current ? 'step' : undefined"
                    :aria-disabled="locked && s.key !== 'details' ? 'true' : undefined"
                    :title="locked && s.key !== 'details' ? 'Create the film first' : ''"
                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left transition"
                    :class="[
                        s.key === current ? 'bg-[#ECFAFD] ring-1 ring-[#16C3D9]' : 'hover:bg-gray-50',
                        locked && s.key !== 'details' ? 'cursor-not-allowed opacity-40 hover:bg-transparent' : '',
                    ]"
                >
                    <span
                        class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-extrabold"
                        :class="s.key === current ? 'bg-[#16C3D9] text-[#06242A]' : done[s.key] ? 'bg-gray-900 text-white' : 'bg-gray-100 text-gray-500'"
                    >
                        <template v-if="done[s.key] && s.key !== current">&#10003;</template>
                        <template v-else>{{ i + 1 }}</template>
                    </span>
                    <span class="min-w-0">
                        <span class="block truncate text-sm font-bold text-gray-900">{{ s.label }}</span>
                        <span class="block truncate text-xs text-gray-500">{{ s.hint }}</span>
                    </span>
                </component>
            </li>
        </ol>
    </nav>
</template>
