<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';

/**
 * A small map for placing one pin, built from OpenStreetMap's map tiles.
 *
 * No map library: the tiles are plain images laid out with the standard web
 * map arithmetic, so there is nothing to install and no key. Click (or tap) to
 * put the pin there; drag to move around; + and − to zoom. The pin is what the
 * film site's own schedule map shows for this session.
 */
const props = defineProps({
    latitude: { type: [String, Number], default: '' },
    longitude: { type: [String, Number], default: '' },
    height: { type: Number, default: 260 },
});

const emit = defineEmits(['pick']);

const TILE = 256;
const MIN_ZOOM = 2;
const MAX_ZOOM = 18;

const box = ref(null);
const width = ref(600);

const toNumber = (v) => (v === '' || v === null || v === undefined || Number.isNaN(Number(v)) ? null : Number(v));
const pin = computed(() => {
    const lat = toNumber(props.latitude);
    const lng = toNumber(props.longitude);
    return lat === null || lng === null || Math.abs(lat) > 85 || Math.abs(lng) > 180 ? null : { lat, lng };
});

const zoom = ref(pin.value ? 15 : MIN_ZOOM);
const center = ref(pin.value ? { ...pin.value } : { lat: 20, lng: 140 });

// -- web mercator -------------------------------------------------------------

const worldSize = (z) => TILE * 2 ** z;

function project({ lat, lng }, z) {
    const s = Math.sin((Math.max(-85.05, Math.min(85.05, lat)) * Math.PI) / 180);
    return {
        x: ((lng + 180) / 360) * worldSize(z),
        y: (0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI)) * worldSize(z),
    };
}

function unproject({ x, y }, z) {
    const size = worldSize(z);
    const lng = (x / size) * 360 - 180;
    const n = Math.PI - (2 * Math.PI * y) / size;
    return { lat: (180 / Math.PI) * Math.atan(Math.sinh(n)), lng: ((((lng + 180) % 360) + 360) % 360) - 180 };
}

// Top-left corner of the view, in world pixels.
const origin = computed(() => {
    const c = project(center.value, zoom.value);
    return { x: c.x - width.value / 2, y: c.y - props.height / 2 };
});

const tiles = computed(() => {
    const z = zoom.value;
    const count = 2 ** z;
    const { x: left, y: top } = origin.value;
    const out = [];
    for (let ty = Math.floor(top / TILE); ty <= Math.floor((top + props.height) / TILE); ty++) {
        if (ty < 0 || ty >= count) continue;
        for (let tx = Math.floor(left / TILE); tx <= Math.floor((left + width.value) / TILE); tx++) {
            const wrapped = ((tx % count) + count) % count;
            out.push({
                key: `${z}/${tx}/${ty}`,
                src: `https://tile.openstreetmap.org/${z}/${wrapped}/${ty}.png`,
                left: tx * TILE - left,
                top: ty * TILE - top,
            });
        }
    }
    return out;
});

const pinAt = computed(() => {
    if (!pin.value) return null;
    const p = project(pin.value, zoom.value);
    return { left: p.x - origin.value.x, top: p.y - origin.value.y };
});

// Set by a click on the map, so the view does not jump to the new pin.
let picking = false;

// Typing coordinates or picking a search result moves the view to the pin.
watch(pin, (now, before) => {
    if (!now) return;
    if (before && Math.abs(now.lat - before.lat) < 1e-9 && Math.abs(now.lng - before.lng) < 1e-9) return;
    if (!picking) {
        center.value = { ...now };
        if (zoom.value < 13) zoom.value = 15;
    }
    picking = false;
});

// -- dragging and clicking ----------------------------------------------------

let drag = null;

function pointerDown(e) {
    if (e.button !== undefined && e.button !== 0) return;
    drag = { x: e.clientX, y: e.clientY, start: project(center.value, zoom.value), moved: false };
    e.currentTarget.setPointerCapture?.(e.pointerId);
}

