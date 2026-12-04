import { reactive } from 'vue'
import { t } from '@/i18n'

/**
 * The driver's count of ticked SKUs on a Smart Freezer / CityBox job item, shared by the separate stock-take step
 * (Components/OpsJob/FreezerStockTakeStep) and Stock In on one page. The server (FreezerStockTake::confirmLocked)
 * re-checks every rule. `line` = the page's channel row: { id (job line id), qty (system), task_stock_take,
 * task_check_expired, product, code }.
 */
export const MAX_QTY = 999
// Brian, 2026-12-02: "Allow 2 more qty from the current qty" — Removed runs 0 … count + 2.
export const REMOVED_EXTRA = 2
// Brian, 2026-12-04: Stock-Take Qty is a dropdown like Removed and Stock In. It runs 0 … the larger of the system qty
// and the capacity, plus COUNT_EXTRA (a basket may hold more than the system thinks).
export const COUNT_EXTRA = 10

export function useStockTakeCount() {
  // The driver's own entries, by job line id. A count the driver has not touched follows the system qty,
  // so a reload after a sale shows the new figure; a touched one is kept.
  const countEntries = reactive({})
  const removed = reactive({})

  function skuName(line) {
    return line.product?.code || line.product?.name || ('#' + line.code)
  }

  function counted(line) {
    return countEntries[line.id] !== undefined ? countEntries[line.id] : Number(line.qty)
  }

  // A SKU ticked only for Chk Expired/defect also shows the count, prefilled with the system qty (Brian, 2026-12-02,
  // job 61159: CC-02 read 0 while expired packs sat in the basket, so Removed offered only 0). Untouched, it is the
  // system qty and is not sent; changed, it is sent and the difference is a count diff, as on a Stock-take SKU.
  function countedNumber(line) {
    if (!line.task_stock_take && countEntries[line.id] === undefined) return Number(line.qty)
    const v = counted(line)
    if (v === '' || v === null || !Number.isInteger(Number(v)) || Number(v) < 0 || Number(v) > MAX_QTY) return null
    return Number(v)
  }

  function onCountInput(line, value) {
    countEntries[line.id] = value === '' ? '' : Number(value)
    // Removed reaches at most REMOVED_EXTRA above the count: a lower count resets a larger choice.
    const c = countedNumber(line)
    if (c != null && removedOf(line) > c + REMOVED_EXTRA) removed[line.id] = c + REMOVED_EXTRA
  }

  function onRemovedChange(line, value) {
    removed[line.id] = Number(value) || 0
  }

  // Removed starts at 0 (Brian, 2026-12-02): the driver changes it only when something came out.
  function removedOf(line) {
    return removed[line.id] ?? 0
  }

  function countOptions(line) {
    const top = Math.max(Number(line.qty) || 0, Number(line.capacity) || 0, countedNumber(line) ?? 0) + COUNT_EXTRA
    return Array.from({ length: Math.min(MAX_QTY, top) + 1 }, (_, i) => i)
  }

  function removedOptions(line) {
    const max = (countedNumber(line) ?? Number(line.qty)) + REMOVED_EXTRA
    return Array.from({ length: Math.max(0, max) + 1 }, (_, i) => i)
  }

  // Removing more than the count means those packs were in the basket: the count is taken as the removed number,
  // so the SKU ends at 0 and the count diff shows the packs the system missed. The driver's own entry is kept, so
  // the Removed list does not grow with each choice.
  function effectiveCount(line) {
    const c = countedNumber(line)
    if (c == null) return null
    return line.task_check_expired ? Math.max(c, removedOf(line)) : c
  }

  function raisedNote(line) {
    const c = countedNumber(line)
    const e = effectiveCount(line)
    if (c == null || e === c) return null
    return t('Count taken as :count: the removed packs were in the basket.', { count: e })
  }

  function countDiff(line) {
    const c = effectiveCount(line)
    return c == null ? null : c - Number(line.qty)
  }

  function adjustment(line) {
    const diff = countDiff(line)
    return diff == null ? null : diff - (line.task_check_expired ? removedOf(line) : 0)
  }

  /** What the SKU holds after the count, before any refill; the system qty while the count box is empty. */
  function qtyAfterCount(line) {
    const a = adjustment(line)
    return Number(line.qty) + (a ?? 0)
  }

  // What goes to the server as counted_qty: always for a Stock-take SKU; for a check-only SKU only when changed.
  function countedForSubmit(line) {
    const c = effectiveCount(line)
    if (line.task_stock_take) return c
    return c !== Number(line.qty) ? c : null
  }

  function entries(lines) {
    return lines.map(line => ({
      id: line.id,
      system_qty: Number(line.qty),
      counted_qty: countedForSubmit(line),
      removed_qty: line.task_check_expired ? removedOf(line) : null,
    }))
  }

  /** Why the count cannot be sent yet: the first SKU whose box is empty or wrong (R13), or null. */
  function missing(lines) {
    const line = lines.find(l => countedNumber(l) == null)
    return line ? t('Enter Stock-Take Qty for :sku', { sku: skuName(line) }) : null
  }

  return {
    skuName, counted, countedNumber, onCountInput, onRemovedChange, removedOf, removedOptions, countOptions,
    effectiveCount, raisedNote, countDiff, adjustment, qtyAfterCount, countedForSubmit, entries, missing,
  }
}
