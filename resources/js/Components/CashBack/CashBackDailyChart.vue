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
import { Chart, registerables } from 'chart.js';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '@/i18n';

Chart.register(...registerables);

const props = defineProps({
  // results.days: [{ date, given_count, used_count, open_count, expired_count, given_cents, used_cents, take_up_pct }]
  days: { type: Array, default: () => [] },
  money: { type: Function, required: true },
  // Rupiah has no cents on screen.
  wholeUnits: { type: Boolean, default: false },
});

const USED = '#16a34a';
const OPEN = '#3b82f6';
const EXPIRED = '#d1d5db';
const GIVEN = '#93c5fd';
const LINE = '#111827';

const view = ref('codes');
const canvas = ref(null);
let chart = null;

const legend = computed(() => (view.value === 'codes'
  ? [
    { label: t('Used'), color: USED },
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
      { ...bar, label: t('Used'), data: props.days.map(d => d.used_count), stack: 's', backgroundColor: USED },
      { ...bar, label: t('Not used yet'), data: props.days.map(d => d.open_count), stack: 's', backgroundColor: OPEN },
      { ...bar, label: t('Expired unused'), data: props.days.map(d => d.expired_count), stack: 's', backgroundColor: EXPIRED },
      { type: 'line', label: t('Take-up'), data: props.days.map(d => d.take_up_pct), yAxisID: 'pct', order: 1,
        borderColor: LINE, backgroundColor: LINE, borderWidth: 1.5, pointRadius: 2, tension: 0.25, spanGaps: true },
    ];
  }
  return [
    { ...bar, label: t('Cash Back given'), data: props.days.map(d => major(d.given_cents)), backgroundColor: GIVEN },
    { ...bar, label: t('Discount used'), data: props.days.map(d => major(d.used_cents)), backgroundColor: USED },
  ];
}

// The take-up axis fits the data (Brian, 2026-12-13: 10% would already be a great take-up, so a 0–100% axis
// flattens the line onto the floor). The smallest scale that leaves the highest day about a fifth of headroom;
// 10% when no day has a take-up yet.
const PCT_SCALES = [[1, 0.25], [2, 0.5], [5, 1], [10, 2], [20, 5], [30, 5], [40, 10], [50, 10], [75, 15], [100, 25]];
function pctScale(values) {
  const high = Math.max(0, ...values.filter(v => v != null).map(Number));
  if (high <= 0) return { top: 10, step: 2 };
  const [top, step] = PCT_SCALES.find(([t]) => t >= high * 1.2) ?? PCT_SCALES[PCT_SCALES.length - 1];
  return { top, step };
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
      ticks: { color: '#6b7280', stepSize: step, font: { size: 10 }, callback: (v) => +v.toFixed(2) + '%' } };
  }
  chart = new Chart(canvas.value, {
    type: 'bar',
    data: { labels: props.days.map(d => dayLabel(d.date)), datasets: datasets() },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: {
            title: (items) => props.days[items[0].dataIndex]?.date ?? '',
            label: (ctx) => {
              if (ctx.dataset.yAxisID === 'pct') return `${ctx.dataset.label}: ${ctx.raw == null ? '–' : ctx.raw + '%'}`;
              return `${ctx.dataset.label}: ${codes ? ctx.raw : props.money(Math.round(ctx.raw * 100))}`;
            },
            footer: (items) => {
              const d = props.days[items[0].dataIndex];
              return d ? t(':n codes given · :amount', { n: d.given_count, amount: props.money(d.given_cents) }) : '';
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