function pointerMove(e) {
    if (!drag) return;
    const dx = e.clientX - drag.x;
    const dy = e.clientY - drag.y;
    if (!drag.moved && Math.hypot(dx, dy) < 4) return;
    drag.moved = true;
    const size = worldSize(zoom.value);
    center.value = unproject({ x: drag.start.x - dx, y: Math.max(0, Math.min(size, drag.start.y - dy)) }, zoom.value);
}

function pointerUp(e) {
    if (!drag) return;
    const wasClick = !drag.moved;
    drag = null;
    if (!wasClick) return;

    const rect = box.value.getBoundingClientRect();
    const at = unproject({ x: origin.value.x + (e.clientX - rect.left), y: origin.value.y + (e.clientY - rect.top) }, zoom.value);
    picking = true; // The pin moves under the cursor; the view stays put.
    emit('pick', { latitude: round(at.lat), longitude: round(at.lng) });
}

const round = (n) => String(Math.round(n * 1e7) / 1e7);

function zoomBy(step) {
    zoom.value = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, zoom.value + step));
}

function centreOnPin() {
    if (!pin.value) return;
    center.value = { ...pin.value };
    zoom.value = Math.max(zoom.value, 15);
}

// -- size -----------------------------------------------------------------------

let observer = null;
onMounted(() => {
    width.value = box.value?.clientWidth || 600;
    observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width || width.value; });
    observer.observe(box.value);
});
onUnmounted(() => observer?.disconnect());
</script>

<template>
    <div
        ref="box"
        class="relative select-none overflow-hidden rounded-lg border border-gray-200 bg-[#AAD3DF]"
        :style="{ height: `${height}px`, touchAction: 'none', cursor: 'crosshair' }"
        @pointerdown="pointerDown"
        @pointermove="pointerMove"
        @pointerup="pointerUp"
        @pointercancel="drag = null"
    >
        <img
            v-for="t in tiles" :key="t.key" :src="t.src" alt="" draggable="false"
            class="pointer-events-none absolute max-w-none"
            :style="{ left: `${t.left}px`, top: `${t.top}px`, width: '256px', height: '256px' }"
        />

        <!-- The pin: its point sits on the spot. -->
        <svg
            v-if="pinAt" viewBox="0 0 24 36" class="pointer-events-none absolute h-9 w-6 drop-shadow"
            :style="{ left: `${pinAt.left - 12}px`, top: `${pinAt.top - 36}px` }"
        >
            <path d="M12 0C5.4 0 0 5.3 0 11.9 0 20.8 12 36 12 36s12-15.2 12-24.1C24 5.3 18.6 0 12 0z" fill="#16C3D9" stroke="#000" stroke-width="1.5" />
            <circle cx="12" cy="12" r="4.5" fill="#000" />
        </svg>

        <div class="absolute right-2 top-2 flex flex-col overflow-hidden rounded-lg border border-gray-300 bg-white shadow" @pointerdown.stop>
            <button type="button" class="h-8 w-8 text-lg font-bold text-gray-700 hover:bg-gray-100" title="Zoom in" @click="zoomBy(1)">+</button>
            <button type="button" class="h-8 w-8 border-t border-gray-200 text-lg font-bold text-gray-700 hover:bg-gray-100" title="Zoom out" @click="zoomBy(-1)">−</button>
            <button
                v-if="pin" type="button" class="h-8 w-8 border-t border-gray-200 text-gray-700 hover:bg-gray-100" title="Back to the pin"
                @click="centreOnPin"
            >
                <svg viewBox="0 0 24 24" class="mx-auto h-4 w-4" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3" /><path d="M12 2v4M12 18v4M2 12h4M18 12h4" /></svg>
            </button>
        </div>

        <p v-if="!pin" class="pointer-events-none absolute left-2 top-2 rounded bg-white/90 px-2 py-1 text-xs font-semibold text-gray-700 shadow">
            No pin yet: find the venue, or click the spot
        </p>

        <a
            href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener"
            class="absolute bottom-0 right-0 bg-white/80 px-1.5 text-[10px] text-gray-700" @pointerdown.stop
        >© OpenStreetMap contributors</a>
    </div>
</template>
