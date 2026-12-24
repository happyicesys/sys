<template>
  <div v-if="show" class="-mx-3 sm:-mx-6 lg:-mx-8 my-3 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
    <p class="font-semibold">{{ $t('Profit on this page is too high: some sales have no cost') }}</p>
    <ul class="mt-1 list-disc pl-5">
      <li v-if="data.no_cost.qty">
        {{ $t(':qty sold (:amount) of :products products with no unit cost.', { qty: data.no_cost.qty.toLocaleString(), amount: money(data.no_cost.amount), products: data.no_cost.products }) }}
      </li>
      <li v-if="data.no_product.qty">
        {{ $t(':qty sold (:amount) with no product known.', { qty: data.no_product.qty.toLocaleString(), amount: money(data.no_product.amount) }) }}
      </li>
    </ul>
    <p class="mt-1">{{ $t('These sales count as full profit for the chosen month. Add the missing unit cost on each product.') }}</p>
    <div v-if="data.products.length" class="mt-2 flex flex-wrap gap-2">
      <a v-for="product in data.products" :key="product.id" :href="`/products/${product.id}/edit`" target="_blank"
        class="rounded border border-amber-300 bg-white px-2 py-0.5 text-xs hover:bg-amber-100">
        {{ product.code }} {{ product.name }} · {{ money(product.amount) }}
      </a>
    </div>
  </div>
</template>

<script setup>
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

// Asks with the page's own address, so it always covers the filters that were searched.
const page = usePage()
const data = ref(null)
const show = computed(() => data.value && (data.value.no_cost.qty > 0 || data.value.no_product.qty > 0))
let latest = 0

watch(() => page.url, (url) => {
  const query = url.split('?')[1] ?? ''
  const mine = ++latest
  data.value = null
  if (new URLSearchParams(query).get('visited') !== 'true') return
  axios.get(`/reports/gp/missing-cost?${query}`)
    .then((response) => { if (mine === latest) data.value = response.data })
    .catch(() => {})
}, { immediate: true })

function money(value) {
  return Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}
</script>
