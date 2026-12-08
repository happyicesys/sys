// A freezer basket's physical slots, left to right as the customer sees them (App\Support\FreezerBasketLayout on the
// server). basket = { basket, divisions, groups: [{ from, to, split }] }: two neighbouring divisions in one group share
// one physical slot, up_down (one behind the other) or left_right.

export const UP_DOWN = 'up_down'
export const LEFT_RIGHT = 'left_right'
// A slot holds one SKU or two. Brian, 2026-12-04 (he calls a physical slot a "division"; 5 since 2026-12-07): a basket
// has up to MAX_SLOTS slots while none is shared, and up to MAX_SLOTS_WHEN_SHARED once any slot holds two; so at most
// 6 codes, and a basket of 4 or 5 never shares.
// Same rule as FreezerBasketLayout::breaksSlotRule() on the server.
export const PHYSICAL_SLOTS = 3
export const MAX_SLOTS = 5
export const MAX_SLOTS_WHEN_SHARED = 3
export const MAX_DIVISIONS = 6

/** Whether `slots` physical slots, `shared` of them holding two SKUs, break the rule. */
export function breaksSlotRule(slots, shared) {
  return slots > (shared > 0 ? MAX_SLOTS_WHEN_SHARED : MAX_SLOTS)
}

export function groupsOf(basket) {
  return Array.isArray(basket?.groups) ? basket.groups : []
}

/** [{ split: null|'up_down'|'left_right', divisions: [1] | [1, 2] }] */
export function slotsOf(basket) {
  const count = Math.max(1, Number(basket?.divisions) || 1)
  const starts = {}
  for (const g of groupsOf(basket)) {
    if (g.to <= count) starts[g.from] = g.split
  }
  const slots = []
  for (let d = 1; d <= count; d++) {
    if (starts[d]) slots.push({ split: starts[d], divisions: [d, ++d] })
    else slots.push({ split: null, divisions: [d] })
  }
  return slots
}

/** Back from slots to { divisions, groups }. */
export function layoutFromSlots(slots) {
  const groups = []
  let n = 0
  for (const slot of slots) {
    if (slot.split && slot.divisions.length === 2) groups.push({ from: n + 1, to: n + 2, split: slot.split })
    n += slot.divisions.length
  }
  return { divisions: n, groups }
}

/**
 * CSS grid columns: every physical slot is as wide as the others, shared or not, as in the basket and in
 * FreezerBasketLayout::cells() (Brian, 2026-12-04: a shared pair "belongs to one basket, it shouldn't take the space
 * from another"; a side-by-side slot was drawn 1.7x wide).
 */
export function slotColumns(slots) {
  return slots.map(() => 'minmax(0, 1fr)').join(' ')
}

/** How many SKUs share this channel code's slot: 1 or 2. */
export function sharedBy(baskets, code) {
  const basket = (baskets || []).find(b => Number(b.basket) === Number(String(code)[0]))
  const division = Number(String(code).slice(1))
  return groupsOf(basket).some(g => g.from === division || g.to === division) ? 2 : 1
}

/** Physical slots in the basket a code belongs to (a basket the layout does not list = 1). */
export function slotCountFor(baskets, code) {
  const basket = (baskets || []).find(b => Number(b.basket) === Number(String(code ?? '')[0]))
  return slotsOf(basket).length
}

/**
 * The product's pieces per slot for a basket of `slots` physical slots, before the half-basket and
 * shared-slot halving (Daniel, 2026-12-07; twin of Product::freezerSlotQtyFor): up to 3 → freezer_slot_qty,
 * 4 and 5 their own figure, a blank one falling back to the 3 figure. Null = not measured, 0 = "No" (too wide).
 */
export function freezerSlotQtyFor(product, slots) {
  if (!product) return null
  const own = slots >= 5 ? product.freezer_slot_qty_5 : (slots === 4 ? product.freezer_slot_qty_4 : null)
  const v = own !== null && own !== undefined && own !== '' ? own : product.freezer_slot_qty
  return v === null || v === undefined || v === '' ? null : Number(v)
}

/** True when Product → Edit says "No" for this basket width: the pack is too wide for its divisions (Brian, 2026-12-08). */
export function tooWideFor(product, slots) {
  return freezerSlotQtyFor(product, slots) === 0
}

const PLACES = { [UP_DOWN]: ['up', 'down'], [LEFT_RIGHT]: ['left', 'right'] }

/** Where a code sits in a shared slot: { split, place, with }, or null when it has its own slot. */
export function placementOf(baskets, code) {
  const basket = (baskets || []).find(b => Number(b.basket) === Number(String(code ?? '')[0]))
  const division = Number(String(code ?? '').slice(1))
  const group = groupsOf(basket).find(g => g.from === division || g.to === division)
  if (!group) return null
  const first = group.from === division
  return { split: group.split, place: PLACES[group.split]?.[first ? 0 : 1], with: `${basket.basket}${first ? group.to : group.from}` }
}

/** What a basket may still do under the slot rule: add a slot, share one, split a pair back into two slots. */
export function slotRoom(basket) {
  const slots = slotsOf(basket)
  const shared = slots.filter(s => s.split).length
  return {
    slots: slots.length,
    shared,
    broken: breaksSlotRule(slots.length, shared),
    // One more single slot.
    addSlot: !breaksSlotRule(slots.length + 1, shared),
    // Any sharing at all: only with 1 to 3 slots (Brian, 2026-12-07: "split only for 1 to 3 SKU, 4 and 5 can not split"),
    // a join included, though joining two of four would leave three.
    share: slots.length <= MAX_SLOTS_WHEN_SHARED,
    // Splitting one pair: one slot more, one pair fewer.
    split: !breaksSlotRule(slots.length + 1, shared - 1),
  }
}
