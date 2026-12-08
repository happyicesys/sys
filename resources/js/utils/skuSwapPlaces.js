// "Implement New Mapping" on a SKU-stocked machine (Smart Freezer, CityBox chiller): where each job line goes in the
// NEW mapping (Brian, 2026-12-08, 50001 job item 36418).
//
// Stock is kept per SKU, so a SKU that stays keeps its own row, and that row carries the OLD code until Stock In moves
// the machine onto the new mapping. A SKU that arrives may hang on a placeholder row (a negative code) or on a retired
// row with a stale one. Grouped by those codes, the job put Capybara (new place 42) in basket 1, listed the new cakes
// (13, 14) at the bottom with no basket, and showed every moved SKU in its old basket.
//
// The page therefore groups and labels lines by their PLACE: the new mapping's code. The stored code is never
// changed: saves, Stock In and the stock ledger keep sending it.

// The same code ranges SkuPlanogram::codeIsValidFor accepts.
const VALID = {
  smart_freezer: code => code >= 10 && code <= 69,
  smart_chiller: code => code >= 101 && code <= 599 && code % 100 >= 1,
}

/** "101A" / "13" / 13 → 101 / 13; anything else → null (ChannelCode::parse, the suffix dropped). */
function parseCode(raw) {
  const m = /^\s*(\d+)\s*[A-Za-z]?\s*$/.exec(String(raw ?? ''))
  return m ? Number(m[1]) : null
}

/**
 * Product id → its place in the new mapping: its lowest valid code, the primary label SkuPlanogram picks.
 *
 * @param {Array<{product_id?: number, product?: {id: number}, channel_code: string|number}>} items the new mapping's items
 * @param {string} machineType vends.machine_type
 * @returns {Record<number, number>}
 */
export function newPlaceByProduct(items, machineType) {
  const valid = VALID[machineType]
  const places = {}
  if (!valid) return places
  for (const item of items || []) {
    const productId = item.product_id ?? item.product?.id
    const code = parseCode(item.channel_code)
    if (productId == null || code == null || !valid(code)) continue
    if (places[productId] == null || code < places[productId]) places[productId] = code
  }
  return places
}

/**
 * Where one job line sits while a SKU swap is staged.
 *
 * @param {object} line
 * @param {number|string} line.code the stored code (the line's machine row)
 * @param {number|string} [line.stagedCode] ops_job_item_channels.vend_channel_code (an arriving SKU's new code)
 * @param {number} [line.productId]
 * @param {boolean} [line.upcoming] is_upcoming_product: a SKU that arrives
 * @param {boolean} [line.leaving] the SKU is not in the new mapping: it comes out where it is now
 * @param {Record<number, number>|null} places newPlaceByProduct(), null when no swap is staged
 * @returns {{place: number|string, was: number|string|null, newLayout: boolean}}
 */
export function swapPlaceOf({ code, stagedCode, productId, upcoming, leaving }, places) {
  if (!places || leaving) return { place: code, was: null, newLayout: false }
  if (upcoming) {
    const staged = parseCode(stagedCode)
    return { place: staged ?? places[productId] ?? code, was: null, newLayout: true }
  }
  const place = places[productId]
  if (place == null) return { place: code, was: null, newLayout: false }
  return { place, was: Number(place) === Number(code) ? null : code, newLayout: true }
}

/** Order lines by place (basket, then division; a chiller's layer, then position), a leaving line after the rest. */
export function compareByPlace(a, b) {
  const pa = Number(a.place)
  const pb = Number(b.place)
  const ka = Number.isFinite(pa) && pa > 0 ? pa : Infinity
  const kb = Number.isFinite(pb) && pb > 0 ? pb : Infinity
  if (ka !== kb) return ka < kb ? -1 : 1
  return (a.is_replaced ? 1 : 0) - (b.is_replaced ? 1 : 0)
}
