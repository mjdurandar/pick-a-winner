<script setup>
import { ref, onMounted, onUnmounted } from 'vue';

/**
 * A wait on a film site's WordPress, said plainly.
 *
 * Schedules and Partners are read and written live on the film site; nothing
 * is kept in this app. WordPress can take a while to answer, so the spinner
 * says why, and after a while says it is still going rather than leave
 * someone wondering whether to click again.
 */
const props = defineProps({
    // What is happening, e.g. "Loading the schedule from Women's Adventure Film Tour…"
    title: { type: String, required: true },
    // Full-screen over the page (a save or delete), or a card in the page (a first load).
    overlay: { type: Boolean, default: false },
    // Seconds before the "still working" line appears.
    slowAfter: { type: Number, default: 10 },
});

const elapsed = ref(0);
let timer = null;
onMounted(() => { timer = setInterval(() => { elapsed.value += 1; }, 1000); });
onUnmounted(() => clearInterval(timer));
</script>

<template>
    <div
        :class="overlay
            ? 'fixed inset-0 z-[60] flex items-center justify-center bg-gray-900/40 p-4'
            : 'flex justify-center rounded-xl bg-white px-6 py-16 shadow-card'"
        role="status" aria-live="polite"
    >
        <div class="flex max-w-md flex-col items-center gap-3 text-center" :class="overlay ? 'rounded-xl bg-white px-6 py-6 shadow-lg' : ''">
            <svg class="h-9 w-9 animate-spin text-[#16C3D9]" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
            </svg>
            <p class="text-sm font-bold text-gray-900">{{ title }}</p>
            <p class="text-xs text-gray-500">
                This comes straight from the film's WordPress website, not from WIN, so it can take a little while
                (usually 5–20 seconds). Please keep this page open.
            </p>
            <p v-if="elapsed >= props.slowAfter" class="text-xs font-semibold text-[#0B7A8A]">
                Still working ({{ elapsed }}s) — WordPress is slow to answer sometimes. No need to click again.
            </p>
        </div>
    </div>
</template>
