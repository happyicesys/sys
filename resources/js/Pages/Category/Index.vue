<template>

  <Head :title="$t('Categories')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Product SubCategory') }}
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
          <div>
            <label for="text" class="block text-sm font-medium text-gray-700">
              {{ $t('Product Category') }}
            </label>
            <MultiSelect
              v-model="filters.categoryGroups"
              :options="categoryGroupOptions"
              valueProp="id"
              label="name"
              mode="tags"
              :placeholder="$t('Select')"
              open-direction="bottom"
              class="mt-1"
            >
            </MultiSelect>
          </div>
          <SearchInput :placeholderStr="$t('Product SubCategory')" v-model="filters.name">
            {{ $t('Product SubCategory') }}
          </SearchInput>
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
                  <span class="font-medium">{{ categories.meta.from ?? 0 }}</span>
                  <span>{{ $t('to') }}</span>
                  <span class="font-medium">{{ categories.meta.to ?? 0 }}</span>
                  <span>{{ $t('of') }}</span>
                  <span class="font-medium">{{ categories.meta.total }}</span>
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
                    <TableHeadSort modelName="category" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('category')">
                      {{ $t('Category') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('name')">
                      {{ $t('Product SubCategory') }}
                    </TableHeadSort>
                    <TableHead>
                      {{ $t('Desc') }}
                    </TableHead>
                    <TableHead>
                    </TableHead>
                  </tr>
                </thead>
                  <tbody class="bg-white">
                    <tr v-for="(category, categoryIndex) in categories.data" :key="category.id" class="divide-x divide-y-2 divide-gray-300 odd:bg-white even:bg-gray-100">
                      <TableData :currentIndex="categoryIndex" :totalLength="categories.length" inputClass="text-center">
                        {{ categories.meta.from + categoryIndex }}
                      </TableData>
                      <TableData :currentIndex="categoryIndex" :totalLength="categories.length" inputClass="text-left">
                        {{ category.category_group_id ? category.category_group_id.name : null }}
                      </TableData>
                      <TableData :currentIndex="categoryIndex" :totalLength="categories.length" inputClass="text-left">
                        {{ category.name }}
                      </TableData>
                      <TableData :currentIndex="categoryIndex" :totalLength="categories.length" inputClass="text-left whitespace-pre-wrap">
                        {{ category.desc }}
                      </TableData>
                      <TableData :currentIndex="categoryIndex" :totalLength="categories.length" inputClass="text-center">
                        <div class="flex justify-center space-x-1">
                          <Button
                            type="button" class="bg-gray-300 hover:bg-gray-400 px-3 py-2 text-xs text-gray-800 flex space-x-1"
                            @click="onEditClicked(category)"
                          >
                            <PencilSquareIcon class="w-4 h-4"></PencilSquareIcon>
                            <span>
                                {{ $t('Edit') }}
                            </span>
                          </Button>
                          <Button
                            type="button" class="bg-red-300 hover:bg-red-400 px-3 py-2 text-xs text-red-800 flex space-x-1"
                            @click="onDeleteClicked(category)"
                          >
                            <TrashIcon class="w-4 h-4"></TrashIcon>
                            <span>
                                {{ $t('Delete') }}
                            </span>
                          </Button>
                        </div>
                      </TableData>
                      </tr>
                <tr v-if="!categories.data.length">
                  <td colspan="24" class="relative whitespace-nowrap py-4 pr-4 pl-3 text-sm font-medium sm:pr-6 lg:pr-8 text-center">
                      {{ $t('No Results Found') }}
                  </td>
                </tr>
              </tbody>
            </table>
            <Paginator v-if="categories.data.length" :links="categories.links" :meta="categories.meta"></Paginator>
          </div>
      </div>
    </div>
  </div>
  <Form
      v-if="showModal"
      :category="category"
      :categoryGroups="props.categoryGroups"
      :classname="props.classname"
      :type="type"
      :showModal="showModal"
      @modalClose="onModalClose"
  >
  </Form>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import Form from '@/Pages/Category/Form.vue';
import Paginator from '@/Components/Paginator.vue';
import SearchInput from '@/Components/SearchInput.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import { BackspaceIcon, MagnifyingGlassIcon, PencilSquareIcon, PlusIcon, TrashIcon } from '@heroicons/vue/20/solid';
import TableHead from '@/Components/TableHead.vue';
import TableData from '@/Components/TableData.vue';
import TableHeadSort from '@/Components/TableHeadSort.vue';
import { ref, onMounted } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { t } from '@/i18n';

const props = defineProps({
  categories: Object,
  categoryGroups: Object,
  classname: String,
})

const filters = ref({
  name: '',
  categoryGroups: [],
  sortKey: 'category',
  sortBy: true,
  numberPerPage: 100,
})
const showModal = ref(false)
const category = ref()
const type = ref('')
const toast = useToast()
const numberPerPageOptions = ref([])
const categoryGroupOptions = ref([])

onMounted(() => {
  categoryGroupOptions.value = props.categoryGroups.data
  numberPerPageOptions.value = [
    { id: 100, value: 100 },
    { id: 200, value: 200 },
    { id: 500, value: 500 },
    { id: 'All', value: t('All') },
  ]
  filters.value.numberPerPage = numberPerPageOptions.value[0]
})

function onCreateClicked() {
  type.value = 'create'
  category.value = null
  showModal.value = true
}

function onDeleteClicked(category) {
  const approval = confirm(t('Are you sure to delete :name?', { name: category.name }));
  if (!approval) {
      return;
  }
  router.delete('/categories/' + category.id, {
    onSuccess: () => {
      toast.success(t('Category deleted successfully'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to delete category'), { timeout: 3000 })
    }
  })
}

function onEditClicked(categoryValue) {
  type.value = 'update'
  category.value = categoryValue
  showModal.value = true
}

function onSearchFilterUpdated() {
  router.get('/categories', {
      ...filters.value,
      classname: props.classname,
      numberPerPage: filters.value.numberPerPage.id,
  }, {
      preserveState: true,
      replace: true,
  })
}

function resetFilters() {
  router.get('/categories?classname=' + props.classname)
}

function sortTable(sortKey) {
  // A new column starts ascending; the same column flips.
  filters.value.sortBy = filters.value.sortKey === sortKey ? !filters.value.sortBy : true
  filters.value.sortKey = sortKey
  onSearchFilterUpdated()
}

function onModalClose() {
  showModal.value = false
}

</script>