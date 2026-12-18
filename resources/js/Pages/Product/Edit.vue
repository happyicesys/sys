<template>
  <Head :title="$t('Edit Product')" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center justify-between gap-4">
        <h2 class="font-semibold text-lg sm:text-xl text-gray-800 leading-tight">
         {{ $t('Edit Product') }}
        </h2>
        <HistoryButton v-if="product" type="Product" :id="product.id" />
      </div>
    </template>

     <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
        <div class="shadow-sm ring-1 ring-black ring-opacity-5 p-5 mb-3">
          <form @submit.prevent="submit" id="submit">
            <div class="grid grid-cols-1 gap-y-3 gap-x-3 sm:grid-cols-6">
              <div class="sm:col-span-6 pb-3">
                <div class="mt-1 flex flex-col md:flex-row space-y-2 md:space-y-0 items-center">
                  <span class="h-28 w-28 overflow-hidden rounded-lg bg-gray-100">
                    <a :href="product.thumbnail.full_url" target="_blank" v-if="product && product.thumbnail">
                      <img class="h-28 w-28 rounded-lg object-contain bg-white border border-gray-200 p-1" :src="product.thumbnail.full_url" alt="" v-if="product && product.thumbnail"/>
                      <RectangleStackIcon class="h-28 w-28 text-gray-300"></RectangleStackIcon>
                    </a>
                  </span>
                  <input v-if="permissions.includes('update products')" type="file" @input="form.thumbnail = $event.target.files[0]" class="ml-5 rounded-md border border-gray-300 bg-white py-2 px-3 text-sm font-medium leading-4 text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"/>
                  <progress v-if="form.progress" :value="form.progress.percentage" max="100">
                    {{ form.progress.percentage }}%
                  </progress>
                  <span class="text-sm p-2 text-red-600">
                    {{ $t('* Image file, max 500kb') }}
                  </span>
                </div>
                <div class="text-sm text-red-600" v-if="form.errors.thumbnail">
                  {{ form.errors.thumbnail }}
                </div>
              </div>
              <div class="sm:col-span-2">
                <FormInput v-model="form.code" :error="form.errors.code" :disabled="!permissions.includes('update products')" required="true">
                  {{ $t('Code') }}
                </FormInput>
                <ProductCodeCheck v-if="!form.errors.code && permissions.includes('update products')" :code="form.code" :except-id="product?.id ?? null" :current="product?.code ?? null" @use="code => form.code = code" />
              </div>
              <div class="sm:col-span-4">
                <FormInput v-model="form.name" :error="form.errors.name" :disabled="!permissions.includes('update products')" required="true">
                  {{ $t('Name') }}
                </FormInput>
              </div>
              <div class="sm:col-span-6">
                <FormTextarea v-model="form.desc" :disabled="!permissions.includes('update products')" :error="form.errors.desc">
                  {{ $t('Desc') }}
                </FormTextarea>
              </div>
              <div class="sm:col-span-2">
                <FormInput v-model="form.measurement_count" :error="form.errors.measurement_count" :disabled="!permissions.includes('update products')">
                  {{ $t('Lowest Unit') }}
                </FormInput>
              </div>
              <div class="sm:col-span-2">
                <FormInput v-model="form.measurement_value" :error="form.errors.measurement_value" :disabled="!permissions.includes('update products')">
                  {{ $t('Volume/ Weight') }}
                </FormInput>
              </div>
              <div class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('UOM') }}
                </label>
                <MultiSelect
                  v-model="form.measurement_unit"
                  :options="measurementUnitOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="top"
                  class="mt-1"
                >
                </MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors.measurement_unit">
                  {{ form.errors.measurement_unit }}
                </div>
              </div>
              <!-- Only meaningful when this deployment has a CMS to pull from —
                   without one the self-system ledger is the only truth, so
                   there is no choice to offer (e.g. LSH). -->
              <div class="sm:col-span-2" v-if="isCmsUrlSet">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Qty in Warehouse from') }}
                </label>
                <MultiSelect
                  v-model="form.warehouse_qty_source"
                  :options="warehouseQtySourceOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="top"
                  class="mt-1"
                  :disabled="!permissions.includes('update products')"
                >
                </MultiSelect>
                <p class="mt-1 text-xs text-gray-500">
                  <b>{{ $t('CMS API') }}</b> {{ $t('= pulled from CMS by product code (vending fleet default).') }}
                  <b>{{ $t('Manual (self-system ledger)') }}</b> {{ $t('= you key incoming stock in Product Management › Warehouse Qty (self-system ledger); picks deduct it.') }}
                  {{ $t('New products: HIPL is CMS API, every other operator is the self-system ledger.') }}
                </p>
                <!-- Saved source only: the CMS item is for the product as saved. -->
                <CreateInCms
                  v-if="cmsItem.can_create && product.id && product.warehouse_qty_source === 'cms'"
                  :product="product"
                  :refer-id="cmsReferId"
                  @linked="id => cmsReferId = id"
                />
                <div class="text-sm text-red-600" v-if="form.errors.warehouse_qty_source">
                  {{ form.errors.warehouse_qty_source }}
                </div>
              </div>
              <div class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Operator') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <MultiSelect
                  v-model="form.operator_id"
                  :options="operatorOptions"
                  trackBy="id"
                  valueProp="id"
                  label="full_name"
                  :placeholder="$t('Select')"
                  open-direction="top"
                  class="mt-1"
                >
                </MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors.operator_id">
                  {{ form.errors.operator_id }}
                </div>
              </div>
              <div class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Category') }}
                </label>
                <MultiSelect
                  v-model="form.category_group_id"
                  @update:modelValue="onCategoryPicked"
                  :options="categoryGroupOptions"
                  trackBy="id"
                  valueProp="id"
                  label="full_name"
                  :placeholder="$t('Select')"
                  open-direction="top"
                  class="mt-1"
                >
                </MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors.category_group_id">
                  {{ form.errors.category_group_id }}
                </div>
              </div>
              <div class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('SubCategory') }}
                </label>
                <MultiSelect
                  v-model="form.category_id"
                  :options="subCategoryOptions"
                  trackBy="id"
                  valueProp="id"
                  label="full_name"
                  :placeholder="form.category_group_id?.id ? $t('Select') : $t('Choose a Category first')"
                  :disabled="!form.category_group_id?.id && !form.category_id?.id"
                  open-direction="top"
                  class="mt-1"
                >
                </MultiSelect>
                <div class="text-xs text-amber-700 mt-1" v-if="subCategoryMismatch(form.category_group_id, form.category_id)">
                  {{ $t('This SubCategory belongs to :category. Choose one under the Category above.', { category: form.category_id.group_name || '-' }) }}
                </div>
                <div class="text-sm text-red-600" v-if="form.errors.category_id">
                  {{ form.errors.category_id }}
                </div>
              </div>

              <div class="sm:col-span-6" v-if="form.id">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div>
                    <span>
                      {{ $t('Campaign Labels') }}
                    </span>
                    <!-- <span class="text-xs text-gray-500">
                      (Select one only)
                    </span> -->
                  </div>
                </label>

                <MultiSelect
                  v-model="form.tags"
                  :options="productTagOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                  mode="tags"
                >
                </MultiSelect>
              </div>
              <div class="sm:col-span-2">
                <label class="flex items-center space-x-2 text-sm font-medium text-gray-700 mt-5">
                  <input
                    type="checkbox"
                    v-model="form.is_healthier_choice"
                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                    :disabled="!permissions.includes('update products')"
                  />
                  <span>{{ $t('Is Healthier Choice') }}</span>
                </label>
              </div>
              <div class="sm:col-span-2">
                <label class="flex items-center space-x-2 text-sm font-medium text-gray-700 mt-5">
                  <input
                    type="checkbox"
                    v-model="form.is_halal"
                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                    :disabled="!permissions.includes('update products')"
                  />
                  <span>{{ $t('Is Halal') }}</span>
                </label>
              </div>
              <div class="sm:col-span-2">
                <label class="flex items-center space-x-2 text-sm font-medium text-gray-700 mt-5">
                  <input
                    type="checkbox"
                    v-model="form.is_parent_sku"
                    class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                    :disabled="!permissions.includes('update products')"
                  />
                  <span>{{ $t('Parent SKU (blind housing)') }}</span>
                </label>
                <p class="text-xs text-gray-400 mt-1">{{ $t('A housing holds no stock itself — bind its flavours & ratios below.') }}</p>
              </div>
              <div class="sm:col-span-2">
                <FormInput v-model="form.nutri_grade" :error="form.errors.nutri_grade" :disabled="!permissions.includes('update products')">
                  {{ $t('Nutri Grade') }}
                </FormInput>
              </div>
              <div class="sm:col-span-6" v-if="form.is_parent_sku && form.id">
                <FlavourBinding
                  v-if="isPersistedParentSku"
                  :product-id="form.id"
                  :parent-code="form.code"
                  :parent-name="form.name"
                  :parent-thumbnail="parentThumbnailUrl"
                  :initial-children="blindChildrenData"
                  :flavour-options="flavourOptionsData"
                />
                <p v-else class="text-xs text-amber-600 rounded-md bg-amber-50 border border-amber-200 p-2">
                  {{ $t('Save the product first (with “Parent SKU” ticked) — then you can bind its flavours here.') }}
                </p>
              </div>

              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-center">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900"> {{ $t('Unit Cost') }}</span>
                  </div>
                </div>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <FormInput v-model="form.unit_cost" :error="form.errors.unit_cost" required="true">
                  {{ $t('Unit Cost') }}
                  <span class="text-xs text-gray-500">
                    {{ $t('(before GST)') }}
                  </span>
                </FormInput>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <DatePicker v-model="form.date_from">
                  {{ $t('Start Date') }}
                  <span class="text-[9px]">
                    {{ $t('(Leave blank to start NOW)') }}
                  </span>
                </DatePicker>
              </div>
              <div class="sm:col-span-6 flex justify-start" v-if="form.id">
                <Button
                  type="button"
                  @click="addUnitCost"
                  class="bg-green-500 hover:bg-green-600 text-white"
                  :class="[
                    !form.unit_cost || isNaN(form.unit_cost) ?
                    'opacity-50 cursor-not-allowed' : ''
                    ]"
                  :disabled="!form.unit_cost || isNaN(form.unit_cost)"
                >
                  <PlusCircleIcon class="w-4 h-4"></PlusCircleIcon>
                  <span>
                    {{ $t('Add') }}
                  </span>
                </Button>
              </div>
              <div class="sm:col-span-6 flex flex-col mt-3" v-if="form.id">
                <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
                  <div class="inline-block min-w-full py-2 align-middle md:px-4 lg:px-6">
                    <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                      <table class="min-w-full divide-y divide-gray-300">
                        <thead class="bg-gray-50">
                          <tr>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              #
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Unit Cost') }} <br>
                              <span class="text-xs text-gray-500">
                                {{ $t('(before GST)') }}
                              </span>
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Start Date') }}
                            </th>
                            <th></th>
                          </tr>
                        </thead>
                        <tbody class="bg-white">
                          <tr v-for="(unitCost, unitCostIndex) in unitCosts" :key="unitCostIndex" :class="unitCostIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                              {{ unitCostIndex + 1 }}
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              <div class="flex flex-col items-center gap-1">
                                <span>{{ unitCost.cost ? unitCost.cost.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}</span>
                                <span
                                  v-if="unitCost.is_blended"
                                  class="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-2 py-0.5 text-[10px] font-semibold text-indigo-700"
                                  :title="$t('Ratio-weighted average of the blind flavours\' unit costs')"
                                >
                                  {{ $t('auto-generated from blind flavours') }}
                                </span>
                              </div>
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              {{ unitCost.date_from }}
                            </td>
                            <td class="whitespace-nowrap py-4 text-sm text-center">
                              <Button
                                v-if="!unitCost.is_blended"
                                class="bg-red-400 hover:bg-red-500 text-white"
                                @click.prevent="removeUnitCost(unitCost)"
                              >
                                <BackspaceIcon class="w-4 h-4"></BackspaceIcon>
                              </Button>
                              <span v-else class="text-[10px] text-gray-400 italic">{{ $t('auto') }}</span>
                            </td>
                          </tr>
                          <tr v-if="!unitCosts.length">
                            <td colspan="4" class="whitespace-nowrap py-4 text-sm font-medium text-black-600 text-center">
                              {{ $t('No Results Found') }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              </div>
              <!--
                Smart Freezer par. Capacity belongs to the SKU, not the cabinet: a box of cones and a
                tub of Magnum do not fit the same number in the same basket, so it is set once here
                and every freezer's channels take it from the planogram (FreezerChannelSync). Blank
                means nobody has measured it — the machine then shows "-" instead of a made-up par.
              -->
              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-center">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900"> {{ $t('Smart Freezer') }}</span>
                  </div>
                </div>
              </div>
              <!--
                One figure per basket width (Daniel, 2026-12-07): a narrower slot holds fewer. The
                planogram picks by how many physical slots the basket has; a blank 4 or 5 uses the
                3 figure. Baskets 1 and 4 and a shared slot halve it (ProductMappingItem).
              -->
              <div class="sm:col-span-6" v-if="form.id">
                <p class="block text-sm font-medium text-gray-700">{{ $t('Pieces per division, by divisions in the basket') }}</p>
                <div class="mt-1 grid grid-cols-3 gap-3 sm:max-w-lg">
                  <div v-for="field in freezerSlotQtyFields" :key="field.key">
                    <!-- "No" (Brian, 2026-12-08): a pack wider than a 4- or 5-division space cannot go in that basket. Stored as 0. -->
                    <template v-if="field.key !== 'freezer_slot_qty' && isNoFit(form[field.key])">
                      <p class="text-sm font-medium text-gray-700">{{ field.label }}</p>
                      <div class="mt-1 flex h-[38px] items-center justify-between gap-2 whitespace-nowrap rounded-md border border-red-300 bg-red-50 px-3 text-sm font-semibold text-red-700" :title="$t('This product does not fit a division of this basket.')">
                        <span>{{ $t('No') }}</span>
                        <button
                          v-if="permissions.includes('update products')"
                          type="button"
                          class="text-xs font-medium text-red-600 underline hover:text-red-800"
                          @click="form[field.key] = ''"
                        >{{ $t('Undo') }}</button>
                      </div>
                    </template>
                    <template v-else>
                      <FormInput
                        v-model="form[field.key]"
                        inputType="number"
                        :minValue="1"
                        :maxValue="999"
                        :placeholderStr="field.key === 'freezer_slot_qty' ? $t('e.g. :value', { value: 20 }) : (form.freezer_slot_qty ? String(form.freezer_slot_qty) : '')"
                        :error="form.errors[field.key]"
                        :disabled="!permissions.includes('update products')"
                      >
                        {{ field.label }}
                      </FormInput>
                      <button
                        v-if="field.key !== 'freezer_slot_qty' && permissions.includes('update products')"
                        type="button"
                        class="mt-1 text-xs text-gray-500 underline hover:text-red-600"
                        @click="form[field.key] = 0"
                      >{{ $t('No') }}</button>
                    </template>
                  </div>
                </div>
                <p class="mt-1 text-xs text-gray-500">
                  {{ $t('How many of this product fit in ONE division, when the basket has 3 (or fewer), 4 or 5 divisions. Used as the channel capacity on every Smart Freezer that carries it; leave blank until it has been counted.') }}
                  {{ $t('A blank 4 or 5 uses the 3-division number.') }}
                  {{ $t('No = the product does not fit that basket: the product mapping warns if it is placed there.') }}
                  {{ $t('Baskets 1 and 4 use half, and a division shared by two products half again.') }}
                </p>
              </div>

              <!--
                CityBox chiller par (Brian, 2026-09-21). Same rule as the freezer: capacity belongs to
                the SKU, and a chiller channel takes it when a mapping puts the product on a code — a
                product on two codes is two facings and gets it twice. CityBox's own par is not
                writable through their API and caps nothing, so ours is the planning number.
              -->
              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-center">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900"> {{ $t('Smart Chiller (CityBox)') }}</span>
                  </div>
                </div>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <FormInput
                  v-model="form.chiller_slot_qty"
                  inputType="number"
                  :minValue="1"
                  :maxValue="999"
                  :placeholderStr="$t('e.g. :value', { value: 5 })"
                  :error="form.errors.chiller_slot_qty"
                  :disabled="!permissions.includes('update products')"
                >
                  {{ $t('Pieces per chiller channel') }}
                </FormInput>
                <p class="mt-1 text-xs text-gray-500">
                  {{ $t('How many of this product fit in ONE chiller channel. Used as the channel capacity on every Smart Chiller mapping that carries it; leave blank until it has been counted.') }}
                </p>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <FormInput
                  v-model="form.shelf_life_days"
                  inputType="number"
                  :minValue="1"
                  :maxValue="3650"
                  :placeholderStr="$t('e.g. :value', { value: 180 })"
                  :error="form.errors.shelf_life_days"
                  :disabled="!permissions.includes('update products')"
                >
                  {{ $t('Shelf Life (days)') }}
                </FormInput>
                <p class="mt-1 text-xs text-gray-500">
                  {{ $t('How many days this product keeps. Leave blank for vending machine and Smart Freezer products.') }}
                </p>
              </div>

              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-center">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900"> {{ $t('Selling Price(s)') }}</span>
                  </div>
                </div>
              </div>
              <!-- CityBox-owned SKU: its prices are their price groups (OPS Pro 价格组), read-only here.
                   A group named RP1–RP5 is also that RP's selling price (CityboxPriceGroupSync). -->
              <div class="sm:col-span-6" v-if="form.id && isCityboxOwned">
                <p class="text-sm text-gray-500 text-center">
                  {{ $t('Set in the CityBox portal (OPS Pro → price groups). A group named RP1–RP5 is that Ref Price Type here. A chiller still charges the price its machine reports.') }}
                </p>
                <div class="mt-3 overflow-x-auto shadow ring-1 ring-black ring-opacity-5 md:rounded-lg" v-if="cityboxPriceGroups.length">
                  <table class="min-w-full divide-y divide-gray-300">
                    <thead class="bg-gray-50">
                      <tr>
                        <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('CityBox price group') }}</th>
                        <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('Ref Price Type') }}</th>
                        <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('Amount') }}</th>
                        <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('Synced') }}</th>
                      </tr>
                    </thead>
                    <tbody class="bg-white">
                      <tr v-for="(group, groupIndex) in cityboxPriceGroups" :key="group.group_id" :class="groupIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                        <td class="whitespace-nowrap px-3 py-2 text-sm text-center text-gray-900">{{ group.group_name }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-sm text-center font-semibold" :class="group.type ? 'text-gray-900' : 'text-gray-400'">
                          {{ group.type ? 'RP' + group.type : $t('not an RP') }}
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 text-sm text-center font-semibold text-gray-900">{{ priceMoney(group.price_cents) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-xs text-center text-gray-500">{{ auditTime(group.synced_at) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <p v-else class="mt-2 text-xs text-gray-400 text-center">{{ $t('This product is in no CityBox price group.') }}</p>
              </div>
              <div class="sm:col-span-3" v-if="form.id && !isCityboxOwned">
                <FormInput v-model="form.selling_price_amount" :error="form.errors.unit_cost" :placeholder="$t('Number')" required="true">
                  {{ $t('Amount') }}
                </FormInput>
              </div>
              <div class="sm:col-span-3" v-if="form.id && !isCityboxOwned">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Ref Price Type') }}
                </label>
                <MultiSelect
                  v-model="form.selling_price_type"
                  :options="priceTypeOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
              </div>
              <div class="sm:col-span-6 flex justify-start" v-if="form.id && !isCityboxOwned">
                <Button
                  type="button"
                  @click="addSellingPrice"
                  class="bg-green-500 hover:bg-green-600 text-white"
                  :class="[
                    !form.selling_price_amount || isNaN(form.selling_price_amount) || !form.selling_price_type ?
                    'opacity-50 cursor-not-allowed' : ''
                    ]"
                  :disabled="!form.selling_price_amount || isNaN(form.selling_price_amount) || !form.selling_price_type"
                >
                  <PlusCircleIcon class="w-4 h-4"></PlusCircleIcon>
                  <span>
                    {{ $t('Add') }}
                  </span>
                </Button>
              </div>
              <div class="sm:col-span-6 flex flex-col mt-3" v-if="form.id && !isCityboxOwned">
                <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
                  <div class="inline-block min-w-full py-2 align-middle md:px-4 lg:px-6">
                    <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                      <table class="min-w-full divide-y divide-gray-300">
                        <thead class="bg-gray-50">
                          <tr>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              #
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Amount') }}
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Ref Price Type') }}
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Last Updated') }}
                            </th>
                            <th></th>
                          </tr>
                        </thead>
                        <tbody class="bg-white">
                          <tr v-for="(sellingPrice, sellingPriceIndex) in sellingPrices" :key="sellingPriceIndex" :class="sellingPriceIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                              {{ sellingPriceIndex + 1 }}
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              {{ sellingPrice.id ? (sellingPrice.amount/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) : sellingPrice.amount }}
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              {{ sellingPrice.type }}
                            </td>
                            <!-- When this RP was set and by whom; "was" = the price it replaced. -->
                            <td class="whitespace-nowrap py-4 px-3 text-xs text-center text-gray-600">
                              <template v-if="sellingPrice.id">
                                <div>{{ auditTime(sellingPrice.set_at) }}</div>
                                <div class="text-blue-600 italic">{{ sellingPrice.set_by || $t('not recorded') }}</div>
                                <div v-if="sellingPrice.previous_amount !== null && sellingPrice.previous_amount !== undefined" class="text-gray-400">
                                  {{ $t('was :price', { price: priceMoney(sellingPrice.previous_amount) }) }}
                                </div>
                              </template>
                              <span v-else-if="!sellingPrice.id" class="text-amber-600">{{ $t('not saved yet') }}</span>
                            </td>
                            <td class="whitespace-nowrap py-4 text-sm text-center">
                              <Button
                                class="bg-red-400 hover:bg-red-500 text-white"
                                @click.prevent="removeSellingPrice(sellingPrice)"
                              >
                                <BackspaceIcon class="w-4 h-4"></BackspaceIcon>
                              </Button>
                            </td>
                          </tr>
                          <tr v-if="!sellingPrices.length">
                            <td colspan="5" class="whitespace-nowrap py-4 text-sm font-medium text-black-600 text-center">
                              {{ $t('No Results Found') }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              </div>
                <!-- Every change to this product's selling prices, newest first (user_logs, since 2026-07-18). -->
                <div class="sm:col-span-6" v-if="form.id && priceHistory.length">
                  <button type="button" class="text-sm font-medium text-indigo-600 hover:text-indigo-800" @click="showPriceHistory = !showPriceHistory">
                    {{ showPriceHistory ? $t('Hide price history (:count)', { count: priceHistory.length }) : $t('Show price history (:count)', { count: priceHistory.length }) }}
                  </button>
                  <div v-if="showPriceHistory" class="mt-2 overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                    <table class="min-w-full divide-y divide-gray-300">
                      <thead class="bg-gray-50">
                        <tr>
                          <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('When') }}</th>
                          <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('Ref Price Type') }}</th>
                          <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('Change') }}</th>
                          <th class="px-3 py-2 text-center text-xs font-semibold text-gray-900">{{ $t('By') }}</th>
                        </tr>
                      </thead>
                      <tbody class="bg-white">
                        <tr v-for="(h, hIndex) in priceHistory" :key="hIndex" :class="hIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                          <td class="whitespace-nowrap px-3 py-2 text-xs text-center text-gray-700">{{ auditTime(h.at) }}</td>
                          <td class="whitespace-nowrap px-3 py-2 text-xs text-center font-semibold text-gray-900">{{ h.type_name }}</td>
                          <td class="whitespace-nowrap px-3 py-2 text-xs text-center">
                            <span v-if="h.kind === 'changed'">
                              <span class="text-gray-400">{{ priceMoney(h.from) }}</span> → <span class="font-semibold text-gray-900">{{ priceMoney(h.to) }}</span>
                            </span>
                            <span v-else-if="h.kind === 'added'" class="text-green-700">{{ $t('added :price', { price: priceMoney(h.to) }) }}</span>
                            <span v-else class="text-red-600">{{ $t('removed :price', { price: priceMoney(h.from) }) }}</span>
                          </td>
                          <td class="whitespace-nowrap px-3 py-2 text-xs text-center text-blue-600 italic">{{ h.by || '-' }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-center">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900"> {{ $t('Translated Name') }}</span>
                  </div>
                </div>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Language') }}
                </label>
                <MultiSelect
                  v-model="form.language"
                  :options="languageOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
              </div>
              <div class="sm:col-span-3" v-if="form.id">
                <FormInput v-model="form.translated_name" :error="form.errors.translated_name">
                  {{ $t('Translated Name') }}
                </FormInput>
              </div>
              <div class="sm:col-span-6 flex justify-start" v-if="form.id">
                <Button
                  type="button"
                  @click="addLanguage"
                  class="bg-green-500 hover:bg-green-600 text-white"
                  :class="[
                    !form.translated_name ?
                    'opacity-50 cursor-not-allowed' : ''
                    ]"
                  :disabled="!form.translated_name"
                >
                  <PlusCircleIcon class="w-4 h-4"></PlusCircleIcon>
                  <span>
                    {{ $t('Add') }}
                  </span>
                </Button>
              </div>
              <div class="sm:col-span-6 flex flex-col mt-3" v-if="form.id">
                <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
                  <div class="inline-block min-w-full py-2 align-middle md:px-4 lg:px-6">
                    <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                      <table class="min-w-full divide-y divide-gray-300">
                        <thead class="bg-gray-50">
                          <tr>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              #
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Language') }}
                            </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                              {{ $t('Translated Name') }}
                            </th>
                            <th></th>
                          </tr>
                        </thead>
                        <tbody class="bg-white">
                          <tr v-for="(language, languageIndex) in languages" :key="languageIndex" :class="languageIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                              {{ languageIndex + 1 }}
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              {{ language.language }}
                            </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                              {{ language.name }}
                            </td>
                            <td class="whitespace-nowrap py-4 text-sm text-center">
                              <Button
                                class="bg-red-400 hover:bg-red-500 text-white"
                                @click.prevent="removeLanguage(languageIndex)"
                              >
                                <BackspaceIcon class="w-4 h-4"></BackspaceIcon>
                              </Button>
                            </td>
                          </tr>
                          <tr v-if="!languages.length">
                            <td colspan="4" class="whitespace-nowrap py-4 text-sm font-medium text-black-600 text-center">
                              {{ $t('No Results Found') }}
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              </div>
            </div>
            <div class="sm:col-span-6">
              <div class="flex space-x-1 mt-5 pt-5 justify-end">
                <Link :href="'/products'" class="inline-block">
                  <Button class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1">
                    <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                    <span>{{ $t('Back') }}</span>
                  </Button>
                </Link>

                <Button type="button" v-if="form.id && permissions.includes('update products')" @click="toggleActivateDeactivate" class="text-white" :class="[form.is_active ? 'bg-red-500 hover:bg-red-600' : 'bg-green-500 hover:bg-green-600']">
                  <div>
                    <span class="flex space-x-1 items-center" v-if="form.is_active">
                      <FolderMinusIcon class="w-4 h-4"></FolderMinusIcon>
                      <span>
                        {{ $t('Deactivate') }}
                      </span>
                    </span>
                    <span class="flex space-x-1 items-center" v-else>
                      <FolderPlusIcon class="w-4 h-4"></FolderPlusIcon>
                      <span>
                        {{ $t('Activate') }}
                      </span>
                    </span>
                  </div>
                </Button>
                <ReplicateProduct
                  v-if="form.id && permissions.includes('create products') && !isCityboxOwned && !product.is_parent_sku"
                  :product="product"
                  :operators="props.operatorOptions.data"
                />
                <Button type="submit" v-if="permissions.includes('update products')" class="bg-green-500 hover:bg-green-600 text-white flex space-x-1">
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    {{ $t('Save') }}
                  </span>
                </Button>
              </div>
            </div>
          </form>
        </div>
        <!-- Look-alike group: read only here, managed on Products → Look-alike Groups. -->
        <div v-if="product && product.id" class="mt-4 flex flex-wrap items-center gap-2 rounded-md border bg-white px-3 py-2 text-sm">
          <span class="font-semibold text-gray-700">{{ $t('Look-alike group') }}:</span>
          <template v-if="lookalikeGroup">
            <span class="rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-medium text-indigo-800">{{ lookalikeGroup.name }}</span>
            <span v-if="lookalikeGroup.others.length" class="text-gray-600">
              {{ $t('with :codes', { codes: lookalikeGroup.others.map(p => p.code).join(', ') }) }}
            </span>
          </template>
          <span v-else class="text-gray-500">{{ $t('None') }}</span>
          <Link href="/products/lookalike-groups" class="ml-auto text-sm font-medium text-indigo-600 hover:underline">{{ $t('Manage look-alike groups') }}</Link>
        </div>
        <FreezerAiTraining
          v-if="aiTraining && product && product.id"
          :product-id="product.id"
          :data="aiTraining"
        />
        <WelcomeSketch
          v-if="welcomeSketch && product && product.id"
          :product-id="product.id"
          :data="welcomeSketch"
        />
      </div>
    </div>
  </div>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import HistoryButton from '@/Components/HistoryButton.vue';
