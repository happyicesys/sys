<template>
  <!-- A slot with one SKU: share it with a new division, or with the slot on its right. -->
  <Menu as="div" class="relative" v-slot="{ open }" :title="blocked ? $t('Only a basket of up to :max divisions can share a division. Remove a division first.', { max: MAX_SLOTS_WHEN_SHARED }) : null">
    <MenuButton type="button" :disabled="disabled || blocked" @mousedown.stop
      class="inline-flex h-7 w-full items-center justify-center gap-1 rounded-lg border border-dashed px-2 text-[11px] font-medium transition disabled:cursor-not-allowed disabled:opacity-40"
      :class="open ? 'border-fuchsia-400 bg-fuchsia-50 text-fuchsia-800' : 'border-slate-300 text-slate-500 hover:border-fuchsia-300 hover:text-fuchsia-700'">
      <Squares2X2Icon class="h-3.5 w-3.5" />{{ $t('Share division') }}
    </MenuButton>
    <MenuItems class="absolute bottom-full left-1/2 z-20 mb-1 w-60 -translate-x-1/2 rounded-xl bg-white p-1.5 text-left shadow-lg ring-1 ring-black/10 focus:outline-none">
      <div class="px-2 pb-1 pt-0.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $t('Add a second SKU to division :code', { code }) }}</div>
      <MenuItem v-for="o in OPTIONS" :key="'add-' + o.split" v-slot="{ active }" :disabled="!canAdd">
        <button type="button" :class="item(active, !canAdd)" @click.prevent="canAdd && $emit('add', o.split)">
          <component :is="o.icon" class="h-4 w-4 flex-none text-fuchsia-600" />{{ o.add() }}
        </button>
      </MenuItem>
      <template v-if="nextCode">
        <div class="mt-1 border-t border-slate-100 px-2 pb-1 pt-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $t('Put :a and :b in one division', { a: code, b: nextCode }) }}</div>
        <MenuItem v-for="o in OPTIONS" :key="'join-' + o.split" v-slot="{ active }">
          <button type="button" :class="item(active)" @click.prevent="$emit('join', o.split)">
            <component :is="o.icon" class="h-4 w-4 flex-none text-fuchsia-600" />{{ o.join() }}
          </button>
        </MenuItem>
      </template>
    </MenuItems>
  </Menu>
</template>

<script setup>
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue'
import { ArrowsRightLeftIcon, ArrowsUpDownIcon, Squares2X2Icon } from '@heroicons/vue/20/solid'
import { t } from '@/i18n'
import { LEFT_RIGHT, MAX_SLOTS_WHEN_SHARED, UP_DOWN } from '@/utils/freezerSlots'

defineProps({
  code: { type: String, required: true },
  // The single slot on its right, or null.
  nextCode: { type: String, default: null },
  // False when the basket already has its most divisions.
  canAdd: { type: Boolean, default: true },
  // True when the basket may not share any slot (four or five divisions, Brian 2026-12-07).
  blocked: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
})
defineEmits(['add', 'join'])

const OPTIONS = [
  { split: UP_DOWN, icon: ArrowsUpDownIcon, add: () => t('Up / Down (one behind the other)'), join: () => t('Up / Down') },
  { split: LEFT_RIGHT, icon: ArrowsRightLeftIcon, add: () => t('Left / Right (side by side)'), join: () => t('Left / Right') },
]
function item(active, off = false) {
  return ['flex min-h-[36px] w-full items-center gap-2 rounded-lg px-2 text-xs font-medium', off ? 'cursor-not-allowed text-slate-300' : (active ? 'bg-fuchsia-50 text-fuchsia-900' : 'text-slate-700')]
}
</script>
