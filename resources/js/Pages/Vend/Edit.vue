<template>
  <Head :title="$t('VM Edit')" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Advance Control for Machine ID#') }}
        <MachineIdLink :code="vendCodeLabel(vend)" />
      </h2>
    </template>

     <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
        <div class="shadow-sm ring-1 ring-black ring-opacity-5 p-5 mb-3">
          <form @submit.prevent="submit" id="submit">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-6 pb-5 mb-3">
            <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Vending Machine') }} </span>
                </div>
              </div>
            </div>
            <div class="sm:col-span-6">
              <div
                  class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit"
                  :class="[vend.is_active ? 'bg-green-300' : 'bg-red-300']"
              >
                <span v-if="vend.is_active">
                  {{ $t('Active') }}
                </span>
                <span v-if="!vend.is_active">
                  {{ $t('Not Active') }}
                </span>
              </div>
            </div>

            <div class="sm:col-span-5" v-if="vend">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                {{ $t('Machine ID#') }}
              </label>
              <div class="mt-1">
                <input
                  type="text"
                  class="shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed"
                  :value="vend ? vendCodeLabel(vend) : ''"
                  disabled
                />
              </div>
            </div>

            <div class="sm:col-span-6 text-blue-600 text-xs" v-if="vend.id">
              {{ $t('** Edit More Device data or Unbind This Site') }}
              <span>
                <a class="text-blue-700" target="_blank" :href="'/settings/vend/' + vend.id + '/update'">
                  {{ $t('(Click Here)') }}
                </a>
              </span>
            </div>

            <!-- <div class="sm:col-span-2">
              <DatePicker v-model="form.begin_date" :error="form.errors.begin_date" @input="onDateFromChanged()"
              v-if="permissions.includes('update vends')"
              disabled=true>
                Begin Date
              </DatePicker>
            </div>
            <div class="sm:col-span-2">
              <DatePicker v-model="form.termination_date" :error="form.errors.termination_date" :minDate="form.begin_date"
              v-if="permissions.includes('update vends')">
                Retired Date
              </DatePicker>
            </div>
            <div class="sm:col-span-3">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                Is Factory?
              </label>
              <MultiSelect
                v-model="form.is_testing"
                :options="booleanStrictOptions"
                trackBy="id"
                valueProp="id"
                label="value"
                placeholder="Select"
                open-direction="bottom"
                class="mt-1"
              >
              </MultiSelect>
              <div class="text-sm text-red-600" v-if="form.errors['customer.is_testing']">
                {{ form.errors['customer.is_testing'] }}
              </div>
            </div>
            <div class="sm:col-span-3">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                Is Active? (Vending Machine)
              </label>

              <MultiSelect
                v-model="form.is_active"
                :options="booleanStrictOptions"
                trackBy="id"
                valueProp="id"
                label="value"
                placeholder="Select"
                open-direction="bottom"
                class="mt-1"
              >
              </MultiSelect>
              <div class="text-sm text-red-600" v-if="form.errors['is_active']">
                {{ form.errors['is_active'] }}
              </div>
            </div> -->

            <div class="sm:col-span-6 mb-4 rounded-md bg-blue-50 p-4 shadow-sm border border-blue-200">
              <div class="flex">
                <div class="flex-shrink-0">
                  <svg class="h-5 w-5 text-blue-400" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd" />
                  </svg>
                </div>
                <div class="ml-3 flex-1 text-sm text-blue-700">
                  <p class="font-bold text-blue-800 mb-1">
                    {{ $t('Remote Restart Instructions') }}
                  </p>
                  <!-- A smart freezer has no VMC and no remote modem: one restart, the app's own (Brian, 2026-11-10). -->
                  <template v-if="isSmartFreezer">
                    <p>
                      {{ $t('Remotely restart the freezer app when the screen is stuck or not responding, or a payment cannot start.') }}
                    </p>
                    <p class="mt-2">
                      {{ $t('The app relaunches in a few seconds. The machine refuses while a sale is in progress.') }}
                    </p>
                  </template>
                  <p v-else>
                    {{ $t('Remotely restart VMC and APK to address issues of Card Terminal not responding and Alert on Lost of Transaction/Sales from Cash Sales/ Card Terminal /via QR / No Digital Screen Activity.') }}
                  </p>
                  <div class="mt-3 text-blue-800" v-if="!isSmartFreezer">
                    <p class="font-semibold">{{ $t('Steps:') }}</p>
                    <ol class="list-decimal list-inside ml-1 mt-1 font-medium">
                      <li>{{ $t('Restart VMC. Wait for 1 min, then') }}</li>
                      <li>{{ $t('Restart APK') }}</li>
                    </ol>
                  </div>
                  <div class="mt-4 flex flex-col space-y-1">
                    <p class="text-red-500 font-semibold text-xs">
                      {{ $t('* Note: Not able to remote restart on machines with \'offline\' status.') }}
                    </p>
                    <p class="text-xs italic text-blue-600">
                      {{ $t('If issue persists after restarting, an onsite check is needed for connectivity and hardware.') }}
                    </p>
                  </div>
                </div>
              </div>
            </div>

            <div class="sm:col-span-6">
              <span class="flex space-x-1">
                <!-- <Button
                  type="button"
                  class="bg-green-500 hover:bg-green-600 text-white flex space-x-1"
                  v-if="permissions.includes('update vends')"
                  @click.prevent="saveVend(form.id)"
                >
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    Save Vending Machine
                  </span>
                </Button> -->
                <Button
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                    @click.prevent="restartVMC(vend.id)"
                    v-if="!isSmartFreezer"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      {{ $t('Restart VMC') }}
                    </span>
                </Button>
                <Button
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1 disabled:opacity-60 disabled:cursor-wait"
                    :disabled="freezerRestart.busy"
                    @click.prevent="isSmartFreezer ? restartFreezerApp(vend.id) : restartAPK(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4" :class="{ 'animate-spin': freezerRestart.busy }"></ArrowPathIcon>
                    <span>
                      {{ $t('Restart APK') }}
                    </span>
                </Button>
                <Button
                    class="bg-yellow-500 hover:bg-yellow-600 text-black flex space-x-1"
                    @click.prevent="syncVendChannels(vend.id)"
                  >
                    <ArrowUpCircleIcon class="w-4 h-4"></ArrowUpCircleIcon>
                    <span>
                      {{ $t('Push Products Info to Machine') }}
                    </span>
                </Button>
                <Button
                    type="button"
                    class="bg-orange-400 hover:bg-orange-500 text-white flex space-x-1 items-center"
                    @click.prevent="openLogModal(vend)"
                    v-if="permissions.includes('admin-access vend-customers')"
                  >
                    <ClockIcon class="w-4 h-4"></ClockIcon>
                    <span>
                      {{ $t('Log') }}
                    </span>
                </Button>
                <!--
                  Reset Modem — always rendered so the action is discoverable.
                  When the vend has a bound modemUnit whose modemType is
                  flagged resetable, the button is yellow and posts to
                  /modem-units/{id}/reset. Otherwise it renders as a greyed-
                  out, click-disabled "N/A Remote Modem" placeholder so the
                  user can tell at a glance that no modem is bound or that
                  the bound modem type can't be remotely reset.
                -->
                <Button
                    type="button"
                    v-if="!isSmartFreezer"
                    :class="canResetModem
                      ? 'bg-yellow-300 hover:bg-yellow-400 text-gray-800 flex space-x-1 items-center'
                      : 'bg-gray-200 text-gray-400 cursor-not-allowed flex space-x-1 items-center'"
                    :disabled="!canResetModem"
                    @click.prevent="canResetModem ? resetModem(boundModemUnit.id) : null"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      {{ canResetModem ? $t('Reset Modem') : $t('N/A Remote Modem') }}
                    </span>
                </Button>
              </span>
              <p
                v-if="isSmartFreezer && freezerRestart.text"
                class="mt-2 text-sm"
                :class="freezerRestart.tone === 'ok' ? 'text-green-700' : (freezerRestart.tone === 'bad' ? 'text-red-600' : 'text-gray-600')"
              >
                {{ freezerRestart.text }}
              </p>
            </div>
            </div>
            <!-- <div class=" pb-5"> -->
                <!-- <h3 class="text-base font-semibold leading-6 text-gray-900 pb-3">Site</h3> -->
                <div class="relative mb-5">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-start">
                    <span class="px-2 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Site') }} </span>
                  </div>
                </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-6 pb-5 mb-3">
              <div class="sm:col-span-6">
                <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit bg-green-300"
                    v-if="form.customer.person_id"
                >
                    <div class="flex flex-col">
                      {{ $t('From CMS') }}
                    </div>
                </div>
                <!-- <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit bg-gray-300"
                    v-if="!form.customer || !form.customer.id"
                >
                    <div class="flex flex-col">
                      No Site Binding
                    </div>
                </div> -->
              </div>
              <!-- {{ Boolean((form.customer.id && !form.customer.person_id) || !form.customer.id) }} <br>
              {{ Boolean(form.customer.id && !form.customer.person_id) }}
              {{ Boolean(!form.customer.id) }} -->
              <fieldset class="sm:col-span-6" v-if="!form.customer.id">
                <legend class="sr-only">{{ $t('Plan') }}</legend>
                <div class="space-y-5">
                  <div class="relative flex items-start">
                    <div class="flex h-6 items-center">
                      <input id="isExisting" aria-describedby="is-existing-description" name="isExisting" type="radio" v-model="isExisting" value="1" class="h-4 w-4 border-gray-300 text-indigo-600 focus:ring-indigo-600" />
                    </div>
                    <div class="ml-3 text-sm leading-6">
                      <label for="is_existing" class="font-medium text-gray-900">{{ $t('Select Existing Site') }}</label>
                    </div>
                  </div>
                  <!-- <div class="relative flex items-start">
                    <div class="flex h-6 items-center">
                      <input id="isExisting" aria-describedby="is-new-description" name="isExisting" type="radio" v-model="isExisting" value="0" class="h-4 w-4 border-gray-300 text-indigo-600 focus:ring-indigo-600" />
                    </div>
                    <div class="ml-3 text-sm leading-6">
                      <label for="is_new" class="font-medium text-gray-900">Create New Site</label>
                    </div>
                  </div> -->
                </div>
              </fieldset>

              <div class="sm:col-span-6" v-if="!vend.customer && isExisting == 1">
                <div class="sm:col-span-6">
                  <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                    {{ $t('Site') }}
                  </label>
                  <MultiSelect
                    v-model="form.customer_id"
                    :options="adminCustomerOptions"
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

              <div class="sm:col-span-6" v-if="vend.customer && vend.customer.person_id">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Site') }}
                </label>
                <div class="mt-1">
                  <input
                    type="text"
                    class="shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed"
                    :value="'#'+(vend.customer.id + 20000) + ' - ' + vend.customer_code + ' - ' + vend.customer_name"
                    disabled
                  />
                </div>
              </div>
              <div class="sm:col-span-6" v-if="vend.customer && !vend.customer.person_id">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Site') }}
                </label>
                <div class="mt-1">
                  <input
                    type="text"
                    class="shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed"
                    :value="'#'+(vend.customer.id + 20000) + ' - ' + (vend.customer.code ? vend.customer.code : '')  + ' - ' + vend.customer_name"
                    disabled
                  />
                </div>
              </div>
