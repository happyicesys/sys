<template>
  <!-- The badge of a shared slot in the planogram editor: pick up-down or left-right, or give each SKU its own slot. -->
  <div class="flex flex-wrap items-center justify-between gap-1">
    <div class="inline-flex overflow-hidden rounded-full bg-white ring-1 ring-inset ring-fuchsia-300" role="radiogroup" :aria-label="$t('How the two SKUs share this division')">
      <button v-for="o in OPTIONS" :key="o.split" type="button" role="radio" :aria-checked="split === o.split" :disabled="disabled" :title="o.title()"
        class="inline-flex h-7 items-center gap-1 px-2 text-[11px] font-semibold transition disabled:cursor-wait"
        :class="split === o.split ? 'bg-fuchsia-600 text-white' : 'text-fuchsia-700 hover:bg-fuchsia-50'"
        @mousedown.stop @click.prevent="split !== o.split && $emit('change', o.split)">
        <component :is="o.icon" class="h-3.5 w-3.5" aria-hidden="true" />{{ o.label() }}
      </button>
    </div>
    <span :title="canSplit ? $t('Give each SKU its own division') : $t('No room for one more division here: up to :max, or up to :shared when any division holds two SKUs.', { max: MAX_SLOTS, shared: MAX_SLOTS_WHEN_SHARED })">
    <button type="button" :disabled="disabled || !canSplit" :aria-label="$t('Give each SKU its own division')"
      class="grid h-7 w-7 place-items-center rounded-full text-fuchsia-500 hover:bg-fuchsia-100 hover:text-fuchsia-800 disabled:cursor-not-allowed disabled:opacity-30"
      @mousedown.stop @click.prevent="$emit('ungroup')">
      <ScissorsIcon class="h-4 w-4" />
    </button>
    </span>
  </div>
</template>

<script setup>
import { ArrowsRightLeftIcon, ArrowsUpDownIcon, ScissorsIcon } from '@heroicons/vue/20/solid'
import { t } from '@/i18n'
import { LEFT_RIGHT, MAX_SLOTS, MAX_SLOTS_WHEN_SHARED, UP_DOWN } from '@/utils/freezerSlots'

defineProps({
  split: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  // False when two slots instead of this one would break the basket's division rule.
  canSplit: { type: Boolean, default: true },
})
defineEmits(['change', 'ungroup'])

const OPTIONS = [
  { split: UP_DOWN, icon: ArrowsUpDownIcon, label: () => t('Up / Down'), title: () => t('One behind the other: the first SKU at the far side, the second nearer the customer') },
  { split: LEFT_RIGHT, icon: ArrowsRightLeftIcon, label: () => t('Left / Right'), title: () => t('Side by side: the first SKU on the left, the second on the right') },
]
</script>
