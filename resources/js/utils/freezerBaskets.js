// A freezer channel code is <basket><division>; ops call basket 1 "the 10 series", basket 2 "the 20 series" …
// (App\Support\FreezerBasket on the server).

export function basketOf(code) {
  const s = String(code ?? '')
  return /^[1-6]\d$/.test(s) ? Number(s[0]) : null
}

// One purple for every ticked basket (Brian, 2026-12-04: the per-basket colours made 50 series look like an error).
// Its head is a solid bar in the border's own shade, so head and box read as one frame (Brian, 2026-12-03).
// Full class names; tailwind.config.js scans utils/*.js (it did not until 2026-12-03, and three borders came out grey).
const TICKED = { border: 'border-violet-600', head: 'bg-violet-600', row: 'bg-violet-50/60', text: 'text-white', chip: 'bg-white/20', pill: 'bg-white text-violet-900', box: 'border-white text-violet-900 focus:ring-violet-500' }
// A basket nobody ticked: the same box, in grey.
const PLAIN = { border: 'border-slate-300', head: 'bg-slate-200', row: 'bg-white', text: 'text-slate-700', chip: 'bg-slate-500', pill: 'bg-white text-slate-700', box: 'border-gray-400 text-sky-600 focus:ring-sky-500' }

export function basketColours(ticked) {
  return ticked ? TICKED : PLAIN
}
