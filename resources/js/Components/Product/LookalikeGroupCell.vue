<script setup>
// One Products index cell: the product's look-alike group, read only (Brian, 2026-11-30). Groups are managed on the
// Look-alike Groups tab, where every member is seen side by side; the freezer basket editor warns when two members
// sit in the same or a neighbouring basket.
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
  product: { type: Object, required: true },
  groups: { type: Array, default: () => [] },
});

const group = computed(() => props.groups.find(g => g.products.some(p => p.id === props.product.id)) || null);
const others = computed(() => (group.value ? group.value.products.filter(p => p.id !== props.product.id) : []));
</script>

<template>
  <div class="flex min-w-[9rem] flex-col items-start space-y-1 text-left">
    <template v-if="group">
      <Link
        href="/products/lookalike-groups"
        class="rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-medium text-indigo-800 hover:underline"
        :title="$t('Manage look-alike groups')"
      >{{ group.name }}</Link>
      <div v-if="others.length" class="flex flex-wrap gap-1">
        <span
          v-for="p in others"
          :key="p.id"
          class="rounded border border-amber-300 bg-amber-50 px-1 py-px text-[10px] font-semibold leading-4 text-amber-800"
          :title="p.name"
        >{{ p.code }}</span>
      </div>
    </template>
    <span v-else class="text-gray-400">—</span>
  </div>
</template>