import DatePicker from '@/Components/DatePicker.vue';
import FormInput from '@/Components/FormInput.vue';
import ProductCodeCheck from '@/Components/Product/ProductCodeCheck.vue';
import FormTextarea from '@/Components/FormTextarea.vue';
import moment from 'moment';
import MultiSelect from '@/Components/MultiSelect.vue';
import ReplicateProduct from '@/Components/Product/ReplicateProduct.vue';
import CreateInCms from '@/Components/Product/CreateInCms.vue';
import FlavourBinding from '@/Pages/Product/FlavourBinding.vue';
import FreezerAiTraining from '@/Pages/Product/FreezerAiTraining.vue';
import WelcomeSketch from '@/Pages/Product/WelcomeSketch.vue';
import { ArrowUturnLeftIcon, BackspaceIcon, CheckCircleIcon, FolderMinusIcon, FolderPlusIcon, PlusCircleIcon, RectangleStackIcon } from '@heroicons/vue/20/solid';
import { ref, onMounted, watch, computed } from 'vue';
import { selectedId, subCategoriesFor, subCategoryMismatch, toSubCategoryOptions } from '@/utils/productSubCategory';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { Dropdown, Tooltip, Menu, vTooltip } from 'floating-vue';
import { t } from '@/i18n';

const props = defineProps({
    categories: Object,
    categoryGroups: Object,
    languageOptions: [Array, Object],
    measurementUnitOptions: Object,
    priceTypeOptions: Object,
    product: Object,
    sellingPriceHistory: { type: Array, default: () => [] },
    cityboxPriceGroups: { type: Array, default: () => [] },
    uoms: Object,
    type: String,
    operatorOptions: Object,
    permissions: [Array, Object],
    productTagOptions: Object,
    flavourOptions: Object,
    aiTraining: Object,
    welcomeSketch: Object,
    lookalikeGroup: { type: Object, default: null },
    cmsItem: { type: Object, default: () => ({ can_create: false, refer_id: null }) },
  })

