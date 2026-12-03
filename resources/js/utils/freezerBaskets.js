// A freezer channel code is <basket><division>; ops call basket 1 "the 10 series", basket 2 "the 20 series" …
// (App\Support\FreezerBasket on the server).

export function basketOf(code) {
  const s = String(code ?? '')
  return /^[1-6]\d$/.test(s) ? Number(s[0]) : null
}

// One colour per basket (Brian + Daniel, 2026-12-03: the driver tells two counted baskets apart by colour).
// A ticked basket's head is a solid bar in the border's own shade, so head and box read as one frame (Brian, 2026-12-03).
// Full class names; tailwind.config.js scans utils/*.js (it did not until 2026-12-03, and three borders came out grey).
const COLOURS = {
  1: { border: 'border-sky-700', head: 'bg-sky-700', row: 'bg-sky-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-sky-900', box: 'border-white text-sky-900 focus:ring-sky-500' },
  2: { border: 'border-violet-600', head: 'bg-violet-600', row: 'bg-violet-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-violet-900', box: 'border-white text-violet-900 focus:ring-violet-500' },
  3: { border: 'border-amber-700', head: 'bg-amber-700', row: 'bg-amber-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-amber-900', box: 'border-white text-amber-900 focus:ring-amber-500' },
  4: { border: 'border-emerald-700', head: 'bg-emerald-700', row: 'bg-emerald-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-emerald-900', box: 'border-white text-emerald-900 focus:ring-emerald-500' },
  5: { border: 'border-rose-600', head: 'bg-rose-600', row: 'bg-rose-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-rose-900', box: 'border-white text-rose-900 focus:ring-rose-500' },
  6: { border: 'border-indigo-600', head: 'bg-indigo-600', row: 'bg-indigo-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-indigo-900', box: 'border-white text-indigo-900 focus:ring-indigo-500' },
}
// A basket nobody ticked: the same box, in grey.
const PLAIN = { border: 'border-slate-300', head: 'bg-slate-200', row: 'bg-white', text: 'text-slate-700', chip: 'bg-slate-500', pill: 'bg-white text-slate-700', box: 'border-gray-400 text-sky-600 focus:ring-sky-500' }

export function basketColours(basket, ticked) {
  return ticked && COLOURS[basket] ? COLOURS[basket] : PLAIN
}
