<script setup>
// Search box for Products → Look-alike Groups: find a product (inactive ones too, active first) by code or name. Each hit shows
// its photo and the group it is in now, so a person sees a move before making it.
import axios from 'axios';
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
  excludeIds: { type: Array, default: () => [] },
  placeholder: { type: String, default: '' },
});
const emit = defineEmits(['pick']);

const term = ref('');
const hits = ref([]);
const open = ref(false);
const loading = ref(false);
let timer = null;
let seq = 0;

watch(term, (value) => {
  clearTimeout(timer);
  if (!value.trim()) {
    hits.value = [];
    open.value = false;
    return;
  }
  timer = setTimeout(() => search(value.trim()), 300);
});

async function search(q) {
  const mine = ++seq;
  loading.value = true;
  try {
    const { data } = await axios.get('/products/lookalike-groups/search', { params: { q } });
    if (mine !== seq) return;
    hits.value = Array.isArray(data?.products) ? data.products : [];
    open.value = true;
  } catch (_) {
    if (mine === seq) hits.value = [];
  } finally {
    if (mine === seq) loading.value = false;
  }
}

function pick(product) {
  emit('pick', product);
  term.value = '';
  hits.value = [];
  open.value = false;
}

function close() {
  setTimeout(() => (open.value = false), 150);
}

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
  <div class="relative w-full">
    <input
      v-model="term"
      type="text"
      class="w-full rounded-md border-gray-300 py-1.5 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
      :placeholder="placeholder || $t('Add a product: type its code or name')"
      @focus="open = hits.length > 0"
      @blur="close"
      @keydown.esc="open = false"
    />
    <div
      v-if="open"
      class="absolute z-20 mt-1 max-h-72 w-full overflow-auto rounded-md border bg-white shadow-lg"
    >
      <div v-if="loading && !hits.length" class="px-3 py-2 text-xs text-gray-500">{{ $t('Searching…') }}</div>
      <div v-else-if="!hits.length" class="px-3 py-2 text-xs text-gray-500">{{ $t('No product matches.') }}</div>
      <button
        v-for="p in hits"
        :key="p.id"
        type="button"
        class="flex w-full items-center gap-2 px-2 py-1.5 text-left hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-50"
        :disabled="excludeIds.includes(p.id)"
        @mousedown.prevent="pick(p)"
      >
        <img v-if="p.photo_url || p.thumbnail_url" :src="p.photo_url || p.thumbnail_url" class="h-9 w-9 flex-none rounded bg-gray-50 object-contain" alt="" loading="lazy" />
        <span v-else class="h-9 w-9 flex-none rounded bg-gray-100"></span>
        <span class="min-w-0 flex-1">
          <span class="block truncate text-sm">
            <span class="font-semibold">{{ p.code }}</span> {{ p.name }}
            <span v-if="!p.is_active" class="ml-1 rounded bg-gray-100 px-1 text-[10px] text-gray-600">{{ $t('Inactive') }}</span>
          </span>
          <span v-if="excludeIds.includes(p.id)" class="text-[11px] text-gray-500">{{ $t('Already in this group') }}</span>
          <span v-else-if="p.group_name" class="text-[11px] text-amber-700">{{ $t('Now in ":group"', { group: p.group_name }) }}</span>
        </span>
      </button>
    </div>
  </div>
</template>
