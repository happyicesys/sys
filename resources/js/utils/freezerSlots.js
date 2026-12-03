// A freezer basket's physical slots, left to right as the customer sees them (App\Support\FreezerBasketLayout on the
// server). basket = { basket, divisions, groups: [{ from, to, split }] }: two neighbouring divisions in one group share
// one physical slot, up_down (one behind the other) or left_right.

export const UP_DOWN = 'up_down'
export const LEFT_RIGHT = 'left_right'
// The basket's partition makes three slots; each holds up to two SKUs.
export const PHYSICAL_SLOTS = 3
export const MAX_DIVISIONS = 6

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

/** CSS grid columns: slots share the width, a side-by-side slot is drawn wider so both SKUs stay readable. */
export function slotColumns(slots) {
  return slots.map(s => `minmax(0, ${s.split === LEFT_RIGHT ? 1.7 : 1}fr)`).join(' ')
}

/** How many SKUs share this channel code's slot: 1 or 2. */
export function sharedBy(baskets, code) {
  const basket = (baskets || []).find(b => Number(b.basket) === Number(String(code)[0]))
  const division = Number(String(code).slice(1))
  return groupsOf(basket).some(g => g.from === division || g.to === division) ? 2 : 1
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
