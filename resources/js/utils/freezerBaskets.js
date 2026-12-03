// A freezer channel code is <basket><division>; ops call basket 1 "the 10 series", basket 2 "the 20 series" …
// (App\Support\FreezerBasket on the server).

export function basketOf(code) {
  const s = String(code ?? '')
  return /^[1-6]\d$/.test(s) ? Number(s[0]) : null
}

// One colour per basket (Brian + Daniel, 2026-12-03: the driver tells two counted baskets apart by colour).
// Full class names, so Tailwind keeps them.
const COLOURS = {
  1: { border: 'border-sky-500', head: 'bg-sky-100', row: 'bg-sky-50/60', text: 'text-sky-900', chip: 'bg-sky-600', box: 'text-sky-600 focus:ring-sky-500' },
  2: { border: 'border-violet-500', head: 'bg-violet-100', row: 'bg-violet-50/60', text: 'text-violet-900', chip: 'bg-violet-600', box: 'text-violet-600 focus:ring-violet-500' },
  3: { border: 'border-amber-500', head: 'bg-amber-100', row: 'bg-amber-50/60', text: 'text-amber-900', chip: 'bg-amber-600', box: 'text-amber-600 focus:ring-amber-500' },
  4: { border: 'border-emerald-500', head: 'bg-emerald-100', row: 'bg-emerald-50/60', text: 'text-emerald-900', chip: 'bg-emerald-600', box: 'text-emerald-600 focus:ring-emerald-500' },
  5: { border: 'border-rose-500', head: 'bg-rose-100', row: 'bg-rose-50/60', text: 'text-rose-900', chip: 'bg-rose-600', box: 'text-rose-600 focus:ring-rose-500' },
  6: { border: 'border-indigo-500', head: 'bg-indigo-100', row: 'bg-indigo-50/60', text: 'text-indigo-900', chip: 'bg-indigo-600', box: 'text-indigo-600 focus:ring-indigo-500' },
}
// A basket nobody ticked: the same box, in grey.
const PLAIN = { border: 'border-slate-300', head: 'bg-slate-100', row: 'bg-white', text: 'text-slate-700', chip: 'bg-slate-500', box: 'text-sky-600 focus:ring-sky-500' }

export function basketColours(basket, ticked) {
  return ticked && COLOURS[basket] ? COLOURS[basket] : PLAIN
}
