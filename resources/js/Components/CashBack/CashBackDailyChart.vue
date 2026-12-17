<template>
  <!-- The Cash Back graph (Brian, 2026-12-13): the codes given each day, followed to today. -->
  <div class="rounded-md border bg-white px-3 py-2">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <span class="text-sm font-semibold text-gray-700">{{ view === 'codes' ? $t('Codes given per day') : $t('Cash Back per day') }}</span>
      <div class="inline-flex rounded-md border overflow-hidden text-xs">
        <button type="button" class="px-2.5 py-1" :class="view === 'codes' ? 'bg-blue-500 text-white' : 'bg-white text-gray-700'" @click="view = 'codes'">{{ $t('Codes') }}</button>
        <button type="button" class="px-2.5 py-1 border-l" :class="view === 'amount' ? 'bg-blue-500 text-white' : 'bg-white text-gray-700'" @click="view = 'amount'">{{ $t('Amount') }}</button>
      </div>
    </div>
    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-gray-600">
      <span v-for="l in legend" :key="l.label" class="inline-flex items-center gap-1">
        <span class="inline-block" :class="l.line ? 'h-0.5 w-4' : 'h-2.5 w-2.5 rounded-sm'" :style="{ background: l.color }"></span>{{ l.label }}
      </span>
    </div>
    <div class="relative h-56 mt-2">
      <canvas ref="canvas" :aria-label="$t('Codes given per day')" role="img"></canvas>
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
  // results.days: [{ date, given_count, used_count, used_2h, used_same_day, used_level1, used_level2, open_count,
  // expired_count, given_cents, used_cents, take_up_pct }]
  days: { type: Array, default: () => [] },
  money: { type: Function, required: true },
  // The used categories' names with their days, from the page (Index.vue usedLabels); plain names without it.
  labels: { type: Object, default: () => ({}) },
  // Rupiah has no cents on screen.
  wholeUnits: { type: Boolean, default: false },
});

// The colours live in one place so the Results pills match the bars (utils/cashBackColors.js).
const C = CASH_BACK_COLORS;
const USED = C.used;
const USED_2H = C.within2h;
const USED_SAME_DAY = C.sameDayAfter2h;
const USED_LEVEL1 = C.level1;
const USED_LEVEL2 = C.level2;
const OPEN = C.open;
const EXPIRED = C.expired;
const GIVEN = C.given;
const LINE = C.line;

const view = ref('codes');
const PLAIN = {
  within2h: () => t('Used within 2 h'),
  sameDayAfter2h: () => t('Used the same day, after 2 h'),
  level1: () => t('Used later in level 1'),
  level2: () => t('Used in level 2'),
};
const name = (key) => props.labels?.[key] || PLAIN[key]();
const canvas = ref(null);
let chart = null;

const legend = computed(() => (view.value === 'codes'
  ? [
    { label: name('within2h'), color: USED_2H },
    { label: name('sameDayAfter2h'), color: USED_SAME_DAY },
    { label: name('level1'), color: USED_LEVEL1 },
    { label: name('level2'), color: USED_LEVEL2 },
    { label: t('Not used yet'), color: OPEN },
    { label: t('Expired unused'), color: EXPIRED },
    { label: t('Take-up % (right axis)'), color: LINE, line: true },
  ]
  : [
    { label: t('Cash Back given'), color: GIVEN },
    { label: t('Discount used'), color: USED },
  ]));

// "13 Dec": the year is in the dates above.
const dayLabel = (date) => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
const major = (cents) => (cents ?? 0) / 100;

