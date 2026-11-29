<template>

  <Head :title="$t('SimCard Package')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Data Management (SimCard Package)') }}
      </h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border my-3 px-3 md:px-3 py-3 ">
        <div class="flex justify-end">
          <Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-5 py-3 md:px-4 text-sm font-medium leading-4 text-white shadow-sm hover:bg-green-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
          @click="onCreateClicked()"
          >
            <PlusIcon class="h-4 w-4" aria-hidden="true"/>
            <span>
              {{ $t('Create') }}
            </span>
          </Button>
        </div>
          <!-- <div class="flex flex-col md:flex-row md:space-x-3 space-y-1 md:space-y-0"> -->
        <div class="grid grid-cols-1 md:grid-cols-5 gap-2">
          <SearchInput :placeholderStr="$t('Name')" v-model="filters.name">
            {{ $t('Name') }}
          </SearchInput>
          <div>
            <label class="block text-sm font-medium text-gray-700">
              {{ $t('Status') }}
            </label>
            <MultiSelect
              v-model="filters.status"
              :options="statusOptions"
              trackBy="id"
              valueProp="id"
              label="value"
              :placeholder="$t('Select')"
              open-direction="bottom"
              class="mt-1"
              :canClear="false"
              @selected="onSearchFilterUpdated()"
            >
            </MultiSelect>
          </div>
        </div>


        <div class="flex flex-col space-y-3 md:flex-row md:space-y-0 justify-between mt-5">
          <div class="mt-3">
            <div class="flex flex-col space-y-1 md:flex-row md:space-y-0 md:space-x-1">
              <Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-white shadow-sm hover:bg-green-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
              @click="onSearchFilterUpdated()"
              >
                <MagnifyingGlassIcon class="h-4 w-4" aria-hidden="true"/>
                <span>
                  {{ $t('Search') }}
                </span>
              </Button>
            </div>
          </div>
          <div class="flex flex-col space-y-2">
              <p class="text-sm text-gray-700 leading-5 flex space-x-1">
                  <span>{{ $t('Showing') }}</span>
                  <span class="font-medium">{{ telcos.meta.from ?? 0 }}</span>
                  <span>{{ $t('to') }}</span>
                  <span class="font-medium">{{ telcos.meta.to ?? 0 }}</span>
                  <span>{{ $t('of') }}</span>
                  <span class="font-medium">{{ telcos.meta.total }}</span>
                  <span>{{ $t('results') }}</span>
              </p>
              <MultiSelect
                  v-model="filters.numberPerPage"
                  :options="numberPerPageOptions"
                  trackBy="id"
                  valueProp="id"
                  label="value"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                  @selected="onSearchFilterUpdated"
              >
              </MultiSelect>
          </div>
        </div>
      </div>

      <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
          <div class="shadow-sm ring-1 ring-black ring-opacity-5 overflow-scroll">
            <table class="min-w-full border-separate" style="border-spacing: 0">
                <thead class="bg-gray-100">
                  <tr class="divide-x divide-gray-200">
                    <TableHead>
                      #
                    </TableHead>
                    <TableHeadSort modelName="name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('name')">
                      {{ $t('Name') }}
                    </TableHeadSort>
                    <TableHead>
                      {{ $t('Desc') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Usage API') }}
                    </TableHead>
                    <!-- SIM summary (Brian, 2026-11-06): what mark1 holds beside
                         what the telco says. "In a machine" is what blocks
                         Deactivate. -->
                    <TableHead>
                      {{ $t('Registered') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Activated') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('In a machine') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Connected yesterday') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Spare') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Data per SIM') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Used yesterday') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Color') }}
                    </TableHead>
                    <TableHead>
                      {{ $t('Status') }}
                    </TableHead>
                    <TableHead>
                    </TableHead>
                  </tr>
                </thead>
                  <tbody class="bg-white">
                    <tr v-for="(telco, telcoIndex) in telcos.data" :key="telco.id" class="divide-x divide-y-2 divide-gray-300 odd:bg-white even:bg-gray-100">
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        {{ telcos.meta.from + telcoIndex }}
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-left">
                        {{ telco.name }}
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-left">
                        <span class="whitespace-pre-line">{{ telco.desc }}</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-left">
                        <template v-if="telco.usage_provider">
                          <div>{{ usageProviderName(telco.usage_provider) }}</div>
                          <div class="text-xs text-gray-500 break-all" v-if="telco.usage_endpoint">{{ telco.usage_endpoint }}</div>
                        </template>
                        <span class="text-gray-400" v-else>-</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <a class="text-blue-700 hover:underline" :href="simcardLink(telco)">{{ telco.simcards_count ?? 0 }}</a>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <template v-if="telco.usage_provider">
                          <a class="text-blue-700 hover:underline" :href="simcardLink(telco, 'activated')">{{ telco.simcards_activated_count ?? 0 }}</a>
                        </template>
                        <span v-else class="text-gray-400" :title="$t('Package has no usage API')">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <a :class="telco.simcards_on_machine_count ? 'text-blue-700 hover:underline font-medium' : 'text-gray-400'" :href="simcardLink(telco, 'on_machine')">
                          {{ telco.simcards_on_machine_count ?? 0 }}
                        </a>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <template v-if="telco.usage_provider">
                          <a class="text-blue-700 hover:underline" :href="simcardLink(telco, 'used_yesterday')">{{ telco.simcards_connected_yesterday_count ?? 0 }}</a>
                        </template>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <template v-if="telco.usage_provider">{{ telco.simcards_spare_count ?? 0 }}</template>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <span v-if="telco.quota_mb">{{ formatMb(telco.quota_mb) }}</span>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <span v-if="telco.usage_provider">{{ formatMb(telco.used_yesterday_mb ?? 0) }}</span>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <div class="flex items-center justify-center space-x-2">
                          <span class="inline-block h-4 w-4 rounded" :style="telcoSwatchStyle(telco.color)"></span>
                          <span :class="telco.color ? '' : 'text-gray-400'">{{ telcoColorName(telco.color) }}</span>
                        </div>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <span
                          class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                          :class="telco.is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'"
                        >
                          {{ telco.is_active ? $t('Active') : $t('Inactive') }}
                        </span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="telcos.length" inputClass="text-center">
                        <div class="flex justify-center space-x-1">
                          <Button
                            type="button" class="bg-gray-300 hover:bg-gray-400 px-3 py-2 text-xs text-gray-800 flex space-x-1"
                            @click="onEditClicked(telco)"
                          >
                            <PencilSquareIcon class="w-4 h-4"></PencilSquareIcon>
                            <span>
                                {{ $t('Edit') }}
                            </span>
                          </Button>
                          <!-- Retire instead of delete. Blocked while a SIM on
                               this package still sits in a machine — the guard
                               is enforced server-side too. -->
                          <Button
                            type="button" class="px-3 py-2 text-xs flex space-x-1"
                            :class="toggleBlocked(telco)
                              ? 'bg-gray-200 text-gray-400 cursor-not-allowed'
                              : (telco.is_active ? 'bg-red-300 hover:bg-red-400 text-red-800' : 'bg-green-300 hover:bg-green-400 text-green-800')"
                            :title="toggleBlocked(telco) ? blockedReason(telco) : ''"
                            @click="onToggleActiveClicked(telco)"
                          >
                            <FolderMinusIcon v-if="telco.is_active" class="w-4 h-4"></FolderMinusIcon>
                            <FolderPlusIcon v-else class="w-4 h-4"></FolderPlusIcon>
                            <span>
                                {{ telco.is_active ? $t('Deactivate') : $t('Activate') }}
                            </span>
                          </Button>
                          <Button
                            type="button" class="bg-red-300 hover:bg-red-400 px-3 py-2 text-xs text-red-800 flex space-x-1"
                            @click="onDeleteClicked(telco)"
                          >
                            <TrashIcon class="w-4 h-4"></TrashIcon>
                            <span>
                                {{ $t('Delete') }}
                            </span>
                          </Button>
                        </div>
                      </TableData>
                      </tr>
                <tr v-if="!telcos.data.length">
                  <td colspan="24" class="relative whitespace-nowrap py-4 pr-4 pl-3 text-sm font-medium sm:pr-6 lg:pr-8 text-center">
                      {{ $t('No Results Found') }}
                  </td>
                </tr>
              </tbody>
            </table>
            <Paginator v-if="telcos.data.length" :links="telcos.links" :meta="telcos.meta"></Paginator>
          </div>
      </div>
    </div>
  </div>
  <Form
      v-if="showModal"
      :telco="telco"
      :type="type"
      :showModal="showModal"
      :usageProviderOptions="usageProviderOptions"
      :colorOptions="colorOptions"
      @modalClose="onModalClose"
  >
  </Form>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import Form from '@/Pages/Telco/Form.vue';
