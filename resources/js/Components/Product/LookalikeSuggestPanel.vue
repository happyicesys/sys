<script setup>
// Products page: "Suggest with Claude" for look-alike groups (App\Services\SmartFreezer\LookalikeSuggester,
// Brian 2026-11-29). Claude compares every freezer product's AI training photo, shrunk to what the freezer camera
// sees, and proposes groups. Nothing is saved until a person presses Apply on a group.
import axios from 'axios';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useToast } from 'vue-toastification';
import { SparklesIcon } from '@heroicons/vue/20/solid';
import { t } from '@/i18n';

const emit = defineEmits(['groups-changed']);
const toast = useToast();

const state = ref({ status: 'none' });
const applied = ref({});
const applying = ref(null);
let timer = null;

async function load() {
  try {
    const { data } = await axios.get('/products/lookalike-groups/suggestion');
    if (!data || typeof data !== 'object') return;
    state.value = data;
    schedule();
  } catch (_) { /* the panel stays as it was */ }
}

function schedule() {
  clearTimeout(timer);
  if (state.value.status === 'running') timer = setTimeout(load, 4000);
}

async function start() {
  try {
    const { data } = await axios.post('/products/lookalike-groups/suggest');
    if (!data || typeof data !== 'object') throw new Error('bad reply');
    state.value = data;
    applied.value = {};
    schedule();
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not start the suggestion'), { timeout: 5000 });
  }
}

async function apply(group, index) {
  applying.value = index;
  try {
    const { data } = await axios.post('/products/lookalike-groups/apply', {
      name: group.name,
      product_ids: group.products.map(p => p.id),
      existing_group_id: group.existing_group_id,
    });
    if (!data || !Array.isArray(data.groups)) throw new Error('bad reply');
    applied.value = { ...applied.value, [index]: true };
    emit('groups-changed', data.groups);
    toast.success(t('Look-alike group saved'), { timeout: 2000 });
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not save the look-alike group'), { timeout: 4000 });
  } finally {
    applying.value = null;
  }
}

function when(iso) {
  return iso ? new Date(iso).toLocaleString() : '';
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
  <div class="mt-4 rounded-lg border border-indigo-200 bg-indigo-50/40 p-3">
    <div class="flex flex-wrap items-center gap-3">
      <button
        type="button"
        class="inline-flex items-center gap-1 rounded-md bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-indigo-300"
        :disabled="state.status === 'running'"
        @click="start"
      >
        <SparklesIcon class="h-4 w-4" />
        {{ state.status === 'running' ? $t('Claude is comparing the packs…') : $t('Suggest look-alike groups with Claude') }}
      </button>
      <span class="text-xs text-gray-600">
        {{ $t('Compares every freezer product\'s AI training photo, at the size the freezer camera sees it. Nothing is saved until you press Apply.') }}
      </span>
    </div>

    <div v-if="state.status === 'failed'" class="mt-2 text-sm text-red-700">
      {{ $t('The last suggestion failed: :error', { error: state.error || '' }) }}
    </div>

    <div v-if="state.status === 'done'" class="mt-3 space-y-2">
      <div class="text-xs text-gray-500">
        {{ $t('Suggested :when by :name', { when: when(state.finished_at), name: state.started_by || '—' }) }}
      </div>
      <div v-if="!state.groups || !state.groups.length" class="text-sm text-gray-700">
        {{ $t('Claude found no new look-alike packs.') }}
      </div>
      <div
        v-for="(g, i) in state.groups"
        :key="i"
        class="flex flex-col gap-2 rounded-md bg-white p-2 ring-1 ring-gray-200 sm:flex-row sm:items-center sm:justify-between"
      >
        <div class="min-w-0">
          <div class="text-sm font-semibold text-gray-900">
            {{ g.name }}
            <span v-if="g.existing_group_id" class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-[11px] font-medium text-gray-600">{{ $t('adds to a saved group') }}</span>
          </div>
          <div class="mt-1 flex flex-wrap gap-1">
            <span
              v-for="p in g.products"
              :key="p.id"
              class="rounded border border-amber-300 bg-amber-50 px-1.5 py-px text-[11px] font-medium text-amber-900"
            >{{ p.code }} {{ p.name }}</span>
          </div>
          <div v-if="g.reason" class="mt-1 text-xs text-gray-600">{{ g.reason }}</div>
        </div>
        <button
          type="button"
          class="flex-none rounded-md px-3 py-1 text-sm font-semibold shadow-sm disabled:cursor-not-allowed"
          :class="applied[i] ? 'bg-green-100 text-green-800' : 'bg-green-600 text-white hover:bg-green-700 disabled:bg-green-300'"
          :disabled="applied[i] || applying === i"
          @click="apply(g, i)"
        >
          {{ applied[i] ? $t('Applied') : $t('Apply') }}
        </button>
      </div>
    </div>
  </div>
</template>