function datasets() {
  const bar = { type: 'bar', borderRadius: 2, maxBarThickness: 28, barPercentage: 0.9, yAxisID: 'y', order: 2 };
  if (view.value === 'codes') {
    return [
      // The four parts add up to Used: 2 h is inside the same day, the same day and later in level 1 are level 1.
      { ...bar, label: name('within2h'), data: props.days.map(d => d.used_2h), stack: 's', backgroundColor: USED_2H },
      { ...bar, label: name('sameDayAfter2h'), data: props.days.map(d => Math.max(0, (d.used_same_day ?? 0) - (d.used_2h ?? 0))), stack: 's', backgroundColor: USED_SAME_DAY },
      { ...bar, label: name('level1'), data: props.days.map(d => d.used_level1), stack: 's', backgroundColor: USED_LEVEL1 },
      { ...bar, label: name('level2'), data: props.days.map(d => d.used_level2), stack: 's', backgroundColor: USED_LEVEL2 },
      { ...bar, label: t('Not used yet'), data: props.days.map(d => d.open_count), stack: 's', backgroundColor: OPEN },
      // The top of the stack carries the day's codes given.
      { ...bar, label: t('Expired unused'), data: props.days.map(d => d.expired_count), stack: 's', backgroundColor: EXPIRED,
        datalabels: barTotalLabel(i => props.days[i]?.given_count) },
      { type: 'line', label: t('Take-up'), data: props.days.map(d => d.take_up_pct), yAxisID: 'pct', order: 1,
        borderColor: LINE, backgroundColor: LINE, borderWidth: 1.5, pointRadius: 2, tension: 0.25, spanGaps: true },
    ];
  }
  return [
    { ...bar, label: t('Cash Back given'), data: props.days.map(d => major(d.given_cents)), backgroundColor: GIVEN,
      datalabels: barTotalLabel(i => props.days[i]?.given_cents, props.money) },
    { ...bar, label: t('Discount used'), data: props.days.map(d => major(d.used_cents)), backgroundColor: USED,
      datalabels: barTotalLabel(i => props.days[i]?.used_cents, props.money) },
  ];
}

function draw() {
  chart?.destroy();
  chart = null;
  if (!canvas.value) return;
  const codes = view.value === 'codes';
  const scales = {
    x: { stacked: codes, grid: { display: false }, ticks: { color: '#6b7280', maxRotation: 0, autoSkip: true, font: { size: 10 } } },
    y: {
      stacked: codes, beginAtZero: true, grid: { color: '#eef0f3', drawBorder: false },
      ticks: { color: '#6b7280', precision: 0, font: { size: 10 }, callback: (v) => (codes ? v : props.money(Math.round(v * 100))) },
    },
  };
  if (codes) {
    const { top, step } = pctScale(props.days.map(d => d.take_up_pct));
    scales.pct = { position: 'right', min: 0, max: top, grid: { display: false, drawBorder: false },
      ticks: { color: '#6b7280', stepSize: step, font: { size: 10 }, callback: pctTick } };
  }
  chart = new Chart(canvas.value, {
    type: 'bar',
    data: { labels: props.days.map(d => dayLabel(d.date)), datasets: datasets() },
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
            // A plain square in the bar's own colour, like the legend and the pills (no dark outline).
            labelColor: (ctx) => {
              const c = ctx.dataset.backgroundColor;
              return { borderColor: c, backgroundColor: c, borderWidth: 0, borderRadius: 2 };
            },
            title: (items) => props.days[items[0].dataIndex]?.date ?? '',
            label: (ctx) => {
              if (ctx.dataset.yAxisID === 'pct') return `${ctx.dataset.label}: ${ctx.raw == null ? '–' : ctx.raw + '%'}`;
              const d = props.days[ctx.dataIndex] ?? {};
              // Each part's share of the codes given that day (the six parts add up to 100%); in money, the discount
              // used as a share of the Cash Back given (the given bar is the whole).
              if (codes) return `${ctx.dataset.label}: ${ctx.raw}${shareOf(ctx.raw, d.given_count)}`;
              const cents = Math.round(ctx.raw * 100);
              return `${ctx.dataset.label}: ${props.money(cents)}${ctx.datasetIndex === 1 ? shareOf(cents, d.given_cents) : ''}`;
            },
            footer: (items) => {
              const d = props.days[items[0].dataIndex];
              if (!d) return '';
              const given = t(':n codes given · :amount', { n: d.given_count, amount: props.money(d.given_cents) });
              return codes ? [t('Used: :n', { n: d.used_count }) + shareOf(d.used_count, d.given_count), given] : given;
            },
          },
        },
      },
      scales,
    },
  });
}

watch(() => [props.days, view.value], () => nextTick(draw), { deep: false });
onMounted(() => nextTick(draw));
onBeforeUnmount(() => chart?.destroy());
</script>
