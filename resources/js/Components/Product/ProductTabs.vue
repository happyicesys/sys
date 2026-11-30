<script setup>
// Products page tabs: the product list, and Look-alike Groups (Brian, 2026-11-30: the group is what staff manage,
// so it has its own tab rather than a dropdown per product).
import { Link } from '@inertiajs/vue3';

defineProps({ current: { type: String, required: true } });

const tabs = [
  { key: 'products', label: 'Products', href: '/products' },
  { key: 'lookalike', label: 'Look-alike Groups', href: '/products/lookalike-groups' },
];
</script>

<template>
  <div class="border-b border-gray-200 overflow-x-auto">
    <nav class="-mb-px flex space-x-2 sm:space-x-4" :aria-label="$t('Products')">
      <Link
        v-for="tab in tabs"
        :key="tab.key"
        :href="tab.href"
        :aria-current="tab.key === current ? 'page' : undefined"
        :class="[
          'shrink-0 whitespace-nowrap border-b-2 px-2 sm:px-3 py-2 text-sm font-medium',
          tab.key === current
            ? 'border-indigo-500 text-indigo-600'
            : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'
        ]"
      >{{ $t(tab.label) }}</Link>
    </nav>
  </div>
</template>