// Product → Edit "Create in CMS": the CMS item id this product is linked to, updated after a create.
const cmsReferId = ref(props.cmsItem?.refer_id ?? null);

// Blind SKU: flavour-binding data (product-level).
const flavourOptionsData = computed(() => props.flavourOptions?.data ?? []);
const blindChildrenData = computed(() => props.product?.data?.blindChildren ?? []);
const parentThumbnailUrl = computed(() => props.product?.data?.thumbnail?.full_url ?? '');
// Only allow binding once is_parent_sku is persisted (the save endpoint requires it).
const isPersistedParentSku = computed(() => !!props.product?.data?.is_parent_sku);

const warehouseQtySourceOptions = ref([
  { id: 'cms', name: t('CMS API (pulled)') },
  { id: 'ledger', name: t('Manual (self-system ledger)') },
]);
const categoryOptions = ref([]);
const categoryGroupOptions = ref([]);
const measurementUnitOptions = ref([]);
const showUomModal = ref(false);
const uomOptions = ref([]);
const unitCosts = ref([]);
const form = ref(useForm(getDefaultForm()));
// SubCategory follows Category: only the chosen Category's sub-categories are offered, and
// changing the Category clears a sub-category that belongs to another one.
const subCategoryOptions = computed(() => subCategoriesFor(categoryOptions.value, form.value.category_group_id, form.value.category_id));
function onCategoryPicked(category) {
  const current = form.value.category_id;
  if (current?.id && current.group_id !== (category?.id ?? null)) {
    form.value.category_id = null;
  }
}
const languages = ref([]);
const languageOptions = ref([]);
const operatorCountry = usePage().props.auth.operatorCountry;
const operatorOptions = ref([]);
const operatorRole = usePage().props.auth.operatorRole;
const permissions = usePage().props.auth.permissions
const isCmsUrlSet = !!usePage().props.isCmsUrlSet
const priceTypeOptions = ref([]);
const product = ref([]);
const productTagOptions = ref([]);
const sellingPrices = ref([]);
const showPriceHistory = ref(false);
const priceHistory = computed(() => props.sellingPriceHistory ?? []);
const cityboxPriceGroups = computed(() => props.cityboxPriceGroups ?? []);

