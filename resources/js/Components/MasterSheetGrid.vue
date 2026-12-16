<script setup>
/**
 * A film's master sheet: its locations as a grid you can type or paste into.
 *
 * Used by the Master Sheet pop-up on the Films screen and by step 3 of a
 * film's own page, so both load, paste and save exactly the same way. Saving
 * writes the film's locations (location.saveSheetsData), asking first before
 * removing any location that already holds sign-ups or tickets.
 */
import { ref, onMounted, onUnmounted } from 'vue';
import axios from 'axios';
import Swal from 'sweetalert2';

const props = defineProps({
    eventId: { type: Number, required: true },
    // Taller in a page than in a pop-up, where the dialog scrolls instead.
    maxHeight: { type: String, default: '' },
    // The Google master sheet's other columns, shown greyed out after the ones
    // this grid edits. Read only: nothing here changes them yet.
    showSheetColumns: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'loaded']);

const sheetsColumns = ['Location', 'Cinema', 'State', 'Country', 'Date', 'Time', 'Category'];
// The rest of the Google master sheet's columns. Filled in by the sheet sync
// when it runs; never typed, pasted into or saved from here.
const sheetOnlyColumns = [
    'Cinema Contact', 'No. of Screenings', 'Booking Status', 'Ticketing Type', 'Booked By',
    'Date Booking Confirmed', 'Film Format', 'DCP Trailer Sent', 'Media Kit Sent', 'DCP Sent',
    'Specific Deliverable Requests',
];
const greyColumns = () => (props.showSheetColumns ? sheetOnlyColumns : []);
const sheetsData = ref([]);
const rowsToAdd = ref(1);
const originalLocationIds = ref([]); // To tell which locations a save removes
const loading = ref(true);
const saving = ref(false);

// Undo / redo
const sheetsHistory = ref([]);
const historyIndex = ref(-1);
const maxHistorySize = 50;

const blankRow = () => ({ id: null, Location: '', Cinema: '', State: '', Country: '', Date: '', Time: '', Category: '' });

const saveToHistory = () => {
    const currentState = JSON.parse(JSON.stringify(sheetsData.value));

    // Drop any redo states once a new change is made after undoing.
    if (historyIndex.value < sheetsHistory.value.length - 1) {
        sheetsHistory.value = sheetsHistory.value.slice(0, historyIndex.value + 1);
    }

    sheetsHistory.value.push(currentState);

    if (sheetsHistory.value.length > maxHistorySize) {
        sheetsHistory.value.shift();
    } else {
        historyIndex.value = sheetsHistory.value.length - 1;
    }
};

const undoSheets = () => {
    if (historyIndex.value > 0) {
        historyIndex.value--;
        sheetsData.value = JSON.parse(JSON.stringify(sheetsHistory.value[historyIndex.value]));
    }
};

const redoSheets = () => {
    if (historyIndex.value < sheetsHistory.value.length - 1) {
        historyIndex.value++;
        sheetsData.value = JSON.parse(JSON.stringify(sheetsHistory.value[historyIndex.value]));
    }
};

// "Friday, January 23, 2026", "Thursday, 5 March 2026", 23/1/2026, 2026-01-23...
const isDateFormat = (text) => {
    const datePatterns = [
        /^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday),\s+(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2},\s+\d{4}$/i,
        /^(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday),\s+\d{1,2}\s+(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{4}$/i,
        /^\d{1,2}\/\d{1,2}\/\d{4}$/,
        /^\d{4}-\d{2}-\d{2}$/,
        /^(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2},?\s+\d{4}$/i,
    ];
    return datePatterns.some((pattern) => pattern.test(text.trim()));
};

const ids = (rows) => rows.map((row) => row.id).filter((id) => id !== null && id !== undefined);

async function load() {
    loading.value = true;
    sheetsHistory.value = [];
    historyIndex.value = -1;

    try {
        const response = await axios.get(route('location.getSheetsData', { eventId: props.eventId }));
        if (response.data.success && response.data.data.length > 0) {
            sheetsData.value = response.data.data;
            originalLocationIds.value = ids(response.data.data);
        } else {
            sheetsData.value = [blankRow()];
            originalLocationIds.value = [];
        }
    } catch (error) {
        console.error('Error loading sheets data:', error);
        sheetsData.value = [blankRow()];
        originalLocationIds.value = [];
    } finally {
        loading.value = false;
    }

    saveToHistory();
    emit('loaded', originalLocationIds.value.length);
}

