<template>
  <!--
    ONE photo button for a phone (Brian, 2026-12-03): a tap opens a small sheet, Take photo or Choose from gallery. Two
    hidden inputs, because no single one does both on Android: an images-only input opens Chrome's Photos picker, which
    has no camera, and `capture` opens the camera with no gallery. A native <dialog> so it shows above a modal it sits in.
  -->
  <button type="button" :disabled="uploading"
    class="flex h-20 w-20 flex-col items-center justify-center rounded-md border-2 border-dashed border-gray-400 bg-white text-gray-600 hover:border-gray-500 disabled:cursor-wait disabled:opacity-50"
    @click.prevent="sheet?.showModal()">
    <CameraIcon class="h-7 w-7" />
    <span class="text-[11px] font-medium leading-tight">{{ uploading ? $t('Uploading…') : $t('Add photo') }}</span>
  </button>
  <dialog ref="sheet" class="camera-sheet" @click.self="close">
    <div class="w-full rounded-t-2xl bg-white p-4 pb-[max(1rem,env(safe-area-inset-bottom))] text-left shadow-xl sm:rounded-2xl">
      <div class="mb-3 text-base font-semibold text-gray-900">{{ $t('Add photo') }}</div>
      <label class="mb-2 flex min-h-[56px] cursor-pointer items-center gap-3 rounded-xl bg-sky-600 px-4 text-base font-semibold text-white active:bg-sky-700">
        <CameraIcon class="h-6 w-6" />{{ $t('Take photo') }}
        <input type="file" class="sr-only" :accept="accept" capture="environment" @change="picked" />
      </label>
      <label class="mb-2 flex min-h-[56px] cursor-pointer items-center gap-3 rounded-xl bg-slate-100 px-4 text-base font-semibold text-slate-800 active:bg-slate-200">
        <PhotoIcon class="h-6 w-6" />{{ $t('Choose from gallery') }}
        <input type="file" class="sr-only" :accept="accept" @change="picked" />
      </label>
      <button type="button" class="min-h-[48px] w-full rounded-xl text-base font-medium text-gray-600 active:bg-gray-100" @click.prevent="close">{{ $t('Cancel') }}</button>
    </div>
  </dialog>
</template>

<script setup>
import { ref } from 'vue'
import { CameraIcon, PhotoIcon } from '@heroicons/vue/24/outline'

defineProps({
  accept: { type: String, default: 'image/*' },
  uploading: { type: Boolean, default: false },
})
// The file input's own change event, as the caller's upload handler reads it.
const emit = defineEmits(['change'])
const sheet = ref(null)

function close() { sheet.value?.close() }
function picked(event) {
  emit('change', event)
  close()
}
</script>

<style scoped>
.camera-sheet { margin: auto auto 0; width: 100%; max-width: 100%; padding: 0; border: 0; background: transparent; }
.camera-sheet::backdrop { background: rgb(15 23 42 / 0.55); }
@media (min-width: 640px) { .camera-sheet { margin: auto; max-width: 24rem; } }
</style>