function auditTime(iso) {
  return iso ? moment(iso).format('YYMMDD hh:mm a') : '';
}

function priceMoney(cents) {
  if (cents === null || cents === undefined) return '';
  const exp = operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent;
  return (cents / Math.pow(10, operatorCountry.currency_exponent)).toLocaleString(undefined, { minimumFractionDigits: exp, maximumFractionDigits: exp });
}
// CityBox owns this SKU (their catalog created it, code = their product id), so a
// chiller charges whatever their API reports and Selling Price(s) is hidden. Unit
// Cost stays: that one is ours and still drives COGS/GP.
// 0 on a 4 / 5 figure = "No": too wide for that basket (Brian, 2026-12-08).
const isNoFit = (v) => v !== null && v !== undefined && v !== '' && Number(v) === 0;
const freezerSlotQtyFields = computed(() => [
  { key: 'freezer_slot_qty', label: t('3 divisions') },
  { key: 'freezer_slot_qty_4', label: t('4 divisions') },
  { key: 'freezer_slot_qty_5', label: t('5 divisions') },
]);
const isCityboxOwned = computed(() => !!props.product?.data?.is_citybox_owned);

// Opened from a freezer Product Mapping's "Not trained" chip (/products/{id}/edit#ai-training): the AI Training
// section renders only after the page has set itself up, so the browser's own jump to the hash finds nothing. Wait for
// it (3 s at most), then let the sections above settle before scrolling.
onMounted(() => {
  if (window.location.hash !== '#ai-training') return
  let tries = 0
  const timer = setInterval(() => {
    const el = document.getElementById('ai-training')
    if (!el && ++tries < 30) return
    clearInterval(timer)
    if (el) setTimeout(() => el.scrollIntoView({ block: 'start' }), 300)
  }, 100)
});

