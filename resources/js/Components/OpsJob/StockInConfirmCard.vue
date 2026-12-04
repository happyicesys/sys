<template>
  <!--
    The last step of a Smart Freezer Stock In (Brian, 2026-12-03): pressing Stock In opens this card with the Freezer
    Inventory Count each SKU ends at, the AFTER photo, and the final confirm, which waits for the photo. Nothing is saved
    before that confirm; the server refuses a Stock In without the photo too.
  -->
  <Modal :open="open" @modalClose="close">
    <template #header>
      <span class="font-semibold text-black">{{ $t('Confirm Stock In') }}</span>
    </template>
    <template #default>
      <div class="text-left text-sm text-gray-800">
        <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
          <div v-for="tile in tiles" :key="tile.label" class="rounded-lg bg-slate-50 px-3 py-2 ring-1 ring-inset ring-slate-200">
            <dt class="text-xs text-slate-500">{{ tile.label }}</dt>
            <dd class="text-xl font-bold tabular-nums" :class="tile.class">{{ tile.value }}</dd>
          </div>
        </dl>

        <!-- Only SKUs whose count moves; the rest is one line. -->
        <div class="mt-3 max-h-[40vh] overflow-y-auto rounded-lg ring-1 ring-inset ring-slate-200">
          <table class="min-w-full divide-y divide-slate-200 text-xs sm:text-sm">
            <thead class="sticky top-0 bg-slate-50 text-[11px] font-semibold text-slate-600 sm:text-xs">
              <tr>
                <th class="px-2 py-2 text-left">{{ $t('Product') }}</th>
                <th class="px-1 py-2 text-center">{{ $t('System') }}</th>
                <th v-if="hasCount" class="px-1 py-2 text-center">{{ $t('Count diff') }}</th>
                <th v-if="hasCount" class="px-1 py-2 text-center">{{ $t('Removed') }}</th>
                <th class="px-1 py-2 text-center">{{ $t('Stock In') }}</th>
                <th class="px-2 py-2 text-center">{{ $t('Freezer Inventory Count') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="row in movedRows" :key="row.id" :class="row.rowClass">
                <td class="px-2 py-1.5">
                  <div class="flex items-center gap-2">
                    <span class="w-7 shrink-0 text-center text-sm font-bold text-slate-700">#{{ row.code }}</span>
                    <img v-if="row.photo" :src="row.photo" alt="" class="h-10 w-10 shrink-0 rounded border border-slate-200 bg-white object-contain p-0.5" />
                    <span v-else class="h-10 w-10 shrink-0 rounded border border-dashed border-slate-200"></span>
                    <span class="text-xs leading-4 text-slate-800 sm:text-sm">{{ row.name }}</span>
                  </div>
                </td>
                <td class="px-1 py-1.5 text-center tabular-nums">{{ row.system }}</td>
                <td v-if="hasCount" class="px-1 py-1.5 text-center font-semibold tabular-nums" :class="signClass(row.diff)">{{ row.counted ? signed(row.diff) : '—' }}</td>
                <td v-if="hasCount" class="px-1 py-1.5 text-center font-semibold tabular-nums" :class="row.removed ? 'text-red-600' : ''">{{ row.counted ? row.removed : '—' }}</td>
                <td class="px-1 py-1.5 text-center font-semibold tabular-nums" :class="signClass(row.refill)">{{ signed(row.refill) }}</td>
                <td class="px-2 py-1.5 text-center text-base font-bold tabular-nums">{{ row.after }}</td>
              </tr>
              <tr v-if="!movedRows.length">
                <td :colspan="hasCount ? 6 : 4" class="px-2 py-3 text-center text-slate-500">{{ $t('Nothing changes on this visit.') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="unchanged" class="mt-1 text-xs text-slate-500">{{ $tc(':count other SKU stays the same.|:count other SKUs stay the same.', unchanged) }}</p>

        <div class="mt-4 rounded-lg border p-3" :class="photos.length ? 'border-green-200 bg-green-50' : 'border-red-300 bg-red-50'">
          <div class="text-sm font-semibold text-gray-900">{{ $t('After restock photo') }} <span class="text-xs font-normal text-gray-600">补货后照片</span></div>
          <div class="mb-2 text-xs" :class="photos.length ? 'text-green-800' : 'text-red-700'">
            {{ photos.length ? $t('Photo added.') : $t('Take one photo of the restocked freezer, door open, every basket in view.') }}
          </div>
          <slot name="photo" />
        </div>

        <div class="mt-4 flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
          <span v-if="!photos.length" class="text-xs font-semibold text-red-600 sm:mr-auto">{{ $t('Add the after restock photo first.') }}</span>
          <Button type="button" class="min-h-[44px] w-full justify-center bg-gray-200 text-gray-800 hover:bg-gray-300 sm:w-fit" :disabled="submitting" @click.prevent="close">{{ $t('Back to counting') }}</Button>
          <Button type="button" class="min-h-[44px] w-full justify-center px-5 text-base text-white sm:w-fit"
            :class="!photos.length || submitting ? 'cursor-not-allowed bg-gray-400' : 'bg-green-600 hover:bg-green-700'"
            :disabled="!photos.length || submitting" @click.prevent="$emit('confirm')">
            {{ submitting ? $t('Saving…') : $t('Confirm Stock In') }}
          </Button>
        </div>
      </div>
    </template>
  </Modal>
</template>

<script setup>
import { computed } from 'vue'
import Button from '@/Components/Button.vue'
import Modal from '@/Components/Modal.vue'
import { t } from '@/i18n'

const props = defineProps({
  open: { type: Boolean, default: false },
  // [{ id, code, name, photo, system, counted (bool), diff, removed, refill, after, rowClass }] in page order.
  rows: { type: Array, default: () => [] },
  // The item's AFTER restock photos.
  photos: { type: Array, default: () => [] },
  submitting: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'confirm'])

const hasCount = computed(() => props.rows.some(r => r.counted))
const movedRows = computed(() => props.rows.filter(r => r.counted || r.refill !== 0))
const unchanged = computed(() => props.rows.length - movedRows.value.length)
const sum = key => props.rows.reduce((total, r) => total + (Number(r[key]) || 0), 0)
const tiles = computed(() => {
  const refill = sum('refill')
  const diff = sum('diff')
  const removed = sum('removed')
  return [
    { label: t('Stock In'), value: signed(refill), class: signClass(refill) },
    ...(hasCount.value ? [
      { label: t('Count diff'), value: signed(diff), class: signClass(diff) },
      { label: t('Removed (expired / defect)'), value: removed, class: removed ? 'text-red-600' : 'text-gray-900' },
    ] : []),
    { label: t('Freezer Inventory Count'), value: sum('after'), class: 'text-gray-900' },
  ]
})

function signed(n) { const v = Number(n) || 0; return v > 0 ? '+' + v : String(v) }
function signClass(n) { const v = Number(n) || 0; return v === 0 ? 'text-gray-900' : (v < 0 ? 'text-red-600' : 'text-emerald-700') }
// A tap outside must not lose the card while the save runs.
function close() { if (!props.submitting) emit('close') }
</script>
