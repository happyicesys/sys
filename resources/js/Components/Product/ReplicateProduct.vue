<template>
  <!-- Copies this SKU for another operator as its own product (ProductReplicator). -->
  <Button type="button" class="flex space-x-1 bg-blue-500 text-white hover:bg-blue-600" @click="start">
    <DocumentDuplicateIcon class="h-4 w-4" />
    <span>{{ $t('Replicate') }}</span>
  </Button>

  <Modal :open="open" @modalClose="open = false">
    <template #header>{{ $t('Replicate :code', { code: product.code }) }}</template>
    <div class="space-y-4 text-left text-sm">
      <p class="text-gray-600">
        {{ $t('Copies the details, photo, labels, AI training with its service provider product code, and welcome sketch into a new product, with the selling prices and unit cost if ticked below. Stock and remarks are not copied.') }}
      </p>

      <div>
        <label for="replicate-operator" class="block font-medium text-gray-700">{{ $t('Operator') }} <span class="text-red-500">*</span></label>
        <select id="replicate-operator" v-model="form.operator_id" @change="onOperatorChanged" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
          <option :value="null" disabled>{{ $t('Select') }}</option>
          <option v-for="operator in operators" :key="operator.id" :value="operator.id">{{ operator.full_name }}</option>
        </select>
        <div class="text-red-600" v-if="form.errors.operator_id">{{ form.errors.operator_id }}</div>
      </div>

      <div>
        <label for="replicate-code" class="block font-medium text-gray-700">{{ $t('New product code') }} <span class="text-red-500">*</span></label>
        <input id="replicate-code" v-model="form.code" @input="form.clearErrors('code')" type="text" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
        <p class="mt-1 text-xs text-gray-500">{{ $t('It must not be used by any other product.') }}</p>
        <div class="text-red-600" v-if="form.errors.code">{{ form.errors.code }}</div>
        <ProductCodeCheck v-else :code="form.code" @taken="taken => codeTaken = taken" @use="code => form.code = code" />
      </div>

      <div v-if="isCmsUrlSet">
        <label for="replicate-source" class="block font-medium text-gray-700">{{ $t('Qty in Warehouse from') }}</label>
        <select id="replicate-source" v-model="form.warehouse_qty_source" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
          <option value="cms">{{ $t('CMS API (pulled)') }}</option>
          <option value="ledger">{{ $t('Manual (self-system ledger)') }}</option>
        </select>
        <p class="mt-1 text-xs text-gray-500">{{ $t('HIPL uses CMS API; every other operator keeps its own self-system ledger.') }}</p>
      </div>

      <label class="flex items-start gap-2">
        <input type="checkbox" v-model="form.with_selling_prices" class="mt-0.5 rounded border-gray-300" />
        <span>
          {{ $t('Copy the selling prices') }}
          <span class="block text-xs text-gray-500">{{ $t('Untick to set the new product\'s prices yourself. A machine on Server Price sells nothing it has no price for.') }}</span>
        </span>
      </label>

      <label class="flex items-start gap-2">
        <input type="checkbox" v-model="form.with_unit_cost" class="mt-0.5 rounded border-gray-300" />
        <span>
          {{ $t('Copy the unit cost') }}
          <span class="block text-xs text-gray-500">{{ $t('The operator you copy to will be able to see it.') }}</span>
        </span>
      </label>

      <div class="flex justify-end gap-2">
        <button type="button" class="rounded-md border border-gray-300 px-4 py-2 text-gray-700 hover:bg-gray-50" @click="open = false">{{ $t('Cancel') }}</button>
        <button type="button" :disabled="form.processing || !form.operator_id || !form.code || codeTaken" @click="save"
          class="rounded-md bg-blue-500 px-4 py-2 font-medium text-white hover:bg-blue-600 disabled:opacity-50">
          {{ form.processing ? $t('Saving...') : $t('Replicate') }}
        </button>
      </div>
    </div>
  </Modal>
</template>

<script setup>
import { ref } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import Button from '@/Components/Button.vue'
import Modal from '@/Components/Modal.vue'
import ProductCodeCheck from '@/Components/Product/ProductCodeCheck.vue'
import { DocumentDuplicateIcon } from '@heroicons/vue/20/solid'

const props = defineProps({
  product: { type: Object, required: true },
  operators: { type: Array, required: true },
})

const isCmsUrlSet = !!usePage().props.isCmsUrlSet
const open = ref(false)
const form = useForm({ operator_id: null, code: '', warehouse_qty_source: 'ledger', with_selling_prices: true, with_unit_cost: true })
const codeTaken = ref(false)

const start = () => {
  form.reset()
  form.clearErrors()
  open.value = true
}

// Suggested, never forced: U-01 for ARK = U-01-ARK. The server refuses a code that is taken and names a free one.
const onOperatorChanged = () => {
  const operator = props.operators.find(o => o.id === form.operator_id)
  form.code = `${props.product.code}-${operator.code}`
  form.warehouse_qty_source = operator.code === 'HIPL' ? 'cms' : 'ledger'
  form.clearErrors()
}

const save = () => {
  form.transform(data => ({ ...data, warehouse_qty_source: isCmsUrlSet ? data.warehouse_qty_source : null }))
    .post(route('products.replicate', props.product.id), { preserveState: 'errors', preserveScroll: 'errors', onSuccess: () => { open.value = false } })
}
</script>