onMounted(() => {
  product.value = props.product.data ? props.product.data : {};
  categoryOptions.value = toSubCategoryOptions(props.categories.data);
  categoryGroupOptions.value = props.categoryGroups.data.map(categoryGroup => ({ id: categoryGroup.id, full_name: categoryGroup.name }));
  languageOptions.value = Object.entries(props.languageOptions).map(([id, name]) => ({ id, name }));
  measurementUnitOptions.value = Object.keys(props.measurementUnitOptions).map(measurementUnit => ({ id: measurementUnit, name: measurementUnit }));
  priceTypeOptions.value = Object.entries(props.priceTypeOptions).map(([id, name]) => ({ id, name }));
  productTagOptions.value = props.productTagOptions.data.map(tag => ({ id: tag.id, name: tag.name }));
  uomOptions.value = props.uoms.data.map(uom => ({ id: uom.id, name: uom.name }));
  operatorOptions.value = props.operatorOptions.data.map(operator => ({
    id: operator.id,
    full_name: operator.full_name,
  }));
  sellingPrices.value = product.value ? product.value.sellingPrices : [];
  unitCosts.value = product.value ? (Array.isArray(product.value.unitCosts) ? product.value.unitCosts : []) : [];
  languages.value = product.value ? (product.value.translated_names_json ? product.value.translated_names_json : []) : [];

  form.value = product.value ? useForm({
    ...product.value,
    category_id: categoryOptions.value.find(categoryOption => categoryOption.id === product.value.category_id),
    category_group_id: categoryGroupOptions.value.find(categoryGroupOption => categoryGroupOption.id === product.value.category_group_id),
    is_halal: product.value.is_halal ?? false,
    is_healthier_choice: product.value.is_healthier_choice ?? false,
    is_parent_sku: product.value.is_parent_sku ?? false,
    warehouse_qty_source: warehouseQtySourceOptions.value.find(o => o.id === (product.value.warehouse_qty_source || 'cms')) || warehouseQtySourceOptions.value[0],
    tags: product.value.tagBindings?.map(tagBinding => productTagOptions.value.find(productTagOption => productTagOption.id === tagBinding.tag.id)),
  }) : useForm(getDefaultForm());
});

