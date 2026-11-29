<template>
  <!-- One measure per day: bars, and optionally a line to compare against
       (e.g. SIMs that passed data vs SIMs in a machine). -->
  <div class="rounded border border-gray-200 bg-white p-3">
    <div class="flex items-baseline justify-between gap-2">
      <span class="text-sm font-semibold text-gray-800">{{ title }}</span>
      <span v-if="total" class="text-xs text-gray-500 text-right">{{ total }}</span>
    </div>
    <div v-if="lineLabel" class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-600">
      <span class="inline-flex items-center gap-1"><span class="inline-block h-3 w-3 rounded-sm" :style="{ background: BAR }"></span>{{ barLabel }}</span>
      <span class="inline-flex items-center gap-1"><span class="inline-block h-0.5 w-4" :style="{ background: LINE }"></span>{{ lineLabel }}</span>
    </div>
    <div class="relative mt-2" :class="heightClass">
      <canvas ref="canvas" :aria-label="title" role="img"></canvas>
    </div>
  </div>
</template>

<script setup>
// SIM card summary (Brian, 2026-11-06): the page's daily graphs and one SIM's
// 30-day bars. Same look as the Happy Hour campaign charts.
import { Chart, registerables } from 'chart.js';
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

Chart.register(...registerables);

const props = defineProps({
  title: { type: String, default: '' },
  total: { type: String, default: '' },
  // ['2026-11-05', …]
  dates: { type: Array, default: () => [] },
  bars: { type: Array, default: () => [] },
  barLabel: { type: String, default: '' },
  line: { type: Array, default: null },
  lineLabel: { type: String, default: '' },
  // Formats a value for the axis and the tooltip.
  format: { type: Function, default: (v) => String(v) },
  heightClass: { type: String, default: 'h-48' },
});

const BAR = '#3b6fd8';
const BAR_HOVER = '#2a55ad';
const LINE = '#111827';

const canvas = ref(null);
let chart = null;

function label(date) {
  const d = new Date(date + 'T00:00:00');
  return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
}

function draw() {
  chart?.destroy();
  if (!canvas.value) return;
  const datasets = [{
    type: 'bar', label: props.barLabel, data: props.bars, order: 2,
    backgroundColor: BAR, hoverBackgroundColor: BAR_HOVER, borderRadius: 3, maxBarThickness: 24, barPercentage: 0.9,
  }];
  if (props.line) {
    datasets.push({
      type: 'line', label: props.lineLabel, data: props.line, order: 1,
      borderColor: LINE, backgroundColor: LINE, borderWidth: 2, pointRadius: 2, tension: 0.2, spanGaps: true,
    });
  }
  chart = new Chart(canvas.value, {
    type: 'bar',
    data: { labels: props.dates.map(label), datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: {
          displayColors: false,
          callbacks: {
            title: (items) => props.dates[items[0].dataIndex] ?? '',
            label: (ctx) => `${ctx.dataset.label}: ${ctx.raw == null ? '—' : props.format(ctx.raw)}`,
          },
        },
      },
      scales: {
        x: { grid: { display: false }, ticks: { color: '#6b7280', maxRotation: 0, autoSkip: true } },
        y: { beginAtZero: true, grid: { color: '#eef0f3', drawBorder: false }, ticks: { color: '#6b7280', callback: (v) => props.format(v) } },
      },
    },
  });
}

onMounted(() => nextTick(draw));
watch(() => [props.dates, props.bars, props.line], () => nextTick(draw), { deep: true });
onBeforeUnmount(() => chart?.destroy());
</script>
