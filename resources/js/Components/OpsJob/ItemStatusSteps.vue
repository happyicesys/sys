<template>
  <!--
    Where an ops job item stands, kept short (Brian, 2026-12-02: "just show the current one and the next one"):
    the current status as a filled pill with its number, then the next status as a dashed "To …" pill. No timeline,
    no description. 1 Pending, 2 Picked, 3 Stock In, 4 Verified (Brian, 2026-12-03: Stock Take was merged into Stock In).
    Only a CityBox chiller item, and a freezer item from before that day, still has Stock Take between Picked and Stock In
    (shown, never stored: the database holds Picked until Stock In), and the five numbers that go with it.
    Flagged / Cancelled show alone, in red.
  -->
  <div class="inline-flex whitespace-nowrap text-[11px] sm:text-xs" :class="stacked ? 'flex-col items-start gap-0.5' : 'flex-nowrap items-center gap-1 sm:gap-1.5'" :aria-label="$t('Status')">
    <span v-if="offTrack" class="inline-flex items-center gap-1.5 rounded-full bg-red-500 px-2.5 py-1 font-semibold text-white shadow-sm">
      {{ $t(offTrack) }}
    </span>
    <template v-else>
      <span class="inline-flex items-center gap-1 rounded-full py-[3px] pl-[3px] pr-2 font-semibold shadow-sm sm:gap-1.5 sm:pr-2.5" :class="current.pill">
        <span class="flex h-4 w-4 items-center justify-center rounded-full bg-white/90 text-[10px] font-bold text-slate-800 sm:h-[18px] sm:w-[18px] sm:text-[11px]">{{ current.no }}</span>
        {{ $t(current.label) }}
      </span>
      <template v-if="next">
        <svg class="h-3 w-3 shrink-0 text-slate-400 sm:h-3.5 sm:w-3.5" :class="stacked ? 'ml-1.5 rotate-90' : ''" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
          <path fill-rule="evenodd" d="M7.3 4.3a1 1 0 011.4 0l5 5a1 1 0 010 1.4l-5 5a1 1 0 01-1.4-1.4L11.6 10 7.3 5.7a1 1 0 010-1.4z" clip-rule="evenodd" />
        </svg>
        <span class="inline-flex items-center gap-1 rounded-full border border-dashed border-slate-400 bg-white py-[2px] pl-[2px] pr-2 font-semibold text-slate-700 sm:gap-1.5 sm:pr-2.5">
          <span class="flex h-4 w-4 items-center justify-center rounded-full border border-slate-300 text-[10px] font-bold text-slate-500 sm:h-[18px] sm:w-[18px] sm:text-[11px]">{{ next.no }}</span>
          {{ $t(next.todo) }}
        </span>
      </template>
    </template>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { tk } from '@/i18n'

const props = defineProps({
  // OpsJobItemResource: status (1, 2, 3, 4, 98, 99), stocktake_confirmed_at and keeps_stock_take_status.
  item: { type: Object, required: true },
  // The item still has the Stock Take status and driver tasks are ticked (and no Stock Action).
  hasStockTake: { type: Boolean, default: false },
  // Current over next, for a narrow table cell (the job page's item list).
  stacked: { type: Boolean, default: false },
})

// The same numbers as OpsJob::itemStatusStep() on the server. `todo` is Brian's wording for reaching that status:
// Pending → To Pick goods, Picked → To Stock In (To Stock Take where it still exists), Stock In → To Verify.
const STATUS = computed(() => {
  const shift = props.item.keeps_stock_take_status ? 1 : 0
  return {
    pending: { no: 1, label: tk('Pending'), todo: null, pill: 'bg-blue-500 text-white' },
    picked: { no: 2, label: tk('Picked'), todo: tk('To Pick goods'), pill: 'bg-amber-400 text-gray-900' },
    stock_take: { no: 3, label: tk('Stock Take'), todo: tk('To Stock Take'), pill: 'bg-violet-500 text-white' },
    stock_in: { no: 3 + shift, label: tk('Stock In'), todo: tk('To Stock In'), pill: 'bg-green-500 text-white' },
    verified: { no: 4 + shift, label: tk('Verified'), todo: tk('To Verify'), pill: 'bg-emerald-600 text-white' },
  }
})

const flow = computed(() => props.hasStockTake
  ? ['pending', 'picked', 'stock_take', 'stock_in', 'verified']
  : ['pending', 'picked', 'stock_in', 'verified'])

const status = computed(() => Number(props.item.status))
const offTrack = computed(() => status.value === 98 ? tk('Flagged') : (status.value === 99 ? tk('Cancelled') : null))

const currentKey = computed(() => {
  switch (status.value) {
    case 2: return props.hasStockTake && props.item.stocktake_confirmed_at ? 'stock_take' : 'picked'
    case 3: return 'stock_in'
    case 4: return 'verified'
    default: return 'pending'
  }
})
const current = computed(() => STATUS.value[currentKey.value])
const next = computed(() => {
  const key = flow.value[flow.value.indexOf(currentKey.value) + 1]
  return key ? STATUS.value[key] : null
})
</script>