watch(() => props.product, (newProduct) => {
  if (newProduct && newProduct.data) {
    const updatedProduct = newProduct.data;
    sellingPrices.value = updatedProduct.sellingPrices || [];
    unitCosts.value = Array.isArray(updatedProduct.unitCosts) ? updatedProduct.unitCosts : [];
    
    // Also update priceTypeOptions to show only available types
    priceTypeOptions.value = Object.entries(props.priceTypeOptions).map(([id, name]) => ({ id, name })).filter(priceTypeOption => {
      return !sellingPrices.value.some(sellingPrice => sellingPrice.type === parseInt(priceTypeOption.id));
    });
  }
}, { deep: true });

function getDefaultForm() {
  return {
    category_id: '',
    category_group_id: '',
    code: '',
    date_from: '',
    desc: '',
    name: '',
    thumbnail: '',
    is_inventory: 1,
    warehouse_qty_source: 'cms',
    is_commission: '',
    is_halal: '',
    is_healthier_choice: '',
    is_parent_sku: false,
    is_supermarket_fee: '',
    category_id: '',
    measurement_count: '',
    measurement_value: '',
    freezer_slot_qty: '',
    freezer_slot_qty_4: '',
    freezer_slot_qty_5: '',
    chiller_slot_qty: '',
    shelf_life_days: '',
    measurement_unit: '',
    nutri_grade: '',
    operator_id: '',
    selling_price_amount: '',
    selling_price_type: '',
    tags: [],
    unit_cost: '',
    date_from: '',
  };
}

