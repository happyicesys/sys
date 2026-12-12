<template>
  <!--
    Cash Back on / off for this operator (Brian, 2026-12-12: "control based on operator"). Saves at once, away from the
    operator form. Off = its machines neither give nor accept Cash Back codes. The amounts live on Machine Management →
    Cash Back (its own row, else HIPL's for an HIPL-group operator).
  -->
  <div id="cash-back" class="col-span-12 sm:col-span-6">
    <div class="relative pt-2 pb-1 md:pt-5 md:pb-3">
      <div class="absolute inset-0 flex items-center" aria-hidden="true">
        <div class="w-full border-t border-gray-300"></div>
      </div>
      <div class="relative flex justify-center">
        <span class="px-3 bg-white text-lg font-medium text-gray-900">{{ $t('Cash Back') }}</span>
      </div>
    </div>

    <div class="mt-2 flex flex-wrap items-center gap-3">
      <button type="button" role="switch" :aria-checked="state.enabled" :disabled="!canEdit || saving"
        class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full border-2 border-transparent transition-colors focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
        :class="state.enabled ? 'bg-green-600' : 'bg-gray-300'" @click="toggle">
        <span class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition"
          :class="state.enabled ? 'translate-x-5' : 'translate-x-0'"></span>
      </button>
      <span class="text-sm font-semibold" :class="state.enabled ? 'text-green-700' : 'text-gray-600'">
        {{ state.enabled ? $t('On') : $t('Off') }}
      </span>
      <span class="text-sm text-gray-700">
        {{ state.enabled
          ? $t(':ready of :total machines give and accept Cash Back codes.', { ready: state.ready, total: state.machines })
          : $t('This operator’s machines neither give nor accept Cash Back codes.') }}
      </span>
    </div>
    <p v-if="state.enabled && !state.has_settings" class="mt-1 text-sm text-amber-700">
      {{ $t('No Cash Back settings cover this operator yet, so nothing runs until they are made on Machine Management → Cash Back.') }}
    </p>
    <p class="mt-1 text-xs text-gray-500">
      {{ $t('A machine runs it only with app 331 or later on a big touch-screen board. The amounts are set on Machine Management → Cash Back.') }}
    </p>
    <p v-if="error" class="mt-1 text-sm text-red-600" role="alert">{{ error }}</p>
  </div>
</template>

<script setup>
import axios from 'axios'
import { reactive, ref } from 'vue'
import { t } from '@/i18n'

const props = defineProps({
  operatorId: { type: [Number, String], required: true },
  cashBack: { type: Object, required: true },
  canEdit: { type: Boolean, default: false },
})

const state = reactive({ ...props.cashBack })
const saving = ref(false)
const error = ref('')

async function toggle() {
  if (!props.canEdit || saving.value) return
  saving.value = true
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/cash-back`, { enabled: !state.enabled })
    Object.assign(state, data.cashBack)
  } catch (e) {
    error.value = e?.response?.data?.message || t('Could not save. Try again.')
  } finally {
    saving.value = false
  }
}
</script>
