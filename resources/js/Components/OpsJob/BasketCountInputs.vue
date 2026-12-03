<template>
  <!-- Phone: two labelled tiles, 44 px controls and 16 px text (no zoom on focus). -->
  <div v-if="compact" class="space-y-1.5">
    <div class="rounded-lg bg-white px-2.5 py-1.5 ring-1 ring-indigo-300">
      <div class="mb-1 flex items-baseline justify-between">
        <span class="text-[11px] font-semibold uppercase tracking-wide text-indigo-800">{{ $t('Stock-Take Qty') }}</span>
        <span class="text-[11px] text-gray-500">{{ $t('System :qty', { qty: line.qty }) }}</span>
      </div>
      <div class="flex items-center">
        <button type="button" :class="stepper" class="rounded-l-md border-r-0" :disabled="disabled" :aria-label="$t('One less')" @click.prevent="count.step(line, -1)">−</button>
        <input type="number" min="0" :max="MAX_QTY" step="1" inputmode="numeric" :aria-label="$t('Stock-Take Qty')"
          class="h-11 w-full min-w-0 border-2 border-indigo-400 px-1 text-center text-base font-semibold focus:border-indigo-600 focus:ring-indigo-600 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
          :disabled="disabled" :value="count.counted(line)" @input="count.onCountInput(line, $event.target.value)" />
        <button type="button" :class="stepper" class="rounded-r-md border-l-0" :disabled="disabled" :aria-label="$t('One more')" @click.prevent="count.step(line, 1)">+</button>
      </div>
      <div v-if="diffText" class="mt-1 text-right text-xs font-semibold" :class="diffClass">{{ $t('Count diff') }} {{ diffText }}</div>
    </div>
    <div class="flex items-center justify-between rounded-lg bg-white px-2.5 py-1.5 ring-1 ring-red-200">
      <span class="text-[11px] font-semibold uppercase tracking-wide text-red-700">{{ $t('Removed') }}</span>
      <select class="h-11 w-20 rounded-md pl-2 pr-6 text-center text-base font-semibold" :class="removedClass" :disabled="disabled" :aria-label="$t('Removed')"
        :value="count.removedOf(line)" @change="count.onRemovedChange(line, $event.target.value)">
        <option v-for="n in count.removedOptions(line)" :key="n" :value="n">{{ n }}</option>
      </select>
    </div>
    <div v-if="note" class="rounded bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800">{{ note }}</div>
  </div>

  <!-- Wider screens: the two table cells of the Stock In table. -->
  <template v-else>
    <td class="bg-indigo-50/60 px-2 py-4 text-center">
      <input type="number" min="0" :max="MAX_QTY" step="1" inputmode="numeric" :aria-label="$t('Stock-Take Qty')"
        class="w-20 rounded-md border-2 border-indigo-400 px-1 text-center font-semibold focus:border-indigo-600 focus:ring-indigo-600 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400"
        :disabled="disabled" :value="count.counted(line)" @input="count.onCountInput(line, $event.target.value)" />
      <div class="mt-1 text-[11px] text-gray-500">
        {{ $t('System :qty', { qty: line.qty }) }}<span v-if="diffText" class="ml-1 font-semibold" :class="diffClass">{{ diffText }}</span>
      </div>
      <div v-if="note" class="mx-auto mt-1 max-w-[10rem] rounded bg-amber-50 px-1 py-0.5 text-xs font-medium text-amber-800">{{ note }}</div>
    </td>
    <td class="bg-red-50/60 px-2 py-4 text-center">
      <select class="w-20 rounded-md pl-1.5 pr-5 text-center font-semibold" :class="removedClass" :disabled="disabled" :aria-label="$t('Removed')"
        :value="count.removedOf(line)" @change="count.onRemovedChange(line, $event.target.value)">
        <option v-for="n in count.removedOptions(line)" :key="n" :value="n">{{ n }}</option>
      </select>
    </td>
  </template>
</template>

<script setup>
import { computed } from 'vue'
import { MAX_QTY } from '@/composables/useStockTakeCount'

const props = defineProps({
  // The page's channel row (see useStockTakeCount).
  line: { type: Object, required: true },
  // The page's useStockTakeCount().
  count: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
})

const stepper = 'flex h-11 w-11 shrink-0 items-center justify-center border-2 border-indigo-400 bg-indigo-50 text-xl font-bold text-indigo-700 active:bg-indigo-100 disabled:border-gray-300 disabled:bg-gray-100 disabled:text-gray-400'
const diff = computed(() => props.count.countDiff(props.line))
const diffText = computed(() => diff.value ? (diff.value > 0 ? '+' + diff.value : String(diff.value)) : '')
const diffClass = computed(() => diff.value < 0 ? 'text-red-600' : 'text-emerald-700')
const note = computed(() => props.count.raisedNote(props.line))
const removedClass = computed(() => {
  if (props.disabled) return 'border-gray-300 bg-gray-100 text-gray-400'
  return props.count.removedOf(props.line) > 0 ? 'border-2 border-red-400 text-red-700' : 'border-gray-300 text-gray-900'
})
</script>
