<template>
  <!-- Product → Edit "Create in CMS" (CmsItemCreator): the CMS inventory item for a CMS-sourced product. -->
  <div class="mt-2 flex flex-wrap items-center gap-2">
    <span v-if="checking" class="text-xs text-gray-500">{{ $t('Checking CMS...') }}</span>
    <button v-else type="button" @click="start"
      class="inline-flex items-center gap-1 rounded-md px-3 py-1.5 text-xs font-medium text-white shadow-sm"
      :class="referId ? 'bg-green-600 hover:bg-green-700' : 'bg-indigo-600 hover:bg-indigo-700'">
      <CircleStackIcon class="h-4 w-4" />
      <span>{{ referId ? $t('Check in CMS') : $t('Create in CMS') }}</span>
    </button>
    <span v-if="referId" class="text-xs text-green-700">{{ $t('In CMS as item #:id', { id: referId }) }}</span>
  </div>

  <Modal :open="open" @modalClose="open = false">
    <template #header>{{ existing && !justCreated ? $t(':code in CMS', { code: product.code }) : $t('Create :code in CMS', { code: product.code }) }}</template>
    <div class="space-y-4 text-left text-sm">
      <div v-if="loading" class="text-gray-500">{{ $t('Asking CMS...') }}</div>

      <div v-else-if="loadError" class="rounded-md border border-red-200 bg-red-50 p-3 text-red-700">{{ loadError }}</div>

      <!-- Already in CMS: shown as it is there, never changed from here. -->
      <div v-else-if="existing" class="space-y-2">
        <div class="rounded-md border p-3" :class="existing.is_inventory && existing.is_active ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-800'">
          <p class="font-medium">
            {{ justCreated ? $t('Created in CMS as item #:id.', { id: existing.id }) : $t(':code is already in CMS as item #:id.', { code: existing.product_id, id: existing.id }) }}
          </p>
          <p class="mt-1">{{ existing.name }} · {{ existing.unit }} · {{ $t(':count pieces per carton', { count: existing.base_unit }) }}</p>
          <p class="mt-1" v-if="!existing.is_inventory">{{ $t('Inventory Count is off for it in CMS, so its warehouse qty will not show here. Tick Inventory Count on the item in CMS.') }}</p>
          <p class="mt-1" v-else-if="!existing.is_active">{{ $t('It is inactive in CMS, so its warehouse qty will not show here. Make it active in CMS.') }}</p>
          <p class="mt-1" v-else>{{ $t('Its warehouse qty shows here once stock is keyed in CMS.') }}</p>
        </div>
        <div class="flex justify-end">
          <button type="button" class="rounded-md border border-gray-300 px-4 py-2 text-gray-700 hover:bg-gray-50" @click="open = false">{{ $t('Close') }}</button>
        </div>
      </div>

      <template v-else>
        <p class="text-gray-600">{{ $t('Makes this product in CMS with Inventory Count ticked, so its warehouse qty comes over here. Halal, Healthier Choice and the description are copied.') }}</p>

        <div>
          <label class="block font-medium text-gray-700">{{ $t('Code') }}</label>
          <div class="mt-1 rounded-md border border-gray-200 bg-gray-50 px-3 py-2">{{ product.code }}</div>
        </div>

        <div>
          <label for="cms-item-name" class="block font-medium text-gray-700">{{ $t('Name in CMS') }} <span class="text-red-500">*</span></label>
          <input id="cms-item-name" v-model="form.name" type="text" maxlength="255" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
          <div class="text-red-600" v-if="errors.name">{{ errors.name }}</div>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label for="cms-item-unit" class="block font-medium text-gray-700">{{ $t('Unit') }} <span class="text-red-500">*</span></label>
            <select id="cms-item-unit" v-model="form.unit" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
              <option v-for="unit in units" :key="unit" :value="unit">{{ unit }}</option>
            </select>
            <div class="text-red-600" v-if="errors.unit">{{ errors.unit }}</div>
          </div>
          <div>
            <label for="cms-item-pcs" class="block font-medium text-gray-700">{{ $t('Total pieces per carton') }} <span class="text-red-500">*</span></label>
            <input id="cms-item-pcs" v-model="form.base_unit" type="number" min="1" step="1" inputmode="numeric" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm" />
            <p class="mt-1 text-xs text-gray-500">{{ $t('CMS counts stock in cartons; this turns them into pieces here.') }}</p>
            <div class="text-red-600" v-if="errors.base_unit">{{ errors.base_unit }}</div>
          </div>
        </div>

        <div>
          <label for="cms-item-category" class="block font-medium text-gray-700">{{ $t('CMS item category') }} <span class="text-red-500">*</span></label>
          <select id="cms-item-category" v-model="form.itemcategory_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm">
            <option :value="null" disabled>{{ $t('Select') }}</option>
            <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
          </select>
          <div class="text-red-600" v-if="errors.itemcategory_id">{{ errors.itemcategory_id }}</div>
        </div>

        <label class="flex items-center gap-2 text-gray-700">
          <input type="checkbox" checked disabled class="rounded border-gray-300" />
          <span>{{ $t('Inventory Count') }}</span>
        </label>

        <div v-if="saveError" class="rounded-md border border-red-200 bg-red-50 p-3 text-red-700">{{ saveError }}</div>

        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-md border border-gray-300 px-4 py-2 text-gray-700 hover:bg-gray-50" @click="open = false">{{ $t('Cancel') }}</button>
          <button type="button" :disabled="saving || !ready" @click="save"
            class="rounded-md bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
            {{ saving ? $t('Creating...') : $t('Create in CMS') }}
          </button>
        </div>
      </template>
    </div>
  </Modal>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import axios from 'axios'
