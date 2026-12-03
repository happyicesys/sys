<template>
  <!-- A strip of photos / videos / PDFs with one "add" tile. Built for a phone:
       a plain file input opens the camera or the gallery, one file per tap. -->
  <div class="flex flex-wrap gap-2">
    <div v-for="file in files" :key="file.id" class="relative">
      <a :href="file.full_url" target="_blank" rel="noopener noreferrer">
        <video v-if="isVideo(file.full_url)" :src="file.full_url" class="h-20 w-20 rounded-md object-cover bg-gray-100" muted playsinline></video>
        <div v-else-if="isPdf(file.full_url)" class="h-20 w-20 rounded-md bg-gray-100 border border-gray-300 flex items-center justify-center text-xs font-semibold text-gray-700">PDF</div>
        <img v-else :src="file.full_url" class="h-20 w-20 rounded-md object-cover bg-gray-100" alt="" loading="lazy" />
      </a>
      <button
        v-if="editable"
        type="button"
        class="absolute -top-2 -right-2 bg-red-500 hover:bg-red-600 text-white rounded-full p-0.5 shadow"
        :title="$t('Remove')"
        @click="remove(file)"
      >
        <XMarkIcon class="h-4 w-4" />
      </button>
    </div>

    <!-- Android Chrome opens an images-only picker as the system Photos picker, which has NO camera
         (2026-12-02, job 61159 on 50001). So on a phone such a slot offers Camera and Gallery as two tiles. -->
    <CameraOrGalleryButton v-if="editable && splitCameraGallery && oneButton" :accept="accept" :uploading="uploading" @change="upload" />
    <template v-else-if="editable && splitCameraGallery">
      <label
        class="h-20 w-20 rounded-md border-2 border-dashed border-gray-300 hover:border-gray-400 flex flex-col items-center justify-center text-gray-500 cursor-pointer"
        :class="{ 'opacity-50 cursor-wait': uploading }"
      >
        <CameraIcon class="h-6 w-6" />
        <span class="text-[10px] leading-tight">{{ uploading ? $t('Uploading…') : $t('Camera') }}</span>
        <input type="file" class="hidden" :accept="accept" capture="environment" :disabled="uploading" @change="upload" />
      </label>
      <label
        class="h-20 w-20 rounded-md border-2 border-dashed border-gray-300 hover:border-gray-400 flex flex-col items-center justify-center text-gray-500 cursor-pointer"
        :class="{ 'opacity-50 cursor-wait': uploading }"
      >
        <PhotoIcon class="h-6 w-6" />
        <span class="text-[10px] leading-tight">{{ $t('Gallery') }}</span>
        <input type="file" class="hidden" :accept="accept" :disabled="uploading" @change="upload" />
      </label>
    </template>
    <label
      v-else-if="editable"
      class="h-20 w-20 rounded-md border-2 border-dashed border-gray-300 hover:border-gray-400 flex flex-col items-center justify-center text-gray-500 cursor-pointer"
      :class="{ 'opacity-50 cursor-wait': uploading }"
    >
      <CameraIcon class="h-6 w-6" />
      <span class="text-[10px] leading-tight">{{ uploading ? $t('Uploading…') : $t('Add') }}</span>
      <input type="file" class="hidden" :accept="accept" :capture="capture || undefined" :disabled="uploading" @change="upload" />
    </label>
  </div>
  <div class="text-xs text-red-600 mt-1" v-if="error">{{ error }}</div>
</template>

<script setup>
import { CameraIcon, PhotoIcon, XMarkIcon } from '@heroicons/vue/20/solid'
import CameraOrGalleryButton from '@/Components/CameraOrGalleryButton.vue'
import { computed, ref } from 'vue'
import { firstErrors } from './stopTypes'
import { t } from '@/i18n'

const MAX_BYTES = 20 * 1024 * 1024 // the server's limit; say so before a slow mobile upload, not after

const props = defineProps({
  files: { type: Array, default: () => [] },
  uploadUrl: String,
  deleteUrl: Function, // (file) => url
  extraFields: { type: Object, default: () => ({}) },
  editable: Boolean,
  accept: { type: String, default: 'image/*,video/*,application/pdf' },
  // 'environment' opens the phone's back camera straight away (restock photos); null = camera or gallery.
  capture: { type: String, default: null },
  // On a phone, one "Add photo" button that asks camera or gallery, in place of the two tiles (Smart Freezer
  // restock photos, Brian 2026-12-03).
  oneButton: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])

// Images only, no fixed capture, on a touch screen: two tiles (camera + gallery). A mixed accept list
// (photo / video / PDF) still gets Chrome's own chooser, which has a camera, so it keeps one tile.
const isTouch = typeof window !== 'undefined' && !!window.matchMedia?.('(pointer: coarse)').matches
const splitCameraGallery = computed(() => !props.capture && isTouch
  && (props.accept || '').split(',').every(type => type.trim().startsWith('image/')))

const uploading = ref(false)
const error = ref('')

const isVideo = (url) => /\.(mp4|mov|webm|qt)(\?|$)/i.test(url || '')
const isPdf = (url) => /\.pdf(\?|$)/i.test(url || '')

function upload(event) {
  const file = event.target.files?.[0]
  event.target.value = '' // let the same file be chosen again
  if (!file) return

  error.value = ''
  if (file.size > MAX_BYTES) {
    error.value = t('That file is over 20 MB.')
    return
  }

  const body = new FormData()
  body.append('file', file)
  Object.entries(props.extraFields).forEach(([key, value]) => body.append(key, value))

  uploading.value = true
  axios.post(props.uploadUrl, body)
    .then(({ data }) => emit('changed', data))
    .catch(e => { error.value = Object.values(firstErrors(e))[0] })
    .finally(() => { uploading.value = false })
}

function remove(file) {
  if (!confirm(t('Remove this file?'))) return
  error.value = ''
  axios.delete(props.deleteUrl(file))
    .then(({ data }) => emit('changed', data))
    .catch(e => { error.value = Object.values(firstErrors(e))[0] })
}
</script>
