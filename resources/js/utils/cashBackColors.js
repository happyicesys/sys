// One colour per Cash Back category, shared by the Results graph and its pills, so a pill and its bar always match
// (Brian, 2026-12-16: "follow the color as in graph box"). Day 0 in two greens, fastest darkest; from day 1 each day
// after the sale its own colour (Brian, 2026-12-17: "D1 to D4, use different color, grey for expired").
export const CASH_BACK_COLORS = {
  used: '#16a34a',
  within2h: '#166534',
  sameDayAfter2h: '#22c55e',
  level1: '#86efac',
  level2: '#f59e0b',
  open: '#3b82f6',
  expired: '#9ca3af',
  given: '#93c5fd',
  line: '#111827',
};

// Day 1, day 2 … after the sale day (used_d1 …): teal, violet, pink, amber (day 4 = level 2 on today's settings), then
// more for longer settings; never the blue of "Not used yet" or the grey of expired.
export const CASH_BACK_DAY_COLORS = ['#0d9488', '#8b5cf6', '#ec4899', '#f59e0b', '#ef4444', '#a16207', '#0ea5e9', '#65a30d'];
export const cashBackDayColor = (n) => CASH_BACK_DAY_COLORS[(n - 1) % CASH_BACK_DAY_COLORS.length];