import Modal from '@/Components/Modal.vue'
import { CircleStackIcon } from '@heroicons/vue/20/solid'
import { t } from '@/i18n'

const props = defineProps({
  product: { type: Object, required: true },
  referId: { type: [Number, null], default: null },
})
const emit = defineEmits(['linked'])

const open = ref(false)
// Not linked yet: ask CMS first whether the code is already there (warehouse qty is pulled by code), so a SKU that
// CMS already has never offers Create. The check links it; CMS down = the button shows and the dialog asks again.
const checking = ref(!props.referId)
const loading = ref(false)
const loadError = ref('')
const saving = ref(false)
const saveError = ref('')
const errors = ref({})
const categories = ref([])
const units = ref([])
const existing = ref(null)
const justCreated = ref(false)
const form = ref({ name: '', unit: 'CTN', base_unit: '', itemcategory_id: null })

const ready = computed(() => form.value.name.trim() !== '' && form.value.unit && Number(form.value.base_unit) >= 1 && form.value.itemcategory_id)

const messageOf = (error, fallback) => error?.response?.data?.message || fallback

const start = async () => {
  open.value = true
  loading.value = true
  loadError.value = ''
  saveError.value = ''
  errors.value = {}
  existing.value = null
  justCreated.value = false
  form.value = { name: props.product.name ?? '', unit: 'CTN', base_unit: '', itemcategory_id: null }
  try {
    const { data } = await axios.get(route('products.cms-item', props.product.id))
    categories.value = data.categories
    units.value = data.units
    if (!units.value.includes(form.value.unit)) form.value.unit = units.value[0] ?? ''
    existing.value = data.item
    if (data.item?.id) emit('linked', data.item.id)
    if (!data.item && !data.product.is_cms_source) {
      loadError.value = t('Only a product whose Qty in Warehouse comes from the CMS API needs a CMS item. Change it and Save first.')
    }
  } catch (error) {
    loadError.value = messageOf(error, t('CMS could not be reached. Try again in a minute.'))
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  if (props.referId) return
  try {
    const { data } = await axios.get(route('products.cms-item', props.product.id))
    if (data.item?.id) emit('linked', data.item.id)
  } catch (error) {
    // Shown when the dialog opens.
  } finally {
    checking.value = false
  }
})

const save = async () => {
  saving.value = true
  saveError.value = ''
  errors.value = {}
  try {
    const { data } = await axios.post(route('products.cms-item.store', props.product.id), form.value)
    existing.value = data.item
    justCreated.value = data.status === 'created'
    emit('linked', data.item.id)
  } catch (error) {
    const body = error?.response?.data ?? {}
    errors.value = Object.fromEntries(Object.entries(body.errors ?? {}).map(([key, value]) => [key, Array.isArray(value) ? value[0] : value]))
    saveError.value = messageOf(error, t('CMS could not be reached. Try again in a minute.'))
  } finally {
    saving.value = false
  }
}
</script>
