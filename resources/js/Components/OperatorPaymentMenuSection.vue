<template>
  <!--
    Which payment options this operator's machines show on their QR menu (Brian, 2026-10-29). Built by
    App\Services\Payment\OperatorPaymentMenu; a switch saves at once. A normal option shows unless switched
    off, an opt-in one (Ace & Apex) only where switched on — so an operator nobody touched keeps the normal menu.
  -->
  <div class="col-span-12 sm:col-span-6">
    <div class="relative pt-2 pb-1 md:pt-5 md:pb-3">
      <div class="absolute inset-0 flex items-center" aria-hidden="true">
        <div class="w-full border-t border-gray-300"></div>
      </div>
      <div class="relative flex justify-center">
        <span class="px-3 bg-white text-lg font-medium text-gray-900">{{ $t('Machine Payment Menu') }}</span>
      </div>
    </div>

    <p class="mt-2 text-sm text-gray-700">
      {{ $t('The QR payment options this operator’s machines show. Machines on app 321 or later update within a minute of a change; older apps update at their next restart.') }}
    </p>
    <div class="text-sm text-red-600" v-if="error">{{ error }}</div>

    <p v-if="!menus.length" class="mt-3 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-600">
      {{ $t('Add a QR payment gateway above to choose its payment options.') }}
    </p>

    <!-- Brian, 2026-12-15: an operator whose machines take no QR at all (Enterprise Singapore: HID cards only). -->
    <div v-if="menus.length" class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-md border px-3 py-2"
      :class="qrOff ? 'border-red-200 bg-red-50' : 'border-gray-200 bg-white'">
      <span class="text-sm font-semibold text-gray-900">{{ $t('QR payment on machines') }}</span>
      <div class="inline-flex rounded-md shadow-sm" role="group">
        <button
          type="button"
          class="px-3 py-1.5 text-xs font-medium border rounded-l-md"
          :class="!qrOff ? 'bg-green-600 border-green-600 text-white' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'"
          :disabled="!canEdit || qrBusy || !qrOff"
          @click="setQrOff(false)"
        >
          {{ $t('On') }}
        </button>
        <button
          type="button"
          class="px-3 py-1.5 text-xs font-medium border-t border-b border-r rounded-r-md"
          :class="qrOff ? 'bg-red-600 border-red-600 text-white' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'"
          :disabled="!canEdit || qrBusy || qrOff"
          @click="setQrOff(true)"
        >
          {{ $t('Off') }}
        </button>
      </div>
      <span v-if="qrOff" class="text-sm text-red-800">
        {{ $t('Machines show no QR option: customers pay by card, cash or HID card only. Machines on app 323 or later stop showing QR within a minute.') }}
      </span>
    </div>

    <!-- Brian, 2026-12-15: HID card and items per purchase from ConnectVend. App 334+ follows it; older apps keep the
         machine's own Setting page tick-boxes, so "Machine decides" is the default and never changes a machine. -->
    <div class="mt-3 rounded-md border border-gray-200 bg-white px-3 py-2">
      <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
        <label class="flex items-center gap-2 text-sm">
          <span class="font-semibold text-gray-900">{{ $t('HID card payment') }}</span>
          <select v-model="controls.hid" class="rounded-md border-gray-300 py-1 text-sm" :disabled="!canEdit || controlsBusy" @change="saveControls">
            <option :value="null">{{ $t('Machine decides') }}</option>
            <option value="on">{{ $t('On') }}</option>
            <option value="off">{{ $t('Off') }}</option>
          </select>
        </label>
        <label class="flex items-center gap-2 text-sm">
          <span class="font-semibold text-gray-900">{{ $t('Items per purchase') }}</span>
          <select v-model="controls.cart_limit" class="rounded-md border-gray-300 py-1 text-sm" :disabled="!canEdit || controlsBusy" @change="saveControls">
            <option :value="null">{{ $t('Machine decides') }}</option>
            <option :value="0">{{ $t('No limit') }}</option>
            <option v-for="n in 10" :key="n" :value="n">{{ $t('At most :count', { count: n }) }}</option>
          </select>
        </label>
      </div>
      <p class="mt-1 text-xs text-gray-600">
        {{ $t('Machines on app :version or later follow these. Older machines keep their own Setting page tick-boxes, which still work there.', { version: machineControlsMinApk }) }}
      </p>
    </div>

    <div v-for="menu in menus" :key="menu.gateway_id" class="mt-3" :class="qrOff ? 'opacity-50' : ''">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
        <span class="font-semibold text-gray-900">{{ menu.gateway }}<template v-if="menu.country"> · {{ menu.country }}</template></span>
        <span class="text-gray-700">{{ $t('Machines show :count option(s)', { count: qrOff ? 0 : menu.shown_count }) }}</span>
      </div>
      <p v-if="menu.falls_back && !qrOff" class="mt-1 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
        {{ $t('Every option is switched off, so the machines show the normal menu.') }}
      </p>

      <div class="mt-2 overflow-x-auto">
        <div class="inline-block min-w-full align-middle">
          <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
            <table class="min-w-full divide-y divide-gray-300">
              <thead class="bg-gray-50">
                <tr>
                  <th scope="col" class="w-12 px-3 py-3 text-center text-sm font-semibold text-gray-900">#</th>
                  <th scope="col" class="px-3 py-3 text-left text-sm font-semibold text-gray-900">{{ $t('Payment Option') }}</th>
                  <th scope="col" class="px-3 py-3 text-center text-sm font-semibold text-gray-900">{{ $t('Code') }}</th>
                  <th scope="col" class="px-3 py-3 text-left text-sm font-semibold text-gray-900">{{ $t('Default') }}</th>
                  <th scope="col" class="px-3 py-3 text-left text-sm font-semibold text-gray-900">{{ $t('Last Changed') }}</th>
                  <th scope="col" class="w-48 px-3 py-3 text-center text-sm font-semibold text-gray-900">{{ $t('On Machines') }}</th>
                </tr>
              </thead>
              <tbody class="bg-white divide-y divide-gray-200">
                <tr v-for="(method, index) in menu.methods" :key="method.id" :class="method.on_menu ? '' : 'bg-gray-50 text-gray-400'">
                  <td class="whitespace-nowrap px-3 py-3 text-sm text-center">{{ index + 1 }}</td>
                  <td class="px-3 py-3 text-sm">
                    <div class="flex items-center gap-3">
                      <img v-if="method.image_url" :src="method.image_url" alt="" class="h-10 w-10 flex-none rounded object-contain bg-white" />
                      <div>
                        <div class="font-semibold" :class="method.on_menu ? 'text-gray-900' : ''">{{ method.name }}</div>
                        <span v-if="method.is_gateway_default" class="rounded bg-blue-100 px-1.5 py-0.5 text-xs font-medium text-blue-700">{{ $t('Default option') }}</span>
                      </div>
                    </div>
                  </td>
                  <td class="whitespace-nowrap px-3 py-3 text-sm text-center tabular-nums">{{ method.code }}</td>
                  <td class="px-3 py-3 text-sm">
                    {{ method.shown_by_default ? $t('Shown to every operator') : $t('Hidden unless switched on') }}
                  </td>
                  <td class="px-3 py-3 text-sm">
                    <template v-if="method.changed_at"><template v-if="method.changed_by">{{ method.changed_by }} · </template>{{ formatTime(method.changed_at) }}</template>
                    <template v-else>—</template>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm text-center">
                    <div class="inline-flex rounded-md shadow-sm" role="group">
                      <button
                        type="button"
                        class="px-3 py-1.5 text-xs font-medium border rounded-l-md"
                        :class="method.is_shown ? 'bg-green-600 border-green-600 text-white' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'"
                        :disabled="!canEdit || qrOff || busyId === method.id || method.is_shown"
                        @click="setShown(method, true)"
                      >
                        {{ $t('Show') }}
                      </button>
                      <button
                        type="button"
                        class="px-3 py-1.5 text-xs font-medium border-t border-b border-r rounded-r-md"
                        :class="!method.is_shown ? 'bg-red-600 border-red-600 text-white' : 'bg-white border-gray-300 text-gray-700 hover:bg-gray-50'"
                        :disabled="!canEdit || qrOff || busyId === method.id || !method.is_shown"
                        @click="setShown(method, false)"
                      >
                        {{ $t('No Show') }}
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Brian, 2026-10-30: each machine's own fetch is the proof it holds the menu (OperatorPaymentMenu::machinesFor). -->
    <div v-if="machines.length" class="mt-5">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
        <span class="font-semibold text-gray-900">{{ $t('Machines') }}</span>
        <span class="text-green-700">{{ $t(':count up to date', { count: counts.current }) }}</span>
        <span v-if="counts.stale" class="text-amber-700">{{ $t(':count waiting', { count: counts.stale }) }}</span>
        <span v-if="counts.unknown" class="text-gray-500">{{ $t(':count not checked yet', { count: counts.unknown }) }}</span>
        <span v-if="polling" class="text-gray-500">{{ $t('Checking…') }}</span>
        <button
          v-if="canEdit"
          type="button"
          class="ml-auto rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
          :disabled="pushing"
          @click="pushAgain"
        >
          {{ $t('Send to machines again') }}
        </button>
      </div>

      <div class="mt-2 max-h-96 overflow-auto shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
        <div class="inline-block min-w-full align-middle">
          <div>
            <table class="min-w-full divide-y divide-gray-300">
              <thead class="sticky top-0 bg-gray-50">
                <tr>
                  <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Machine') }}</th>
                  <th scope="col" class="px-3 py-2 text-center text-sm font-semibold text-gray-900">{{ $t('App') }}</th>
                  <th scope="col" class="px-3 py-2 text-center text-sm font-semibold text-gray-900">{{ $t('HID') }}</th>
                  <th scope="col" class="px-3 py-2 text-center text-sm font-semibold text-gray-900">{{ $t('Items per purchase') }}</th>
                  <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Menu on machine') }}</th>
                  <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Last fetched') }}</th>
                  <th scope="col" class="px-3 py-2 text-left text-sm font-semibold text-gray-900">{{ $t('Last sent') }}</th>
                </tr>
              </thead>
              <tbody class="bg-white divide-y divide-gray-200">
                <tr v-for="machine in machines" :key="machine.id">
                  <td class="px-3 py-2 text-sm">
                    <span class="font-semibold tabular-nums">{{ machine.code }}</span>
                    <span v-if="machine.site" class="text-gray-600"> - {{ machine.site }}</span>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm text-center tabular-nums">{{ machine.apk_version || '—' }}</td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm text-center">
                    <span v-if="machine.hid === true" class="rounded bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-800">{{ $t('On') }}</span>
                    <span v-else-if="machine.hid === false" class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600">{{ $t('Off') }}</span>
                    <span v-else class="text-gray-400">—</span>
                    <div v-if="noWayToPay(machine)" class="mt-1 text-xs font-medium text-red-700">{{ $t('No way to pay on the screen') }}</div>
                    <div v-else-if="pendingHid(machine)" class="mt-1 text-xs text-amber-700">{{ $t('Set on the machine (app below :version)', { version: machineControlsMinApk }) }}</div>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm text-center">
                    <span v-if="machine.cart_limit === 0">{{ $t('No limit') }}</span>
                    <span v-else-if="machine.cart_limit">{{ machine.cart_limit }}</span>
                    <span v-else class="text-gray-400" :title="$t('Reported from app :version', { version: machineControlsMinApk })">—</span>
                    <div v-if="controls.cart_limit !== null && !machine.controls_apply" class="mt-1 text-xs text-amber-700">{{ $t('Set on the machine (app below :version)', { version: machineControlsMinApk }) }}</div>
                  </td>
                  <td class="px-3 py-2 text-sm">
                    <span v-if="machine.state === 'current'" class="rounded bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-800">{{ $t('Up to date') }}</span>
                    <template v-else>
                      <span v-if="machine.state === 'stale'" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">{{ $t('Waiting') }}</span>
                      <span v-else class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600">{{ $t('Not checked yet') }}</span>
                      <span class="ml-1 text-xs text-gray-500">
                        {{ machine.instant ? $t('updates when it is online') : $t('updates at its next restart (app below 321)') }}
                      </span>
                    </template>
                  </td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm">{{ machine.fetched_at ? formatTime(machine.fetched_at) : '—' }}</td>
                  <td class="whitespace-nowrap px-3 py-2 text-sm">{{ machine.pushed_at ? formatTime(machine.pushed_at) : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import axios from 'axios'
import moment from 'moment'
import { t } from '@/i18n'

const props = defineProps({
  operatorId: { type: [Number, String], required: true },
  paymentMenus: { type: Array, default: () => [] },
  paymentMenuMachines: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: false },
  machineQrOff: { type: Boolean, default: false },
  machineControls: { type: Object, default: () => ({ hid: null, cart_limit: null }) },
  machineControlsMinApk: { type: Number, default: 334 },
})

const controls = ref({ hid: props.machineControls?.hid ?? null, cart_limit: props.machineControls?.cart_limit ?? null })
watch(() => props.machineControls, (value) => {
  controls.value = { hid: value?.hid ?? null, cart_limit: value?.cart_limit ?? null }
})
const controlsBusy = ref(false)

/** What the machine will really offer for HID: ConnectVend's choice on app 334+, else its own tick-box. */
function effectiveHid(machine) {
  if (machine.controls_apply && controls.value.hid !== null) return controls.value.hid === 'on'
  return machine.hid
}

function pendingHid(machine) {
  return controls.value.hid !== null && !machine.controls_apply && machine.hid !== (controls.value.hid === 'on')
}

/** QR off, and the machine offers neither HID, card nor cash on its screen: a customer could not pay there. */
function noWayToPay(machine) {
  return qrOff.value && effectiveHid(machine) === false && machine.card === false && machine.cash === false
}

async function saveControls() {
  if (!props.canEdit) return
  controlsBusy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/payment-menu/controls`, controls.value)
    controls.value = { hid: data.machineControls?.hid ?? null, cart_limit: data.machineControls?.cart_limit ?? null }
    machines.value = data.paymentMenuMachines || machines.value
  } catch (e) {
    error.value = e?.response?.data?.message || t('Could not save. Please try again.')
  } finally {
    controlsBusy.value = false
  }
}

const qrOff = ref(props.machineQrOff)
watch(() => props.machineQrOff, (value) => { qrOff.value = !!value })

const menus = ref([...props.paymentMenus])
watch(() => props.paymentMenus, (value) => { menus.value = [...(value || [])] })

const machines = ref([...props.paymentMenuMachines])
watch(() => props.paymentMenuMachines, (value) => { machines.value = [...(value || [])] })

const counts = computed(() => ({
  current: machines.value.filter((m) => m.state === 'current').length,
  stale: machines.value.filter((m) => m.state === 'stale').length,
  unknown: machines.value.filter((m) => m.state === 'unknown').length,
}))

// After a save the push goes out ~10 s later and each machine fetches within seconds of it, so the list re-checks
// every 5 s for two minutes, or until no machine that can update at once is still waiting.
const POLL_EVERY_MS = 5000
const POLL_FOR_MS = 120000
const polling = ref(false)
let pollTimer = null
let pollUntil = 0

function stopPolling() {
  if (pollTimer) clearTimeout(pollTimer)
  pollTimer = null
  polling.value = false
}

function startPolling() {
  pollUntil = Date.now() + POLL_FOR_MS
  if (!pollTimer) {
    polling.value = true
    pollTimer = setTimeout(poll, POLL_EVERY_MS)
  }
}

async function poll() {
  pollTimer = null
  try {
    const { data } = await axios.get(`/operators/${props.operatorId}/payment-menu/machines`)
    machines.value = data.paymentMenuMachines || []
  } catch (e) {
    // A missed check is retried on the next tick.
  }
  const waiting = machines.value.some((m) => m.instant && m.state !== 'current')
  // A check still in flight when the page closed must not start the next one.
  if (!unmounted && waiting && Date.now() < pollUntil) {
    pollTimer = setTimeout(poll, POLL_EVERY_MS)
  } else {
    polling.value = false
  }
}

let unmounted = false
onBeforeUnmount(() => {
  unmounted = true
  stopPolling()
})

const pushing = ref(false)

async function pushAgain() {
  pushing.value = true
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/payment-menu/push`)
    machines.value = data.paymentMenuMachines || []
    startPolling()
  } catch (e) {
    error.value = e?.response?.data?.message || t('Could not send. Please try again.')
  } finally {
    pushing.value = false
  }
}

const busyId = ref(null)
const error = ref('')

function formatTime(iso) {
  return moment(iso).format('YYMMDD h:mm a')
}

const qrBusy = ref(false)

async function setQrOff(off) {
  if (!props.canEdit) return
  if (off && !window.confirm(t('Switch QR payment off on every machine of this operator?'))) return
  qrBusy.value = true
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/payment-menu/qr`, { off })
    qrOff.value = !!data.machineQrOff
    machines.value = data.paymentMenuMachines || machines.value
    startPolling()
  } catch (e) {
    error.value = e?.response?.data?.message || t('Could not save. Please try again.')
  } finally {
    qrBusy.value = false
  }
}

async function setShown(method, show) {
  if (!props.canEdit) return
  busyId.value = method.id
  error.value = ''
  try {
    const { data } = await axios.post(`/operators/${props.operatorId}/payment-menu`, { payment_method_id: method.id, is_shown: show })
    menus.value = data.paymentMenus || []
    machines.value = data.paymentMenuMachines || machines.value
    startPolling()
  } catch (e) {
    error.value = e?.response?.data?.message || t('Could not save. Please try again.')
  } finally {
    busyId.value = null
  }
}
</script>
