<template>
  <!--
    On-site additions to the driver tasks (Brian, 2026-12-02: "allow onsite staffs to add channels for stock-take and
    check defect"): once the item is Picked and before the count is confirmed, the driver opens this list of the item's
    SKUs and switches Stock-take / Expired/defect on for any of them, saved at once. The office's ticks are shown
    locked; a SKU added on site can be switched off again. Rules: FreezerStockTake::setOnSite.
  -->
  <div>
    <button type="button"
      class="inline-flex min-h-[44px] items-center gap-1.5 rounded-md border border-dashed border-sky-400 bg-white px-3 py-2 text-sm font-semibold text-sky-800 hover:bg-sky-50"
      @click="open = true">
      <span class="text-lg leading-none">+</span> {{ $t('Add SKU to count or check') }}
    </button>

    <Teleport to="body">
      <Modal :open="open" @modalClose="open = false">
        <template #header>
          <span class="text-base font-semibold text-black">{{ $t('Add SKU to count or check') }}</span>
        </template>
        <template #default>
          <p class="mb-3 text-left text-sm text-gray-600">{{ $t('Tap Stock-take or Expired/defect on any SKU. It joins the list to count before Stock In.') }}</p>
          <ul class="max-h-[60vh] divide-y divide-gray-100 overflow-y-auto text-left">
            <li v-for="line in sortedLines" :key="line.id" class="flex items-center gap-3 py-2">
              <img v-if="line.product && line.product.thumbnail" :src="line.product.thumbnail.full_url" alt=""
                class="h-11 w-11 shrink-0 rounded-md border border-gray-200 bg-white object-contain p-0.5" />
              <div v-else class="h-11 w-11 shrink-0 rounded-md bg-gray-100"></div>
              <div class="min-w-0 flex-1">
                <div class="text-xs text-gray-500">#{{ line.code }} · {{ $t('System Qty') }} {{ line.qty }}</div>
                <div class="truncate text-sm font-semibold text-gray-900">{{ line.product?.code }} <span class="font-normal text-gray-700">{{ line.product?.name }}</span></div>
                <div v-if="isOffice(line)" class="text-[11px] text-gray-500">{{ $t('Marked by the office') }}</div>
                <div v-else-if="line.task_added_on_site" class="text-[11px] text-sky-700">{{ $t('Added on site') }}</div>
              </div>
              <div class="flex shrink-0 flex-col gap-1 sm:flex-row">
                <button type="button" :disabled="busy === line.id || lockedOn(line, 'stock_take')"
                  class="min-h-[36px] rounded-full border px-2.5 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-50"
                  :class="line.task_stock_take ? 'border-indigo-500 bg-indigo-500 text-white' : 'border-indigo-300 bg-white text-indigo-700'"
                  @click="toggle(line, 'stock_take')">
                  {{ line.task_stock_take ? '✓ ' : '' }}{{ $t('Stock-take') }}
                </button>
                <button type="button" :disabled="busy === line.id || lockedOn(line, 'check_expired')"
                  class="min-h-[36px] rounded-full border px-2.5 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-50"
                  :class="line.task_check_expired ? 'border-red-500 bg-red-500 text-white' : 'border-red-300 bg-white text-red-700'"
                  @click="toggle(line, 'check_expired')">
                  {{ line.task_check_expired ? '✓ ' : '' }}{{ $t('Expired/defect') }}
                </button>
              </div>
            </li>
          </ul>
          <div class="mt-4 flex justify-end">
            <button type="button" class="min-h-[44px] rounded-md bg-sky-600 px-4 text-sm font-semibold text-white hover:bg-sky-700" @click="open = false">
              {{ $t('Done') }}
            </button>
          </div>
        </template>
      </Modal>
    </Teleport>
  </div>
</template>

<script setup>
import axios from 'axios'
import { computed, ref } from 'vue'
import { useToast } from 'vue-toastification'
import Modal from '@/Components/Modal.vue'
import { t } from '@/i18n'

const props = defineProps({
  itemId: { type: Number, required: true },
  // The page's channel rows (not upcoming): { id (job line id), code, qty, product, task_stock_take,
  // task_check_expired, task_added_on_site }.
  lines: { type: Array, required: true },
})
const emit = defineEmits(['changed'])
const toast = useToast()
const open = ref(false)
const busy = ref(null)

// Already-marked SKUs first, then by channel code.
const sortedLines = computed(() => [...props.lines].sort((a, b) =>
  (Number(hasTask(b)) - Number(hasTask(a))) || String(a.code).localeCompare(String(b.code), undefined, { numeric: true })))

function hasTask(line) { return !!(line.task_stock_take || line.task_check_expired) }
function isOffice(line) { return hasTask(line) && !line.task_added_on_site }
// The office's own tick cannot come off on site; the task it left off can still be added.
function lockedOn(line, task) { return isOffice(line) && !!line[task === 'stock_take' ? 'task_stock_take' : 'task_check_expired'] }

async function toggle(line, task) {
  if (busy.value || lockedOn(line, task)) return
  const next = {
    stock_take: task === 'stock_take' ? !line.task_stock_take : !!line.task_stock_take,
    check_expired: task === 'check_expired' ? !line.task_check_expired : !!line.task_check_expired,
  }
  busy.value = line.id
  try {
    await axios.post(`/ops-jobs/items/${props.itemId}/stock-take/lines`, { line_id: line.id, ...next })
    emit('changed')
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not save'), { timeout: 6000 })
  } finally {
    busy.value = null
  }
}
</script>
