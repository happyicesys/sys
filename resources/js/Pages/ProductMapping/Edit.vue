<template>
  <Head :title="$t('VM Edit')" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex flex-col md:flex-row md:items-center md:space-x-2 gap-1">
        <span class="text-gray-600" v-if="productMapping.data && productMapping.data.id">
          {{ $t('Editing') }}
        </span>
        <span v-if="productMapping.data && productMapping.data.id">
          {{ productMapping.data.name }}
        </span>
        <!--
          Mapping type badge. The same ProductMapping table powers all three
          planograms; this chip surfaces which editor mode the page is in.
          machine_type is set at create-time (Form.vue radio) and read-only here
          to keep channel_code formats consistent with what's already bound.
        -->
        <span
          v-if="productMapping.data && productMapping.data.id"
          class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold w-fit"
          :class="machineTypeBadge.class"
        >
          {{ $t(machineTypeBadge.label) }}
        </span>
        <!--
          Convert the mapping type. Vending→Smart seeds the basket grid from the
          channel codes already bound (see ProductMappingController::toggleSmart),
          so an existing planogram opens fully shaped. Confirm first — it swaps the
          whole editor mode.
        -->
        <!-- Hidden for chiller mappings: the freezer toggle does not apply to them
             (the server refuses it anyway; no button beats a refused click). -->
        <button
          v-if="productMapping.data && productMapping.data.id && productMapping.data.machine_type !== 'smart_chiller'"
          type="button"
          class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 w-fit"
          @click="convertMappingType"
        >
          {{ productMapping.data.is_smart ? $t('Convert to Vending') : $t('Convert to Smart Freezer') }}
        </button>
      </div>
    </template>
    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3 overflow-visible">
      <!-- mark1 owns a chiller's planogram since 2026-09-21; CityBox's Pre-Stock Setup is only
           the list their AI recognises, so a product mapped here must also exist on the machine
           over there (the machine's settings page flags any that do not). -->
      <div v-if="isSmartChiller" class="mt-4 rounded-md bg-indigo-50 border border-indigo-200 p-3 text-sm text-indigo-900">
        <span class="font-semibold">{{ $t('Smart Chiller planogram.') }}</span>
        {{ $t('Channel codes run') }} <b>101–599</b> {{ $t('— the first digit is the layer (101 = layer 1, slot 1). Only products in CityBox\'s catalogue can be selected, and each product must also be loaded on that machine in the CityBox portal, or their AI cannot recognise it.') }}
      </div>
      <div class="mt-6 flex flex-col overflow-visible">
        <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8 overflow-visible">
          <div class="shadow-sm ring-1 ring-black ring-opacity-5 overflow-visible p-5">
            <form @submit.prevent="submit" id="submit">
              <div class="grid grid-cols-1 gap-y-3 gap-x-3 sm:grid-cols-6">

                <div class="sm:col-span-6">
                  <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit"
                    :class="[productMapping.data.is_active ? 'bg-green-300' : 'bg-red-300']"
                    v-if="productMapping.data && productMapping.data.id"
                  >
                    <span v-if="productMapping.data.is_active">
                      {{ $t('Active') }}
                    </span>
                    <span v-if="!productMapping.data.is_active">
                      {{ $t('Not Active') }}
                    </span>
                  </div>
                </div>
                <div class="sm:col-span-6">
                  <FormInput v-model="form.name" :error="form.errors.name" required="true">
                    {{ $t('Name') }}
                  </FormInput>
                </div>
                <div class="sm:col-span-6">
                  <FormTextarea v-model="form.remarks" :error="form.errors.remarks">
                    {{ $t('Remarks') }}
                  </FormTextarea>
                </div>

                <div class="sm:col-span-6">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('Operator') }}
                  </label>
                  <MultiSelect
                    v-model="form.operator_id"
                    :options="operatorOptions.data"
                    trackBy="id"
                    valueProp="id"
                    label="name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  >
                  </MultiSelect>
                </div>
                <div class="sm:col-span-3">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('Upcoming Product Mapping') }}
                  </label>
                  <MultiSelect
                    v-model="form.upcoming_product_mapping_id"
                    :options="upcomingOptions"
                    trackBy="id"
                    valueProp="id"
                    label="name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  >
                  </MultiSelect>
                </div>
                <div class="sm:col-span-3">
                  <DatePicker
                    v-model="form.upcoming_product_mapping_start_date"
                    :isPreviousNextButton="false"
                    :disabled="!form.upcoming_product_mapping_id"
                  >
                    {{ $t('Upcoming Product Mapping Start Date') }}
                  </DatePicker>
                  <p class="mt-1 text-xs text-gray-500">
                    {{ form.upcoming_product_mapping_id
                      ? $t('When the upcoming product mapping is scheduled to start.')
                      : $t('Select an upcoming product mapping first.') }}
                  </p>
                  <div class="text-sm text-red-600" v-if="form.errors.upcoming_product_mapping_start_date">
                    {{ form.errors.upcoming_product_mapping_start_date }}
                  </div>
                </div>

                <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
                  <div class="relative">
                    <div class="absolute inset-0 flex items-center" aria-hidden="true">
                      <div class="w-full border-t border-gray-300"></div>
                    </div>
                    <div class="relative flex justify-center ">
                      <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded-md"> {{ $t('Attachment(s)') }} </span>
                    </div>
                  </div>
                </div>

                <div class="sm:col-span-6">
                  <AttachmentListProductMapping
                    :items="productMapping.data.attachments"
                    :priceTypeOptions="priceTypeOptions"
                  >
                  </AttachmentListProductMapping>
                </div>

                <div class="sm:col-span-6">
                  <UploadFileInput
                    :endpoint="'/product-mappings/' + productMapping.data.id + '/upload-attachments'"
                  >
                  </UploadFileInput>
                </div>
                <div class="sm:col-span-6">
                  <DropzoneFileInput :endpoint="'/product-mappings/' + productMapping.data.id + '/upload-attachments'"></DropzoneFileInput>
                </div>

                <!-- Mock menu screen (Brian, 2026-12-11): how a machine on this mapping would draw its menu, from the SAVED
                     mapping at RP2 unless another RP is picked; redrawn after every save. Not for chillers: no app of ours
                     draws their menu. -->
                <div class="sm:col-span-6 pt-2 md:pt-5" v-if="form.id && !isSmartChiller">
                  <MenuScreenPreview
                    :items="productMapping.data.productMappingItems || []"
                    :isSmart="!!productMapping.data.is_smart"
                    :basketLayout="productMapping.data.basket_layout_json || []"
                    :preview="menuPreview"
                    :priceTypeOptions="props.priceTypeOptions"
                  />
                </div>

                <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
                  <div class="relative">
                    <div class="absolute inset-0 flex items-center" aria-hidden="true">
                      <div class="w-full border-t border-gray-300"></div>
                    </div>
                    <div class="relative flex justify-center">
                      <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded-md">
                        {{ form.is_smart ? $t('Smart Freezer Basket Layout') : $t('Vend Channels Product Mapping') }}
                      </span>
                    </div>
                  </div>
                </div>

                <!-- Mapped products with no selling price (MissingSellingPrices, Brian 2026-12-05): a freezer shows such a
                     tile as "Unavailable" and it cannot be bought; a vending machine on Server Price sells it at the
                     board price. A warning, never a block: the price is set on Product → Edit. -->
                <div class="sm:col-span-6" v-if="form.id && missingPriceItems.length">
                  <div class="flex items-start gap-2 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800 ring-1 ring-red-200">
                    <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 flex-none" />
                    <div class="min-w-0 flex-1">
                      <div class="flex flex-wrap items-center gap-2 font-semibold">
                        {{ tc(':count product has no selling price|:count products have no selling price', missingPriceItems.length) }}
                        <span
                          v-for="rp in missingPriceTypes"
                          :key="rp"
                          class="inline-flex rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white"
                          :title="$t('The Sites of the machines on this mapping sell at this price type')"
                        >{{ rp }}</span>
                      </div>
                      <div class="mt-0.5 text-red-700">
                        {{ form.is_smart
                          ? $t('The freezer shows these as “Unavailable” and customers cannot buy them. Set the price on Product → Edit; the freezer reads it at once.')
                          : $t('Machines on Server Price cannot sell these at a server price. Set the price on Product → Edit.') }}
                      </div>
                      <ul class="mt-2 space-y-1">
                        <li v-for="m in missingPriceItems" :key="m.product_id" class="flex flex-wrap items-center gap-x-2 gap-y-1">
                          <span class="inline-flex rounded bg-white px-1.5 py-px text-xs font-semibold ring-1 ring-red-200">{{ m.channel_codes.join(', ') }}</span>
                          <span class="font-medium">{{ m.code }}</span>
                          <span class="truncate">{{ m.name }}</span>
                          <span class="inline-flex rounded border border-red-300 bg-white px-1.5 py-px text-xs font-semibold text-red-700">
                            {{ m.missing.length
                              ? $t('No :types price', { types: m.missing.join(', ') })
                              : $t('No price') }}
                          </span>
                          <span v-if="!m.has_any_price" class="text-xs text-red-600">{{ $t('No price at all') }}</span>
                          <a
                            :href="'/products/' + m.product_id + '/edit'"
                            target="_blank"
                            class="text-xs font-semibold text-indigo-700 underline hover:text-indigo-900"
                          >{{ $t('Set price') }}</a>
                        </li>
                      </ul>
                    </div>
                  </div>
                </div>

                <!-- Mapped products the freezer AI cannot recognise yet (FreezerAiTrainingStatus, Brian 2026-12-07): never
                     trained by the service provider, photos never sent, or still waiting for approval. A warning, never a
                     block: a new SKU may be mapped before it is trained. Fixed on Product → Edit → Smart Freezer AI Training. -->
                <div class="sm:col-span-6" v-if="form.id && form.is_smart && aiTrainingItems.length">
                  <div class="flex items-start gap-2 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
                    <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 flex-none" />
                    <div class="min-w-0 flex-1">
                      <div class="font-semibold">
                        {{ tc(':count product is not trained for the freezer AI yet|:count products are not trained for the freezer AI yet', aiTrainingItems.length) }}
                      </div>
                      <div class="mt-0.5 text-amber-800">
                        {{ $t('The freezer still sells them, but its AI cannot recognise them, so it cannot check what the customer took. Submit the photos on Product → Edit → Smart Freezer AI Training.') }}
                      </div>
                      <ul class="mt-2 space-y-1">
                        <li v-for="m in aiTrainingItems" :key="m.product_id" class="flex flex-wrap items-center gap-x-2 gap-y-1">
                          <span class="inline-flex rounded bg-white px-1.5 py-px text-xs font-semibold ring-1 ring-amber-200">{{ m.channel_codes.join(', ') }}</span>
                          <span class="font-medium">{{ m.code }}</span>
                          <span class="truncate">{{ m.name }}</span>
                          <span
                            class="inline-flex rounded border px-1.5 py-px text-xs font-semibold"
                            :class="aiTrainingChipClass(m.state)"
                            :title="aiTrainingInfo(m.state) ? $t(aiTrainingInfo(m.state).hint) : ''"
                          >{{ aiTrainingInfo(m.state) ? $t(aiTrainingInfo(m.state).label) : m.state }}</span>
                          <a
                            :href="aiTrainingUrl(m.product_id)"
                            target="_blank"
                            class="text-xs font-semibold text-indigo-700 underline hover:text-indigo-900"
                          >{{ $t('Open AI Training') }}</a>
                        </li>
                      </ul>
                    </div>
                  </div>
                </div>

                <!--
                  Smart-freezer planogram editor. Drives the SAME backend endpoints
                  the vending row below uses (POST /items/create, DELETE /items/{id}),
                  so storage in product_mapping_items is identical (channel_code is
                  already varchar). Basket layout shape persists on save via
                  form.basket_layout_json. Vending UI below is unchanged.
                -->
                <div class="sm:col-span-6" v-if="form.id && form.is_smart">
                  <SmartFreezerLayout
                    :productMappingId="form.id"
                    :products="productOptions"
                    :productMappingItems="productMappingItems"
                    :basketLayout="form.basket_layout_json || []"
                    :lookalikeGroups="lookalikeGroups"
                    :missingPrices="missingPriceItems"
                    :aiTrainingStates="aiTrainingStates"
                    @layout-changed="onSmartLayoutChanged"
                    @items-changed="onSmartItemsChanged"
                  />
                </div>

                <div class="sm:col-span-1" v-if="form.id && !form.is_smart && !isSmartChiller">
                  <label class="flex justify-start text-sm font-medium text-gray-700">{{ $t('Display Sequence') }}</label>
                  <select v-model="form.sequence" class="mt-1 block w-full rounded-md border-gray-300">
                    <option v-for="n in productMappingItems.length + 1" :key="n" :value="n">{{ n }}</option>
                  </select>
                </div>
                <div class="sm:col-span-1" v-if="form.id && !form.is_smart">
                  <FormInput v-model="form.channel_code" :error="form.errors.channel_code" :placeholderStr="$t('Channel ID')">
                    {{ $t('Channel ID') }}
                  </FormInput>
                </div>
                <div class="sm:col-span-3" v-if="form.id && !form.is_smart">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('Product') }}
                  </label>
                  <MultiSelect
                    v-model="form.product_id"
                    :options="productOptions"
                    trackBy="id"
                    valueProp="id"
                    label="full_name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  >
                  </MultiSelect>
                  <div class="text-sm text-red-600" v-if="form.errors.product_id">
                    {{ form.errors.product_id }}
                  </div>
                </div>

                <div class="sm:col-span-1" v-if="form.id && !form.is_smart">
                  <Button
                    type="button"
                    @click.prevent="bindProductMappingItem()"
                    class="bg-green-500 hover:bg-green-600 text-white flex space-x-1 sm:mt-6"
                    :class="[!form.channel_code || !form.product_id ? 'opacity-50 cursor-not-allowed' : '']"
                    :disabled="!form.channel_code || !form.product_id"
                  >
                    <PlusCircleIcon class="w-4 h-4"></PlusCircleIcon>
                    <span>
                      {{ $t('Add') }}
                    </span>
                  </Button>
                </div>

                <div class="sm:col-span-6 flex flex-col mt-3" v-if="form.id && !form.is_smart">
                  <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
                    <div class="inline-block min-w-full py-2 align-middle md:px-4 lg:px-6">
                      <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg pb-24">
                        <table class="min-w-full divide-y divide-gray-300">
                          <thead class="bg-gray-50" @click.capture="preventHashNav">
                            <tr>
                              <!-- <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                #
                              </th> -->
                              <!-- A chiller has no APK menu, so a display sequence means nothing there (Brian, 2026-09-23). -->
                              <TableHeadSort
                                v-if="!isSmartChiller"
                                modelName="sequence"
                                :sortKey="form.sortKey"
                                :sortBy="form.sortBy"
                                @sort-table="sortTable('sequence')"
                              >
                                {{ $t('Display Sequence') }}
                              </TableHeadSort>
                              <TableHeadSort
                                modelName="channel_code"
                                :sortKey="form.sortKey"
                                :sortBy="form.sortBy"
                                @sort-table="sortTable('channel_code')"
                              >
                                {{ $t('Channel Code') }}
                              </TableHeadSort>
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                {{ $t('Thumbnail') }}
                              </th>
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                {{ $t('Product') }}
                              </th>
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                {{ $t('Category') }}
                              </th>
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                {{ $t('SubCategory') }}
                              </th>
                              <!-- Capacity per SKU (Brian, 2026-09-22): Default Capacity = the product's
                                   chiller_slot_qty (Product → Edit); Real Capacity (was "Reality") = this mapping's override,
                                   saved with the page's Save. Blank = use the default. -->
                              <th v-if="isSmartChiller" scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" :title="$t('From Product → Edit → Smart Chiller (read-only here)')">
                                {{ $t('Default') }}<br>{{ $t('Capacity') }}
                              </th>
                              <th v-if="isSmartChiller" scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" :title="$t('Pieces this channel really holds, for this mapping only; blank uses the Default Capacity')">
                                {{ $t('Real') }}<br>{{ $t('Capacity') }}
                              </th>
                              <!-- <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                Server Price ({{ operatorCountry.currency_symbol }}) <br>
                                <MultiSelect
                                    v-model="form.selling_price_type"
                                    :options="priceTypeOptions"
                                    trackBy="id"
                                    valueProp="id"
                                    label="name"
                                    placeholder="Select"
                                    open-direction="bottom"
                                    class="mt-1 w-full min-w-36"
                                    @selected="onSellingPriceChanged"
                                  >
                                  </MultiSelect>

                              </th> -->
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                {{ $t('Action') }}
                              </th>
                            </tr>
                          </thead>
                          <tbody class="bg-white">
                            <template
                                v-for="(productMappingItem, idx) in productMappingItems"
                                :key="productMappingItem.id ?? productMappingItem.channel_code ?? idx"
                              >
                            <tr
                                :class="[
                                  (productMappingItem.product && productMappingItem.product.is_parent_sku) ? '!bg-indigo-50 border-t-2 border-indigo-200' : (idx % 2 === 0 ? undefined : 'bg-gray-50'),
                                  // Chiller: a bold rule where the layer changes (301 → 401), so the
                                  // table reads shelf by shelf like the cabinet does.
                                  startsNewLayer(idx) ? 'border-t-4 border-gray-700' : '',
                                ]"
                              >
                              <td v-if="!isSmartChiller" class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center" :class="[(productMappingItem.product && productMappingItem.product.is_parent_sku) ? 'border-l-4 border-indigo-400' : '']">
                                <select v-model="productMappingItem.sequence" @change="onSequenceChanged(productMappingItem)">
                                  <option :value="null"></option>
                                  <option v-for="n in productMappingItems.length" :key="n" :value="n">{{ n }}</option>
                                </select>
                              </td>
                              <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                                <!-- Chiller: the code is typed in place ("101a" reads as 101A), the table
                                     re-sorts 5 s after the last keystroke, and a duplicate or a whole/split
                                     clash (101 with 101A) is flagged here and blocks Save. Applied on Save. -->
                                <template v-if="isSmartChiller">
                                  <input
                                    type="text" maxlength="4"
                                    :value="productMappingItem.channel_code"
                                    @input="onChannelCodeInput(productMappingItem, $event.target.value)"
                                    @blur="onChannelCodeBlur(productMappingItem)"
                                    class="w-20 rounded-md text-center text-sm font-semibold focus:ring-indigo-500"
                                    :class="channelCodeProblems[productMappingItem.channel_code] ? 'border-red-500 bg-red-50 text-red-700 focus:border-red-500' : 'border-gray-300 focus:border-indigo-500'"
                                    :title="$t('Save the page to apply')"
                                  />
                                  <div v-if="channelCodeProblems[productMappingItem.channel_code]" class="mt-1 text-xs text-red-600 whitespace-normal max-w-[9rem] mx-auto">
                                    {{ channelCodeProblems[productMappingItem.channel_code] }}
                                  </div>
                                </template>
                                <template v-else>{{ productMappingItem.channel_code }}</template>
                              </td>
                              <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                                <div class="flex justify-center">
                                  <img class="h-24 w-24 md:h-20 md:w-20 rounded-lg object-contain bg-white border border-gray-200 p-1" :src="productMappingItem.product.thumbnail.full_url" alt="" v-if="productMappingItem.product && productMappingItem.product.thumbnail"/>
                                </div>
                              </td>
                              <td class="py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-left">
                                <span v-if="productMappingItem.product.code">
                                  {{ productMappingItem.product.code }} -
                                </span>
                                <span>
                                  {{ productMappingItem.product.name }}
                                </span>
                                <a
                                  v-if="productMappingItem.product && missingPriceFor(productMappingItem.product.id)"
                                  :href="'/products/' + productMappingItem.product.id + '/edit'"
                                  target="_blank"
                                  class="ml-1 inline-flex rounded border border-red-300 bg-red-50 px-1.5 py-px text-xs font-semibold text-red-700 hover:underline"
                                  :title="$t('Click to set the price on Product → Edit')"
                                >
                                  {{ missingPriceFor(productMappingItem.product.id).missing.length
                                    ? $t('No :types price', { types: missingPriceFor(productMappingItem.product.id).missing.join(', ') })
                                    : $t('No price') }}
                                </a>
                              </td>
                              <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                                <span v-if="productMappingItem.product.category && productMappingItem.product.categoryGroup">
                                  {{ productMappingItem.product.categoryGroup.name }}
                                </span>
                              </td>
                              <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                                <span v-if="productMappingItem.product.category">
                                  {{ productMappingItem.product.category.name }}
                                </span>
                              </td>
                              <td v-if="isSmartChiller" class="whitespace-nowrap py-4 pl-4 pr-3 text-sm text-gray-700 sm:pl-6 text-center">
                                {{ productMappingItem.product && productMappingItem.product.chiller_slot_qty ? productMappingItem.product.chiller_slot_qty : '-' }}
                              </td>
                              <td v-if="isSmartChiller" class="whitespace-nowrap py-4 pl-4 pr-3 text-sm text-gray-900 sm:pl-6 text-center">
                                <input
                                  type="number" min="0" max="999" step="1"
                                  :value="realityShown(productMappingItem, idx)"
                                  @input="onRealityInput(productMappingItem, idx, $event.target.value)"
                                  @blur="onRealityBlur(productMappingItem, idx)"
                                  placeholder="-"
                                  class="w-20 rounded-md border-gray-300 text-center text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                  :class="isCapacityOverridden(productMappingItem) ? 'bg-amber-50 border-amber-300 font-semibold' : ''"
                                  :title="$t('Pre-filled with the product\'s default; type a different number to override. Save the page to apply.')"
                                />
                              </td>
                              <!-- <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                                <span v-if="form.selling_price_type && productMappingItem.product && productMappingItem.product.sellingPrices">
                                  {{((productMappingItem.product.sellingPrices[0].amount)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                                </span>
                              </td> -->
                              <td class="whitespace-nowrap py-4 text-sm text-center">
                                <Button
                                  class="bg-red-400 hover:bg-red-500 text-white"
                                  @click="unbindProductMappingItem(productMappingItem)"
                                >
                                  <BackspaceIcon class="w-4 h-4"></BackspaceIcon>
                                </Button>
                              </td>
                            </tr>
                            <tr
                              v-if="productMappingItem.product && productMappingItem.product.is_parent_sku"
                              class="!bg-indigo-50 border-b-2 border-indigo-200"
                            >
                              <td colspan="7" class="border-l-4 border-indigo-400 px-6 pb-3 pt-0">
                                <div class="pl-8 text-left">
                                  <div class="flex items-center justify-between flex-wrap gap-2">
                                    <span class="text-xs font-semibold text-indigo-700">
                                      {{ $t('↳ Blind flavours of :code (:count)', { code: productMappingItem.product.code, count: (productMappingItem.product.blindChildren || []).length }) }}
                                    </span>
                                    <Link :href="'/products/' + productMappingItem.product.id + '/edit'" class="text-[11px] text-indigo-600 hover:text-indigo-800 underline">
                                      {{ $t('Edit on product →') }}
                                    </Link>
                                  </div>
                                  <div v-if="(productMappingItem.product.blindChildren || []).length" class="mt-1.5 flex flex-wrap gap-1.5">
                                    <span
                                      v-for="child in productMappingItem.product.blindChildren"
                                      :key="child.id"
                                      class="inline-flex items-center gap-1.5 rounded-full bg-white ring-1 ring-indigo-200 py-0.5 pl-0.5 pr-2 text-[11px] font-medium text-indigo-700"
                                    >
                                      <img
                                        v-if="child.child_product && child.child_product.thumbnail_url"
                                        :src="child.child_product.thumbnail_url"
                                        class="h-8 w-8 rounded-md object-contain bg-white p-0.5 ring-1 ring-indigo-200 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition"
                                        alt=""
                                        :title="$t('Click to enlarge')"
                                        @click="openImagePreview(child)"
                                      />
                                      <span v-else class="h-8 w-8 rounded-md bg-indigo-100"></span>
                                      {{ child.child_product ? (child.child_product.code + ' - ' + child.child_product.name) : $t('Flavour') }}
                                      <span class="text-indigo-500">{{ child.weight_pct }}%</span>
                                    </span>
                                  </div>
                                  <p v-else class="mt-1 text-[11px] text-amber-600">
                                    {{ $t('No flavours bound yet — set them in Product → Edit.') }}
                                  </p>
                                </div>
                              </td>
                            </tr>
                            </template>
                            <tr v-if="!productMappingItems.length">
                              <td colspan="7" class="whitespace-nowrap py-4 text-sm font-medium text-gray-600 text-center">
                                {{ $t('No Records Found') }}
                              </td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div class="sm:col-span-6 mt-5 ">
                <div class="flex justify-between">
                  <div class="flex space-x-1 justify-start">
                    <Button type="button" class="bg-blue-500 hover:bg-blue-600 text-white flex space-x-1" v-if="form.id" @click="replicateProductMapping()">
                      <DocumentDuplicateIcon class="w-4 h-4"></DocumentDuplicateIcon>
                      <span>
                        {{ $t('Replicate') }}
                      </span>
                    </Button>

                    <Button type="button" v-if="form.id" @click="toggleActivateDeactivate" class="text-white" :class="[form.is_active ? 'bg-red-500 hover:bg-red-600' : 'bg-green-500 hover:bg-green-600']">
                      <div>
                        <span class="flex flex-col space-y-1" v-if="form.is_active">
                          <span class="flex space-x-1 items-center">
                            <FolderMinusIcon class="w-4 h-4"></FolderMinusIcon>
                            <span>
                              {{ $t('Deactivate') }}
                            </span>
                          </span>
                          <span class="text-xs">
                            {{ $t('(Product Mapping(s) still Binded)') }}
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
                  </div>

                  <div class="flex space-x-1 justify-end">
                    <Link :href="'/product-mappings'">
                      <Button
                        type="button" class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1 h-full"
                      >
                        <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                        <span>
                          {{ $t('Back') }}
                        </span>
                      </Button>
                    </Link>

                    <Button type="submit" class="bg-green-500 hover:bg-green-600 text-white flex space-x-1">
                      <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                      <span>
                        {{ $t('Save') }}
                      </span>
                    </Button>
                  </div>
                </div>

              </div>
            </form>
          </div>
        </div>
      </div>
    </div>

    <!-- Flavour thumbnail enlarge popup -->
    <ImagePreviewModal
      :open="imagePreview.open"
      :url="imagePreview.url"
      :title="imagePreview.title"
      @close="imagePreview.open = false"
    />
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import AttachmentListProductMapping from '@/Components/AttachmentListProductMapping.vue';
import Button from '@/Components/Button.vue';
import DatePicker from '@/Components/DatePicker.vue';
import DropzoneFileInput from '@/Components/DropzoneFileInput.vue';
import FormInput from '@/Components/FormInput.vue';
import FormTextarea from '@/Components/FormTextarea.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import ImagePreviewModal from '@/Components/ImagePreviewModal.vue';
import MenuScreenPreview from '@/Components/ProductMapping/MenuScreenPreview.vue';
import SmartFreezerLayout from '@/Pages/ProductMapping/SmartFreezerLayout.vue';
import { aiTrainingChipClass, aiTrainingInfo, aiTrainingUrl } from '@/utils/freezerAiTraining';
import TableHeadSort from '@/Components/TableHeadSort.vue';
import UploadFileInput from '@/Components/UploadFileInput.vue';
import { ArrowUturnLeftIcon, BackspaceIcon, CheckCircleIcon, DocumentDuplicateIcon, ExclamationTriangleIcon, FolderMinusIcon, FolderPlusIcon, PlusCircleIcon } from '@heroicons/vue/20/solid';
import { ref, onMounted, computed, watch } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { t, tk, tc } from '@/i18n';

const props = defineProps({
  priceTypeOptions: Object,
  products: Object,
  productMapping: Object,
  operatorOptions: Object,
  upcomingProductMappingOptions: Object,
  lookalikeGroups: { type: Array, default: () => [] },
  // MissingSellingPrices::forMapping: { price_types: ['RP2'], items: [{ product_id, code, name, channel_codes, missing, has_any_price }] }
  missingPrices: { type: Object, default: () => ({ price_types: [], items: [] }) },
  menuPreview: { type: Object, default: () => ({ default_type: 2, prices: {}, site_types: [] }) },
  // FreezerAiTrainingStatus::forMapping: { items: [{ product_id, code, name, channel_codes, state }], states: { [productId]: state } }
  aiTraining: { type: Object, default: () => ({ items: [], states: {} }) },
})

const aiTrainingItems = computed(() => props.aiTraining?.items || [])
const aiTrainingStates = computed(() => props.aiTraining?.states || {})

const missingPriceItems = computed(() => props.missingPrices?.items || [])
const missingPriceTypes = computed(() => props.missingPrices?.price_types || [])
const missingPriceByProduct = computed(() => new Map(missingPriceItems.value.map(m => [Number(m.product_id), m])))
function missingPriceFor(productId) {
  return missingPriceByProduct.value.get(Number(productId)) || null
}

const emit = defineEmits(['modalClose'])

// A CityBox chiller planogram: 3-digit codes 101-599, CityBox SKUs only.
const isSmartChiller = computed(() => props.productMapping?.data?.machine_type === 'smart_chiller')

// Header chip. Keyed off machine_type, NOT is_smart — is_smart is true only for
// smart_freezer, so a chiller used to fall through to the "Vending Machine"
// label (Brian, 2026-09-22). Labels match Vend::MACHINE_TYPE_MAPPINGS.
const MACHINE_TYPE_BADGES = {
  smart_freezer: { label: tk('Smart Freezer'), class: 'bg-indigo-600 text-white' },
  smart_chiller: { label: tk('Smart Chiller (CityBox)'), class: 'bg-emerald-600 text-white' },
  vending_machine: { label: tk('Vending Machine'), class: 'bg-slate-200 text-slate-800' },
}
const machineTypeBadge = computed(
  () => MACHINE_TYPE_BADGES[props.productMapping?.data?.machine_type] ?? MACHINE_TYPE_BADGES.vending_machine
)

const form = ref(
  useForm(getDefaultForm())
)
const operatorCountry = usePage().props.auth.operatorCountry
const priceTypeOptions = ref([])
const productOptions = ref([])
const productMappingItems = ref([])
const upcomingOptions = ref([])
// Flavour thumbnail enlarge popup
const imagePreview = ref({ open: false, url: '', title: '' })
function openImagePreview(child) {
  const cp = child?.child_product
  if (!cp || !cp.thumbnail_url) return
  imagePreview.value = { open: true, url: cp.thumbnail_url, title: `${cp.code} - ${cp.name}` }
}
const toast = useToast()

// ── Chiller channel codes: inline edit, natural order, duplicate guard ──────
// Mirrors App\Support\ChannelCode: <number><one optional letter>, ordered number
// then letter (101 < 101A < 101B < 102). Only the chiller table uses these.
function parseChannelCode(raw) {
  const m = /^\s*(\d+)\s*([A-Za-z])?\s*$/.exec(String(raw ?? ''))
  return m ? { code: Number(m[1]), suffix: m[2] ? m[2].toUpperCase() : '' } : null
}
function normalizeChannelCode(raw) {
  const p = parseChannelCode(raw)
  return p ? `${p.code}${p.suffix}` : String(raw ?? '').trim().toUpperCase()
}
function compareChannelCode(a, b) {
  const pa = parseChannelCode(a), pb = parseChannelCode(b)
  if (pa && pb) return pa.code - pb.code || pa.suffix.localeCompare(pb.suffix)
  if (pa || pb) return pa ? -1 : 1
  return String(a).localeCompare(String(b))
}
// Layer = the hundreds digit of a chiller code (101–599 → 1–5); null when the
// code does not parse or the mapping is not a chiller.
function layerOf(item) {
  if (!isSmartChiller.value) return null
  const p = parseChannelCode(item.channel_code)
  return p ? Math.floor(p.code / 100) : null
}
function startsNewLayer(idx) {
  if (idx === 0 || !isSmartChiller.value) return false
  const here = layerOf(productMappingItems.value[idx])
  const prev = layerOf(productMappingItems.value[idx - 1])
  return here !== null && prev !== null && here !== prev
}
let resortTimer = null
function onChannelCodeInput(item, value) {
  // Uppercase as they type so "101a" is 101A everywhere at once; keep the raw
  // text otherwise so a half-typed code is not mangled under the cursor.
  item.channel_code = String(value ?? '').toUpperCase()
  if (resortTimer) clearTimeout(resortTimer)
  resortTimer = setTimeout(resortChannelCodes, 5000)
}
function onChannelCodeBlur(item) {
  item.channel_code = normalizeChannelCode(item.channel_code)
}
function resortChannelCodes() {
  resortTimer = null
  productMappingItems.value = [...productMappingItems.value].sort((a, b) => compareChannelCode(a.channel_code, b.channel_code))
}
// code → message, for every code used more than once. "102" and "102A" are
// different positions and may coexist (Brian, 2026-09-23); only an exact repeat
// is a problem, because two SKUs would then share one label.
const channelCodeProblems = computed(() => {
  if (!isSmartChiller.value) return {}
  const byCode = {}
  for (const item of productMappingItems.value) {
    const code = normalizeChannelCode(item.channel_code)
    byCode[code] = (byCode[code] || 0) + 1
  }
  const problems = {}
  for (const [code, n] of Object.entries(byCode)) {
    if (n > 1) problems[code] = t('Duplicate: :code is used :count times', { code, count: n })
  }
  return problems
})

// ── Real Capacity (was "Reality") ───────────────────────────────────────────────────────
// The box SHOWS the product's default (Brian, 2026-09-23) so ops read the number
// that is actually in force, not a blank. It is only STORED when it differs from
// that default — otherwise a later change on Product → Edit would never reach a
// mapping again. Typing goes through a per-row draft so the field is never
// rewritten under the cursor; on blur it settles back to the canonical value.
const realityDraft = ref({})
function realityKey(item, idx) { return item.id ?? ('row' + idx) }
function defaultCapacityOf(item) {
  const v = item && item.product ? item.product.chiller_slot_qty : null
  return v === null || v === undefined || v === '' ? null : Number(v)
}
function isCapacityOverridden(item) {
  return item.capacity_override !== null && item.capacity_override !== undefined && item.capacity_override !== ''
}
function realityShown(item, idx) {
  const k = realityKey(item, idx)
  if (k in realityDraft.value) return realityDraft.value[k]
  if (isCapacityOverridden(item)) return String(item.capacity_override)
  const d = defaultCapacityOf(item)
  return d === null ? '' : String(d)
}
function onRealityInput(item, idx, raw) {
  const text = String(raw ?? '')
  realityDraft.value[realityKey(item, idx)] = text
  const trimmed = text.trim()
  if (trimmed === '') { item.capacity_override = null; return }
  const v = Math.max(0, Math.min(999, parseInt(trimmed, 10) || 0))
  item.capacity_override = v === defaultCapacityOf(item) ? null : v
}
function onRealityBlur(item, idx) {
  delete realityDraft.value[realityKey(item, idx)]
}

onMounted(() => {

  priceTypeOptions.value = [
    {id: '', name: t('--- Clear ---') },
    ...Object.entries(props.priceTypeOptions).map(([id, name]) => ({id: id, name: name}))
  ]
  productOptions.value = props.products.data;

  upcomingOptions.value = [
    {id: '', name: t('--- Clear ---')},
    ...props.upcomingProductMappingOptions.data
  ];

  productMappingItems.value = props.productMapping
  ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
  : []
  form.value = props.productMapping ? useForm({
    ...props.productMapping.data,
    operator_id: props.operatorOptions.data.find(op => op.id === (props.productMapping.data.operator_id || 1)),
    upcoming_product_mapping_id: props.upcomingProductMappingOptions.data.find(op => op.id === props.productMapping.data.upcoming_product_mapping_id),
    // selling_price_type: priceTypeOptions.value.find((data) => data.id == props.productMapping.data.selling_price_type),
  }) : useForm(getDefaultForm());

  form.value.sortKey = usePage().props.sortKey || ''
  form.value.sortBy  = !!usePage().props.sortBy
})


// Start date only applies once an upcoming product mapping is chosen. If the
// user clears the upcoming mapping, drop any start date so we don't persist an
// orphaned value (the backend clears it too, but this keeps the UI honest).
watch(() => form.value.upcoming_product_mapping_id, (val) => {
  if (!val) {
    form.value.upcoming_product_mapping_start_date = ''
  }
})

function getDefaultForm() {
  return {
    id: '',
    name: '',
    is_active: '',
    remarks: '',
    channel_code: '',
    product_id: '',
    server_amount: '',
    sequence: '',
    operator_id: props.operatorOptions?.data?.find(op => op.id === 1),
    upcoming_product_mapping_id: '',
    upcoming_product_mapping_start_date: '',
    // Smart-freezer planogram. is_smart is read-only on Edit (set at creation
    // time); basket_layout_json carries the per-basket division shape and is
    // mutated locally by SmartFreezerLayout, persisted on Save via the
    // existing /update endpoint.
    is_smart: false,
    basket_layout_json: [],
    sortKey: '',
    sortBy: false,
  }
}

// SmartFreezerLayout bubbles the latest per-basket division shape up here so
// it ships with the next Save round-trip.
function onSmartLayoutChanged(layout) {
  form.value.basket_layout_json = layout
}

// SmartFreezerLayout binds/unbinds via the same endpoints the vending row uses.
// The child's router.post/router.delete already returned a redirect-back, so by
// the time this handler runs Inertia has already refreshed props.productMapping
// with the new items (with real DB IDs). We just re-derive the local ref from
// those fresh props — mirroring the immediate re-derive in the vending
// bindProductMappingItem onSuccess. An extra router.reload here used to cause
// the "needs refresh to take effect + scroll jumps to top" symptom because two
// chained Inertia visits stopped honouring preserveScroll/preserveState
// reliably; trusting the post/delete's own redirect-back avoids that.
function onSmartItemsChanged() {
  productMappingItems.value = props.productMapping
    ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
    : []
}


function onSequenceChanged(changedItem) {
  // Validate that the item has a valid ID before attempting to update
  if (!changedItem.id || typeof changedItem.id !== 'number') {
    toast.error(t("Unable to update sequence. Please refresh the page and try again."), {
      timeout: 5000
    });
    // Reload the page to get fresh data
    router.reload({
      only: ['productMapping', 'missingPrices', 'aiTraining', 'menuPreview'],
      replace: true,
      preserveState: true,
      preserveScroll: true,
    });
    return;
  }

  router.post('/product-mappings/items/' + changedItem.id + '/sequence', {
    sequence: changedItem.sequence,
  }, {
    onSuccess: () => {
      toast.success(t("Sequence updated"), {
        timeout: 3000
      });
      productMappingItems.value = props.productMapping
      ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
      : []

      router.reload({
        only: ['productMappingItems', 'missingPrices', 'aiTraining', 'menuPreview'],
        replace: true,
        preserveState: true,
      })
    },
    onError: (errors) => {
      toast.error(t("Failed to update sequence: :error", { error: errors.sequence || t("Unknown error") }), {
        timeout: 5000
      });
    },
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}

function convertMappingType() {
  const toSmart = !props.productMapping.data.is_smart
  const msg = toSmart
    ? t('Convert this mapping to a Smart Freezer? The editor switches to the basket planogram (bound channels keep their codes).')
    : t('Convert this mapping back to a Vending Machine? The editor switches to the channel table.')
  if (!window.confirm(msg)) return
  router.post('/product-mappings/' + props.productMapping.data.id + '/toggle-smart', {}, {
    preserveScroll: true,
    // The server refuses for chiller mappings, duplicate channel codes, and while machines
    // of the old kind are bound — without a toast those refusals are an invisible no-op.
    onError: (errors) => {
      toast.error(errors.machine_type || errors.is_smart || errors.productMappingItems || t('Convert failed.'), {
        timeout: 8000
      });
    },
  })
}

function submit() {
  form.value.clearErrors()
  // Chiller: refuse the save client-side on a duplicate or whole/split clash — the
  // server refuses too, but the row-level flags are what tell the operator which one.
  const problems = Object.values(channelCodeProblems.value)
  if (problems.length) {
    toast.error(t(':problem. Fix the highlighted channel code(s) before saving.', { problem: problems[0] }), { timeout: 8000 })
    return
  }
  if (isSmartChiller.value) {
    for (const item of productMappingItems.value) item.channel_code = normalizeChannelCode(item.channel_code)
  }
  form.value
    .transform((data) => ({
      ...data,
      // selling_price_type: data.selling_price_type?.id,
      productMappingItems: productMappingItems.value.map((item) => ({
        ...item,
      })),
      is_active: data.is_active.id,
      operator_id: data.operator_id?.id,
      upcoming_product_mapping_id: data.upcoming_product_mapping_id ? data.upcoming_product_mapping_id.id : null,
    }))
    .post('/product-mappings/' + form.value.id + '/update', {
      // Surface the server's flash here rather than in a watch(): a watcher on
      // page.props.flash.success would silently skip a second save that produced
      // the IDENTICAL message (Vue sees no value change), so the operator would
      // think the smart-freezer push had not fired. onSuccess runs every save.
      onSuccess: (page) => {
        // A 2xx here only means the SAVE succeeded — the smart-freezer MQTT nudge
        // is best-effort and reports itself through flash.error, so surface both.
        const flash = page?.props?.flash
        if (flash?.error) toast.error(flash.error, { timeout: 8000 })
        else if (flash?.success) toast.success(flash.success)

        // The server's update() wipes and recreates every product_mapping_item,
        // so every row now has a NEW id. The redirect-back already refreshed
        // props.productMapping; re-derive the local copy from it, otherwise the
        // next per-row action (DELETE /items/{id}, inline update, sequence
        // change) is sent with a stale id and findOrFail answers 404.
        productMappingItems.value = props.productMapping
          ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
          : []
        emit('modalClose')
      },
      onError: (errors) => {
        const first = errors.productMappingItems || errors.channel_code || Object.values(errors)[0]
        if (first) toast.error(String(first), { timeout: 8000 })
      },
      preserveState: true,
      // Keep the operator where they were: the redirect-back re-renders the same
      // page, and without this the long channel table jumped back to the top.
      preserveScroll: true,
      replace: true,
    })
}

function bindProductMappingItem() {

  router.post('/product-mappings/' + form.value.id + '/items/create', {
    channel_code: form.value.channel_code,
    product_id: form.value.product_id.id,
    sequence: form.value.sequence,
    productMappingId: form.value.id,
  }, {
    onSuccess: (page) => {
      // update the product mapping items
      productMappingItems.value = props.productMapping
      ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
      : []
      toast.success(t("Product Mapping Item added"), {
        timeout: 3000
      });

      // Reload to ensure fresh data with proper IDs
      router.reload({
        only: ['productMapping', 'missingPrices', 'aiTraining', 'menuPreview'],
        replace: true,
        preserveState: true,
        preserveScroll: true,
      })
    },
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
  // reset quick-add fields
  form.value.channel_code = '';
  form.value.product_id = '';
  form.value.sequence = null;
}

function getDefaultSellingPriceId(productMappingItem) {
  return productMappingItem.product?.sellingPrices.filter((data) => data.id === productMappingItem.selling_price_id).map((data) => ({ id: data.id, full_name: 'P' + data.type + ' (' + (data.amount/100).toFixed(2) + ')' }))
}

function onSearchFilterUpdated() {
  router.reload({
    // ask for the prop that actually contains the items
    only: ['productMapping', 'sortKey', 'sortBy'],
    data: {
      sortKey: form.value.sortKey,
      sortBy: form.value.sortBy,
    },
    replace: true,
    preserveState: true,
    preserveScroll: true,
    onSuccess: page => {
      productMappingItems.value = page.props.productMapping.data.productMappingItems.map(item => ({
        ...item,
        selling_price_id: getDefaultSellingPriceId(item)[0],
      }))
      // keep the UI arrows in sync
      form.value.sortKey = page.props.sortKey
      form.value.sortBy  = page.props.sortBy
    }
  })
}


function onSellingPriceChanged() {
  router.reload({
    only: ['productMapping', 'missingPrices', 'aiTraining', 'menuPreview'],
    data: {
      selling_price_type: form.value.selling_price_type?.id,
    },
    replace: true,
    preserveState: true,
    onSuccess: page => {
      productMappingItems.value = page.props.productMapping.data.productMappingItems.map(item => ({
        ...item,
        selling_price_id: getDefaultSellingPriceId(item)[0], // Ensure the list has initialized IDs
      }))
    }
  })
}

function onServerAmountChanged(id, amount) {
  router.post('/product-mappings/items/' + id + '/update', {
    server_amount: amount,
  },{
    onSuccess: () => {
    },
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}

function preventHashNav(e) {
  const a = e.target.closest('a');
  if (!a) return;
  const href = a.getAttribute('href');
  // only cancel hash anchors in the header
  if ((href === '#' || href === '' || href?.startsWith('#')) && a.closest('thead')) {
    e.preventDefault(); // stops the scroll-to-top
  }
}

function productMappingItemOptionsMapping(productMappingItem) {
  return productMappingItem.product?.sellingPrices.map((data) => ({ id: data.id, full_name: 'P' + data.type + ' (' + (data.amount/100).toFixed(2) + ')' }))
}

function sortTable(sortKey) {
  form.value.sortKey = sortKey;
  form.value.sortBy = !form.value.sortBy;
  onSearchFilterUpdated();
}

function toggleActivateDeactivate() {
  form.value.post('/product-mappings/' + form.value.id + '/toggle-activate-deactivate', {
    onSuccess: () => {
      emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function unbindProductMappingItem(productMappingItem) {
  productMappingItems.value.splice(productMappingItems.value.indexOf(productMappingItem), 1)

    router.delete('/product-mappings/items/' + productMappingItem.id, {
      onSuccess: (page) => {
        productMappingItems.value = props.productMapping
        ? JSON.parse(JSON.stringify(props.productMapping.data.productMappingItems))
        : []
        toast.success(t("Product Mapping Item Deleted"), {
          timeout: 3000
        });
      },
      preserveState: true,
      preserveScroll: true,
      replace: true,
    })
}

function replicateProductMapping() {
  router.post('/product-mappings/replicate',
    {
      id: form.value.id,
    },
    {
      onSuccess: () => {
        toast.success(t("Mappings replicated"), {
          timeout: 3000
        });
      },
      preserveState: false,
      replace: true,
    })
}
</script>
