<template>
  <!--
    Step c + d of a Smart Freezer restock (Daniel's spec v8, R9–R13): after Open Door the driver sees
    ONLY the SKUs the office marked, counts them (Stock-Take Qty, prefilled with the system qty) and
    chooses how many expired / defective units came out (Removed, "?" until chosen, 0 allowed).
    Confirm stock-take sets each SKU to counted − removed in ConnectVend; the freezer reads that count.
    The server (FreezerStockTake::confirm) re-checks every rule.
  -->
  <div class="mb-3 space-y-3">
    <div class="rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">
      <b>{{ $t('Step c · Stock-take & Chk Expired/defect') }}</b>
      — {{ $tc(':count SKU marked by office.|:count SKUs marked by office.', lines.length) }}
      {{ $t('Count the stock and remove expired / defect items. Then put new stock in first, old stock on top.') }}
    </div>
    <div v-if="undecidedSales > 0" class="rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
      {{ $tc('This freezer has :count card sale still waiting for the AI or a person. Deciding it later moves the count again.|This freezer has :count card sales still waiting for the AI or a person. Deciding them later moves the count again.', undecidedSales) }}
    </div>

    <div class="overflow-x-auto shadow ring-1 ring-black ring-opacity-5 rounded-lg">
      <table class="min-w-full divide-y divide-gray-300 bg-white text-sm">
        <thead class="bg-gray-50 text-xs font-semibold text-gray-900">
          <tr>
            <th class="hidden sm:table-cell px-2 py-3 text-center">#</th>
            <th class="hidden sm:table-cell px-2 py-3 text-center">{{ $t('Image') }}</th>
            <th class="px-1 sm:px-2 py-3 text-center">{{ $t('Product') }}</th>
            <th class="hidden sm:table-cell px-2 py-3 text-center">{{ $t('Task') }}</th>
            <th class="px-1 sm:px-2 py-3 text-center">{{ $t('System Qty') }}</th>
            <th class="px-1 sm:px-2 py-3 text-center bg-indigo-50">{{ $t('Stock-Take Qty') }}</th>
            <th class="px-1 sm:px-2 py-3 text-center bg-red-50">
              <div>{{ $t('Removed') }}</div>
              <div class="hidden sm:block font-normal text-gray-600">{{ $t('Expired / defect') }}</div>
            </th>
            <th class="px-1 sm:px-2 py-3 text-center">
              <div class="hidden sm:block">{{ $t('Adjustment') }}</div>
              <div class="sm:hidden">{{ $t('Adj.') }}</div>
              <div class="hidden sm:block font-normal text-gray-500">{{ $t('count diff − removed') }}</div>
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="line in lines" :key="line.id">
            <td class="hidden sm:table-cell px-2 py-3 text-center font-semibold text-gray-800">{{ line.code }}</td>
            <td class="hidden sm:table-cell px-2 py-3">
              <div class="flex justify-center">
                <img v-if="line.product && line.product.thumbnail" :src="line.product.thumbnail.full_url" alt=""
                  class="h-16 w-16 rounded-lg object-contain bg-white border border-gray-200 p-1" />
              </div>
            </td>
            <td class="px-1 sm:px-2 py-3 text-center text-gray-800 max-w-[6.5rem] sm:max-w-none break-words">
              <div class="sm:hidden text-[10px] text-gray-500">#{{ line.code }}</div>
              <div class="font-semibold">{{ line.product?.code }}</div>
              <div class="text-xs">{{ line.product?.name }}</div>
              <div class="sm:hidden mt-1 flex flex-wrap justify-center gap-1">
                <TaskBadges :line="line" />
              </div>
            </td>
            <td class="hidden sm:table-cell px-2 py-3">
              <div class="flex flex-col items-center gap-1">
                <TaskBadges :line="line" />
              </div>
            </td>
            <td class="px-1 sm:px-2 py-3 text-center font-semibold text-gray-800">{{ line.qty }}</td>
            <td class="px-1 sm:px-2 py-3 text-center bg-indigo-50/40">
              <input v-if="line.task_stock_take" type="number" min="0" :max="MAX_QTY" step="1" inputmode="numeric"
                class="w-14 sm:w-20 px-1 rounded-md border-2 border-indigo-400 text-center font-semibold focus:border-indigo-600 focus:ring-indigo-600"
                :value="counted(line)" @input="onCountInput(line, $event.target.value)" />
              <span v-else class="text-gray-400">—</span>
            </td>
            <td class="px-1 sm:px-2 py-3 text-center bg-red-50/40">
              <select v-if="line.task_check_expired"
                class="w-[3.75rem] sm:w-20 pl-1.5 pr-5 rounded-md text-center font-semibold"
                :class="removed[line.id] == null ? 'border-2 border-red-500 text-red-600' : 'border-gray-300 text-gray-900'"
                :value="removed[line.id] == null ? '' : removed[line.id]" @change="onRemovedChange(line, $event.target.value)">
                <option value="">?</option>
                <option v-for="n in removedOptions(line)" :key="n" :value="n">{{ n }}</option>
              </select>
              <span v-else class="text-gray-400">—</span>
            </td>
            <td class="px-1 sm:px-2 py-3 text-center font-bold" :class="adjustmentClass(line)">{{ adjustmentText(line) }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
      <Button type="button" class="px-3 py-2 text-white w-full sm:w-fit disabled:opacity-60"
        :class="blocker || submitting ? 'bg-gray-400 cursor-not-allowed' : 'bg-indigo-600 hover:bg-indigo-700'"
        :disabled="!!blocker || submitting" @click.prevent="onConfirm">
        {{ submitting ? $t('Saving…') : $t('Confirm stock-take') }}
      </Button>
      <span v-if="blocker" class="text-sm font-semibold text-red-600">{{ blocker }}</span>
    </div>
  </div>
</template>

<script setup>
import Button from '@/Components/Button.vue'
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
    ]
  },
})

