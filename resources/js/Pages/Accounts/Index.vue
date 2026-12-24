<script setup>
// Transactions → GST & Reconciliation (Brian, 2026-12-05; BANK_RECONCILIATION_PLAN_2026-12-03.md §5).
// One page, one quarter picker, tabs GST · Files · Settings. Every figure and every to-do is
// decided on the server (App\Services\Reconciliation\QuarterReview); this page only draws them,
// in words a non-accountant can follow.
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import axios from 'axios';
import { t, tk } from '@/i18n';

const props = defineProps({
    tab: { type: String, default: 'gst' },
    quarters: { type: Array, default: () => [] },
    review: { type: Object, required: true },
    terms: { type: Object, default: null },
    canSettings: { type: Boolean, default: false },
});

const page = usePage();
const can = (p) => (page.props.auth?.roles || []).includes('superadmin') || (page.props.auth?.permissions || []).includes(p);
const flash = computed(() => page.props.flash?.success);

const q = computed(() => props.review.quarter);
const fig = computed(() => props.review.figures);
const currentTab = ref(['gst', 'files', 'settings'].includes(props.tab) ? props.tab : 'gst');

// The server sends these sentences as keys (QuarterReview); listed here so i18n:scan finds them.
const TODO_TEXT = [
    tk('Set up which operators are on this GST return, and at what rate.'),
    tk(':operator sold :amount this quarter, and how it goes on the GST return is not decided yet.'),
    tk(':count days of this quarter are not worked out yet, so the figures are too low. Press Refresh and wait a few minutes.'),
    tk('The NETS file for :date is missing.'),
    tk('The NETS file for :date is in but not synced yet.'),
    tk('The NETS file for :date looks incomplete: :product has :count lines, usually about :usual.'),
    tk('There are no NETS files before :date, so card sales before then cannot be checked against NETS.'),
];
void TODO_TEXT;

