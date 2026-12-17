<template>
  <!-- The second Cash Back graph (Brian, 2026-12-17): the pills' codes on the day each was USED, in the pills' four parts. -->
  <div class="rounded-md border bg-white px-3 py-2">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <span class="text-sm font-semibold text-gray-700">
        {{ view === 'codes' ? $t('Codes used per day') : $t('Discount used per day') }}
        <span class="font-normal text-gray-500">· {{ view === 'codes' ? $t(':n codes', { n: totals.count }) : money(totals.cents) }}</span>
      </span>
      <div class="inline-flex rounded-md border overflow-hidden text-xs">
        <button type="button" class="px-2.5 py-1" :class="view === 'codes' ? 'bg-blue-500 text-white' : 'bg-white text-gray-700'" @click="view = 'codes'">{{ $t('Codes') }}</button>
        <button type="button" class="px-2.5 py-1 border-l" :class="view === 'amount' ? 'bg-blue-500 text-white' : 'bg-white text-gray-700'" @click="view = 'amount'">{{ $t('Amount') }}</button>
      </div>
    </div>
    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-gray-600">
      <span v-for="p in PARTS" :key="p.key" class="inline-flex items-center gap-1">
        <span class="inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: p.color }"></span>{{ name(p.key) }}
      </span>
      <span class="inline-flex items-center gap-1">
        <span class="inline-block h-0.5 w-4" :style="{ background: LINE }"></span>{{ $t('Codes used ÷ codes given that day, % (right axis)') }}
      </span>
      <span class="text-gray-500">{{ $t('The codes given in the dates above, on the day they were used.') }}</span>
    </div>
    <div class="relative h-56 mt-2">
      <canvas ref="canvas" :aria-label="$t('Codes used per day')" role="img"></canvas>
    </div>
  </div>
</template>

<script setup>
import { CASH_BACK_COLORS } from '@/utils/cashBackColors';
import { barTotalLabel, pctScale, pctTick, shareOf } from '@/utils/cashBackPctScale';
import ChartDataLabels from 'chartjs-plugin-datalabels';
import { Chart, registerables } from 'chart.js';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '@/i18n';

Chart.register(...registerables);

const props = defineProps({
  // results.used_days: [{ date, used_count, used_cents, return_spend_cents, used_2h, used_2h_cents,
  // used_same_day_after_2h, used_same_day_after_2h_cents, used_level1, used_level1_cents, used_level2, used_level2_cents,
  // sales_count, code_sales_count, given_day_count, used_given_pct }]
  days: { type: Array, default: () => [] },
  money: { type: Function, required: true },
  // The used categories' names with their days, from the page (Index.vue usedLabels).
  labels: { type: Object, default: () => ({}) },
});

// The same four parts, colours and order as the pills and the first graph.
const C = CASH_BACK_COLORS;
const PARTS = [
  { key: 'within2h', field: 'used_2h', color: C.within2h },
  { key: 'sameDayAfter2h', field: 'used_same_day_after_2h', color: C.sameDayAfter2h },
  { key: 'level1', field: 'used_level1', color: C.level1 },
  { key: 'level2', field: 'used_level2', color: C.level2 },
];
const PLAIN = {
  within2h: () => t('Used within 2 h'),
  sameDayAfter2h: () => t('Used the same day, after 2 h'),
  level1: () => t('Used later in level 1'),
  level2: () => t('Used in level 2'),
};
const name = (key) => props.labels?.[key] || PLAIN[key]();
// The line (Brian, 2026-12-17: "today use / today given = 38 / 753 = 5%"): the codes used that day against the codes given
// that day, on its own right-hand axis, in the first graph's take-up line colour. The same in both views: it counts codes.
const LINE = C.line;

const view = ref('codes');
const canvas = ref(null);
let chart = null;

const totals = computed(() => props.days.reduce((s, d) => ({
  count: s.count + (d.used_count ?? 0), cents: s.cents + (d.used_cents ?? 0),
}), { count: 0, cents: 0 }));

const dayLabel = (date) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
const major = (cents) => (cents ?? 0) / 100;

