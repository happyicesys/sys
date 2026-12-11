<template>
  <!--
    Setting/Edit > Smart Freezer > the freezer's own picture of its shop page (FreezerMenuScreenshots, Brian
    2026-12-11). Freezer app 70+ draws the page off screen after every mapping push (or on "Take again") while
    nobody is using it, so the customer's screen never changes. One picture per freezer; the newest replaces it.
  -->
  <div class="sm:col-span-6">
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
      <header class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
        <div class="flex flex-wrap items-center gap-2">
          <h3 class="text-sm font-semibold text-gray-900">{{ $t('Menu on the freezer') }}</h3>
          <span v-if="data.captured_at" class="text-xs text-gray-500">
            {{ $t('taken :when', { when: shown(data.captured_at) }) }}
            · {{ data.auto ? $t('after a mapping change') : $t('asked by :name', { name: data.requested_by || $t('unknown') }) }}
          </span>
        </div>
        <span v-if="canRequest" class="inline-block" v-tooltip="data.supported ? '' : data.reason">
          <Button type="button" class="text-white"
                  :class="data.supported && !asking ? 'bg-sky-700 hover:bg-sky-800' : 'bg-gray-300 cursor-not-allowed'"
                  :disabled="!data.supported || asking" @click.prevent="takeAgain">
            <ArrowPathIcon class="mr-1 h-4 w-4" :class="data.state === 'waiting' ? 'animate-spin' : ''" />
            {{ $t('Take again') }}
          </Button>
        </span>
      </header>

      <div class="space-y-3 p-4 text-sm">
        <p v-if="!loaded" class="text-gray-500">{{ $t('Loading…') }}</p>
        <template v-else>
          <p v-if="!data.supported" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
            {{ data.reason }}
          </p>
          <p v-if="data.state === 'waiting'" class="rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-800 ring-1 ring-inset ring-sky-200">
            {{ $t('Asked at :when. The freezer takes the picture when nobody is using it, usually within a minute.', { when: shown(data.asked_at) }) }}
          </p>
          <p v-else-if="data.state === 'no_answer'" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
            {{ $t('Asked at :when, but the freezer sent no picture (offline, or busy the whole time). The picture below is older.', { when: shown(data.asked_at) }) }}
          </p>
          <p v-if="message" class="text-xs text-amber-700">{{ message }}</p>

          <a v-if="data.image_url" :href="data.image_url" target="_blank" rel="noopener"
             class="block overflow-hidden rounded-lg border border-gray-200 bg-gray-100"
             v-tooltip="$t('Open full size')">
            <img :src="data.image_url" :alt="$t('Menu on the freezer')" loading="lazy" class="block h-auto w-full" />
          </a>
          <p v-else-if="data.supported && data.state !== 'waiting'" class="rounded-md border border-dashed border-gray-300 py-8 text-center text-sm text-gray-500">
            {{ $t('No picture yet. One is taken after the next mapping change, or press Take again.') }}
          </p>
          <p class="text-xs text-gray-500">
            {{ $t('Drawn by the freezer exactly as a customer sees it after Tap to shop, with an empty cart. The customer\'s screen does not change.') }}
          </p>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import Button from '@/Components/Button.vue'
import { ArrowPathIcon } from '@heroicons/vue/20/solid'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import moment from 'moment'
import { t } from '@/i18n'

const props = defineProps({
  vendId: { type: Number, required: true },
  canRequest: { type: Boolean, default: false },
})

/** Polled while the freezer is asked: every 5 s, for the 12 minutes it may wait for an idle moment. */
const POLL_MS = 5000
const POLL_LIMIT_MS = 12 * 60 * 1000

const data = ref({ supported: false, state: 'none' })
const loaded = ref(false)
const asking = ref(false)
const message = ref('')
let timer = null
let pollStarted = 0

const shown = (value) => (value ? moment(value).format('YYMMDD hh:mm a') : '')

async function load() {
  try {
    const { data: body } = await axios.get(`/vends/${props.vendId}/menu-screenshot`)
    data.value = body
  } catch (e) {
    message.value = t('Could not read the menu picture.')
  } finally {
    loaded.value = true
  }
  schedulePoll()
}

function schedulePoll() {
  clearTimeout(timer)
  timer = null
  if (data.value.state !== 'waiting') return
  if (!pollStarted) pollStarted = Date.now()
  if (Date.now() - pollStarted > POLL_LIMIT_MS) return
  timer = setTimeout(load, POLL_MS)
}

async function takeAgain() {
  asking.value = true
  message.value = ''
  try {
    const { data: body } = await axios.post(`/vends/${props.vendId}/menu-screenshot`)
    data.value = { ...data.value, ...body }
    pollStarted = Date.now()
    schedulePoll()
  } catch (e) {
    message.value = e?.response?.data?.message || t('The freezer could not be asked. Try again in a minute.')
  } finally {
    asking.value = false
  }
}

onMounted(load)
onBeforeUnmount(() => clearTimeout(timer))
</script>