<!--
              <div class="sm:col-span-6" v-if="(form.customer.id && !form.customer.person_id) || (!form.customer.id && isExisting != 1)">
                <div class="sm:col-span-2">
                  <FormInput v-model="form.customer.code" :error="form.errors['customer.code']" :disabled="form.customer.person_id">
                    Cust Code
                  </FormInput>
                </div>
                <div class="sm:col-span-3">
                  <FormInput v-model="form.customer.name" :error="form.errors['customer.name']" required="true" :disabled="form.customer.person_id">
                    Cust Name
                  </FormInput>
                </div>
              </div> -->
              <div class="sm:col-span-6 text-blue-600 text-xs" v-if="vend.customer && vend.customer.person_id">
                {{ $t('** Customer Data only editable from CMS') }}
                <span>
                  <a class="text-blue-700" target="_blank" :href="'//admin.happyice.com.sg/person/' + vend.customer.person_id + '/edit'">
                    {{ $t('(Click Here)') }}
                  </a>
                </span>
              </div>
              <div class="sm:col-span-6 text-blue-600 text-xs" v-if="vend.customer && !vend.customer.person_id">
                {{ $t('** Edit customer data') }}
                <span>
                  <a class="text-blue-700" target="_blank" :href="'/customers/' + vend.customer.id + '/edit'">
                    {{ $t('(Click Here)') }}
                  </a>
                </span>
              </div>
              <!-- <div class="sm:col-span-2">
                <DatePicker v-model="form.customer.begin_date" :error="form.errors['customer.begin_date']" @input="onDateFromChanged()"
                v-if="permissions.includes('update vends')">
                  Begin Date
                </DatePicker>
              </div> -->
            </div>

            <!-- <div  v-if="(form.customer.id && !form.customer.person_id) || (!form.customer.id && isExisting != 1)">
              <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6">
              <div class="sm:col-span-6 pt-2 pb-1 md:pt-6 md:pb-3">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-start">
                    <span class="px-4 bg-white text-lg font-medium text-gray-900 rounded"> Contact </span>
                  </div>
                </div>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.contact.name" :error="form.errors['customer.contact.name']" :disabled="form.customer.person_id">
                  Name
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.contact.email" :error="form.errors['customer.contact.email']" :disabled="form.customer.person_id">
                  Email
                </FormInput>
              </div>
              <div class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  Phone Code
                </label>
                <MultiSelect
                  v-model="form.customer.contact.phone_country_id"
                  :options="countryOptions"
                  :disabled="form.customer.person_id"
                  trackBy="id"
                  valueProp="id"
                  label="phone_code"
                  placeholder="Select"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors['customer.contact.phone_country_id']">
                  {{ form.errors['customer.contact.phone_country_id'] }}
                </div>
              </div>
              <div class="sm:col-span-4">
                <FormInput v-model="form.customer.contact.phone_num" required="true" :error="form.errors['customer.contact.phone_num']" :disabled="form.customer.person_id">
                  Phone Number
                </FormInput>
              </div>


              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-start">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> Address </span>
                  </div>
                </div>
              </div>


              <div class="sm:col-span-6">
                <SearchAddressInput v-model="form.customer.address.postcode" @selected="onAddressSelected" required="true" :error="form.errors['customer.address.postcode']" :disabled="form.customer.person_id">
                  Postcode
                </SearchAddressInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.address.unit_num" required="true" :error="form.errors['customer.address.unit_num']">
                  Unit Num
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.address.block_num" :error="form.errors['customer.address.block_num']" :disabled="form.customer.person_id">
                  Block Num
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.address.building" :error="form.errors['customer.address.building']" :disabled="form.customer.person_id">
                  Building Name
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <FormInput v-model="form.customer.address.street_name" required="true" :error="form.errors['customer.address.street_name']" :disabled="form.customer.person_id">
                  Street Name
                </FormInput>
              </div>
              <div class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  Country
                </label>
                <MultiSelect
                  v-model="form.customer.address.country_id"
                  :options="countryOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  placeholder="Select"
                  open-direction="bottom"
                  class="mt-1"
                  :disabled="form.customer.person_id"
                >
                </MultiSelect>
                <div class="text-sm text-red-600" v-if="form.errors['customer.address.country_id']">
                  {{ form.errors['customer.address.country_id'] }}
                </div>
              </div>
              <div class="sm:col-span-3 hidden">
                <FormInput v-model="form.customer.address.latitude">
                  Latitude
                </FormInput>
              </div>
              <div class="sm:col-span-3 hidden">
                <FormInput v-model="form.customer.address.longitude">
                  Longitude
                </FormInput>
              </div>

              <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
                <div class="relative">
                  <div class="absolute inset-0 flex items-center" aria-hidden="true">
                    <div class="w-full border-t border-gray-300"></div>
                  </div>
                  <div class="relative flex justify-start">
                    <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> Operator </span>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-span-6 sm:col-span-6">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                Operator
                <span class="text-red-500">
                   *
                </span>
              </label>
              <MultiSelect
                v-model="form.customer.operator_id"
                :options="operatorOptions"
                trackBy="id"
                valueProp="id"
                label="full_name"
                placeholder="Select"
                open-direction="top"
                class="mt-1"
              >
              </MultiSelect>
              <div class="text-sm text-red-600" v-if="form.errors['customer.operator_id']">
                {{ form.errors['customer.operator_id'] }}
              </div>
            </div>
          </div> -->
          <!-- </div> -->

          <div class="sm:col-span-6 pb-3">
            <span class="flex justify-between">
              <span class="flex space-x-1">
                <!-- <Button
                  type="button"
                  class="bg-green-500 hover:bg-green-600 text-white flex space-x-1"
                  v-if="permissions.includes('update vends')"
                  @click.prevent="saveCustomer(form.customer_id)"
                >
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    Save Site
                  </span>
                </Button> -->
                <Link :href="permissions.includes('read machine-view') ? '/vends' : '/settings'">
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
              <!-- <Button
                type="button"
                class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                v-if="vend && vend.customer && permissions.includes('update vends')"
                @click.prevent="unbindCustomer(form.id)"
              >
                <XCircleIcon class="w-4 h-4"></XCircleIcon>
                <span>
                  Unbind VM & Site
                </span>
              </Button> -->
            </span>
          </div>

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-6 pb-5 mb-3">
            <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('APK Logs') }} </span>
                </div>
              </div>
            </div>
            <!-- The freezer app ignores UPDATELOG and has never filled this table: point to where its logs come from. -->
            <div v-if="isSmartFreezer" class="sm:col-span-6 text-sm text-gray-700">
              {{ $t('A smart freezer sends its logs from Machine Settings, Remote controls, Logs.') }}
              <Link
                v-if="permissions.includes('read machine-settings')"
                :href="'/settings/vend/' + vend.id + '/update'"
                class="ml-1 font-medium text-indigo-600 hover:text-indigo-500"
              >
                {{ $t('Open Machine Settings') }}
              </Link>
            </div>
            <div class="sm:col-span-6 flex justify-between" v-if="!isSmartFreezer">
              <div class="flex space-x-2 items-center">
                <div>
                  <DatePicker
                      v-model="form.trigger_log_date"
                  >
                      {{ $t('From') }}
                  </DatePicker>
                </div>
                <Button
                  class="bg-yellow-500 hover:bg-yellow-600 text-white flex space-x-1 h-fit"
                  @click.prevent="triggerLogUpload(vend.id)"
                >
                  <ArrowUpTrayIcon class="w-4 h-4"></ArrowUpTrayIcon>
                  <span>
                    {{ $t('Trigger Log Upload') }}
                  </span>
                </Button>
              </div>
            </div>
            <div class="sm:col-span-6 flex flex-col mt-3" v-if="!isSmartFreezer">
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
                          {{ $t('Created At') }}
                        </th>
                        <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                          {{ $t('File') }}
                        </th>
                      </tr>
                    </thead>
                    <tbody class="bg-white">
                      <tr v-for="(log, logIndex) in vend.logs" :key="log.id" :class="logIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                          {{ logIndex + 1 }}
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                          {{ formatDatetime(log.created_at) }}
                        </td>
                        <td class="whitespace-nowrap py-4 text-sm text-center">
                          <div class="flex w-0 space-x-2 items-center">
                            <PaperClipIcon class="h-5 w-5 flex-shrink-0 text-gray-400" aria-hidden="true" />
                            <a :href="log.full_url" target="_blank" class="font-medium text-indigo-600 hover:text-indigo-500">{{ $t('Download') }}</a>
                          </div>
                        </td>
                      </tr>
                      <tr v-if="!vend.logs || !vend.logs.length">
                        <td colspan="3" class="whitespace-nowrap py-4 text-sm font-medium text-black text-center">
                          {{ $t('No records found') }}
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
            </div>
            <!-- <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3" v-if="form.id">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-center">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900"> End of Month Inventory Snapshots </span>
                </div>
              </div>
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
                          End of Month
                          <span class="text-xs">
                            (every last day of the month 11.59:59pm)
                          </span>
                        </th>
                        <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                          Action
                        </th>
                      </tr>
                    </thead>
                    <tbody class="bg-white">
                      <tr v-for="(vendSnapshot, vendSnapshotIndex) in vend.vendSnapshots" :key="vendSnapshot.id" :class="vendSnapshotIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                          {{ vendSnapshotIndex + 1 }}
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center">
                          {{ vendSnapshot.endOfMonthNameYear }}
                        </td>
                        <td class="whitespace-nowrap py-4 text-sm text-center">
                          <Button
                            class="bg-gray-200 hover:bg-gray-300"
                            @click="downloadVendSnapshot(vendSnapshot.id)"
                          >
                            <ArrowDownTrayIcon class="w-4 h-4"></ArrowDownTrayIcon>
                          </Button>
                        </td>
                      </tr>
                      <tr v-if="!vend.vendSnapshots || !vend.vendSnapshots.length">
                        <td colspan="3" class="whitespace-nowrap py-4 text-sm font-medium text-black text-center">
                          No records found
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
            </div> -->

            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
  <VendLogModal
    v-if="showLogModal"
    :open="showLogModal"
    :vend="logVend"
    @close="closeLogModal"
  />
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import DatePicker from '@/Components/DatePicker.vue';
import FormInput from '@/Components/FormInput.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import SearchAddressInput from '@/Components/SearchAddressInput.vue';
import { ArrowPathIcon, ArrowUpCircleIcon, ArrowUpTrayIcon, ArrowUturnDownIcon, ArrowUturnLeftIcon, CheckCircleIcon, ClockIcon, PaperClipIcon, XCircleIcon } from '@heroicons/vue/20/solid';
import { defineAsyncComponent, ref, onMounted, onBeforeUnmount, computed } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';

