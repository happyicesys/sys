<template>
  <!--
    The 4-digit code of this operator's smart freezers' technician pad (Brian, 2026-12-02). App\Services\Freezer\
    FreezerPasscodes. Saves at once, away from the operator form. The table shows the code each freezer last confirmed,
    because one that was offline may hold neither the current nor the previous code.
  -->
  <div class="col-span-12 sm:col-span-6">
    <div class="relative pt-2 pb-1 md:pt-5 md:pb-3">
      <div class="absolute inset-0 flex items-center" aria-hidden="true">
        <div class="w-full border-t border-gray-300"></div>
      </div>
      <div class="relative flex justify-center">
        <span class="px-3 bg-white text-lg font-medium text-gray-900">{{ $t('Freezer Passcode') }}</span>
      </div>
    </div>

    <p class="mt-2 text-sm text-gray-700">
      {{ $t('The 4-digit code for this operator’s smart freezers (9 taps on the top right corner). A freezer keeps the last code it received, also after a restart or with no connection.') }}
    </p>

    <p v-if="loadError" class="mt-2 text-sm text-red-600">
      {{ $t('Could not load the passcode.') }}
      <button type="button" class="underline" @click="load">{{ $t('Try again') }}</button>
    </p>

    <template v-if="passcode">
      <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div class="rounded-md border border-gray-200 px-3 py-2">
          <dt class="text-sm text-gray-600">{{ $t('Current passcode') }}</dt>
          <dd class="text-2xl font-semibold tabular-nums tracking-widest text-gray-900">{{ passcode.current.code }}</dd>
          <dd class="text-xs text-gray-600">
            <template v-if="!passcode.current.is_default"><template v-if="passcode.current.set_by">{{ passcode.current.set_by }} · </template>{{ formatTime(passcode.current.set_at) }}</template>
            <template v-else>{{ $t('Default, until you set one') }}</template>
          </dd>
        </div>
        <div class="rounded-md border border-gray-200 px-3 py-2">
          <dt class="text-sm text-gray-600">{{ $t('Previous passcode') }}</dt>
          <dd class="text-2xl font-semibold tabular-nums tracking-widest text-gray-900">{{ passcode.previous?.code || '—' }}</dd>
          <dd class="text-xs text-gray-600" v-if="passcode.previous">
            <template v-if="passcode.previous.is_default">{{ $t('Default') }}</template>
            <template v-else><template v-if="passcode.previous.set_by">{{ passcode.previous.set_by }} · </template>{{ formatTime(passcode.previous.set_at) }}</template>
          </dd>
        </div>
      </dl>

      <div v-if="canEdit" class="mt-3 flex flex-wrap items-end gap-2">
        <div>
          <label :for="inputId" class="block text-sm font-medium text-gray-700">{{ $t('New passcode') }}</label>
          <!-- Enter saves the code, not the operator form around it. -->
          <input
            :id="inputId"
            v-model="newCode"
            type="text"
            inputmode="numeric"
            maxlength="4"
            autocomplete="off"
            class="mt-1 w-32 rounded-md border-gray-300 text-lg tabular-nums tracking-widest shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
            @input="newCode = newCode.replace(/[^0-9]/g, '')"
            @keydown.enter.prevent="save"
          />
        </div>
        <button
          type="button"
          class="rounded-md bg-green-600 px-3 py-2 text-sm font-medium text-white hover:bg-green-700 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="newCode.length !== 4 || saving"
          @click="save"
        >
          {{ saving ? $t('Saving…') : $t('Save passcode') }}
        </button>
      </div>
      <p v-if="error" class="mt-1 text-sm text-red-600" role="alert">{{ error }}</p>

      <div v-if="passcode.freezers.length" class="mt-4 overflow-x-auto shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
        <table class="min-w-full divide-y divide-gray-300">
          <thead class="bg-gray-50">
            <tr>
              <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Freezer') }}</th>
              <th scope="col" class="px-3 py-2 text-center text-sm font-semibold text-gray-900">{{ $t('App') }}</th>
              <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Passcode on freezer') }}</th>
              <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Last check') }}</th>
            </tr>
          </thead>
          <tbody class="bg-white divide-y divide-gray-200">
            <tr v-for="freezer in passcode.freezers" :key="freezer.id">
              <td class="px-3 py-2 text-sm">
                <MachineIdLink class="font-semibold tabular-nums" :code="freezer.code" />
                <span v-if="freezer.site" class="text-gray-600"> - {{ freezer.site }}</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-sm text-center tabular-nums">{{ freezer.apk_version_code || '—' }}</td>
              <td class="px-3 py-2 text-sm"><FreezerPasscodeState :freezer="freezer" /></td>
              <td class="whitespace-nowrap px-3 py-2 text-sm">{{ freezer.checked_at ? formatTime(freezer.checked_at) : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>

<script setup>
import FreezerPasscodeState from '@/Components/FreezerPasscodeState.vue'
import MachineIdLink from '@/Components/MachineIdLink.vue'
import axios from 'axios'
import moment from 'moment'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@/i18n'

const props = defineProps({
  operatorId: { type: [Number, String], required: true },
  canEdit: { type: Boolean, default: false },
})

const inputId = `freezer-passcode-${props.operatorId}`
const passcode = ref(null)
const loadError = ref(false)
const newCode = ref('')
const saving = ref(false)
const error = ref('')

function formatTime(iso) {
  return moment(iso).format('YYMMDD h:mm a')
}

async function load() {
  loadError.value = false
  try {
    const { data } = await axios.get(`/operators/${props.operatorId}/freezer-passcode`)
    passcode.value = data.freezerPasscode
  } catch (e) {
    loadError.value = true
  }
}

async function save() {
  if (!props.canEdit || newCode.value.length !== 4 || saving.value) return
  saving.value = true
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/freezer-passcode`, { code: newCode.value })
    passcode.value = data.freezerPasscode
    newCode.value = ''
    startPolling()
  } catch (e) {
    error.value = e?.response?.data?.errors?.code?.[0] || e?.response?.data?.message || t('Could not save. Please try again.')
  } finally {
    saving.value = false
  }
}

// An online freezer confirms within seconds of a save, so the list re-checks every 5 s for two minutes.
const POLL_EVERY_MS = 5000
const POLL_FOR_MS = 120000
let pollTimer = null
let pollUntil = 0
let unmounted = false

function startPolling() {
  pollUntil = Date.now() + POLL_FOR_MS
  if (!pollTimer) pollTimer = setTimeout(poll, POLL_EVERY_MS)
}

async function poll() {
  pollTimer = null
  try {
    const { data } = await axios.get(`/operators/${props.operatorId}/freezer-passcode`)
    passcode.value = data.freezerPasscode
  } catch (e) {
    // A missed check is retried on the next tick.
  }
  const waiting = (passcode.value?.freezers || []).some((f) => f.state === 'older' || (f.state === 'default' && !passcode.value.current.is_default))
  if (!unmounted && waiting && Date.now() < pollUntil) pollTimer = setTimeout(poll, POLL_EVERY_MS)
}

onMounted(load)
onBeforeUnmount(() => {
  unmounted = true
  if (pollTimer) clearTimeout(pollTimer)
})
</script>
