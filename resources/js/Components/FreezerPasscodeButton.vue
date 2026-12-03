<template>
  <!--
    Passcode of one smart freezer's technician pad, for the person standing at it: on an ops job (item page and job page,
    the Open Door rule) and on Setting/Edit. The codes are fetched on the press, never part of the page; the server
    decides access and answers for smart freezers only.
  -->
  <span :class="block ? 'block w-full sm:inline-block sm:w-auto' : ''">
    <Button
      type="button"
      class="bg-white border border-gray-300 text-gray-800 hover:bg-gray-50 flex items-center space-x-1"
      :class="[compact ? 'text-xs px-2 py-1' : '', block ? 'w-full min-h-[44px] justify-center sm:w-auto sm:min-h-0' : '']"
      :disabled="busy"
      @click.prevent="show"
    >
      <KeyIcon class="h-4 w-4" />
      <span>{{ busy ? $t('Loading…') : $t('Freezer Passcode') }}</span>
    </Button>

    <Teleport to="body">
      <Modal :open="open" @modalClose="close">
        <template #header>
          <span class="font-semibold text-black">{{ $t('Freezer Passcode') }} · {{ machineCode }}</span>
        </template>
        <template #default>
          <div v-if="codes" class="space-y-3 text-sm text-gray-700">
            <p>{{ $t('Tap the top right corner of the freezer screen 9 times, then enter the code.') }}</p>
            <div class="rounded-md border-2 border-green-600 px-3 py-2">
              <div class="text-sm text-gray-600">{{ $t('Try this first') }}</div>
              <div v-if="codes.freezer.held_code" class="text-3xl font-semibold tabular-nums tracking-widest text-gray-900">{{ codes.freezer.held_code }}</div>
              <div v-else class="text-base font-semibold text-gray-900">{{ $t('A passcode set on another server') }}</div>
              <div class="mt-1"><FreezerPasscodeState :freezer="codes.freezer" /></div>
            </div>
            <dl class="grid grid-cols-2 gap-3">
              <div class="rounded-md border border-gray-200 px-3 py-2">
                <dt class="text-gray-600">{{ $t('Current passcode') }}</dt>
                <dd class="text-xl font-semibold tabular-nums tracking-widest text-gray-900">{{ codes.current.code }}</dd>
              </div>
              <div class="rounded-md border border-gray-200 px-3 py-2">
                <dt class="text-gray-600">{{ $t('Previous passcode') }}</dt>
                <dd class="text-xl font-semibold tabular-nums tracking-widest text-gray-900">{{ codes.previous?.code || '—' }}</dd>
              </div>
            </dl>
            <p class="text-xs text-gray-600">{{ $t('After 5 wrong codes the pad locks for 5 minutes.') }}</p>
          </div>
          <div class="mt-4 flex justify-end">
            <Button type="button" class="bg-gray-200 hover:bg-gray-300 text-gray-800" @click.prevent="close">{{ $t('Close') }}</Button>
          </div>
        </template>
      </Modal>
    </Teleport>
  </span>
</template>

<script setup>
import Button from '@/Components/Button.vue'
import FreezerPasscodeState from '@/Components/FreezerPasscodeState.vue'
import Modal from '@/Components/Modal.vue'
import { KeyIcon } from '@heroicons/vue/20/solid'
import axios from 'axios'
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import { t } from '@/i18n'

const props = defineProps({
  // Where the codes are read: one of the two freezer-passcode routes.
  url: { type: String, required: true },
  machineCode: { type: [Number, String], default: '' },
  block: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
})

const toast = useToast()
const open = ref(false)
const busy = ref(false)
const codes = ref(null)

async function show() {
  busy.value = true
  try {
    const { data } = await axios.get(props.url)
    codes.value = data
    open.value = true
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not load the passcode.'))
  } finally {
    busy.value = false
  }
}

function close() {
  open.value = false
  codes.value = null
}
</script>