const VendLogModal = defineAsyncComponent(() => import('@/Components/VendLogModal.vue'));
import { fromPairs } from 'lodash';
import { vendCodeLabel } from '@/utils/vendCode';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import { useToast } from "vue-toastification";
import { t } from '@/i18n';

const props = defineProps({
    adminCustomerOptions: Object,
    countries: Object,
    operatorOptions: Object,
    vend: Object,
    type: String,
  })

const form = ref(
  useForm(getDefaultForm())
)

const adminCustomerOptions = ref([])

const booleanStrictOptions = ref([
    {id: 'true', value: t('Yes')},
    {id: 'false', value: t('No')},
])

const countryOptions = ref([])
const isExisting = ref(1)
const operatorOptions = ref([])
const permissions = usePage().props.auth.permissions
const toast = useToast()
const showLogModal = ref(false)
const logVend = ref(null)

function openLogModal(vendData) {
  let targetId = vendData?.id;
  if (!targetId && vendData?.vend_id) {
    targetId = vendData.vend_id;
  }

  logVend.value = {
    ...vendData,
    id: targetId,
    code: vendData?.code || ''
  }
  showLogModal.value = true
}

function closeLogModal() {
  showLogModal.value = false
  logVend.value = null
}

function getDefaultForm() {
  return {
    id: '',
    begin_date: '',
    code: '',
    customer_id: '',
    customer: {
      operator_id: '',
      begin_date: '',
      termination_date: '',
      id: '',
      code: '',
      name: '',
      address: {
        block_num: '',
        building: '',
        country_id: '',
        latitude: '',
        longitude: '',
        postcode: '',
        street_name: '',
        unit_num: '',
      },
      contact: {
        name: '',
        email: '',
        phone_country_id: '',
        phone_num: '',
      },
    },
    termination_date: '',
    trigger_log_date: moment().format('YYYY-MM-DD'),
    is_testing: '',
    is_active: '',
  }
}

