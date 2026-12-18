// The Cash Back graphs' percent axis fits the data (Brian, 2026-12-13: 10% would already be a great take-up, so a
// 0–100% axis flattens the line onto the floor). The smallest scale that leaves the highest day about a fifth of
// headroom; 10% when no day has a figure yet. Shared by the take-up line and the "sales that used a code" line.
const PCT_SCALES = [[1, 0.25], [2, 0.5], [5, 1], [10, 2], [20, 5], [30, 5], [40, 10], [50, 10], [75, 15], [100, 25]];

export function pctScale(values) {
  const high = Math.max(0, ...values.filter(v => v != null).map(Number));
  if (high <= 0) return { top: 10, step: 2 };
  const [top, step] = PCT_SCALES.find(([t]) => t >= high * 1.2) ?? PCT_SCALES[PCT_SCALES.length - 1];
  return { top, step };
}

export const pctTick = (v) => +v.toFixed(2) + '%';

// " (75%)" after a figure in a graph's hover box (Brian, 2026-12-17: "besides the qty, add the %"): the part's share of
// the day's whole, one decimal where it is not whole. Nothing when the whole is 0, so an empty day reads as before.
export function shareOf(part, whole) {
  if (!whole) return '';
  const pct = Math.round((1000 * (part ?? 0)) / whole) / 10;
  return ` (${pct}%)`;
}

// The day's total on top of its bar (Brian, 2026-12-17: "put number on top of graph bar"), for chartjs-plugin-datalabels.
// Put it on the TOP dataset of a stack: a 0 there still sits at the stack's top. Hidden when the total is 0, and
// 'auto' drops a label that would overlap its neighbour (a 30-day range on a phone).
export function barTotalLabel(totalAt, format = (v) => v) {
  return {
    display: (ctx) => ((totalAt(ctx.dataIndex) ?? 0) > 0 ? 'auto' : false),
    anchor: 'end', align: 'end', offset: totalOffset, clamp: true,
    color: '#374151', font: { size: 10, weight: '600' },
    // A light backing, so the number stays readable where the percent line crosses it.
    backgroundColor: 'rgba(255, 255, 255, 0.85)', borderRadius: 3, padding: { top: 1, bottom: 0, left: 3, right: 3 },
    formatter: (v, ctx) => format(totalAt(ctx.dataIndex)),
  };
}

// Height of a 10 px label with its backing, and the gap between the line's dot and its % label (linePctLabel).
const LABEL_H = 15;
const PCT_GAP = 4;

// The bar total sits 1 px above its bar, unless the line's dot is just under the bar top: its % label (above the dot)
// would then cover the total, so the total is lifted above it (12 Dec, Brian 2026-12-18). Both labels always show.
function totalOffset(ctx) {
  const i = ctx.dataIndex;
  const barTop = ctx.chart.getDatasetMeta(ctx.datasetIndex).data[i]?.y;
  const line = ctx.chart.data.datasets.find(d => d.type === 'line');
  const value = line?.data[i];
  // From the line's axis, not its points: the bar labels are placed before the line's points have a position.
  const axis = line && ctx.chart.scales[line.yAxisID];
  if (barTop == null || value == null || !axis) return 1;
  const dot = axis.getPixelForValue(Number(value));
  const pctTop = dot - PCT_GAP - LABEL_H;
  const pctBottom = dot - PCT_GAP;
  // The total normally spans [barTop - 1 - LABEL_H, barTop - 1]; clear when the two do not meet.
  if (pctBottom < barTop - 1 - LABEL_H || pctTop > barTop - 1) return 1;
  return Math.max(1, barTop - pctTop + 2);
}

// The line's own % above each dot, one decimal (Brian, 2026-12-18: "show the % (1 decimal) above the dot"). A day with
// no figure has no dot and no label; 'auto' drops one that would overlap a neighbour on a long range.
export function linePctLabel(color) {
  return {
    display: (ctx) => (ctx.dataset.data[ctx.dataIndex] == null ? false : 'auto'),
    anchor: 'center', align: 'top', offset: PCT_GAP, clamp: true,
    color, font: { size: 10, weight: '600' },
    backgroundColor: 'rgba(255, 255, 255, 0.85)', borderRadius: 3, padding: { top: 1, bottom: 0, left: 3, right: 3 },
    formatter: (v) => Number(v).toFixed(1) + '%',
  };
}