const money = (cents) => {
    const v = (Number(cents) || 0) / 100;
    return (v < 0 ? '-$' : '$') + Math.abs(v).toLocaleString('en-SG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};
const plain = (cents) => ((Number(cents) || 0) / 100).toFixed(2);
const day = (ymd) => ymd ? new Date(ymd + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
const monthName = (ym) => new Date(ym + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

const todoText = (item) => {
    const params = { ...(item.params || {}) };
    if (params.date) params.date = day(params.date);
    for (const [k, v] of Object.entries(item.money || {})) params[k] = money(v);
    return t(item.key, params);
};

function go(params) {
    router.get('/accounts', { q: q.value.key, tab: currentTab.value, ...params }, { preserveState: false });
}
function switchTab(name) {
    currentTab.value = name;
    window.history.replaceState({}, '', `/accounts?q=${q.value.key}&tab=${name}`);
}

const copied = ref(null);
async function copy(box, cents) {
    try {
        await navigator.clipboard.writeText(plain(cents));
        copied.value = box;
        setTimeout(() => { copied.value = null; }, 1500);
    } catch (e) { /* the figure stays on screen to type */ }
}

const statusLine = computed(() => {
    if (props.review.status === 'running') return { text: t('Quarter still running'), cls: 'bg-gray-100 text-gray-700' };
    if (props.review.status === 'ready') return { text: t('Ready to file'), cls: 'bg-emerald-100 text-emerald-800' };
    return { text: t(':count things to do', { count: props.review.blocking }), cls: 'bg-amber-100 text-amber-800' };
});
const dueLine = computed(() => {
    const d = q.value.days_to_due;
    if (d === null) return t('due :date', { date: day(q.value.due) });
    if (d < 0) return t('due :date (date has passed)', { date: day(q.value.due) });
    return t('due :date (:days days left)', { date: day(q.value.due), days: d });
});

function confirmComplete(date) {
    if (!confirm(t('Mark the NETS file for :date as complete? Only do this if NETS confirms the low count is real.', { date: day(date) }))) return;
    router.post(`/accounts/nets-days/${date}/complete`, {}, { preserveScroll: true });
}
function undoComplete(date) {
    router.delete(`/accounts/nets-days/${date}/complete`, { preserveScroll: true });
}
function refresh() {
    router.post('/accounts/refresh', { q: q.value.key }, { preserveScroll: true });
}

const showDetails = ref(false);
const railNames = { card: tk('Card terminals'), qr: tk('QR (Omise)'), cash: tk('Cash'), other: tk('Other (Grab, HID…)') };
const bankChecked = { card: true, qr: true, cash: false, other: false };

// ---- Files tab
const uploading = ref(false);
const results = ref([]);
const dragging = ref(false);
async function sendFiles(fileList) {
    const files = Array.from(fileList || []);
    if (!files.length) return;
    uploading.value = true;
    const form = new FormData();
    files.forEach((f) => form.append('files[]', f));
    try {
        const { data } = await axios.post('/accounts/files', form);
        results.value = data.results;
    } catch (e) {
        results.value = [{ file: '', ok: false, message: e.response?.data?.message || t('Upload failed. Try again.') }];
    } finally {
        uploading.value = false;
    }
}
function onDrop(e) { dragging.value = false; sendFiles(e.dataTransfer.files); }

const calendar = computed(() => {
    const byMonth = {};
    for (const d of props.review.files.days) {
        const ym = d.date.slice(0, 7);
        (byMonth[ym] ||= []).push(d);
    }
    return Object.entries(byMonth).map(([ym, days]) => {
        const lead = (new Date(ym + '-01T00:00:00').getDay() + 6) % 7; // Monday first
        return { ym, lead, days };
    });
});
const dayStyle = {
    ok: 'bg-emerald-50 border-emerald-300 text-emerald-800',
    missing: 'bg-red-50 border-red-300 text-red-700',
    unsynced: 'bg-sky-50 border-sky-300 text-sky-800',
    incomplete: 'bg-amber-50 border-amber-400 text-amber-800',
};
const dayMark = { ok: '✓', missing: '✗', unsynced: '…', incomplete: '⚠' };
const dayTip = (d) => {
    const lines = [];
    if (d.state === 'ok') lines.push(t('File in and synced'));
    if (d.state === 'missing') lines.push(t('No file yet'));
    if (d.state === 'unsynced') lines.push(t('File in, not synced yet'));
    for (const s of d.short) lines.push(t(':product has :count lines, usually about :usual.', s));
    if (d.confirmed_complete) lines.push(t('Marked complete by :name', { name: d.confirmed_complete.by || '-' }));
    for (const r of d.reports) lines.push(`${r.file}${r.duplicate ? ' — ' + t('Duplicate file') : ''}`);
    return lines.join('\n');
};
const dayLink = (d) => {
    const r = d.reports.find((x) => !x.duplicate) || d.reports[0];
    return r ? `/card-settlements/${r.id}` : null;
};

// ---- Settings tab
const treatments = {
    standard: { text: tk('Standard-rated (GST charged)'), tip: tk('Our sale, GST at the rate shown is inside the price.') },
    zero_rated: { text: tk('Zero-rated (0%)'), tip: tk('Our sale, taxable at 0%. Goes in Box 2.') },
    exempt: { text: tk('Exempt'), tip: tk('Our sale, exempt from GST. Goes in Box 3.') },
    not_our_sale: { text: tk('Not our sale (we only collect)'), tip: tk('The operator is the seller; we collect the money for them. Left off our return.') },
    undecided: { text: tk('Not decided yet'), tip: tk('Waiting for the accountant. The quarter is not ready while this operator sells.') },
};
const termForm = useForm({ operator_id: '', effective_from: '', treatment: 'standard', rate_percent: 9, note: '' });
function saveTerm() {
    termForm.post('/accounts/gst-terms', { preserveScroll: true, onSuccess: () => termForm.reset() });
}
const opName = (id) => props.terms?.operators.find((o) => o.id === id)?.name || `#${id}`;
const currentTerms = computed(() => {
    if (!props.terms) return [];
    const today = new Date().toISOString().slice(0, 10);
    const seen = new Set();
    return props.terms.rows.filter((r) => r.effective_from <= today && !seen.has(r.operator_id) && seen.add(r.operator_id));
});
const termLabel = (r) => t(treatments[r.treatment]?.text || r.treatment) + (r.treatment === 'standard' ? ` ${(r.rate_bps / 100).toFixed(2).replace(/\.00$/, '')}%` : '');
</script>

<template>
<Head :title="$t('GST & Reconciliation')" />
<BreezeAuthenticatedLayout>
    <template #header>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $t('GST & Reconciliation') }}</h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3 max-w-6xl">
        <div v-if="flash" class="mb-3 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ flash }}</div>

        <!-- quarter + tabs -->
        <div class="flex flex-wrap items-end gap-3 mb-3">
            <div>
                <label class="block text-xs font-medium text-gray-700">{{ $t('GST quarter') }}</label>
                <select :value="q.key" @change="go({ q: $event.target.value })"
                    class="mt-1 shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block text-sm border-gray-300 rounded-md">
                    <option v-for="o in quarters" :key="o.key" :value="o.key">{{ o.label }}</option>
                </select>
            </div>
            <nav class="flex gap-1 border-b border-gray-200 grow">
                <button v-for="name in ['gst', 'files', ...(canSettings ? ['settings'] : [])]" :key="name" type="button"
                    @click="switchTab(name)"
                    class="px-4 py-2 text-sm font-medium -mb-px border-b-2"
                    :class="currentTab === name ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'">
                    {{ name === 'gst' ? $t('GST') : name === 'files' ? $t('Files') : $t('Settings') }}
                </button>
            </nav>
        </div>

        <!-- ===================== GST ===================== -->
        <div v-if="currentTab === 'gst'" class="space-y-3">
            <div class="bg-white rounded-md border px-4 py-3 flex flex-wrap items-center gap-3">
                <div class="text-lg font-semibold text-gray-800">{{ quarters.find((o) => o.key === q.key)?.label || q.key }}</div>
                <div class="text-sm text-gray-600">{{ dueLine }}</div>
                <span class="rounded px-2 py-0.5 text-sm font-semibold" :class="statusLine.cls">{{ statusLine.text }}</span>
                <div class="ml-auto text-xs text-gray-500 flex items-center gap-2">
                    <span v-if="fig.built_at">{{ $t('Figures as of :time', { time: fig.built_at }) }}</span>
                    <button v-if="can('update bank-reconciliations')" type="button" @click="refresh"
                        class="rounded border border-gray-300 px-2 py-1 text-gray-700 hover:bg-gray-50">{{ $t('Refresh figures') }}</button>
                </div>
            </div>

            <!-- the F5 boxes -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div v-for="b in [
                        { box: 1, title: tk('Box 1 · Standard-rated sales'), sub: tk('Before GST'), cents: fig.box1 },
                        { box: 2, title: tk('Box 2 · Zero-rated sales'), sub: tk('Sales taxed at 0%'), cents: fig.box2 },
                        { box: 6, title: tk('Box 6 · Output tax due'), sub: tk('The GST inside the sales'), cents: fig.box6 },
                    ]" :key="b.box" class="bg-white rounded-md border px-4 py-3">
                    <div class="text-sm font-medium text-gray-700">{{ $t(b.title) }}</div>
                    <div class="text-xs text-gray-500">{{ $t(b.sub) }}</div>
                    <div class="mt-2 flex items-center gap-2">
                        <span class="text-2xl font-semibold tabular-nums text-gray-900">{{ money(b.cents) }}</span>
                        <button type="button" @click="copy(b.box, b.cents)"
                            class="rounded border border-gray-300 px-2 py-0.5 text-xs text-gray-700 hover:bg-gray-50">
                            {{ copied === b.box ? $t('Copied') : $t('Copy') }}
                        </button>
                    </div>
                </div>
            </div>
            <div v-if="fig.box3" class="text-sm text-gray-700">{{ $t('Box 3 · Exempt sales') }}: <b class="tabular-nums">{{ money(fig.box3) }}</b></div>
            <p class="text-xs text-gray-500">{{ $t('Boxes 5 and 7 (purchases and the GST on them) come from the accounting software, not from here.') }}</p>

            <!-- to do -->
            <div class="bg-white rounded-md border">
                <div class="px-4 py-2 border-b text-sm font-semibold text-gray-800">{{ $t('To do before filing') }}</div>
                <div v-if="!review.todo.length" class="px-4 py-3 text-sm text-emerald-700">{{ $t('Nothing to do.') }}</div>
                <ul class="divide-y">
                    <li v-for="(item, i) in review.todo" :key="i" class="px-4 py-2 flex flex-wrap items-center gap-2 text-sm">
                        <span :class="item.blocks ? 'text-amber-600' : 'text-gray-400'">{{ item.blocks ? '●' : 'ⓘ' }}</span>
                        <span class="grow text-gray-800">{{ todoText(item) }}</span>
                        <button v-if="item.action === 'settings' && canSettings" type="button" @click="switchTab('settings')"
                            class="rounded bg-indigo-600 px-2 py-1 text-xs font-semibold text-white">{{ $t('Open Settings') }}</button>
                        <button v-if="['upload', 'incomplete'].includes(item.action)" type="button" @click="switchTab('files')"
                            class="rounded bg-indigo-600 px-2 py-1 text-xs font-semibold text-white">{{ item.action === 'upload' ? $t('Upload it') : $t('Upload it again') }}</button>
                        <button v-if="item.action === 'incomplete' && can('update bank-reconciliations')" type="button" @click="confirmComplete(item.date)"
                            class="rounded border border-gray-300 px-2 py-1 text-xs text-gray-700">{{ $t('It is complete') }}</button>
                        <Link v-if="['open_report', 'incomplete'].includes(item.action) && item.report_id" :href="`/card-settlements/${item.report_id}`"
                            class="rounded border border-gray-300 px-2 py-1 text-xs text-gray-700">{{ $t('Open the file') }}</Link>
                    </li>
                </ul>
            </div>

            <!-- details -->
            <div class="bg-white rounded-md border">
                <button type="button" @click="showDetails = !showDetails" class="w-full px-4 py-2 text-left text-sm font-semibold text-gray-800">
                    {{ showDetails ? '▾' : '▸' }} {{ $t('Show details') }}
                </button>
                <div v-if="showDetails" class="px-4 pb-4 space-y-4 text-sm">
                    <table class="min-w-full">
                        <tbody class="divide-y">
                            <tr><td class="py-1">{{ $t('Sales (what customers paid, GST inside)') }}</td><td class="py-1 text-right tabular-nums">{{ money(fig.sales) }}</td></tr>
                            <tr :title="$t('A card or QR vend that failed, but the money was not returned. It counts until a refund claim pays it back.')">
                                <td class="py-1">{{ $t('Failed vends, money kept') }} ⓘ</td><td class="py-1 text-right tabular-nums">{{ money(fig.failed_kept) }}</td></tr>
                            <tr><td class="py-1">{{ $t('Refunds paid by hand (PayNow, PayPal, bank)') }}</td><td class="py-1 text-right tabular-nums">{{ money(-fig.refunds) }}</td></tr>
                            <tr class="font-semibold"><td class="py-1">{{ $t('On the return') }}</td><td class="py-1 text-right tabular-nums">{{ money(fig.sales + fig.failed_kept - fig.refunds) }}</td></tr>
                            <tr v-for="r in fig.by_rate" :key="r.rate_bps" class="text-gray-600">
                                <td class="py-1 pl-4">{{ $t('At :rate% GST: :net, of which GST :gst', { rate: r.rate_bps / 100, net: money(r.net), gst: money(r.gst) }) }}</td><td></td></tr>
                        </tbody>
                    </table>

                    <div>
                        <div class="font-semibold text-gray-800 mb-1">{{ $t('How customers paid') }}</div>
                        <table class="min-w-full">
                            <tbody class="divide-y">
                                <tr v-for="(cents, rail) in fig.rails" :key="rail">
                                    <td class="py-1">{{ $t(railNames[rail] || rail) }}</td>
                                    <td class="py-1 text-xs" :class="bankChecked[rail] ? 'text-gray-500' : 'text-amber-700'">
                                        {{ bankChecked[rail] ? $t('Bank check coming soon') : $t('Not bank-checked (from the sales record)') }}</td>
                                    <td class="py-1 text-right tabular-nums">{{ money(cents) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div>
                        <div class="font-semibold text-gray-800 mb-1">{{ $t('By month') }}</div>
                        <table class="min-w-full">
                            <thead class="text-xs text-gray-500"><tr>
                                <th class="text-left py-1">{{ $t('Month') }}</th><th class="text-right">{{ $t('Box 1') }}</th>
                                <th class="text-right">{{ $t('Box 2') }}</th><th class="text-right">{{ $t('Box 6') }}</th>
                                <th class="text-right">{{ $t('Refunds paid') }}</th></tr></thead>
                            <tbody class="divide-y">
                                <tr v-for="m in review.months" :key="m.month">
                                    <td class="py-1">{{ monthName(m.month) }}</td>
                                    <td class="text-right tabular-nums">{{ money(m.box1) }}</td><td class="text-right tabular-nums">{{ money(m.box2) }}</td>
                                    <td class="text-right tabular-nums">{{ money(m.box6) }}</td><td class="text-right tabular-nums">{{ money(m.refunds) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-gray-500 mt-1">{{ $t('GST is worked out once on the quarter total, so the months may differ from it by a cent.') }}</p>
                    </div>

                    <div v-for="group in [
                            { list: fig.operators, title: tk('Operators on this return') },
                            { list: fig.undecided, title: tk('Operators not decided yet') },
                            { list: fig.excluded, title: tk('Not on this return') },
                        ]" :key="group.title">
                        <template v-if="group.list.length">
                            <div class="font-semibold text-gray-800 mb-1">{{ $t(group.title) }}</div>
                            <table class="min-w-full">
                                <tbody class="divide-y">
                                    <tr v-for="op in group.list" :key="op.operator_id">
                                        <td class="py-1">{{ op.code }}</td>
                                        <td class="py-1 text-xs text-gray-500">{{ op.treatments.map((x) => x === 'none' ? $t('No GST rule') : $t(treatments[x]?.text || x)).join(', ') }}</td>
                                        <td class="py-1 text-right tabular-nums">{{ money(op.net) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===================== Files ===================== -->
        <div v-if="currentTab === 'files'" class="space-y-3">
            <div v-if="can('create card-settlements')"
                class="rounded-md border-2 border-dashed px-4 py-6 text-center"
                :class="dragging ? 'border-indigo-500 bg-indigo-50' : 'border-gray-300 bg-white'"
                @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false" @drop.prevent="onDrop">
                <div class="text-sm text-gray-700">{{ $t('Drop NETS daily files here, several at once') }}</div>
                <label class="mt-2 inline-block cursor-pointer rounded bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white">
                    {{ uploading ? $t('Uploading…') : $t('Choose files') }}
                    <input type="file" multiple accept=".csv,text/csv" class="hidden" :disabled="uploading" @change="sendFiles($event.target.files); $event.target.value = ''" />
                </label>
                <p class="mt-2 text-xs text-gray-500">{{ $t('The system reads each file to know what it is. A file already in is refused, never stored twice.') }}</p>
            </div>
            <ul v-if="results.length" class="bg-white rounded-md border divide-y text-sm">
                <li v-for="(r, i) in results" :key="i" class="px-4 py-2 flex gap-2">
                    <span :class="r.ok ? 'text-emerald-600' : 'text-red-600'">{{ r.ok ? '✓' : '✗' }}</span>
                    <span class="text-gray-500">{{ r.file }}</span>
                    <span class="text-gray-800">{{ r.message }}</span>
                    <Link v-if="r.report_id" :href="`/card-settlements/${r.report_id}`" class="ml-auto text-indigo-600 underline">{{ $t('Open') }}</Link>
                </li>
            </ul>

            <div class="bg-white rounded-md border px-4 py-3">
                <div class="flex flex-wrap items-center gap-3 mb-2">
                    <div class="text-sm font-semibold text-gray-800">{{ $t('NETS daily files') }}</div>
                    <div class="flex flex-wrap gap-3 text-xs text-gray-600">
                        <span><span class="text-emerald-700">✓</span> {{ $t('In and synced') }}</span>
                        <span><span class="text-sky-700">…</span> {{ $t('In, not synced yet') }}</span>
                        <span><span class="text-amber-700">⚠</span> {{ $t('Looks incomplete') }}</span>
                        <span><span class="text-red-700">✗</span> {{ $t('Missing') }}</span>
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div v-for="m in calendar" :key="m.ym">
                        <div class="text-sm font-medium text-gray-700 mb-1">{{ monthName(m.ym) }}</div>
                        <div class="grid grid-cols-7 gap-1 text-center text-[11px] text-gray-400">
                            <span v-for="(w, wi) in ['M', 'T', 'W', 'T', 'F', 'S', 'S']" :key="'wd' + wi">{{ w }}</span>
                            <span v-for="n in m.lead" :key="'lead' + n"></span>
                            <component :is="dayLink(d) ? Link : 'span'" v-for="d in m.days" :key="d.date" :href="dayLink(d) || undefined"
                                :title="dayTip(d)"
                                class="rounded border py-1 text-xs leading-tight"
                                :class="d.state ? dayStyle[d.state] : 'border-gray-100 text-gray-300'">
                                <span class="block">{{ Number(d.date.slice(8)) }}</span>
                                <span class="block font-semibold">{{ d.state ? dayMark[d.state] : '' }}<span v-if="d.reports.length > 1" class="text-gray-500">²</span></span>
                            </component>
                        </div>
                    </div>
                </div>
                <div v-if="review.files.days.some((d) => d.confirmed_complete)" class="mt-3 text-xs text-gray-600 space-y-1">
                    <div v-for="d in review.files.days.filter((x) => x.confirmed_complete)" :key="d.date">
                        {{ $t(':date marked complete by :name', { date: day(d.date), name: d.confirmed_complete.by || '-' }) }}
                        <button v-if="can('update bank-reconciliations')" type="button" class="ml-1 text-indigo-600 underline" @click="undoComplete(d.date)">{{ $t('Undo') }}</button>
                    </div>
                </div>
                <p class="mt-3 text-xs text-gray-500">{{ $t('A small ² means the day has two files; the second copy is labelled Duplicate file and counts nothing.') }}</p>
            </div>
        </div>

        <!-- ===================== Settings ===================== -->
        <div v-if="currentTab === 'settings' && canSettings && terms" class="space-y-3">
            <div class="bg-white rounded-md border px-4 py-3">
                <div class="text-sm font-semibold text-gray-800 mb-2">{{ $t('Which operators are on the GST return') }}</div>
                <table class="min-w-full text-sm">
                    <thead class="text-xs text-gray-500"><tr>
                        <th class="text-left py-1">{{ $t('Operator') }}</th><th class="text-left">{{ $t('Now') }}</th><th class="text-left">{{ $t('Since') }}</th></tr></thead>
                    <tbody class="divide-y">
                        <tr v-for="r in currentTerms" :key="r.id">
                            <td class="py-1">{{ opName(r.operator_id) }}</td>
                            <td :title="$t(treatments[r.treatment]?.tip || '')">{{ termLabel(r) }}</td>
                            <td>{{ day(r.effective_from) }}</td>
                        </tr>
                        <tr v-if="!currentTerms.length"><td colspan="3" class="py-2 text-gray-500">{{ $t('No operator is set up yet.') }}</td></tr>
                    </tbody>
                </table>
            </div>

            <form class="bg-white rounded-md border px-4 py-3 grid grid-cols-1 md:grid-cols-6 gap-2 items-end" @submit.prevent="saveTerm">
                <div class="md:col-span-6 text-sm font-semibold text-gray-800">{{ $t('Change a rule from a date') }}</div>
                <div class="md:col-span-2">
                    <label class="block text-xs font-medium text-gray-700">{{ $t('Operator') }}</label>
                    <select v-model="termForm.operator_id" class="mt-1 block w-full text-sm border-gray-300 rounded-md">
                        <option value="" disabled>{{ $t('Pick one') }}</option>
                        <option v-for="o in terms.operators" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-700">{{ $t('From') }}</label>
                    <input type="date" v-model="termForm.effective_from" class="mt-1 block w-full text-sm border-gray-300 rounded-md" />
                </div>
                <div class="md:col-span-2">
                    <label class="block text-xs font-medium text-gray-700">{{ $t('How its sales go on the return') }}</label>
                    <select v-model="termForm.treatment" class="mt-1 block w-full text-sm border-gray-300 rounded-md">
                        <option v-for="(v, k) in treatments" :key="k" :value="k">{{ $t(v.text) }}</option>
                    </select>
                </div>
                <div v-if="termForm.treatment === 'standard'">
                    <label class="block text-xs font-medium text-gray-700">{{ $t('GST %') }}</label>
                    <input type="number" step="0.01" min="0" max="50" v-model="termForm.rate_percent" class="mt-1 block w-full text-sm border-gray-300 rounded-md" />
                </div>
                <div class="md:col-span-5">
                    <label class="block text-xs font-medium text-gray-700">{{ $t('Why (who decided)') }}</label>
                    <input type="text" v-model="termForm.note" maxlength="500" class="mt-1 block w-full text-sm border-gray-300 rounded-md" />
                </div>
                <button type="submit" :disabled="termForm.processing" class="rounded bg-indigo-600 px-3 py-2 text-sm font-semibold text-white">{{ $t('Save') }}</button>
                <div class="md:col-span-6 text-xs text-red-600" v-for="(e, k) in termForm.errors" :key="k">{{ e }}</div>
                <p class="md:col-span-6 text-xs text-gray-500">{{ $t('A rule is never changed or deleted: a new rule from a later date takes over, so past quarters keep the rule they were worked with.') }}</p>
            </form>

            <div class="bg-white rounded-md border px-4 py-3">
                <div class="text-sm font-semibold text-gray-800 mb-2">{{ $t('History') }}</div>
                <table class="min-w-full text-sm">
                    <tbody class="divide-y">
                        <tr v-for="r in terms.rows" :key="r.id">
                            <td class="py-1">{{ opName(r.operator_id) }}</td><td>{{ termLabel(r) }}</td>
                            <td>{{ $t('from :date', { date: day(r.effective_from) }) }}</td>
                            <td class="text-xs text-gray-500">{{ r.note }}</td>
                            <td class="text-xs text-gray-500">{{ r.by || $t('System') }} · {{ r.at }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</BreezeAuthenticatedLayout>
</template>