onMounted(() => {
  // console.log(JSON.parse(JSON.stringify(props.vend)))
  countryOptions.value = props.countries.data
  operatorOptions.value = props.operatorOptions.data
  form.value = props.vend ? useForm({
    ...props.vend,
    is_active: props.vend.is_active == 1 ? booleanStrictOptions.value.find(option => option.id === 'true') : booleanStrictOptions.value.find(option => option.id === 'false'),
    is_testing: props.vend.is_testing == 1 ? booleanStrictOptions.value.find(option => option.id === 'true') : booleanStrictOptions.value.find(option => option.id === 'false'),
    trigger_log_date: moment().format('YYYY-MM-DD'),
    customer: {
      ...JSON.parse(JSON.stringify(props.vend.customer)),
      code: props.vend.customer && props.vend.customer.person_id && props.vend.customer.virtual_customer_code ? props.vend.customer.virtual_customer_code + ' (' + props.vend.customer.virtual_customer_prefix + ')' : (props.vend.customer ? props.vend.customer.code : null),
      operator_id: props.vend.customer ? props.vend.customer.operator_id ? operatorOptions.value.find(operator => operator.id === props.vend.customer.operator_id) : null : null,
      contact: props.vend.customer ? {
        ...JSON.parse(JSON.stringify(props.vend.customer.contact))
      } : {
        name: '',
        email: '',
        phone_country_id: '',
        phone_num: '',
      },
      address: props.vend.customer ? {
        ...props.vend.customer.delivery_address,
        country_id: props.vend && props.vend.customer && props.vend.customer.delivery_address ? countryOptions.value.find(country => country.id === props.vend.customer.delivery_address.country_id) : null,
      } : {
        block_num: '',
        building: '',
        country_id: '',
        latitude: '',
        longitude: '',
        postcode: '',
        street_name: '',
        unit_num: '',
      },
    },
  }) : useForm(getDefaultForm())
  adminCustomerOptions.value = props.adminCustomerOptions.data.map(customer => ({
    id: customer.id,
    full_name: customer.person_id ? (customer.id + 20000) + ' - ' + customer.name  : customer.code + ' - ' + customer.name,
  }))
  // console.log(JSON.parse(JSON.stringify(form.value)))
})