function skuName(line) {
  return line.product?.code || line.product?.name || ('#' + line.code)
}

function counted(line) {
  return countEntries[line.id] !== undefined ? countEntries[line.id] : Number(line.qty)
}

function countedNumber(line) {
  if (!line.task_stock_take) return Number(line.qty)
  const v = counted(line)
  if (v === '' || v === null || !Number.isInteger(Number(v)) || Number(v) < 0 || Number(v) > MAX_QTY) return null
  return Number(v)
}

function onCountInput(line, value) {
  countEntries[line.id] = value === '' ? '' : Number(value)
  // Removed can never be more than what is in the freezer: a lower count resets a larger choice.
  const max = countedNumber(line)
  if (max != null && removed[line.id] != null && removed[line.id] > max) removed[line.id] = null
}

function onRemovedChange(line, value) {
  removed[line.id] = value === '' ? null : Number(value)
}

function removedOptions(line) {
  const max = countedNumber(line) ?? Number(line.qty)
  return Array.from({ length: Math.max(0, max) + 1 }, (_, i) => i)
}

function adjustment(line) {
  const c = countedNumber(line)
  if (c == null) return null
  if (line.task_check_expired && removed[line.id] == null) return null
  return (c - Number(line.qty)) - (line.task_check_expired ? removed[line.id] : 0)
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
  for (const line of props.lines) {
    if (line.task_stock_take && countedNumber(line) == null) {
      return t('Enter Stock-Take Qty for :sku', { sku: skuName(line) })
    }
    if (line.task_check_expired && removed[line.id] == null) {
      return t('Choose Removed qty for :sku (0 if none)', { sku: skuName(line) })
    }
  }
  return null
})

async function onConfirm() {
  if (blocker.value || submitting.value) return
  if (!confirm(t('Confirm the stock-take? Each marked SKU is set to your count minus what you removed, in ConnectVend and in the freezer.'))) return
  submitting.value = true
  try {
    await axios.post(`/ops-jobs/items/${props.itemId}/stock-take`, {
      entries: props.lines.map(line => ({
        id: line.id,
        system_qty: Number(line.qty),
        counted_qty: line.task_stock_take ? countedNumber(line) : null,
        removed_qty: line.task_check_expired ? removed[line.id] : null,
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
