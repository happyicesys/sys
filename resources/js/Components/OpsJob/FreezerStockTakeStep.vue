<template>
  <!--
    Step c + d of a Smart Freezer or CityBox chiller restock (Daniel's spec v8, R9–R13; chillers since 2026-12-02):
    the driver sees ONLY the SKUs the
    office marked, from the moment the item is Picked (Brian, 2026-12-01: the Stock In table never shows
    before the stock-take). Until the before photo and Open Door, `locked` names the missing step and every
    box stays shut. Once open the driver counts them (Stock-Take Qty, prefilled with the system qty) and
    chooses how many expired / defective units came out (Removed, starting at 0 — Brian, 2026-12-02: no "?" to
    choose first). A SKU ticked only
    for the check shows the count too, prefilled. Removed offers up to 2 more than the count (Brian, 2026-12-02: CC-02
    read 0 with expired packs in the basket); removing more than the count means those packs were there, so the
    count is taken as the removed number (effectiveCount) and the SKU ends at 0.
    Confirm stock-take sets each SKU to counted − removed in ConnectVend; the freezer reads that count.
    The server (FreezerStockTake::confirm) re-checks every rule.
  -->
  <div class="mb-3 space-y-3">
    <div class="rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">
      <b>{{ $t('Step c · Stock-take & New in first · Remove Expired/Defect') }}</b>
      — {{ $tc(':count SKU to count or check.|:count SKUs to count or check.', lines.length) }}
      {{ $t('Count the stock and remove expired / defect items. Then put new stock in first, old stock on top.') }}
      <div v-if="locked" class="mt-1 font-semibold text-sky-800">
        🔒 {{ $t('Stock In comes after this. The boxes open once the door is open.') }}
      </div>
      <!-- On site the driver may add more SKUs to count or check (Brian, 2026-12-02). -->
      <div v-if="allLines.length" class="mt-2">
        <StockTakeAddSkus :item-id="itemId" :lines="allLines" @changed="$emit('reload')" />
      </div>
    </div>
    <div v-if="undecidedSales > 0" class="rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
      {{ $tc('This freezer has :count card sale still waiting for the AI or a person. Deciding it later moves the count again.|This freezer has :count card sales still waiting for the AI or a person. Deciding them later moves the count again.', undecidedSales) }}
    </div>

    <!-- Phone (Brian, 2026-12-01: mobile audit): one card per SKU with its photo, a − / + count with 44 px
         targets and 16 px text (no zoom on focus), and the Adjustment on the card's top line. -->
    <div class="space-y-2 sm:hidden">
      <div v-for="line in lines" :key="line.id" class="rounded-lg bg-white p-3 shadow ring-1 ring-black ring-opacity-5">
        <div class="flex items-start gap-3">
          <img v-if="line.product && line.product.thumbnail" :src="line.product.thumbnail.full_url" alt=""
            class="h-14 w-14 shrink-0 rounded-lg border border-gray-200 bg-white object-contain p-0.5" />
          <div v-else class="h-14 w-14 shrink-0 rounded-lg bg-gray-100"></div>
          <div class="min-w-0 flex-1">
            <div class="text-xs text-gray-500">#{{ line.code }}</div>
            <div class="font-semibold leading-5 text-gray-900">{{ line.product?.code }}</div>
            <div class="text-sm leading-5 text-gray-700">{{ line.product?.name }}</div>
            <div class="mt-1 flex flex-wrap gap-1"><TaskBadges :line="line" /></div>
          </div>
          <div class="shrink-0 text-right">
            <div class="text-xs text-gray-500">{{ $t('Adj.') }}</div>
            <div class="text-xl font-bold leading-7" :class="adjustmentClass(line)">{{ adjustmentText(line) }}</div>
          </div>
        </div>
        <div class="mt-3 flex items-end justify-between gap-2 border-t border-gray-100 pt-3">
          <div class="w-14 shrink-0 text-center">
            <div class="text-xs text-gray-500">{{ $t('System Qty') }}</div>
            <div class="flex h-11 items-center justify-center text-lg font-semibold text-gray-900">{{ line.qty }}</div>
          </div>
          <div class="text-center">
            <div class="text-xs text-indigo-700">{{ $t('Stock-Take Qty') }}</div>
            <div class="flex items-center">
              <button type="button" class="flex h-11 w-11 items-center justify-center rounded-l-md border-2 border-r-0 border-indigo-400 bg-indigo-50 text-xl font-bold text-indigo-700 active:bg-indigo-100 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
                :disabled="!!locked" :aria-label="$t('One less')" @click="step(line, -1)">−</button>
              <input type="number" min="0" :max="MAX_QTY" step="1" inputmode="numeric"
                class="h-11 w-14 border-2 border-indigo-400 px-1 text-center text-base font-semibold focus:border-indigo-600 focus:ring-indigo-600 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
                :disabled="!!locked" :value="counted(line)" @input="onCountInput(line, $event.target.value)" />
              <button type="button" class="flex h-11 w-11 items-center justify-center rounded-r-md border-2 border-l-0 border-indigo-400 bg-indigo-50 text-xl font-bold text-indigo-700 active:bg-indigo-100 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
                :disabled="!!locked" :aria-label="$t('One more')" @click="step(line, 1)">+</button>
            </div>
          </div>
          <div class="text-center">
            <div class="text-xs text-red-700">{{ $t('Removed') }}</div>
            <select v-if="line.task_check_expired"
              class="h-11 w-20 rounded-md pl-2 pr-6 text-center text-base font-semibold"
              :class="removedClass(line)" :disabled="!!locked"
              :value="removedOf(line)" @change="onRemovedChange(line, $event.target.value)">
              <option v-for="n in removedOptions(line)" :key="n" :value="n">{{ n }}</option>
            </select>
            <div v-else class="flex h-11 w-20 items-center justify-center text-gray-400">—</div>
          </div>
        </div>
        <div v-if="raisedNote(line)" class="mt-2 rounded bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800">{{ raisedNote(line) }}</div>
        <div v-else-if="!line.task_stock_take" class="mt-2 text-xs text-gray-500">{{ checkOnlyHint(line) }}</div>
      </div>
    </div>

    <div class="hidden overflow-x-auto rounded-lg shadow ring-1 ring-black ring-opacity-5 sm:block">
      <table class="min-w-full divide-y divide-gray-300 bg-white text-sm">
        <thead class="bg-gray-50 text-xs font-semibold text-gray-900">
          <tr>
            <th class="px-2 py-3 text-center">#</th>
            <th class="px-2 py-3 text-center">{{ $t('Image') }}</th>
            <th class="px-2 py-3 text-center">{{ $t('Product') }}</th>
            <th class="px-2 py-3 text-center">{{ $t('Task') }}</th>
            <th class="px-2 py-3 text-center">{{ $t('System Qty') }}</th>
            <th class="bg-indigo-50 px-2 py-3 text-center">{{ $t('Stock-Take Qty') }}</th>
            <th class="bg-red-50 px-2 py-3 text-center">
              <div>{{ $t('Removed') }}</div>
              <div class="font-normal text-gray-600">{{ $t('Expired / defect') }}</div>
            </th>
            <th class="px-2 py-3 text-center">
              <div>{{ $t('Adjustment') }}</div>
              <div class="font-normal text-gray-500">{{ $t('count diff − removed') }}</div>
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="line in lines" :key="line.id">
            <td class="px-2 py-3 text-center font-semibold text-gray-800">{{ line.code }}</td>
            <td class="px-2 py-3">
              <div class="flex justify-center">
                <img v-if="line.product && line.product.thumbnail" :src="line.product.thumbnail.full_url" alt=""
                  class="h-16 w-16 rounded-lg border border-gray-200 bg-white object-contain p-1" />
              </div>
            </td>
            <td class="px-2 py-3 text-center text-gray-800">
              <div class="font-semibold">{{ line.product?.code }}</div>
              <div class="text-xs">{{ line.product?.name }}</div>
            </td>
            <td class="px-2 py-3">
              <div class="flex flex-col items-center gap-1"><TaskBadges :line="line" /></div>
            </td>
            <td class="px-2 py-3 text-center font-semibold text-gray-800">{{ line.qty }}</td>
            <td class="bg-indigo-50/40 px-2 py-3 text-center">
              <input type="number" min="0" :max="MAX_QTY" step="1" inputmode="numeric"
                class="w-20 rounded-md border-2 border-indigo-400 px-1 text-center font-semibold focus:border-indigo-600 focus:ring-indigo-600 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
                :disabled="!!locked" :value="counted(line)" @input="onCountInput(line, $event.target.value)" />
              <div v-if="raisedNote(line)" class="mx-auto mt-1 max-w-[10rem] rounded bg-amber-50 px-1 py-0.5 text-xs font-medium text-amber-800">{{ raisedNote(line) }}</div>
              <div v-else-if="!line.task_stock_take" class="mx-auto mt-1 max-w-[10rem] text-xs text-gray-500">{{ checkOnlyHint(line) }}</div>
            </td>
            <td class="bg-red-50/40 px-2 py-3 text-center">
              <select v-if="line.task_check_expired"
                class="w-20 rounded-md pl-1.5 pr-5 text-center font-semibold"
                :class="removedClass(line)" :disabled="!!locked"
                :value="removedOf(line)" @change="onRemovedChange(line, $event.target.value)">
                <option v-for="n in removedOptions(line)" :key="n" :value="n">{{ n }}</option>
              </select>
              <span v-else class="text-gray-400">—</span>
            </td>
            <td class="px-2 py-3 text-center font-bold" :class="adjustmentClass(line)">{{ adjustmentText(line) }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Confirm stays in reach on a phone: fixed to the bottom of the screen while step c is open, with the
         reason it is still disabled right above it (the page's scroll containers defeat position: sticky). The
         spacer keeps the last card clear of the bar. On a wider screen it sits under the table as before. -->
    <div v-if="!locked" class="h-28 sm:hidden" aria-hidden="true"></div>
    <div :class="locked ? '' : 'fixed inset-x-0 bottom-0 z-30 border-t border-gray-200 bg-white/95 px-4 pb-[max(0.75rem,env(safe-area-inset-bottom))] pt-3 shadow-[0_-4px_12px_rgba(0,0,0,0.08)] backdrop-blur sm:static sm:z-auto sm:border-0 sm:bg-transparent sm:p-0 sm:shadow-none sm:backdrop-blur-none'">
      <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
        <Button type="button" class="h-11 w-full justify-center px-4 text-base text-white disabled:opacity-60 sm:w-fit"
          :class="blocker || submitting ? 'bg-gray-400 cursor-not-allowed' : 'bg-indigo-600 hover:bg-indigo-700'"
          :disabled="!!blocker || submitting" @click.prevent="onConfirm">
          {{ submitting ? $t('Saving…') : $t('Confirm stock-take') }}
        </Button>
        <span v-if="blocker" class="order-first text-sm font-semibold text-red-600 sm:order-last">{{ blocker }}</span>
      </div>
    </div>
  </div>
</template>

<script setup>
import Button from '@/Components/Button.vue'
import StockTakeAddSkus from '@/Components/OpsJob/StockTakeAddSkus.vue'
import axios from 'axios'
import { computed, defineComponent, h, reactive, ref } from 'vue'
import { useToast } from 'vue-toastification'
import { t } from '@/i18n'

const props = defineProps({
  itemId: { type: Number, required: true },
  // The page's channel rows for the ticked SKUs: { id (job line id), code, qty (system), product,
  // task_stock_take, task_check_expired }.
  lines: { type: Array, required: true },
  undecidedSales: { type: Number, default: 0 },
  // Why the boxes are still shut (no before photo / door not open yet), or null once the driver may count.
  locked: { type: String, default: null },
  // A CityBox chiller (Brian, 2026-12-02): same count, but the new figure reaches CityBox with Stock In.
  isChiller: { type: Boolean, default: false },
  // Every SKU line of the item (not upcoming), for the on-site "Add SKU to count or check" list.
  allLines: { type: Array, default: () => [] },
})
const emit = defineEmits(['confirmed', 'reload'])
const toast = useToast()
const MAX_QTY = 999

// The driver's own entries, by job line id. A count the driver has not touched follows the system qty,
// so a reload after a sale shows the new figure; a touched one is kept.
const countEntries = reactive({})
const removed = reactive({})
const submitting = ref(false)

const TaskBadges = defineComponent({
  props: { line: Object },
  setup(p) {
    return () => [
      p.line.task_stock_take ? h('span', { class: 'inline-flex rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-semibold text-indigo-700' }, t('Stock-take')) : null,
      p.line.task_check_expired ? h('span', { class: 'inline-flex rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700' }, t('Expired/defect')) : null,
      p.line.task_added_on_site ? h('span', { class: 'inline-flex rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800' }, t('Added on site')) : null,
    ]
  },
})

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

// The phone's − / + buttons: one unit at a time from what the box shows now, never below 0.
function step(line, delta) {
  const now = countedNumber(line) ?? Number(line.qty)
  onCountInput(line, Math.min(MAX_QTY, Math.max(0, now + delta)))
}

function onRemovedChange(line, value) {
  removed[line.id] = Number(value) || 0
}

function checkOnlyHint(line) {
  return t('Found a different number? Change the count, or choose Removed (up to 2 more than the count).')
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

// What goes to the server as counted_qty: always for a Stock-take SKU; for a check-only SKU only when changed.
function countedForSubmit(line) {
  const c = effectiveCount(line)
  if (line.task_stock_take) return c
  return c !== Number(line.qty) ? c : null
}

// Brian, 2026-12-02: "Allow 2 more qty from the current qty" — Removed runs 0 … count + 2.
const REMOVED_EXTRA = 2
function removedOptions(line) {
  const max = (countedNumber(line) ?? Number(line.qty)) + REMOVED_EXTRA
  return Array.from({ length: Math.max(0, max) + 1 }, (_, i) => i)
}

// Removed starts at 0 (Brian, 2026-12-02): the driver changes it only when something came out.
function removedOf(line) {
  return removed[line.id] ?? 0
}

function removedClass(line) {
  if (props.locked) return 'border-gray-300 bg-gray-100 text-gray-400'
  return removedOf(line) > 0 ? 'border-2 border-red-400 text-red-700' : 'border-gray-300 text-gray-900'
}

function adjustment(line) {
  const c = effectiveCount(line)
  if (c == null) return null
  return (c - Number(line.qty)) - (line.task_check_expired ? removedOf(line) : 0)
}

function adjustmentText(line) {
  const a = adjustment(line)
  if (a == null) return '—'
  return a > 0 ? '+' + a : String(a)
}

function adjustmentClass(line) {
  const a = adjustment(line)
  return a == null || a === 0 ? 'text-gray-800' : (a < 0 ? 'text-red-600' : 'text-emerald-700')
}

// Why Confirm is disabled, for the first SKU still missing an answer (R13).
const blocker = computed(() => {
  if (props.locked) return props.locked
  for (const line of props.lines) {
    if (countedNumber(line) == null) {
      return t('Enter Stock-Take Qty for :sku', { sku: skuName(line) })
    }
  }
  return null
})

async function onConfirm() {
  if (blocker.value || submitting.value) return
  const question = props.isChiller
    ? t('Confirm the stock-take? Each marked SKU is set to your count minus what you removed in ConnectVend; CityBox gets the new count with Stock In.')
    : t('Confirm the stock-take? Each marked SKU is set to your count minus what you removed, in ConnectVend and in the freezer.')
  if (!confirm(question)) return
  submitting.value = true
  try {
    await axios.post(`/ops-jobs/items/${props.itemId}/stock-take`, {
      entries: props.lines.map(line => ({
        id: line.id,
        system_qty: Number(line.qty),
        counted_qty: countedForSubmit(line),
        removed_qty: line.task_check_expired ? removedOf(line) : null,
      })),
    })
    toast.success(t('Stock-take confirmed'), { timeout: 3000 })
    emit('confirmed')
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not confirm the stock-take'), { timeout: 8000 })
    // A sale since the page loaded: reload so the new system qty shows (untouched counts follow it).
    if (e?.response?.status === 422) emit('reload')
  } finally {
    submitting.value = false
  }
}
</script>
