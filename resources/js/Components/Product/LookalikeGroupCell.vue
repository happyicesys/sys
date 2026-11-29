<script setup>
// One Products index cell: the product's look-alike group (App\Services\SmartFreezer\LookalikeGroups, Brian 2026-11-29).
// Packs in one group are ones a freezer camera cannot tell apart; the freezer basket editor warns when two members
// sit in the same or a neighbouring basket. Saved at once (JSON), so the list keeps its filters.
import axios from 'axios';
import { computed, ref } from 'vue';
import { useToast } from 'vue-toastification';
import { PencilSquareIcon } from '@heroicons/vue/20/solid';
import { t } from '@/i18n';

const props = defineProps({
  product: { type: Object, required: true },
  groups: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: false },
});
const emit = defineEmits(['groups-changed']);

const toast = useToast();
const saving = ref(false);
const NEW = '__new__';

// Membership from the group list, so a group applied from Suggest with Claude shows in every row at once.
const group = computed(() => props.groups.find(g => g.products.some(p => p.id === props.product.id)) || null);
const others = computed(() => (group.value ? group.value.products.filter(p => p.id !== props.product.id) : []));

async function post(url, body) {
  saving.value = true;
  try {
    const { data } = await axios.post(url, body);
    if (!data || !Array.isArray(data.groups)) throw new Error('bad reply');
    emit('groups-changed', data.groups);
    return data;
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not save the look-alike group'), { timeout: 4000 });
    return null;
  } finally {
    saving.value = false;
  }
}

async function onChange(event) {
  const value = event.target.value;
  let body;
  if (value === NEW) {
    const name = window.prompt(t('Name of the new look-alike group (e.g. "Eclair, gold box")'));
    if (!name || !name.trim()) {
      event.target.value = group.value ? group.value.id : '';
      return;
    }
    body = { new_name: name.trim() };
  } else {
    body = { group_id: value === '' ? null : Number(value) };
  }
  const data = await post(`/products/${props.product.id}/lookalike-group`, body);
  if (data) {
    toast.success(t('Look-alike group saved'), { timeout: 2000 });
  } else {
    event.target.value = group.value ? group.value.id : '';
  }
}

async function rename() {
  if (!group.value) return;
  const name = window.prompt(t('Rename look-alike group'), group.value.name);
  if (!name || !name.trim() || name.trim() === group.value.name) return;
  if (await post(`/products/lookalike-groups/${group.value.id}/rename`, { name: name.trim() })) {
    toast.success(t('Look-alike group renamed'), { timeout: 2000 });
  }
}
</script>

<template>
  <div class="flex min-w-[11rem] flex-col items-start space-y-1 text-left">
    <div v-if="canEdit" class="flex w-full items-center gap-1">
      <select
        class="w-full rounded-md border-gray-300 py-1 pl-2 pr-7 text-xs focus:border-indigo-500 focus:ring-indigo-500"
        :value="group ? group.id : ''"
        :disabled="saving"
        @change="onChange"
      >
        <option value="">{{ $t('— None —') }}</option>
        <option v-for="g in groups" :key="g.id" :value="g.id">{{ g.name }}</option>
        <option :value="NEW">{{ $t('+ New group…') }}</option>
      </select>
      <button v-if="group" type="button" class="text-gray-400 hover:text-indigo-600" :title="$t('Rename look-alike group')" @click="rename">
        <PencilSquareIcon class="h-4 w-4" />
      </button>
    </div>
    <span v-else-if="group" class="rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-medium text-indigo-800">{{ group.name }}</span>
    <span v-else class="text-gray-400">—</span>

    <div v-if="others.length" class="flex flex-wrap gap-1">
      <span
        v-for="p in others"
        :key="p.id"
        class="rounded border border-amber-300 bg-amber-50 px-1 py-px text-[10px] font-semibold leading-4 text-amber-800"
        :title="p.name"
      >{{ p.code }}</span>
    </div>
    <span v-else-if="group" class="text-[11px] text-gray-500">{{ $t('Add another look-alike to this group') }}</span>
  </div>
</template>
