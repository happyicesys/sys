<template>
  <!-- How two SKUs share one physical slot of a freezer basket (Brian + Daniel, 2026-12-03): for the person filling it. -->
  <span class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-fuchsia-100 px-2 py-0.5 text-[11px] font-semibold leading-4 text-fuchsia-800 ring-1 ring-inset ring-fuchsia-200">
    <component :is="split === UP_DOWN ? ArrowsUpDownIcon : ArrowsRightLeftIcon" class="h-3.5 w-3.5" aria-hidden="true" />
    {{ split === UP_DOWN ? $t('Up / Down') : $t('Left / Right') }}
  </span>
</template>

<script setup>
import { ArrowsRightLeftIcon, ArrowsUpDownIcon } from '@heroicons/vue/20/solid'
import { UP_DOWN } from '@/utils/freezerSlots'

defineProps({ split: { type: String, required: true } })
</script>
