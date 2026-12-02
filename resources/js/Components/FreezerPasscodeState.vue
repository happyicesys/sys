<template>
  <!-- Which technician-pad code one freezer holds (FreezerPasscodes::present). -->
  <span>
    <template v-if="freezer.state === 'current'">
      <span class="rounded bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-800">{{ $t('Current passcode') }}</span>
      <span class="ml-1 text-xs text-gray-600">{{ $t('received :time', { time: formatTime(freezer.held_since) }) }}</span>
    </template>
    <span v-else-if="freezer.state === 'older' && freezer.held_code" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium tabular-nums text-amber-800">{{ $t('Still on :code', { code: freezer.held_code }) }}</span>
    <span v-else-if="freezer.state === 'older'" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">{{ $t('A passcode set on another server') }}</span>
    <span v-else-if="freezer.state === 'app_too_old'" class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-700">{{ $t('Default passcode :code (needs app 64)', { code: freezer.held_code }) }}</span>
    <span v-else class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-700">{{ $t('Default passcode :code', { code: freezer.held_code }) }}</span>
  </span>
</template>

<script setup>
import moment from 'moment'

defineProps({ freezer: { type: Object, required: true } })

function formatTime(iso) {
  return iso ? moment(iso).format('YYMMDD h:mm a') : ''
}
</script>
