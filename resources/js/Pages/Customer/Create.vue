<template>
  <Head :title="$t('Site')" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Create Site') }}
      </h2>
    </template>

     <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
        <div class="shadow-sm ring-1 ring-black ring-opacity-5 p-5 mb-3">
          <form @submit.prevent="submit" id="submit">
            <div class=" pb-5">
                <!-- <h3 class="text-base font-semibold leading-6 text-gray-900 pb-3">{{ $t('Site') }}</h3> -->
                <div class="relative mb-5">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-start">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Site') }} </span>
                  </div>
                </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-6 pb-5 mb-3">
              <div class="sm:col-span-6 flex space-x-1">
                <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit"
                    :class="customer.status_id === 2 ? 'bg-green-300' : (customer.status_id === 1 ? 'bg-red-300' : 'bg-amber-300')"
                    v-if="customer.id"
                >
                  <span>{{ customer.status_name || '—' }}</span>
                </div>
                <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit bg-green-300"
                    v-if="customer.id && customer.person_id"
                >
                    <div class="flex flex-col">
                      {{ $t('From CMS') }}
                    </div>
                </div>
                <!-- <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit bg-gray-300"
                    v-if="customer.id && !customer.vend"
                >
                    <div class="flex flex-col">
                      No Site Binding
                    </div>
                </div> -->
              </div>

              <!-- CMS Linking ID — the CMS person id this site links to, used by
                   "Create API Invoice". Editable; paste the "SYS Linking ID" shown
                   on the matching CMS person page. -->
              <div class="sm:col-span-6">
                <div class="flex items-end gap-2">
                  <div class="flex-1 min-w-0">
                    <FormInput v-model="form.person_id" inputType="number" :placeholderStr="$t('CMS person id — links invoicing')">
                      <span class="inline-flex items-center gap-2">
                        {{ $t('CMS Linking ID') }}
                        <a v-if="form.person_id && cmsEndpoint" :href="cmsEndpoint + '/person/' + form.person_id + '/edit'" target="_blank" rel="noopener noreferrer" class="text-blue-600 text-xs font-normal underline">
                          {{ $t('Open in CMS ↗') }}
                        </a>
                      </span>
                    </FormInput>
                  </div>
                  <!-- "Pull from CMS" — on-demand, ONE-WAY CMS → form fill. Fetches
                       the CMS person for the keyed-in ID and fills the fields below
                       (Site Name, contacts, GST, bank, address via OneMap-by-postcode
                       — same behaviour as the postcode key-in autofill). Nothing is
                       saved until Save Site is pressed; nothing is pushed to CMS. -->
                  <Button
                    type="button"
                    class="bg-blue-500 hover:bg-blue-600 text-white flex space-x-1 whitespace-nowrap"
                    :class="{ 'opacity-50 cursor-not-allowed': !form.person_id || cmsPulling }"
                    :disabled="!form.person_id || cmsPulling"
                    v-if="cmsEndpoint"
                    @click.prevent="pullFromCms()"
                  >
                    <ArrowPathIcon class="w-4 h-4" :class="{ 'animate-spin': cmsPulling }"></ArrowPathIcon>
                    <span>{{ cmsPulling ? $t('Pulling…') : $t('Pull from CMS') }}</span>
                  </Button>
                </div>
                <p
                  v-if="cmsPullMessage"
                  class="text-sm mt-1"
                  :class="cmsPullOk ? 'text-green-600' : 'text-red-600'"
                >{{ cmsPullMessage }}</p>
                <!-- person_id error rendered with v-html so the duplicate-binding
                     message's <a> link to the already-bound site is clickable.
                     store() validates this top-level, so the key is person_id. -->
                <div
                  v-if="form.errors.person_id"
                  class="text-sm text-red-600 mt-1"
                  v-html="form.errors.person_id"
                ></div>
              </div>

              <!--
                "Pull From CMS" create option disabled — we're moving toward
                detaching the mark1↔CMS link. The Create flow is forced to
                "Create New Site" via isExisting=0 below. Keep the markup
                commented (not deleted) so it can be restored quickly if the
                CMS link is re-enabled.
              -->
              <fieldset class="sm:col-span-6" v-if="false">
                <legend class="sr-only">{{ $t('Plan') }}</legend>
                <div class="flex space-x-5">
                  <div class="relative flex items-start" v-if="cmsEndpoint">
                    <div class="flex h-6 items-center">
                      <input id="isExisting" aria-describedby="is-existing-description" name="isExisting" type="radio" v-model="isExisting" value="1" class="h-4 w-4 border-gray-300 text-indigo-600 focus:ring-indigo-600" />
                    </div>
                    <div class="ml-3 text-sm leading-6">
                      <label for="is_existing" class="font-medium text-gray-900">{{ $t('Pull From CMS') }}</label>
                    </div>
                  </div>
                  <div class="relative flex items-start">
                    <div class="flex h-6 items-center">
                      <input id="isExisting" aria-describedby="is-new-description" name="isExisting" type="radio" v-model="isExisting" value="0" class="h-4 w-4 border-gray-300 text-indigo-600 focus:ring-indigo-600" />
                    </div>
                    <div class="ml-3 text-sm leading-6">
                      <label for="is_new" class="font-medium text-gray-900">{{ $t('Create New Site') }}</label>
                    </div>
                  </div>
                </div>
              </fieldset>

              <div class="sm:col-span-6" v-if="!customer.id && isExisting == 1">
                <div class="sm:col-span-6">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('CMS Customer') }}
                  </label>
                  <MultiSelect
                    v-model="form.cms_customer_id"
                    :options="cmsCustomerOptions"
                    trackBy="id"
                    valueProp="id"
                    label="full_name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  >
                  </MultiSelect>
                </div>
              </div>
            </div>

              <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6" v-if="(customer.id && !customer.person_id) || (!customer.id && isExisting != 1)">
                <!-- <div class="sm:col-span-2">
                  <FormInput v-model="form.code" :error="form.errors.code" placeholderStr="Cust Code">
                    Cust Code
                  </FormInput>
                </div> -->
                <div class="sm:col-span-5">
                  <FormInput v-model="form.name" :error="form.errors.name" required="true" :placeholderStr="$t('Site Name')">
                    {{ $t('Site Name') }}
                  </FormInput>
                </div>

                <div class="sm:col-span-2">
                  <DatePicker v-model="form.begin_date" :error="form.errors.begin_date" @input="onDateFromChanged()"
                  v-if="permissions.includes('update customers')">
                    {{ $t('Begin Date') }}
                  </DatePicker>
                </div>
              </div>

              <!-- Status (Site) + lifecycle dates — mirrors Customer/Edit.vue.
                   Picking Active or Removed opens a date prompt (Active Date /
                   Removed Date); Inactive auto-stamps its date server-side. -->
              <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6" v-if="(customer.id && !customer.person_id) || (!customer.id && isExisting != 1)">
                <div class="sm:col-span-3">
                  <label for="text" class="flex justify-start items-center text-sm font-medium text-gray-700">
                    {{ $t('Status (Site)') }}
                  </label>
                  <MultiSelect
                    v-model="form.status_id"
                    :options="statusOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  ></MultiSelect>
                  <div class="text-sm text-red-600" v-if="form.errors.status_id">
                    {{ form.errors.status_id }}
                  </div>
                  <!-- Active / Removed dates captured via the status prompt. -->
                  <p class="mt-1 text-xs text-gray-500" v-if="form.active_date">
                    {{ $t('Active Date: :date', { date: fmtDate(form.active_date) }) }}
                  </p>
                  <p class="mt-1 text-xs text-gray-500" v-if="form.removed_date">
                    {{ $t('Removed Date: :date', { date: fmtDate(form.removed_date) }) }}
                  </p>
                </div>
                <!-- Inactive Date — auto-captured server-side when the status is
                     set to "Inactive". Read-only (not user-settable). -->
                <div class="sm:col-span-3" v-if="form.termination_date">
                  <label class="flex justify-start text-sm font-medium text-gray-700">{{ $t('Inactive Date') }}</label>
                  <div class="mt-1 text-sm text-gray-700">
                    {{ fmtDate(form.termination_date) }}
                  </div>
                  <p class="mt-1 text-xs text-gray-400">
                    {{ $t('Auto-set when the site status is changed to Inactive.') }}
                  </p>
                </div>
              </div>

              <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6" v-if="(customer.id && !customer.person_id) || (!customer.id && isExisting != 1)">
                <div class="sm:col-span-3">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('Reference Price Type') }}
                    <ExclamationCircleIcon class="w-5 h-5 self-center pl-1" v-tooltip="$t('Desired Price to be Set on Vending Machine')"></ExclamationCircleIcon>
                  </label>
                  <MultiSelect
                    v-model="form.selling_price_type"
                    :options="sellingPriceTypeOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                  ></MultiSelect>
                </div>

                <!-- Operator — moved up from its own section; placed right after
                     Reference Price Type. Inline with it on desktop. -->
                <div class="sm:col-span-3">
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
                    open-direction="bottom"
                    class="mt-1"
                  >
                  </MultiSelect>
                  <div class="text-sm text-red-600" v-if="form.errors.operator_id">
                    {{ form.errors.operator_id }}
                  </div>
                </div>
              </div>
              <!-- <div class="sm:col-span-2">
                <DatePicker v-model="form.customer.termination_date" :error="form.errors['customer.termination_date']" :minDate="form.customer.begin_date"
                v-if="permissions.includes('update customers')" disabled="true">
                  Termination Date
                </DatePicker>
              </div> -->

          <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6 pb-6" v-if="(customer.id && !customer.person_id) || (!customer.id && isExisting != 1)">
            <div class="sm:col-span-6 pt-2 pb-1 md:pt-6 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Site Address (Machine Placement Exact Location)') }} </span>
                </div>
              </div>
            </div>


            <div class="sm:col-span-6">
              <FormInput v-model="form.address.map_url" :error="form.errors['address.map_url']" :placeholderStr="$t('Google Map URL')">
                <div class="flex space-x-1">
                  <span> {{ $t('Google Map URL') }} </span>
                  <span v-if="form.address.map_url">
                    <a class="text-blue-700" target="_blank" rel="noopener noreferrer" :href="'//' + form.address.map_url">
                      <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                    </a>
                  </span>
                </div>
              </FormInput>
            </div>
            <div class="sm:col-span-6">
              <SearchAddressInput v-model="form.address.postcode" @selected="onAddressSelected" @typed="(value, previous) => clearPickedAddress('address', value, previous)" :error="form.errors['address.postcode']" :apiEnabled="addressApiEnabled" :provider="mapProvider">
                {{ $t('Postcode') }} <span class="text-gray-400 font-normal">{{ $t('(key in to autofill)') }}</span>
              </SearchAddressInput>
              <p v-if="needsAddressPick('address')" class="mt-1 text-xs text-amber-600">{{ $t('Pick the address from the list to fill in Block, Building and Street.') }}</p>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.address.unit_num" :error="form.errors['address.unit_num']" :placeholderStr="$t('Unit Num')">
                {{ $t('Unit Num') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.address.block_num" :error="form.errors['address.block_num']" :placeholderStr="$t('Block Num')">
                {{ $t('Block Num') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.address.building" :error="form.errors['address.building']" :disabled="lockAddressFields" :placeholderStr="$t('Building Name')">
                {{ $t('Building Name') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.address.street_name" :error="form.errors['address.street_name']" :disabled="lockAddressFields" :placeholderStr="$t('Street Name')">
                {{ $t('Street Name') }}
              </FormInput>
            </div>
            <!-- Country field removed from UI — single-country localized deployment.
                 form.address.country_id is defaulted from the operator's country
                 (auth.operatorCountry) in onMounted. -->
            <div class="sm:col-span-3 hidden">
              <FormInput v-model="form.address.latitude" :placeholderStr="$t('Latitude')">
                {{ $t('Latitude') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3 hidden">
              <FormInput v-model="form.address.longitude" :placeholderStr="$t('Longitude')">
                {{ $t('Longitude') }}
              </FormInput>
            </div>

            <!-- Site-level contact (distinct from the Billing Contact below).
                 Stored directly on the customers table. Phone is plain text —
                 no country code (single-country localized deployment). -->
            <div class="sm:col-span-6">
              <FormInput v-model="form.site_contact_person" :error="form.errors.site_contact_person" :placeholderStr="$t('Site Contact Person')">
                {{ $t('Site Contact Person') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.site_phone_number" :error="form.errors.site_phone_number" :placeholderStr="$t('Site Phone Number')">
                {{ $t('Site Phone Number') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.site_alt_phone_number" :error="form.errors.site_alt_phone_number" :placeholderStr="$t('Alt Site Phone Number')">
                {{ $t('Alt Site Phone Number') }}
              </FormInput>
            </div>

            <!-- Remarks for the delivery address — free text, stored on the
                 customers table (address_remarks). -->
            <div class="sm:col-span-6">
              <FormTextarea v-model="form.address_remarks" :error="form.errors.address_remarks" :placeholderStr="$t('e.g. Loading bay at rear, ask security for access')" rows="2">
                {{ $t('Remarks for Address') }}
              </FormTextarea>
            </div>
            <!-- How a Grab rider finds the machine (customers.grab_driver_instruction). -->
            <div class="sm:col-span-6">
              <FormTextarea v-model="form.grab_driver_instruction" :error="form.errors.grab_driver_instruction" :placeholderStr="$t('e.g. Machine is at the lobby, level 1, next to the lift. Ask the guardhouse to let you in.')" rows="3">
                {{ $t('Grab driver instruction') }}
              </FormTextarea>
            </div>

            </div>

            <!-- Billing & Bank Section — highlighted container (matches Placement Contract Detail styling) -->
            <div class="sm:col-span-6 bg-blue-50 border border-blue-200 rounded-lg p-4 mt-3 mb-3 shadow-sm" v-if="(customer.id && !customer.person_id) || (!customer.id && isExisting != 1)">
              <!-- Billing Contact -->
              <h3 class="text-lg font-semibold text-gray-900 mb-3 pb-2 border-b border-blue-200">
                {{ $t('Billing Contact') }}
              </h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-6">
            <div class="sm:col-span-6">
              <FormInput v-model="form.contact.company" :error="form.errors['contact.company']" :placeholderStr="$t('Company')">
                {{ $t('Bill From (Company Full Name or Personal Name)') }}
              </FormInput>
            </div>
            <div class="sm:col-span-6">
              <label class="flex items-center gap-2 cursor-pointer select-none">
                <input
                  type="checkbox"
                  v-model="form.is_gst_registered"
                  class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600"
                />
                <span class="text-sm font-medium text-gray-700"> {{ $t('Is GST Registered?') }} </span>
              </label>
            </div>
            <div class="sm:col-span-3">
              <FormInput v-model="form.contact.name" :error="form.errors['contact.name']" :placeholderStr="$t('Contact Person')">
                {{ $t('Billing Contact Person') }}
              </FormInput>
            </div>
            <div class="sm:col-span-3">
              <FormTextarea v-model="form.contact.email" :error="form.errors['contact.email']" :placeholderStr="$t('One email per line (or comma-separated)')" rows="2">
                {{ $t('Email') }}
              </FormTextarea>
            </div>
            <!-- Phone Code removed from UI — single-country localized deployment.
                 form.contact.phone_country_id is defaulted from the operator's
                 country (auth.operatorCountry) in onMounted. -->
            <div class="sm:col-span-3">
              <FormInput v-model="form.contact.phone_num" :error="form.errors['contact.phone_num']" :placeholderStr="$t('Phone Number')">
                {{ $t('Phone Number') }}
              </FormInput>
            </div>
            <!-- Alt Phone Code removed from UI — defaulted from operator country. -->
            <div class="sm:col-span-3">
              <FormInput v-model="form.contact.alt_phone_num" :error="form.errors['contact.alt_phone_num']" :placeholderStr="$t('Alt Phone Number')">
                {{ $t('Alt Phone Number') }}
              </FormInput>
            </div>

            <!-- Billing Address — "same as Delivery Address" toggle. When
                 checked (default) the billing fields are hidden and the server
                 mirrors the delivery address into the billing record. When
                 unchecked the user fills a dedicated billing address. -->
            <div class="sm:col-span-6 flex items-center gap-2 mt-1">
              <input
                type="checkbox"
                id="billing_same_as_delivery"
                v-model="form.is_billing_same_as_delivery"
                class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600"
              />
              <label for="billing_same_as_delivery" class="text-sm font-medium text-gray-700 cursor-pointer">
                {{ $t('Billing Address same as Site Address') }}
              </label>
            </div>

            <template v-if="!form.is_billing_same_as_delivery">
              <div class="sm:col-span-6">
                <SearchAddressInput v-model="form.billing_address.postcode" @selected="onBillingAddressSelected" @typed="(value, previous) => clearPickedAddress('billing_address', value, previous)" :error="form.errors['billing_address.postcode']" :apiEnabled="addressApiEnabled" :provider="mapProvider">
                  {{ $t('Postcode') }} <span class="text-gray-400 font-normal">{{ $t('(key in to autofill)') }}</span>
                </SearchAddressInput>
                <p v-if="needsAddressPick('billing_address')" class="mt-1 text-xs text-amber-600">{{ $t('Pick the address from the list to fill in Block, Building and Street.') }}</p>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.billing_address.unit_num" :error="form.errors['billing_address.unit_num']" :placeholderStr="$t('Unit Num')">
                  {{ $t('Unit Num') }}
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.billing_address.block_num" :error="form.errors['billing_address.block_num']" :placeholderStr="$t('Block Num')">
                  {{ $t('Block Num') }}
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.billing_address.building" :error="form.errors['billing_address.building']" :disabled="lockAddressFields" :placeholderStr="$t('Building Name')">
                  {{ $t('Building Name') }}
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.billing_address.street_name" :error="form.errors['billing_address.street_name']" :disabled="lockAddressFields" :placeholderStr="$t('Street Name')">
                  {{ $t('Street Name') }}
                </FormInput>
              </div>
              <!-- Country field removed from UI — defaulted from operator country. -->
            </template>
              </div>

              <!-- Bank Details -->
              <h3 class="text-lg font-semibold text-gray-900 mt-5 mb-3 pb-2 border-b border-blue-200">
                {{ $t('Bank Details') }}
              </h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-6">
              <div class="sm:col-span-6">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Bank Name') }}
                </label>
                <MultiSelect
                  v-model="form.bank_id"
                  :options="bankOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="top"
                  class="mt-1"
                ></MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors.bank_id">
                  {{ form.errors.bank_id }}
                </div>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.bank_account_name" :error="form.errors.bank_account_name" :placeholderStr="$t('Account Holder Name')">
                  {{ $t('Account Holder Name') }}
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.bank_account_number" :error="form.errors.bank_account_number" :placeholderStr="$t('Account Number')">
                  {{ $t('Account Number') }}
                </FormInput>
              </div>
              </div>
            </div>

              <div class="sm:col-span-6 mt-4">
                <span class="flex justify-between">
                  <span class="flex space-x-1">
                    <Button
                      type="button"
                      class="bg-green-500 hover:bg-green-600 text-white flex space-x-1"
                      v-if="permissions.includes('update customers')"
                      @click.prevent="saveCustomer()"
                    >
                      <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                      <span>
                        {{ $t('Save Site') }}
                      </span>
                    </Button>
                    <Link :href="'/customers'">
                      <Button
                        class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1"
                      >
                        <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                        <span>
                          {{ $t('Back') }}
                        </span>
                      </Button>
                    </Link>
                  </span>
                </span>
              </div>

              <!-- ── Status effective-date prompt (modal) ─────────────────
                   Opens when the user selects Active or Removed. Captures the
                   Active Date / Removed Date the save persists. Cancel reverts
                   the status selection. Mirrors Customer/Edit.vue. -->
              <Teleport to="body">
                <Modal :open="statusDateModal.open" @modalClose="cancelStatusDate">
                  <template #header>
                    <span>{{ statusDateModal.status === STATUS_REMOVED ? $t('Removed Date') : $t('Active Date') }}</span>
                  </template>
                  <div class="text-left">
                    <p class="text-xs text-gray-500 mb-3">
                      <template v-if="statusDateModal.status === STATUS_REMOVED">
                        {{ $t('Enter the date this site is removed. Commission stops after this date (the removal month is prorated).') }}
                      </template>
                      <template v-else>
                        {{ $t('Enter the date this site becomes active. Commission is calculated from this date.') }}
                      </template>
                    </p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-6">
                      <div class="sm:col-span-6">
                        <DatePicker
                          v-model="statusDateModal.date"
                          :isPreviousNextButton="false"
                        >
                          {{ statusDateModal.status === STATUS_REMOVED ? $t('Removed Date') : $t('Active Date') }} <span class="text-red-500">*</span>
                        </DatePicker>
                        <p class="text-xs text-red-600 mt-1" v-if="statusDateModal.error">{{ statusDateModal.error }}</p>
                      </div>
                    </div>
                    <div class="mt-4 flex justify-end gap-2">
                      <button
                        type="button"
                        class="px-3 py-1.5 text-sm rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50"
                        @click="cancelStatusDate"
                      >
                        {{ $t('Cancel') }}
                      </button>
                      <button
                        type="button"
                        class="px-3 py-1.5 text-sm rounded-md bg-indigo-600 text-white hover:bg-indigo-700"
                        @click="confirmStatusDate"
                      >
                        {{ $t('Confirm') }}
                      </button>
                    </div>
                  </div>
                </Modal>
              </Teleport>
          </div>
          </form>
        </div>
      </div>
    </div>
  </div>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import { t } from '@/i18n';
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import { vendCodeLabel } from '@/utils/vendCode';
import Button from '@/Components/Button.vue';
import DatePicker from '@/Components/DatePicker.vue';
import FormInput from '@/Components/FormInput.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import Modal from '@/Components/Modal.vue';
import SearchAddressInput from '@/Components/SearchAddressInput.vue';
import FormTextarea from '@/Components/FormTextarea.vue';
import { ArrowPathIcon, ArrowTopRightOnSquareIcon, ArrowUturnDownIcon, ArrowUturnLeftIcon, CheckCircleIcon, PaperClipIcon, XCircleIcon, ExclamationCircleIcon } from '@heroicons/vue/20/solid';
import { ref, computed, onMounted, watch, nextTick } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { fromPairs } from 'lodash';
import { vTooltip } from 'floating-vue';

const props = defineProps({
    cmsCustomerOptions: Object,
    vendOptions: Object,
    countries: Object,
    operatorOptions: Object,
    bankOptions: [Array, Object],
    customer: Object,
    type: String,
    cmsEndpoint: String,
    sellingPriceTypeOptions: [Array, Object],
  })

const form = ref(
  useForm(getDefaultForm())
)

// Site Status options (mirrors Customer/Edit.vue + Customer::STATUSES_MAPPING).
// id 3 is the relabelled "Removed" (formerly "Pending").
const statusOptions = ref([
  { id: 5, value: t('Potential') },
  { id: 4, value: t('New') },
  { id: 2, value: t('Active') },
  { id: 3, value: t('Removed') },
  { id: 1, value: t('Inactive') },
]);

// Status ids that prompt for an effective date when chosen (mirrors
// Customer::STATUS_DATE_FIELDS). 2 = Active → active_date, 3 = Removed →
// removed_date.
const STATUS_ACTIVE = 2;
const STATUS_REMOVED = 3;

// Date formatters used by the template (moment is global via bootstrap.js).
const fmtDate = (d) => (d ? moment(d).format('YYYY-MM-DD') : '');

// ── Status effective-date prompt ──────────────────────────────────────────
const statusDateModal = ref({ open: false, status: null, prevStatus: null, date: '', error: '' });
// Guards so the watcher ignores (a) the initial form hydration and (b) our own
// programmatic revert when the user cancels the date prompt.
const statusWatchReady = ref(false);
const suppressStatusWatch = ref(false);

// When the user picks Active or Removed, prompt for the effective date. Other
// statuses save straight away (Inactive auto-stamps its date server-side).
watch(() => form.value.status_id, (newVal, oldVal) => {
  if (!statusWatchReady.value || suppressStatusWatch.value) return;
  const v = typeof newVal === 'object' && newVal !== null ? newVal.id : newVal;
  const prevId = typeof oldVal === 'object' && oldVal !== null ? oldVal.id : oldVal;
  if (v === prevId) return;
  if (v === STATUS_ACTIVE || v === STATUS_REMOVED) {
    const preset = v === STATUS_REMOVED
      ? (form.value.removed_date || moment().format('YYYY-MM-DD'))
      : (form.value.active_date || moment().format('YYYY-MM-DD'));
    statusDateModal.value = { open: true, status: v, prevStatus: oldVal, date: preset, error: '' };
  }
});

function confirmStatusDate() {
  const d = statusDateModal.value.date;
  if (!d || d === 'Invalid date') {
    statusDateModal.value.error = t('Please choose a date.');
    return;
  }
  const formatted = moment(d).format('YYYY-MM-DD');
  if (statusDateModal.value.status === STATUS_REMOVED) {
    form.value.removed_date = formatted;
  } else if (statusDateModal.value.status === STATUS_ACTIVE) {
    form.value.active_date = formatted;
    // Re-activating opens a fresh interval — clear any prior removed date.
    form.value.removed_date = null;
  }
  statusDateModal.value.open = false;
}

function cancelStatusDate() {
  // Revert the status selection without re-triggering the watcher.
  const prev = statusDateModal.value.prevStatus;
  suppressStatusWatch.value = true;
  form.value.status_id = prev;
  statusDateModal.value.open = false;
  nextTick(() => { suppressStatusWatch.value = false; });
}

const adminCustomerOptions = ref([])

const booleanStrictOptions = ref([
    {id: 'true', value: t('Yes')},
    {id: 'false', value: t('No')},
])

const cmsCustomerOptions = ref([])
const countryOptions = ref([])
// Operator's country — single-country localized deployment. Used to default
// the (now hidden) Country and Phone Code fields so the saved payload stays
// complete even though the selectors were removed from the UI.
const operatorCountry = usePage().props.auth.operatorCountry
// Address autofill provider (set via MAP_PROVIDER in .env): 'onemap' (SG) or
// 'google' (e.g. Indonesia). When a supported provider is set the search API
// is active; with none configured the API is skipped and Building/Street fall
// back to manual entry.
const mapProvider = usePage().props.mapProvider
const addressApiEnabled = computed(() => ['onemap', 'google'].includes(mapProvider))
// Lock Building/Street only for OneMap — its postcode→address data is
// authoritative. Google's results are less consistent, so keep them editable.
const lockAddressFields = computed(() => mapProvider === 'onemap')
const operatorCountryOption = ref(null)
// Pull-From-CMS path is disabled — force the Create page into the
// "Create New Customer" branch regardless of whether cmsEndpoint is set.
const isExisting = ref(0)
const operatorOptions = ref([])
const bankOptions = ref([])
const permissions = usePage().props.auth.permissions
const vendOptions = ref([])
const sellingPriceTypeOptions = ref([])

function getDefaultForm() {
  return {
    id: '',
    customer_id: '',
    // CMS Linking ID — CMS person id used by "Create API Invoice".
    person_id: '',
    // customer: {
    operator_id: '',
    begin_date: '',
    termination_date: '',
    // Site lifecycle dates (set via the status-change prompt) — mirror Edit.vue.
    active_date: null,
    removed_date: null,
    id: '',
    code: '',
    name: '',
    // Site-level contact (separate from the billing contact relation).
    site_contact_person: '',
    site_phone_number: '',
    site_alt_phone_number: '',
    // Free-text remarks for the delivery address.
    address_remarks: '',
    grab_driver_instruction: '',
    address: {
      block_num: '',
      building: '',
      country_id: '',
      latitude: '',
      longitude: '',
      map_url: '',
      postcode: '',
      street_name: '',
      unit_num: '',
    },
    contact: {
      name: '',
      company: '',
      email: '',
      phone_country_id: '',
      phone_num: '',
      alt_phone_country_id: '',
      alt_phone_num: '',
    },
    is_gst_registered: false,
    // Billing Address — defaults to "same as delivery" (checkbox checked),
    // so these fields stay hidden until the user unchecks it.
    is_billing_same_as_delivery: true,
    billing_address: {
      block_num: '',
      building: '',
      country_id: '',
      latitude: '',
      longitude: '',
      postcode: '',
      street_name: '',
      unit_num: '',
    },
    // },
    // Bank Details — required together (Bank Name + Account Name + Number).
    bank_id: '',
    bank_account_name: '',
    bank_account_number: '',
    // },
    vend_id: '',
    cms_customer_id: '',
    // Pull-From-CMS path is disabled in the UI; always start as "Create New".
    is_existing: 0,
    selling_price_type: '',
    // Default new sites to Potential (status_id 5). The backend store() falls
    // back to Active when status_id is absent, so we send it explicitly here.
    status_id: 5,
  }
}

onMounted(() => {
  cmsCustomerOptions.value = Object.values(props.cmsCustomerOptions).map(data => ({
  id: data.id,
  full_name: data.prefix + '-' + data.code + ' - ' + data.company
}));
  countryOptions.value = props.countries.data
  // Resolve the operator's country to the matching option object (so the
  // transform's `.id` access works), falling back to the raw operatorCountry
  // model or the first country in the list.
  operatorCountryOption.value =
    countryOptions.value.find(c => c.id === operatorCountry?.id)
    || operatorCountry
    || countryOptions.value[0]
    || null
  operatorOptions.value = props.operatorOptions.data
  bankOptions.value = props.bankOptions && props.bankOptions.data ? props.bankOptions.data : []
  sellingPriceTypeOptions.value = Object.entries(props.sellingPriceTypeOptions).map(([id, value]) => {
    return {
      id: id,
      value: value,
    };
  });
  form.value = useForm(getDefaultForm())
  form.value.selling_price_type = sellingPriceTypeOptions.value.find(option => option.value === 'RP2')

  // Default the hidden Country / Phone Code fields to the operator's country.
  form.value.address.country_id = operatorCountryOption.value
  form.value.billing_address.country_id = operatorCountryOption.value
  form.value.contact.phone_country_id = operatorCountryOption.value
  form.value.contact.alt_phone_country_id = operatorCountryOption.value

  vendOptions.value = props.vendOptions.map(vend => ({
    id: vend.id,
    full_name: vendCodeLabel(vend),
  }))

  // Arm the status-change watcher only AFTER hydration has flushed, so the
  // initial status assignment doesn't pop the date prompt.
  nextTick(() => { statusWatchReady.value = true; });

  // adminCustomerOptions.value = props.adminCustomerOptions.data.map(customer => ({
  //   id: customer.id,
  //   full_name: customer.person_id ? customer.virtual_customer_code + ' (' + customer.virtual_customer_prefix + ') - ' + customer.name  : customer.code + ' - ' + customer.name,
  // }))
})

function deleteCustomer(customerID) {
  form.value.clearErrors()

  form.value
    .delete('/customers/' + customerID, {
    onSuccess: () => {
      // Inertia's router has no push() - visit() is the correct API.
      router.visit('/customers')
    },
    preserveState: true,
    replace: true,
  })
}

function toggleActivationCustomer(customerID) {
  form.value.clearErrors()

  form.value
    .post('/customers/' + customerID + '/toggle-activation', {
    onSuccess: () => {
      // emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function saveCustomer() {
  form.value.clearErrors()

  // console.log(JSON.parse(JSON.stringify(form.value.vend_id)))
  form.value
    .transform((data) => ({
      ...data,
      cms_customer_id: data.cms_customer_id ? data.cms_customer_id.id : null,
      begin_date: data.begin_date && data.begin_date != 'Invalid date' ? data.begin_date : null,
      termination_date: data.termination_date && data.termination_date != 'Invalid date' ? data.termination_date : null,
      // Site lifecycle dates (set via the status-change prompt).
      active_date: data.active_date && data.active_date != 'Invalid date' ? moment(data.active_date).format('YYYY-MM-DD') : null,
      removed_date: data.removed_date && data.removed_date != 'Invalid date' ? moment(data.removed_date).format('YYYY-MM-DD') : null,
      // status_id may be an object ({id,value}) from MultiSelect — send the id.
      status_id: data.status_id && typeof data.status_id === 'object' ? data.status_id.id : data.status_id,
      operator_id: data.operator_id ? data.operator_id.id : null,
      contact: {
        ...data.contact,
        phone_country_id: data.contact.phone_country_id ? data.contact.phone_country_id.id : null,
        alt_phone_country_id: data.contact.alt_phone_country_id ? data.contact.alt_phone_country_id.id : null,
      },
      address: {
        ...data.address,
        country_id: data.address.country_id ? data.address.country_id.id : null,
      },
      billing_address: {
        ...data.billing_address,
        country_id: data.billing_address.country_id ? data.billing_address.country_id.id : null,
      },
      is_existing: isExisting.value,
      selling_price_type: data.selling_price_type ? data.selling_price_type.id : null,
      bank_id: data.bank_id ? data.bank_id.id : null,
    }))
    .post('/customers/store', {
    onSuccess: () => {
      // emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function saveVend(vendID) {
  form.value.clearErrors()

  form.value
    .transform((data) => ({
      ...data,
      begin_date: data.begin_date && data.begin_date != 'Invalid date' ? data.begin_date : null,
      termination_date: data.termination_date && data.termination_date != 'Invalid date' ? data.termination_date : null,
      is_testing: data.is_testing.id,
    }))
    .post('/customers/' + vendID + '/update', {
    onSuccess: () => {
      // emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function submit() {
  // Implicit form submissions (Enter key / a submit-typed button) used to
  // post the raw form to '/customers//update' (form.id is '' on Create) and
  // then crash on an undefined `emit`. Route them through the real create.
  saveCustomer()
}

// ── "Pull from CMS" — on-demand, ONE-WAY CMS → form fill ──────────────────
// Backend: GET /customers/cms-person-pull (CmsPersonPullService). Fills the
// form fields only; the user reviews and presses Save Site to persist.
// Nothing is ever pushed back to CMS from here (CMS is the source of truth —
// edit there, then re-pull).
const cmsPulling = ref(false)
const cmsPullMessage = ref('')
const cmsPullOk = ref(false)

async function pullFromCms() {
  if (!form.value.person_id || cmsPulling.value) return
  cmsPulling.value = true
  cmsPullMessage.value = ''
  try {
    const { data } = await axios.get('/customers/cms-person-pull', {
      params: { person_id: form.value.person_id },
    })
    if (!data.found) {
      cmsPullOk.value = false
      cmsPullMessage.value = data.message || t('No CMS person found for this ID.')
      return
    }
    applyCmsPull(data.data)
    cmsPullOk.value = true
    cmsPullMessage.value = t('Pulled from CMS — review the fields below, then Save.')
  } catch (e) {
    cmsPullOk.value = false
    cmsPullMessage.value = e?.response?.data?.message || t('Pull failed — please try again.')
  } finally {
    cmsPulling.value = false
  }
}

// Apply the pulled CMS person to the form. Overwrites the mapped fields (CMS
// is the source of truth for a pull); address block/building/street/geocode
// come from OneMap-by-postcode (same as the postcode key-in autofill), unit
// num from the CMS address text — never from OneMap.
function applyCmsPull(d) {
  forgetAddressBeforeTyping('address');
  forgetAddressBeforeTyping('billing_address');
  if (d.name) form.value.name = d.name
  form.value.site_contact_person = d.site_contact_person ?? ''
  form.value.site_phone_number = d.site_phone_number ?? ''
  form.value.site_alt_phone_number = d.site_alt_phone_number ?? ''
  form.value.address_remarks = d.address_remarks ?? ''
  form.value.is_gst_registered = !!d.is_gst_registered
  form.value.contact.company = d.contact?.company ?? ''
  form.value.contact.email = d.contact?.email ?? ''
  // Bank — backend returns the mapped mark1 banks.id (null when CMS has no
  // bank / an unmapped name); the dropdown needs the option object.
  form.value.bank_id = d.bank_id ? (bankOptions.value.find(b => b.id === d.bank_id) || null) : null
  form.value.bank_account_name = d.bank_account_name ?? ''
  form.value.bank_account_number = d.bank_account_number ?? ''

  if (d.address) {
    form.value.address = {
      ...form.value.address,
      postcode: d.address.postcode ?? '',
      unit_num: d.address.unit_num ?? '',
      block_num: d.address.block_num ?? '',
      building: d.address.building ?? '',
      street_name: d.address.street_name ?? '',
      latitude: d.address.latitude ?? '',
      longitude: d.address.longitude ?? '',
      map_url: d.address.map_url ?? '',
      country_id: form.value.address.country_id || operatorCountryOption.value,
    }
  }

  form.value.is_billing_same_as_delivery = !!d.is_billing_same_as_delivery
  if (!d.is_billing_same_as_delivery && d.billing_address) {
    form.value.billing_address = {
      ...form.value.billing_address,
      postcode: d.billing_address.postcode ?? '',
      unit_num: d.billing_address.unit_num ?? '',
      block_num: d.billing_address.block_num ?? '',
      building: d.billing_address.building ?? '',
      street_name: d.billing_address.street_name ?? '',
      latitude: d.billing_address.latitude ?? '',
      longitude: d.billing_address.longitude ?? '',
      country_id: form.value.billing_address.country_id || operatorCountryOption.value,
    }
  }
}

function onAddressSelected(address) {
  forgetAddressBeforeTyping('address');
  form.value.address = {
    block_num: address.BLK_NO,
    building: address.BUILDING,
    country_id: operatorCountryOption.value,
    latitude: address.LATITUDE,
    longitude: address.LONGITUDE ?? address.LONGTITUDE,
    postcode: address.POSTAL,
    street_name: address.ROAD_NAME,
    unit_num: '',
  }
  // searchAddressForm.value = null
}

// Typing in the postcode box keeps nothing from an earlier pick. Until
// 2026-12-17 only the postcode changed, so the old pick's block / building /
// street stayed on screen, locked for OneMap so staff could not correct them
// (619747, 6 Fishery Port Road, showed building "JALAN BATU"). They are
// cleared on each keystroke and filled again when an address is picked.
// The address the box held before typing began is kept, so typing that
// postcode back (a slip of the finger) restores it instead of leaving it blank.
const ADDRESS_PICK_FIELDS = ['postcode', 'block_num', 'building', 'street_name', 'latitude', 'longitude'];
const addressBeforeTyping = { address: null, billing_address: null };

function clearPickedAddress(which, value, previous) {
  const a = form.value[which];
  if (!lockAddressFields.value || !a) return;
  if (!addressBeforeTyping[which]) {
    addressBeforeTyping[which] = Object.fromEntries(ADDRESS_PICK_FIELDS.map(k => [k, a[k] ?? '']));
    addressBeforeTyping[which].postcode = previous ?? '';
  }
  const before = addressBeforeTyping[which];
  if (String(value ?? '').trim() !== '' && String(value).trim() === String(before.postcode).trim()) {
    Object.assign(a, { block_num: before.block_num, building: before.building, street_name: before.street_name, latitude: before.latitude, longitude: before.longitude });
    return;
  }
  Object.assign(a, { block_num: '', building: '', street_name: '', latitude: '', longitude: '' });
}

// A pick (or a CMS pull) fills the whole address, so the next keystroke
// remembers that one.
function forgetAddressBeforeTyping(which) {
  addressBeforeTyping[which] = null;
}

function needsAddressPick(which) {
  const a = form.value[which];
  return lockAddressFields.value && !!a && !!String(a.postcode ?? '').trim()
    && !a.block_num && !a.building && !a.street_name;
}

function onBillingAddressSelected(address) {
  forgetAddressBeforeTyping('billing_address');
  form.value.billing_address = {
    block_num: address.BLK_NO,
    building: address.BUILDING,
    country_id: operatorCountryOption.value,
    latitude: address.LATITUDE,
    longitude: address.LONGITUDE ?? address.LONGTITUDE,
    postcode: address.POSTAL,
    street_name: address.ROAD_NAME,
    unit_num: '',
  }
}

function unbindCustomer(vendID) {
  form.value
    .post('/vends/' + vendID + '/unbind-customer', {
      onSuccess: () => {
      },
      preserveState: true,
      replace: true,
    })
}

function downloadVendSnapshot(vendSnapshotId) {
    axios({
        method: 'get',
        url: '/customers/customer-snapshots/excel/' + vendSnapshotId,
        responseType: 'blob',
    }).then(response => {
        fileDownload(response.data, 'Vending_Channels_' + moment().format('YYMMDDhhmmss') +'.xlsx')
    }).catch(error => {
        console.log(error)
    }).finally(() => {
    })
}
</script>