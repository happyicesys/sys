<template>
  <!--
    Where an ops job item stands, kept short (Brian, 2026-12-02: "just show the current one and the next one"):
    the current status as a filled pill with its number, then the next status as a dashed "To …" pill. No timeline,
    no description. Same on vending, Smart Freezer and CityBox chiller. A Smart Freezer or CityBox chiller item with
    driver tasks has Stock Take between Picked and Stock In (shown, never stored: the database holds Picked until Stock In).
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
  // OpsJobItemResource: status (1, 2, 3, 4, 98, 99) and stocktake_confirmed_at.
  item: { type: Object, required: true },
  // A Smart Freezer or CityBox chiller item with driver tasks ticked (and no Stock Action): Stock Take is a status
  // of its own. Vending machines never have it (Brian, 2026-12-02).
  hasStockTake: { type: Boolean, default: false },
  // Current over next, for a narrow table cell (the job page's item list).
  stacked: { type: Boolean, default: false },
})

// Each status keeps ONE number wherever it is shown (Brian, 2026-12-02): 1 Pending, 2 Picked, 3 Stock Take,
// 4 Stock In, 5 Verified (vending, with no Stock Take, runs 1 2 4 5) — the same numbers as
// OpsJob::itemStatusStep() on the server. `todo` is Brian's wording for reaching that status: Pending → To Pick
// goods, Picked → To Stock Take or To Stock In, Stock In → To Verify. Colours match the old status badges.
const STATUS = {
  pending: { no: 1, label: tk('Pending'), todo: null, pill: 'bg-blue-500 text-white' },
  picked: { no: 2, label: tk('Picked'), todo: tk('To Pick goods'), pill: 'bg-amber-400 text-gray-900' },
  stock_take: { no: 3, label: tk('Stock Take'), todo: tk('To Stock Take'), pill: 'bg-violet-500 text-white' },
  stock_in: { no: 4, label: tk('Stock In'), todo: tk('To Stock In'), pill: 'bg-green-500 text-white' },
  verified: { no: 5, label: tk('Verified'), todo: tk('To Verify'), pill: 'bg-emerald-600 text-white' },
}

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
const current = computed(() => STATUS[currentKey.value])
const next = computed(() => {
  const key = flow.value[flow.value.indexOf(currentKey.value) + 1]
  return key ? STATUS[key] : null
})
</script>