function submit() {
  form.value.clearErrors();

  form.value
      .transform((data) => {
        return {
          ...data,
          category_id: selectedId(data.category_id),
          category_group_id: selectedId(data.category_group_id),
          measurement_unit: data.measurement_unit.id,
          operator_id: data.operator_id.id,
          warehouse_qty_source: (data.warehouse_qty_source && data.warehouse_qty_source.id) ? data.warehouse_qty_source.id : (data.warehouse_qty_source || 'cms'),
          unitCosts: unitCosts.value,
          languages: languages.value,
          sellingPrices: sellingPrices.value,
          tags: form.value.tags?.map(tag => tag.id),
        }
      })
      .post('/products/' + form.value.id + '/update', {
        onSuccess: () => {
          const toast = useToast();
          toast.success(t('Product updated successfully'));
        },
        preserveScroll: true,
        preserveState: true,
        replace: true,
      });
}

function toggleActivateDeactivate() {
  form.value.post('/products/' + form.value.id + '/toggle-activate-deactivate', {
    onSuccess: () => {
      const toast = useToast();
      toast.success(t('Product status updated successfully'));
    },
    preserveState: true,
    replace: true,
  });
}

function onUomModalClose() {
  showUomModal.value = false;
}

function addUnitCost() {
  if (!Array.isArray(unitCosts.value)) {
    unitCosts.value = [];
  }

  unitCosts.value.unshift({
    cost: form.value.unit_cost,
    date_from: form.value.date_from ? form.value.date_from : moment().format('YYYY-MM-DD'),
  });
}

