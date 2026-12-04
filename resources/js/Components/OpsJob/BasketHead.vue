<template>
  <!--
    The head of one basket's box on a Smart Freezer job item (Brian + Daniel, 2026-12-03): "10 series", and the ONE tick
    for the whole basket — stock-take and remove expired / defect together, because the basket is tipped out. Pending: the
    office's checkbox. Picked: what the driver does with it, or the button to add a basket on site. After Stock In: Counted.
  -->
  <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-left" :class="colours.text">
    <span class="inline-flex items-center gap-2">
      <span class="inline-flex h-6 min-w-6 items-center justify-center rounded-md px-1.5 text-xs font-bold text-white" :class="colours.chip">{{ basket }}</span>
      <span class="text-sm font-bold">{{ $t(':series series', { series: basket * 10 }) }}</span>
      <span class="text-xs font-normal opacity-90">{{ $tc(':count SKU|:count SKUs', skus) }}</span>
      <span v-if="ticked && bySystem" class="whitespace-nowrap rounded-full bg-amber-300 px-2 py-0.5 text-[11px] font-bold text-amber-950">{{ $t('Selected by system') }}</span>
    </span>

    <template v-if="stage === 'pending'">
      <label class="inline-flex min-h-[44px] items-center gap-2 md:min-h-0" :class="editable ? 'cursor-pointer' : 'cursor-default'">
        <input type="checkbox" class="h-5 w-5 rounded disabled:opacity-60" :class="colours.box"
          :checked="ticked" :disabled="!editable || busy" @change="$emit('toggle', $event.target.checked)" />
        <span class="text-sm font-semibold">{{ $t('Stock-take & remove expired/defect') }}</span>
      </label>
    </template>

    <template v-else-if="stage === 'picked'">
      <template v-if="ticked">
        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold text-white" :class="colours.chip">{{ $t('Stock-take & remove expired/defect') }}</span>
        <span class="text-xs">{{ $t('Tip the basket out, count it, put new stock in first.') }}</span>
        <span v-if="onSite" class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="colours.pill">
          {{ $t('Added on site') }}
          <button type="button" class="font-bold underline" :disabled="busy" @click.prevent="$emit('toggle', false)">{{ $t('Take off') }}</button>
        </span>
      </template>
      <button v-else-if="editable" type="button" :disabled="busy"
        class="ml-auto inline-flex min-h-[44px] items-center rounded-md bg-white px-3 text-xs font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 md:min-h-[32px]"
        @click.prevent="$emit('toggle', true)">
        + {{ $t('Count this basket') }}
      </button>
    </template>

    <span v-else-if="ticked" class="rounded-full px-2.5 py-0.5 text-xs font-semibold text-white" :class="colours.chip">
      ✓ {{ $t('Counted') }}<template v-if="onSite"> · {{ $t('Added on site') }}</template>
    </span>

    <span v-if="stage !== 'plain'" class="whitespace-nowrap rounded px-1.5 text-[11px] leading-5 tabular-nums"
      :class="last ? last.class : 'bg-gray-100 text-gray-500'">
      {{ $t('Last stock-take') }}: {{ last ? last.text : $t('Never') }}
    </span>
  </div>
</template>

<script setup>
defineProps({
  basket: { type: Number, required: true },
  skus: { type: Number, default: 0 },
  // 'pending' (office ticks) | 'picked' (the driver) | 'done' (after Stock In) | 'plain' (an item with a Stock Action)
  stage: { type: String, required: true },
  ticked: { type: Boolean, default: false },
  // The system ticked it when the job was made (the due row).
  bySystem: { type: Boolean, default: false },
  onSite: { type: Boolean, default: false },
  editable: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  // { text, class }: when the whole basket was last counted; null = never.
  last: { type: Object, default: null },
  colours: { type: Object, required: true },
})
defineEmits(['toggle'])
</script>
