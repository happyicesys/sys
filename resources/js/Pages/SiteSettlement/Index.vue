<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import moment from 'moment';
import { t } from '@/i18n';

const props = defineProps({
    settlements: { type: Object, required: true },
    counts: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
});

const statusLabels = { open: t('Open'), closed: t('Closed') };

const filters = ref({
    search: props.filters.search || '',
    status: props.filters.status || '',
    date_from: props.filters.date_from || '',
    date_to: props.filters.date_to || '',
});

function applyFilters() {
    router.get('/site-settlements', { ...filters.value }, { preserveState: true, replace: true });
}
function clearFilters() {
    filters.value = { search: '', status: '', date_from: '', date_to: '' };
    applyFilters();
}
function pickStatus(key) {
    filters.value.status = filters.value.status === key ? '' : key;
    applyFilters();
}

// ---- batch: tick open settlements, mark their unpaid sites paid, close ----
// Only Open settlements on this page can be ticked; the server re-checks.
const selected = ref([]);
const paidDate = ref(moment().format('YYYY-MM-DD'));
const busy = ref(false);
const batchError = computed(() => usePage().props.errors?.settlement || '');
const openRows = computed(() => props.settlements.data.filter((s) => s.status === 'open'));
const allSelected = computed(() => openRows.value.length > 0 && openRows.value.every((s) => selected.value.includes(s.id)));
const selectedRows = computed(() => props.settlements.data.filter((s) => selected.value.includes(s.id)));
const selectedUnpaid = computed(() => selectedRows.value.reduce((n, s) => n + Math.max(0, s.row_count - s.done_count), 0));
const selectedTotal = computed(() => selectedRows.value.reduce((n, s) => n + s.total_cents, 0));
const money = (cents) => (cents / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function toggleAll(e) { selected.value = e.target.checked ? openRows.value.map((s) => s.id) : []; }
function toggleRow(id) {
    const i = selected.value.indexOf(id);
    if (i === -1) selected.value.push(id); else selected.value.splice(i, 1);
}
function payAndClose() {
    if (!selected.value.length || !paidDate.value) return;
    if (!confirm(t('Mark :sites unpaid site(s) in :count settlement(s) as paid on :date and close them? This records each payment in the settlement ledger.', {
        sites: selectedUnpaid.value, count: selected.value.length, date: paidDate.value,
    }))) return;
    busy.value = true;
    router.post('/site-settlements/pay-and-close', { ids: selected.value, paid_date: paidDate.value }, {
        preserveScroll: true,
        onSuccess: () => { selected.value = []; },
        onFinish: () => { busy.value = false; },
    });
}

const statusClass = (s) => ({
    open: 'bg-amber-100 text-amber-800',
    closed: 'bg-blue-100 text-blue-800',
}[s] || 'bg-gray-100 text-gray-700');
</script>

<template>
<Head :title="$t('Site Settlement')" />
<BreezeAuthenticatedLayout>
    <template #header>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $t('Site Settlement') }}</h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
        <div class="flex flex-wrap gap-2 mb-3">
            <span v-for="(label, key) in statusLabels" :key="key"
                class="text-xs font-semibold px-3 py-1.5 rounded-full border bg-white cursor-pointer"
                :class="filters.status === key ? 'border-teal-500 text-teal-700' : 'border-gray-200 text-gray-600'"
                @click="pickStatus(key)">
                {{ label }} <b class="text-gray-900">{{ counts[key] || 0 }}</b>
            </span>
        </div>

        <div class="bg-white rounded-md border p-3 mb-3 grid grid-cols-1 md:grid-cols-6 gap-2 items-start">
            <input v-model="filters.search" :placeholder="$t('CST reference')" class="border rounded-md px-3 py-2 text-sm md:col-span-2" @keyup.enter="applyFilters" />
            <input type="date" v-model="filters.date_from" class="border rounded-md px-3 py-2 text-sm" />
            <input type="date" v-model="filters.date_to" class="border rounded-md px-3 py-2 text-sm" />
            <div class="flex gap-2 md:col-span-2">
                <button @click="applyFilters" class="bg-teal-600 text-white rounded-md px-4 py-2 text-sm font-medium hover:bg-teal-700">{{ $t('Search') }}</button>
                <button @click="clearFilters" class="bg-gray-100 text-gray-700 rounded-md px-3 py-2 text-sm border">{{ $t('Clear') }}</button>
            </div>
        </div>

        <div v-if="selected.length" class="bg-teal-50 border border-teal-200 rounded-md p-3 mb-3 flex flex-wrap items-end gap-3">
            <div class="text-sm text-gray-700">
                {{ $t(':count settlement(s) selected · :sites unpaid site(s) · $:total', { count: selected.length, sites: selectedUnpaid, total: money(selectedTotal) }) }}
            </div>
            <label class="text-xs text-gray-600 flex flex-col">
                {{ $t('Paid date') }}
                <input type="date" v-model="paidDate" class="border rounded-md px-3 py-1.5 text-sm" />
            </label>
            <button @click="payAndClose" :disabled="busy || !paidDate"
                class="bg-green-600 text-white rounded-md px-4 py-2 text-sm font-semibold hover:bg-green-700 disabled:opacity-50">
                ✓ {{ $t('Mark paid & close (:count)', { count: selected.length }) }}
            </button>
            <button @click="selected = []" class="text-sm text-gray-500 underline">{{ $t('Clear') }}</button>
        </div>
        <div v-if="batchError" class="text-sm text-red-600 mb-3">{{ batchError }}</div>

        <div class="bg-white rounded-md border overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                    <tr class="[&>th]:px-4 [&>th]:py-2 [&>th]:whitespace-nowrap [&>th]:text-left">
                        <th class="!pr-0 w-8">
                            <input type="checkbox" class="rounded" :checked="allSelected" :disabled="!openRows.length" @change="toggleAll"
                                :title="$t('Select every open settlement on this page')" />
                        </th>
                        <th>{{ $t('Settlement') }}</th>
                        <th>{{ $t('Date') }}</th>
                        <th>{{ $t('Payout Group / Operator') }}</th>
                        <th class="text-center">{{ $t('Status') }}</th>
                        <th class="text-center">{{ $t('Sites') }}</th>
                        <th class="text-right">{{ $t('Total') }}</th>
                        <th class="text-center">{{ $t('Paid') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in settlements.data" :key="s.id" class="border-t hover:bg-gray-50 cursor-pointer" @click="router.visit('/site-settlements/' + s.id)">
                        <td class="pl-4 pr-0 py-3" @click.stop>
                            <input v-if="s.status === 'open'" type="checkbox" class="rounded" :checked="selected.includes(s.id)" @change="toggleRow(s.id)" />
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="font-semibold text-teal-700">{{ s.reference }}</span>
                            <span v-if="s.is_stale" class="ml-2 text-[10px] font-semibold uppercase tracking-wide bg-red-100 text-red-700 px-1.5 py-0.5 rounded">{{ $t('stale') }}</span>
                        </td>
                        <td class="px-4 py-3">{{ s.settlement_date }}</td>
                        <td class="px-4 py-3">{{ s.head }}</td>
                        <td class="px-4 py-3 text-center">
                            <span class="inline-block text-xs font-bold px-2 py-1 rounded-full" :class="statusClass(s.status)">{{ statusLabels[s.status] || s.status }}</span>
                        </td>
                        <td class="px-4 py-3 text-center">{{ s.count }}</td>
                        <td class="px-4 py-3 text-right font-medium whitespace-nowrap">${{ s.total }}</td>
                        <td class="px-4 py-3 text-center whitespace-nowrap">{{ s.done_count }} / {{ s.row_count }}</td>
                    </tr>
                    <tr v-if="!settlements.data.length"><td colspan="8" class="px-4 py-8 text-center text-gray-400">{{ $t('No settlements yet. Push locked-unpaid rows from the Site Summary page.') }}</td></tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between mt-3 text-sm text-gray-600">
            <span>{{ $t('Showing :from–:to of :total', { from: settlements.from || 0, to: settlements.to || 0, total: settlements.total }) }}</span>
            <div class="flex gap-1">
                <template v-for="(l, i) in settlements.links" :key="i">
                    <Link v-if="l.url" :href="l.url" v-html="l.label" preserve-scroll
                        class="px-3 py-1.5 rounded border text-sm"
                        :class="l.active ? 'bg-teal-600 text-white border-teal-600' : 'bg-white text-gray-600'" />
                    <span v-else v-html="l.label" class="px-3 py-1.5 rounded border text-sm text-gray-300"></span>
                </template>
            </div>
        </div>
    </div>
</BreezeAuthenticatedLayout>
</template>