import Paginator from '@/Components/Paginator.vue';
import SearchInput from '@/Components/SearchInput.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import { BackspaceIcon, FolderMinusIcon, FolderPlusIcon, MagnifyingGlassIcon, PencilSquareIcon, PlusIcon, TrashIcon } from '@heroicons/vue/20/solid';
import { telcoColorName, telcoSwatchStyle } from '@/constants/telcoColors';
import TableHead from '@/Components/TableHead.vue';
import TableData from '@/Components/TableData.vue';
import TableHeadSort from '@/Components/TableHeadSort.vue';
import { ref, onMounted } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { t } from '@/i18n';

const props = defineProps({
  telcos: Object,
  status: String,
  usageProviderOptions: {
    type: Array,
    default: () => [],
  },
  colorOptions: {
    type: Array,
    default: () => [],
  },
})

const statusOptions = ref([
  { id: 'active', value: t('Active') },
  { id: 'inactive', value: t('Inactive') },
  { id: 'all', value: t('All') },
])

const filters = ref({
  name: '',
  sortKey: '',
  sortBy: true,
  numberPerPage: 100,
  status: { id: 'active', value: t('Active') },
})
const showModal = ref(false)
const telco = ref()
const type = ref('')
const toast = useToast()
const numberPerPageOptions = ref([])