// Undo / redo from the keyboard while the grid is on screen.
const keyHandler = (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'z' && !e.shiftKey) {
        e.preventDefault();
        undoSheets();
    } else if ((e.ctrlKey || e.metaKey) && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) {
        e.preventDefault();
        redoSheets();
    }
};

onMounted(() => {
    load();
    document.addEventListener('keydown', keyHandler);
});
onUnmounted(() => document.removeEventListener('keydown', keyHandler));

const addSheetsRow = () => {
    sheetsData.value.push(blankRow());
    saveToHistory();
};

const addMultipleRows = () => {
    const numRows = parseInt(rowsToAdd.value) || 1;
    if (numRows > 0 && numRows <= 1000) {
        for (let i = 0; i < numRows; i++) sheetsData.value.push(blankRow());
        rowsToAdd.value = 1;
        saveToHistory();
    } else {
        Swal.fire('Invalid Number', 'Please enter a number between 1 and 1000', 'warning');
    }
};

const removeSheetsRow = (index) => {
    sheetsData.value.splice(index, 1);
    saveToHistory();
};

const ensureRow = (index) => {
    while (sheetsData.value.length <= index) sheetsData.value.push(blankRow());
    if (!sheetsData.value[index]) sheetsData.value[index] = { id: null };
    if (sheetsData.value[index].id === undefined) sheetsData.value[index].id = null;
};

const handlePaste = (event, rowIndex, columnIndex) => {
    event.preventDefault();
    const pasteData = event.clipboardData.getData('text');
    const currentColumn = sheetsColumns[columnIndex];
    const lines = pasteData.split('\n').filter((line) => line.trim());

    // A column of dates pasted into Date fills Date only, one per row.
    const looksLikeDates = isDateFormat(lines[0]?.trim() || '') || lines.some((line) => isDateFormat(line.trim()));

    if (currentColumn === 'Date' && looksLikeDates) {
        lines.forEach((line, lineIndex) => {
            const dateValue = line.trim();
            if (dateValue) {
                ensureRow(rowIndex + lineIndex);
                sheetsData.value[rowIndex + lineIndex].Date = dateValue;
            }
        });
        sheetsData.value = [...sheetsData.value];
        saveToHistory();
        return;
    }

    if (lines.length === 1 && !pasteData.includes('\t') && !pasteData.includes(',')) {
        // One cell.
        if (!sheetsData.value[rowIndex]) sheetsData.value[rowIndex] = {};
        sheetsData.value[rowIndex][currentColumn] = pasteData.trim();
        event.target.value = pasteData.trim();
        saveToHistory();
        return;
    }

    // Several cells: tab separated (from a spreadsheet), else comma separated,
    // filled in from the cell pasted into.
    lines.forEach((line, lineIndex) => {
        const values = line.includes('\t') ? line.split('\t').map((v) => v.trim()) : line.split(',').map((v) => v.trim());
        const targetRowIndex = rowIndex + lineIndex;
        ensureRow(targetRowIndex);

        values.forEach((value, valueIndex) => {
            const targetColIndex = columnIndex + valueIndex;
            if (targetColIndex < sheetsColumns.length) {
                sheetsData.value[targetRowIndex][sheetsColumns[targetColIndex]] = value;
            }
        });
    });

    sheetsData.value = [...sheetsData.value];
    saveToHistory();
};

let cellChangeTimeout = null;
const handleCellChange = (rowIndex, columnKey, value) => {
    if (!sheetsData.value[rowIndex]) sheetsData.value[rowIndex] = {};
    sheetsData.value[rowIndex][columnKey] = value;

    // One history entry per pause in typing, not one per key.
    clearTimeout(cellChangeTimeout);
    cellChangeTimeout = setTimeout(saveToHistory, 500);
};

const escapeHtml = (value) =>
    String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    })[char]);

