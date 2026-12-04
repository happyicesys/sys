<template>
  <!-- Live check under a product code field (Brian, 2026-12-04): a code may be used by one product only, any operator.
       The server refuses it on save anyway (App\Support\ProductCode); this says so while typing. -->
  <div v-if="state.taken" class="mt-1 text-sm text-red-600">
    {{ state.message }}
    <button v-if="state.suggestion" type="button" class="ml-1 underline hover:text-red-800" @click="$emit('use', state.suggestion)">
      {{ $t('Use :code', { code: state.suggestion }) }}
    </button>
  </div>
  <div v-else-if="state.free" class="mt-1 text-xs text-green-700">{{ $t('Code is free.') }}</div>
</template>

<script setup>
import axios from 'axios'
import { onBeforeUnmount, reactive, watch } from 'vue'

const props = defineProps({
  code: { type: [String, Number], default: '' },
  // The product being edited: its own code is never "taken".
  exceptId: { type: Number, default: null },
  // Edit: the code the product has now is not checked (old duplicates stay saveable).
  current: { type: String, default: null },
})
const emit = defineEmits(['use', 'taken'])

const state = reactive({ taken: false, free: false, message: null, suggestion: null })
let timer = null
let asked = 0

const reset = () => Object.assign(state, { taken: false, free: false, message: null, suggestion: null })

watch(() => [props.code, props.exceptId, props.current], () => {
  clearTimeout(timer)
  const code = String(props.code ?? '').trim()
  if (code === '' || (props.current !== null && code.toLowerCase() === String(props.current).trim().toLowerCase())) {
    reset()
    emit('taken', false)
    return
  }
  timer = setTimeout(async () => {
    const mine = ++asked
    try {
      const { data } = await axios.get('/products/code-check', { params: { code, except: props.exceptId ?? undefined } })
      if (mine !== asked) return
      Object.assign(state, { taken: data.taken, free: !data.taken, message: data.message, suggestion: data.suggestion })
      emit('taken', data.taken)
    } catch {
      if (mine === asked) reset() // the save still checks
    }
  }, 350)
}, { immediate: true })

onBeforeUnmount(() => clearTimeout(timer))
</script>
