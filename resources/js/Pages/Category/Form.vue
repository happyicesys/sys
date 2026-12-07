<template>
  <Teleport to="body">
    <Modal :open="showModal" @modalClose="$emit('modalClose')">
      <template #header >
        <div class="flex flex-col md:flex-row space-x-2">
          <span class="text-gray-600" v-if="props.category">
            {{ $t('Editing Product SubCategory') }}
          </span>
          <span v-if="props.category">
            {{ props.category.name }}
          </span>
          <span class="text-gray-600" v-else>
            {{ $t('Create New Product SubCategory') }}
          </span>
        </div>
      </template>
      <template #default>
        <form @submit.prevent="submit" id="submit">
          <div class="grid grid-cols-1 gap-y-3 gap-x-3 sm:grid-cols-6">
            <div class="sm:col-span-6">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                {{ $t('Category') }}
              </label>
              <MultiSelect
                v-model="form.category_group_id"
                :options="categoryGroupOptions"
                trackBy="id"
                valueProp="id"
                label="name"
                :placeholder="$t('Select')"
                open-direction="bottom"
                class="mt-1"
              >
              </MultiSelect>
              <div class="text-sm text-red-600" v-if="form.errors.category_group_id">
                {{ form.errors.category_group_id }}
              </div>
            </div>
            <div class="sm:col-span-6">
              <FormInput v-model="form.name" :error="form.errors.name" required="true">
                {{ $t('Product SubCategory') }}
              </FormInput>
            </div>
            <div class="sm:col-span-6">
              <FormTextarea v-model="form.desc" :error="form.errors.desc">
                {{ $t('Desc') }}
              </FormTextarea>
            </div>
          </div>
          <div class="sm:col-span-6">
            <div class="flex space-x-1 mt-5 justify-end">
              <Button
                class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1"
                @click="$emit('modalClose')"
                form="submit"
              >
                <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                <span>
                  {{ $t('Back') }}
                </span>
              </Button>
              <Button type="submit" class="bg-green-500 hover:bg-green-600 text-white flex space-x-1">
                <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                <span>
                  {{ $t('Save') }}
                </span>
              </Button>
            </div>
          </div>
        </form>
      </template>
    </Modal>
  </Teleport>
</template>

<script setup>
import Button from '@/Components/Button.vue';
import FormInput from '@/Components/FormInput.vue';
import FormTextarea from '@/Components/FormTextarea.vue';
import Modal from '@/Components/Modal.vue';
import MultiSelect from '@/Components/MultiSelect.vue'
import { ArrowUturnLeftIcon, CheckCircleIcon } from '@heroicons/vue/20/solid';
import { useForm } from '@inertiajs/vue3';
import { ref, onMounted } from 'vue'
import { useToast } from "vue-toastification";
import { t } from '@/i18n';

const props = defineProps({
  category: Object,
  categoryGroups: Object,
  classname: String,
  type: String,
  showModal: Boolean,
})

const emit = defineEmits(['modalClose'])

const form = ref(
  useForm(getDefaultForm())
)
const categoryGroupOptions = ref([])
const toast = useToast()

onMounted(() => {
  categoryGroupOptions.value = props.categoryGroups.data
  form.value = props.category ? useForm(props.category) : useForm(getDefaultForm())
  if(props.type === 'create') {
    form.value.category_group_id = form.value.category_group_id ? form.value.category_group_id : ''
  }
})

function getDefaultForm() {
  return {
    name: '',
    desc: '',
    category_group_id: '',
  }
}

function submit() {
  form.value.clearErrors()

  if(props.type === 'create') {
    form.value
    .transform((data) => ({
      ...data,
      category_group_id: data.category_group_id.id,
      classname: props.classname,
    }))
    .post('/categories/create', {
      onSuccess: () => {
        toast.success(t("Category created successfully"), { timeout: 3000 })
        emit('modalClose')
      },
      onError: () => {
        toast.error(t("Failed to create category"), { timeout: 3000 })
      },
      preserveState: true,
      replace: true,
    })
  }

  if(props.type === 'update') {
    form.value
      .transform((data) => ({
        ...data,
        category_group_id: data.category_group_id.id,
        classname: props.classname,
      }))
      .post('/categories/' + form.value.id + '/update', {
      onSuccess: () => {
        toast.success(t("Category updated successfully"), { timeout: 3000 })
        emit('modalClose')
      },
      onError: () => {
        toast.error(t("Failed to update category"), { timeout: 3000 })
      },
      preserveState: true,
      replace: true,
    })
  }
}

</script>