function syncVendChannels(vendID) {
  router.post('/vends/' + vendID + '/sync-vend-channels', {}, {
    onSuccess: () => {
      toast.success(t('Machine channels synced successfully'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to sync machine channels'), { timeout: 3000 })
    },
    preserveScroll: true,
    preserveState: true,
    replace: true,
  })
}

function formatDatetime(datetime) {
  return datetime ? moment(datetime).format('YYYY-MM-DD hh:mm a') : ''
}

// A smart freezer has no VMC and ignores the vending REBOOTANDROID frame, so Restart APK sends the
// freezer app's own `restart` op and shows its answer (Brian, 2026-11-10).
const isSmartFreezer = computed(() => props.vend?.machine_type === 'smart_freezer')
const freezerRestart = ref({ busy: false, text: '', tone: '' })
let freezerRestartTimer = null

function stopFreezerRestartPoll() {
  if (freezerRestartTimer) {
    clearTimeout(freezerRestartTimer)
    freezerRestartTimer = null
  }
}

function showFreezerRestartAnswer(status, message) {
  freezerRestart.value.busy = false
  if (status === 'ok') {
    freezerRestart.value.tone = 'ok'
    freezerRestart.value.text = t('The machine is restarting the app. It is back in about a minute.')
    toast.success(freezerRestart.value.text, { timeout: 5000 })
    return
  }
  freezerRestart.value.tone = 'bad'
  if (status === 'busy') {
    freezerRestart.value.text = t('A sale is in progress, so the machine did not restart. Try again when the sale ends.')
  } else if (status === 'timeout') {
    freezerRestart.value.text = t('The machine did not answer. It may be offline.')
  } else {
    freezerRestart.value.text = t('The machine did not restart: :status', { status: message || status })
  }
  toast.error(freezerRestart.value.text, { timeout: 6000 })
}

function pollFreezerRestart(vendID, commandID, startedAt) {
  freezerRestartTimer = setTimeout(async () => {
    freezerRestartTimer = null
    try {
      const { data } = await window.axios.get('/vends/' + vendID + '/freezer-restart-app/' + commandID)
      if (data.status !== 'pending') {
        showFreezerRestartAnswer(data.status, data.message)
        return
      }
    } catch (e) {
      // A dropped poll is retried; the command itself was sent.
    }
    if (Date.now() - startedAt > 120000) {
      showFreezerRestartAnswer('timeout')
      return
    }
    pollFreezerRestart(vendID, commandID, startedAt)
  }, 2000)
}

async function restartFreezerApp(vendID) {
  if (freezerRestart.value.busy) return
  if (!confirm(t('Restart the freezer app? The machine refuses while a sale is in progress.'))) return
  stopFreezerRestartPoll()
  freezerRestart.value = { busy: true, text: t('Restart sent. Waiting for the machine to answer...'), tone: '' }
  try {
    const { data } = await window.axios.post('/vends/' + vendID + '/freezer-restart-app')
    pollFreezerRestart(vendID, data.id, Date.now())
  } catch (e) {
    const errors = e?.response?.data?.errors
    const text = (errors && errors.restart && errors.restart[0]) || e?.response?.data?.message || t('Failed to restart APK')
    freezerRestart.value = { busy: false, text, tone: 'bad' }
    toast.error(text, { timeout: 6000 })
  }
}

onBeforeUnmount(stopFreezerRestartPoll)

function restartAPK(vendID) {
  router.post('/vends/' + vendID + '/restart-apk', {}, {
    onSuccess: () => {
      toast.success(t('APK restarted successfully'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to restart APK'), { timeout: 3000 })
    },
    preserveScroll: true,
    preserveState: true,
    replace: true,
  })
}

function restartVMC(vendID) {
  router.post('/vends/' + vendID + '/restart-vmc', {}, {
    onSuccess: () => {
      toast.success(t('VMC restarted successfully'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to restart VMC'), { timeout: 3000 })
    },
    preserveScroll: true,
    preserveState: true,
    replace: true,
  })
}

/**
 * Resolve the bound modem unit on this vend regardless of the JSON key
 * that Laravel used to serialize it. The controller passes the raw Vend
 * model (not a VendResource) so Eloquent's default `$snakeAttributes`
 * converts the `modemUnit` relationship into the snake_case `modem_unit`
 * key in the payload. Falling back to either spelling keeps this page
 * working without having to wire a Resource through the edit() endpoint.
 */
const boundModemUnit = computed(() => {
  const vendValue = props.vend
  if (!vendValue) return null
  return vendValue.modemUnit || vendValue.modem_unit || null
})

/**
 * Whether the action-bar "Reset Modem" button should be enabled. True
 * whenever this vend has a bound modem unit with an id — per the user's
 * spec, "if no remote modem, become GREY", so we gate on modem presence
 * only (not on the is_resetable flag).
 */
const canResetModem = computed(() => {
  const modemUnit = boundModemUnit.value
  return !!(modemUnit && modemUnit.id)
})

/**
 * Reset Modem — mirrors the handler in Vend/Index.vue. Confirms first so
 * a misclick can't accidentally reboot the modem. Uses preserveState /
 * preserveScroll so the Advance Control page stays put after the POST.
 */
function resetModem(modemUnitID) {
  if (!modemUnitID) return
  const approval = confirm(t('Are you sure to reset this modem?'))
  if (!approval) return

  router.post('/modem-units/' + modemUnitID + '/reset', {}, {
    onSuccess: () => {
      toast.success(t('Reset signal sent'), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t('Failed to reset modem'), { timeout: 3000 })
    },
    preserveScroll: true,
    preserveState: true,
    replace: true,
  })
}

function saveCustomer(customerID) {
  form.value.clearErrors()

  form.value
    .transform((data) => ({
      ...data,
      customer: {
        ...data.customer,
        begin_date: data.customer.begin_date && data.customer.begin_date != 'Invalid date' ? data.customer.begin_date : null,
        termination_date: data.customer.termination_date && data.customer.termination_date != 'Invalid date' ? data.customer.termination_date : null,
        operator_id: data.customer.operator_id ? data.customer.operator_id.id : null,
        contact: {
          ...data.customer.contact,
          phone_country_id: data.customer.contact.phone_country_id ? data.customer.contact.phone_country_id.id : null,
        },
        address: {
          ...data.customer.address,
          country_id: data.customer.address.country_id ? data.customer.address.country_id.id : null,
        },
      },
      customer_id: data.customer_id ? data.customer_id.id : null,
      is_existing: isExisting.value,
    }))
    .post('/customers/' + customerID + '/update', {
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
      is_active: data.is_active.id,
      is_testing: data.is_testing.id,
    }))
    .post('/vends/' + vendID + '/update', {
    onSuccess: () => {
      // emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function submit() {
  form.value.clearErrors()

  form.value
    .post('/vends/' + form.value.id + '/update', {
    onSuccess: () => {
      emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function triggerLogUpload() {
  form.value
    .post('/vends/' + form.value.id + '/trigger-log-upload', {
    onSuccess: () => {
      emit('modalClose')
    },
    preserveState: true,
    replace: true,
  })
}

function onAddressSelected(address) {
  form.value.customer.address = {
    block_num: address.BLK_NO,
    building: address.BUILDING,
    country_id: countryOptions.value[0],
    latitude: address.LATITUDE,
    longitude: address.LONGITUDE ?? address.LONGTITUDE,
    postcode: address.POSTAL,
    street_name: address.ROAD_NAME,
    unit_num: '',
  }
  // searchAddressForm.value = null
}

function unbindCustomer(vendID) {
  form.value
      .post('/vends/' + vendID + '/unbind-customer/vends', {
        onSuccess: () => {
        },
        preserveState: true,
        replace: true,
      })
}

</script>