function removeUnitCost(unitCost) {
  if (unitCost.id) {
    router.delete('/products/unit-costs/' + unitCost.id, {
      onSuccess: () => {
        const toast = useToast();
        toast.success(t('Unit cost deleted successfully'));
      },
      onError: (errors) => {
        const toast = useToast();
        toast.error(errors.unit_cost || t('Failed to delete unit cost'), { timeout: 8000 });
      },
      preserveState: true,
      replace: true,
    });
  } else {
    unitCosts.value.splice(unitCosts.value.indexOf(unitCost), 1);
  }
}

function addLanguage() {
  languages.value.push({
    id: form.value.language.id,
    language: form.value.language.name,
    name: form.value.translated_name,
  });
  form.value.language = '';
  form.value.translated_name = '';
}

function removeLanguage(key) {
  languages.value.splice(key, 1);
}

function addSellingPrice() {
  sellingPrices.value.push({
    amount: form.value.selling_price_amount,
    type: form.value.selling_price_type.id,
  });
  form.value.selling_price_amount = '';
  form.value.selling_price_type = '';
  priceTypeOptions.value = priceTypeOptions.value.filter(priceTypeOption => {
    return !sellingPrices.value.some(sellingPrice => sellingPrice.type === priceTypeOption.id);
  });
}

function removeSellingPrice(sellingPrice) {
  if (sellingPrice.id) {
    router.delete('/products/selling-prices/' + sellingPrice.id, {
      onSuccess: () => {
        const toast = useToast();
        toast.success(t('Selling price deleted successfully'));
      },
      preserveState: true,
      replace: true,
    });
  } else {
    sellingPrices.value.splice(sellingPrices.value.indexOf(sellingPrice), 1);
    priceTypeOptions.value = Object.entries(props.priceTypeOptions).map(([id, name]) => ({ id, name })).filter(priceTypeOption => {
      return !sellingPrices.value.some(sellingPrice => sellingPrice.type === priceTypeOption.id);
    });
  }
}

</script>