onMounted(() => {
  numberPerPageOptions.value = [
    { id: 100, value: 100 },
    { id: 200, value: 200 },
    { id: 500, value: 500 },
    { id: 'All', value: t('All') },
  ]
  filters.value.numberPerPage = numberPerPageOptions.value[0]

  // Reflect the status the backend actually applied (default 'active').
  const activeStatus = props.status || 'active'
  filters.value.status = statusOptions.value.find(o => o.id === activeStatus) || statusOptions.value[0]
})

function onCreateClicked() {
  type.value = 'create'
  telco.value = null
  showModal.value = true
}

function onDeleteClicked(telco) {
  const approval = confirm(t('Are you sure to delete :name?', { name: telco.name }));
  if (!approval) {
      return;
  }
  router.delete('/telcos/' + telco.id, {
    onSuccess: () => {
      toast.success(t('SimCard Package deleted successfully'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to delete SimCard Package'), { timeout: 3000 })
    }
  })
}

// A package with SIM cards still in machines cannot be retired: those
// machines' "SimCard Package" badge reads off this row.
function toggleBlocked(telco) {
  return telco.is_active && (telco.simcards_on_machine_count ?? 0) > 0
}

function blockedReason(telco) {
  return t('Cannot deactivate :name: :count SIM card(s) on this package are still bound to a machine.', { name: telco.name, count: telco.simcards_on_machine_count })
}

// SimCard Packages are never deleted from ops - only deactivated, so simcards
// and every report reached through telco_id keep their label.
function onToggleActiveClicked(telco) {
  if (toggleBlocked(telco)) {
    toast.error(blockedReason(telco), { timeout: 5000 })
    return
  }

  const action = telco.is_active ? 'deactivate' : 'activate'
  const approval = confirm(action === 'deactivate'
    ? t('Are you sure to deactivate :name?', { name: telco.name })
    : t('Are you sure to activate :name?', { name: telco.name }));
  if (!approval) {
      return;
  }
  router.post('/telcos/' + telco.id + '/toggle-activate-deactivate', {}, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      toast.success(action === 'deactivate' ? t('SimCard Package deactivated successfully') : t('SimCard Package activated successfully'), { timeout: 3000 })
    },
    onError: (errors) => {
      toast.error(errors.is_active || (action === 'deactivate' ? t('Failed to deactivate SimCard Package') : t('Failed to activate SimCard Package')), { timeout: 5000 })
    }
  })
}

function onEditClicked(telcoValue) {
  type.value = 'update'
  telco.value = telcoValue
  showModal.value = true
}

function onSearchFilterUpdated() {
  router.get('/telcos', {
      ...filters.value,
      numberPerPage: filters.value.numberPerPage.id,
      status: filters.value.status?.id ?? filters.value.status,
  }, {
      preserveState: true,
      replace: true,
  })
}

function resetFilters() {
  router.get('/telcos')
}

function sortTable(sortKey) {
  filters.value.sortKey = sortKey
  filters.value.sortBy = !filters.value.sortBy
  onSearchFilterUpdated()
}

function onModalClose() {
  showModal.value = false
}

// The SIM card page, filtered to this package (and to one summary card).
function simcardLink(telco, flag = null) {
  const params = new URLSearchParams({ telco_id: telco.id })
  if (flag) params.set('flag', flag)
  return '/simcards?' + params.toString()
}

function formatMb(mb) {
  const n = Number(mb)
  if (n >= 1024) return (n / 1024).toFixed(n % 1024 === 0 ? 0 : 2) + ' GB'
  return (n >= 100 ? n.toFixed(0) : n.toFixed(1)) + ' MB'
}

function usageProviderName(key) {
  const option = props.usageProviderOptions.find(o => o.id === key)
  return option ? option.name : key
}
</script>