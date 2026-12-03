<template>
  <!-- For the person filling the freezer: this SKU shares its slot, and which half of it is its own. -->
  <span v-if="placement" class="inline-flex items-center gap-0.5 whitespace-nowrap rounded-full bg-fuchsia-100 px-1.5 py-px text-[10px] font-bold leading-4 text-fuchsia-800 ring-1 ring-inset ring-fuchsia-200">
    <component :is="placement.split === UP_DOWN ? ArrowsUpDownIcon : ArrowsRightLeftIcon" class="h-3 w-3" aria-hidden="true" />
    {{ label }}
  </span>
</template>

<script setup>
import { computed } from 'vue'
import { ArrowsRightLeftIcon, ArrowsUpDownIcon } from '@heroicons/vue/20/solid'
import { t } from '@/i18n'
import { UP_DOWN, placementOf } from '@/utils/freezerSlots'

const props = defineProps({
  // The mapping's basket_layout_json.
  layout: { type: Array, default: () => [] },
  code: { type: [String, Number], required: true },
})
const placement = computed(() => placementOf(props.layout, props.code))
const label = computed(() => {
  switch (placement.value?.place) {
    case 'up': return t('Up, shares with :code', { code: placement.value.with })
    case 'down': return t('Down, shares with :code', { code: placement.value.with })
    case 'left': return t('Left, shares with :code', { code: placement.value.with })
    default: return t('Right, shares with :code', { code: placement.value.with })
  }
})
</script>