function draw() {
  chart?.destroy();
  chart = null;
  if (!canvas.value) return;
  const codes = view.value === 'codes';
  const bar = { type: 'bar', borderRadius: 2, maxBarThickness: 28, barPercentage: 0.9, stack: 's' };
  const pct = pctScale(props.days.map(d => d.used_given_pct));
  chart = new Chart(canvas.value, {
    type: 'bar',
    data: {
      labels: props.days.map(d => dayLabel(d.date)),
      datasets: [
        ...PARTS.map((p, n) => ({
          ...bar, label: name(p.key), backgroundColor: p.color,
          data: props.days.map(d => (codes ? d[p.field] ?? 0 : major(d[p.field + '_cents']))),
          // The top of the stack carries the day's Used (codes) or discount used (amount).
          ...(n === PARTS.length - 1 ? { datalabels: codes
            ? barTotalLabel(i => props.days[i]?.used_count)
            : barTotalLabel(i => props.days[i]?.used_cents, props.money) } : {}),
        })),
        { type: 'line', label: t('Used ÷ given that day'), data: props.days.map(d => d.used_given_pct ?? null), yAxisID: 'pct', order: 1,
          borderColor: LINE, backgroundColor: LINE, borderWidth: 1.5, pointRadius: 2, tension: 0.25, spanGaps: true },
      ],
    },
    plugins: [ChartDataLabels],
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      layout: { padding: { top: 16 } },
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: false },
        // Only the bars that ask for one carry a number (barTotalLabel).
        datalabels: { display: false },
        tooltip: {
          callbacks: {
            labelColor: (ctx) => {
              const c = ctx.dataset.backgroundColor;
              return { borderColor: c, backgroundColor: c, borderWidth: 0, borderRadius: 2 };
            },
            title: (items) => props.days[items[0].dataIndex]?.date ?? '',
            label: (ctx) => {
              if (ctx.dataset.yAxisID === 'pct') return `${ctx.dataset.label}: ${ctx.raw == null ? '–' : ctx.raw + '%'}`;
              // Each part's share of that day's Used (codes) or discount used (amount): the four add up to 100%.
              const d = props.days[ctx.dataIndex] ?? {};
              if (codes) return `${ctx.dataset.label}: ${ctx.raw}${shareOf(ctx.raw, d.used_count)}`;
              const cents = Math.round(ctx.raw * 100);
              return `${ctx.dataset.label}: ${props.money(cents)}${shareOf(cents, d.used_cents)}`;
            },
            footer: (items) => {
              const d = props.days[items[0].dataIndex];
              if (!d) return '';
              return [
                t('Used: :n', { n: d.used_count }),
                t('Discount used: :amount', { amount: props.money(d.used_cents) }),
                t('Paid on these visits: :amount', { amount: props.money(d.return_spend_cents) }),
                t(':used used ÷ :given given that day', { used: d.code_sales_count ?? 0, given: (d.given_day_count ?? 0).toLocaleString('en-US') }),
                t(':used of :sales sales used a code', { used: d.code_sales_count ?? 0, sales: (d.sales_count ?? 0).toLocaleString('en-US') }),
              ];
            },
          },
        },
      },
      scales: {
        x: { stacked: true, grid: { display: false }, ticks: { color: '#6b7280', maxRotation: 0, autoSkip: true, font: { size: 10 } } },
        y: {
          stacked: true, beginAtZero: true, grid: { color: '#eef0f3', drawBorder: false },
          ticks: { color: '#6b7280', precision: 0, font: { size: 10 }, callback: (v) => (codes ? v : props.money(Math.round(v * 100))) },
        },
        pct: {
          position: 'right', min: 0, max: pct.top, grid: { display: false, drawBorder: false },
          ticks: { color: '#6b7280', stepSize: pct.step, font: { size: 10 }, callback: pctTick },
        },
      },
    },
  });
}

watch(() => [props.days, view.value, props.labels], () => nextTick(draw), { deep: false });
onMounted(() => nextTick(draw));
onBeforeUnmount(() => chart?.destroy());
</script>