// Spell out what each removed screening takes with it. A location taken off the
// master sheet really is deleted, with the entries people already submitted.
const confirmDeletesWithData = async (locationsWithData) => {
    const rows = locationsWithData.map((loc) => {
        const parts = [];
        if (loc.signups) parts.push(`${loc.signups} sign-up${loc.signups === 1 ? '' : 's'}`);
        if (loc.tickets) parts.push(`${loc.tickets} ticket attendee${loc.tickets === 1 ? '' : 's'}`);
        return `<li class="mb-1"><b>${escapeHtml(loc.name)}</b>${loc.date ? ` (${escapeHtml(loc.date)})` : ''}
                <br><span style="color:#b91c1c;">${parts.join(' + ')}</span></li>`;
    }).join('');

    const total = locationsWithData.reduce((sum, loc) => sum + loc.signups + loc.tickets, 0);

    const result = await Swal.fire({
        title: 'Delete these locations and their data?',
        html: `<p class="text-start">You removed ${locationsWithData.length} location${locationsWithData.length === 1 ? '' : 's'}
                  that already ${locationsWithData.length === 1 ? 'has' : 'have'} entries. Saving deletes
                  ${locationsWithData.length === 1 ? 'it' : 'them'} along with <b>${total} attendee record${total === 1 ? '' : 's'}</b>.</p>
               <ul class="text-start" style="max-height:240px; overflow-y:auto;">${rows}</ul>
               <p class="text-start"><b>This cannot be undone.</b> Cancel to leave the sheet as it was —
                  nothing is saved either way until you choose.</p>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Yes, delete permanently',
        cancelButtonText: 'Cancel',
        focusCancel: true,
    });

    return result.isConfirmed;
};

async function save() {
    const dataToSave = sheetsData.value.filter((row) =>
        row.Location || row.Cinema || row.State || row.Country || row.Date || row.Time || row.Category);

    if (dataToSave.length === 0) {
        Swal.fire('Warning', 'No data to save', 'warning');
        return;
    }

    const currentIds = ids(dataToSave);
    const idsToDelete = originalLocationIds.value.filter((id) => !currentIds.includes(id));

    const post = (confirmDeletes) => axios.post(route('location.saveSheetsData'), {
        event_id: props.eventId,
        // The greyed-out master sheet columns are not this grid's to save.
        data: dataToSave.map(({ sheet, ...row }) => row),
        ids_to_delete: idsToDelete,
        confirm_deletes: confirmDeletes,
    });

    saving.value = true;
    try {
        let response = await post(false);

        // Nothing written yet: the server is asking about the attendee data the
        // removed locations hold. Yes replays the identical save.
        if (response.data.needs_confirmation) {
            if (!await confirmDeletesWithData(response.data.locations_with_data)) {
                Swal.fire('Nothing saved', 'You cancelled, so the sheet was left as it was.', 'info');
                return;
            }
            response = await post(true);
        }

        if (response.data.success) {
            await load();
            emit('saved', originalLocationIds.value.length, response.data.message);
        } else {
            Swal.fire('Error', response.data.error || 'Failed to save data', 'error');
        }
    } catch (error) {
        console.error('Error saving sheets data:', error);
        Swal.fire('Error', error.response?.data?.error || 'Failed to save locations', 'error');
    } finally {
        saving.value = false;
    }
}

defineExpose({ save, reload: load });
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center gap-2 border-b border-gray-100 px-3 py-2">
            <button type="button" @click="undoSheets" :disabled="historyIndex <= 0" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 disabled:opacity-40 hover:enabled:bg-gray-50">Undo</button>
            <button type="button" @click="redoSheets" :disabled="historyIndex >= sheetsHistory.length - 1" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 disabled:opacity-40 hover:enabled:bg-gray-50">Redo</button>
            <span class="text-xs text-gray-400">⌘Z / ⌘⇧Z · paste straight from your spreadsheet</span>
        </div>

        <div :class="maxHeight ? 'overflow-auto' : ''" :style="maxHeight ? { maxHeight } : {}">
            <table class="w-full border-collapse text-sm">
                <thead class="sticky top-0 z-10">
                    <tr class="bg-gray-100">
                        <th scope="col" class="w-12 border-b border-gray-200 px-2 py-2 text-center text-[10.5px] font-bold uppercase tracking-wider text-gray-500">#</th>
                        <th v-for="column in sheetsColumns" :key="column" scope="col" class="whitespace-nowrap border-b border-gray-200 px-2 py-2 text-left text-[10.5px] font-bold uppercase tracking-wider text-gray-500">
                            {{ column }}
                        </th>
                        <th
                            v-for="column in greyColumns()" :key="`s-${column}`" scope="col"
                            title="From the Google master sheet. Read only for now."
                            class="whitespace-nowrap border-b border-gray-200 bg-gray-50 px-2 py-2 text-left text-[10.5px] font-bold uppercase tracking-wider text-gray-300"
                        >{{ column }}</th>
                        <th scope="col" class="w-16 border-b border-gray-200 px-2 py-2"><span class="sr-only">Remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="loading">
                        <td :colspan="sheetsColumns.length + greyColumns().length + 2" class="px-4 py-10 text-center text-sm text-gray-400">Loading the locations…</td>
                    </tr>
                    <template v-else>
                        <tr v-for="(row, rowIndex) in sheetsData" :key="rowIndex" class="border-b border-gray-100 hover:bg-gray-50">
                            <td class="px-2 py-1 text-center text-xs tabular-nums text-gray-400">{{ rowIndex + 1 }}</td>
                            <td v-for="(column, columnIndex) in sheetsColumns" :key="column" class="px-1 py-1">
                                <input
                                    :value="row[column]"
                                    type="text"
                                    class="w-full min-w-[110px] rounded-md border-gray-200 px-2 py-1.5 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]"
                                    @input="handleCellChange(rowIndex, column, $event.target.value)"
                                    @paste="handlePaste($event, rowIndex, columnIndex)"
                                />
                            </td>
                            <td v-for="column in greyColumns()" :key="`s-${column}`" class="bg-gray-50 px-1 py-1">
                                <input
                                    :value="row.sheet?.[column] ?? ''" type="text" disabled
                                    :aria-label="`${column} (read only)`"
                                    class="w-full min-w-[110px] cursor-not-allowed rounded-md border-gray-100 bg-gray-50 px-2 py-1.5 text-sm text-gray-400"
                                />
                            </td>
                            <td class="px-2 py-1 text-center">
                                <button
                                    type="button" @click="removeSheetsRow(rowIndex)"
                                    class="rounded-md px-2 py-1 text-xs font-semibold text-red-700 hover:bg-red-50"
                                    :aria-label="`Remove row ${rowIndex + 1}`"
                                >Remove</button>
                            </td>
                        </tr>
                        <tr v-if="!sheetsData.length">
                            <td :colspan="sheetsColumns.length + greyColumns().length + 2" class="px-4 py-10 text-center text-sm text-gray-400">
                                No rows yet. Add one below, or paste straight from your spreadsheet.
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="flex flex-wrap items-center gap-3 border-t border-gray-100 px-3 py-3">
            <button type="button" @click="addSheetsRow" class="rounded-lg border border-gray-200 px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50">+ Add a row</button>
            <label class="flex items-center gap-2 text-xs text-gray-600">
                Add
                <input v-model="rowsToAdd" type="number" min="1" max="1000" class="w-20 rounded-lg border-gray-200 px-2 py-1.5 text-sm focus:border-[#16C3D9] focus:ring-[#16C3D9]" aria-label="How many rows to add" />
                rows
                <button type="button" @click="addMultipleRows" class="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">Add</button>
            </label>
            <span class="flex-1"></span>
            <p class="text-xs text-gray-500">{{ sheetsData.length }} row{{ sheetsData.length === 1 ? '' : 's' }}</p>
            <slot name="actions" :saving="saving" :save="save" />
            <button type="button" @click="save" :disabled="saving || loading" class="rounded-lg bg-[#16C3D9] px-4 py-2 text-sm font-bold text-[#06242A] hover:brightness-105 disabled:opacity-50">
                {{ saving ? 'Saving…' : 'Save master sheet' }}
            </button>
        </div>
    </div>
</template>
