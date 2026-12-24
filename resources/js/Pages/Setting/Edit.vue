<template>
  <Head :title="$t('VM Edit')" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Editing Machine') }}
        <MachineIdLink :vend="vend" />
      </h2>
    </template>

     <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="w-full md:w-2/3 xl:w-1/2">
        <label class="block text-sm font-medium text-gray-700">
          {{ $t('Machine') }}
        </label>
        <MultiSelect
          :key="machineJumpKey"
          :modelValue="currentMachineOption"
          :options="machineJumpOptions"
          valueProp="id"
          label="label"
          :placeholder="$t('Search by code, customer, or ref ID')"
          open-direction="bottom"
          class="mt-1"
          :can-clear="false"
          @selected="onMachineJump"
        >
        </MultiSelect>
      </div>
      <!-- Brian, 2026-11-24 (IDN 10030): Server Price with no Site = mark1 has no RP to send, so the machine sells at
           whatever its controller holds (Rp99.900 / Rp1 there). Said loudly, at the top, from what is SAVED. -->
      <div v-if="serverPriceNoSite" class="mt-4 rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800">
        <div class="flex items-start gap-2">
          <ExclamationTriangleIcon class="h-5 w-5 flex-shrink-0 text-red-500" aria-hidden="true" />
          <div>
            <p class="font-semibold">{{ $t('No Site bound, but this machine is set to Server Price') }}</p>
            <p class="mt-1">{{ $t('ConnectVend has no Reference Price to send, so the machine sells at the prices stored in its own controller, which may be wrong. Bind the machine to its Site (Site section below) and the machine picks up the Site\'s prices within a minute.') }}</p>
          </div>
        </div>
      </div>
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
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ machineKindLabel }} </span>
                </div>
              </div>
            </div>

            <div class="sm:col-span-6 flex space-x-1">
              <div
                  class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit"
                  :class="[vend.is_testing ? 'bg-gray-300' : (vend.is_active ? 'bg-green-300' : 'bg-red-300')]"
              >
                <span v-if="vend.is_testing">
                  {{ $t('Factory') }}
                </span>
                <span v-if="!vend.is_testing && vend.is_active">
                  {{ $t('Active') }}
                </span>
                <span v-if="!vend.is_testing && !vend.is_active && !vend.is_disposed && !vend.is_sold">
                  {{ $t('Not Active') }}
                </span>
                <span v-if="vend.is_disposed">
                  {{ $t('Disposed') }}
                </span>
                <span v-if="vend.is_sold">
                  {{ $t('Sold') }}
                </span>
              </div>
              <!-- <span v-if="vend.delivery_product_mapping_vends" v-for="(deliveryProductMappingVend, index) in vend.delivery_product_mapping_vends">
                <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit text-gray-800 bg-green-400"
                    v-if="deliveryProductMappingVend.delivery_product_mapping && deliveryProductMappingVend.delivery_product_mapping.delivery_platform_operator && deliveryProductMappingVend.delivery_product_mapping.delivery_platform_operator.delivery_platform"
                >
                  {{ deliveryProductMappingVend.delivery_product_mapping.delivery_platform_operator.delivery_platform.name }}
                </div>
              </span> -->
            </div>

            <div class="sm:col-span-2" v-if="vend">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                {{ $t('Machine ID#') }}
              </label>
              <div class="mt-1">
                <input
                  type="text"
                  class="shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed"
                  :value="vendCodeLabel(vend)"
                  disabled
                />
              </div>
              <!--
                Remote screen capture. ONE frame per click - no streaming, and the
                machine shows nothing at all while it is taken. The machine's last
                five pictures are kept privately as history (older ones deleted) and
                served through a permission-checked endpoint, never a public URL.
              -->
              <div class="mt-2" v-if="(isVendingMachine || isSmartFreezer) && vend && vend.code && canOperate">
                <!--
                  Tooltip sits on the wrapper, not the button: a disabled native
                  <button> swallows mouse events, so a tooltip bound to it would
                  never show - and the disabled state is exactly when the operator
                  needs to read why.
                -->
                <span class="inline-flex items-center gap-1">
                  <span class="inline-block" v-tooltip="screenshotTooltip">
                    <Button
                      type="button"
                      class="!text-xs disabled:opacity-50 disabled:cursor-not-allowed"
                      :disabled="screenshotBusy || !screenshotSupported"
                      @click="viewScreen()"
                    >
                      <ArrowPathIcon v-if="screenshotBusy" class="w-4 h-4 mr-1 animate-spin" />
                      {{ screenshotBusy ? $t('Waiting for machine...') : $t('View Screen') }}
                    </Button>
                  </span>
                  <ExclamationCircleIcon
                    v-if="!screenshotSupported"
                    class="w-5 h-5 text-amber-500 cursor-help"
                    :aria-label="$t('Why View Screen is unavailable')"
                    v-tooltip="screenshotUnavailableReason"
                  />
                </span>
              </div>
              <!-- Smart Freezer only (Brian, 2026-12-03): a vending machine has no passcode yet. -->
              <div class="mt-2" v-if="isSmartFreezer && vend && vend.id && permissions.includes('update machine-settings')">
                <FreezerPasscodeButton :url="`/vends/${vend.id}/freezer-passcode`" :machine-code="vend.code" compact />
              </div>
            </div>
            <div class="sm:col-span-4">
              <FormInput v-model="form.label_name" :error="form.errors.label_name">
                {{ $t('Label') }}
              </FormInput>
                <FieldAudit :entry="fieldAudit.label_name" />
            </div>

            <!-- Machine Type is fixed at creation (Setting/Create) and read-only here: it gates
                 which product mappings the machine can bind, and a Smart Chiller's CityBox
                 link travels with it. form.machine_type is still kept populated because the
                 mapping filters and the submit transform read it. -->
            <div class="sm:col-span-6">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                {{ $t('Machine Type') }}
              </label>
              <div class="mt-1">
                <input
                  type="text"
                  class="shadow-sm block w-full sm:w-1/2 text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed"
                  :value="form.machine_type ? $t(form.machine_type.value) : ''"
                  disabled
                />
              </div>
              <p class="mt-1 text-xs text-blue-600">
                {{ $t('Set when the machine was created — not editable. Restricts the mapping lists below to mappings built for this machine kind.') }}
              </p>
              <div class="text-sm text-red-600" v-if="form.errors.machine_type">
                {{ form.errors.machine_type }}
              </div>
            </div>

            <!-- The machine's own record (Brian, 2026-12-10: Begin Date to Modem IMEI): an operator
                 (operator-update machine-settings) only views it. Everything below it is the operator's to
                 change; VendController::update keeps these values for them whatever is posted. -->
            <fieldset
              :disabled="!canEditMachine"
              class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6 min-w-0"
              :class="{ '[&_.custom-multiselect]:pointer-events-none [&_.dp__main]:pointer-events-none': !canEditMachine }"
            >
            <div v-if="!canEditMachine" class="sm:col-span-6 rounded border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-800">
              {{ $t('Machine details are read-only. Ask HappyIce to change them.') }}
            </div>
            <div class="sm:col-span-2">
              <DatePicker v-model="form.begin_date" :error="form.errors.begin_date" @input="onDateFromChanged()"
              v-if="canOperate">
                {{ $t('Begin Date') }}
              </DatePicker>
                <FieldAudit :entry="fieldAudit.begin_date" />
            </div>
            <div class="sm:col-span-2">
              <DatePicker v-model="form.termination_date" :error="form.errors.termination_date" :minDate="form.begin_date"
              v-if="canOperate">
                {{ $t('Retired Date') }}
              </DatePicker>
                <FieldAudit :entry="fieldAudit.termination_date" />
            </div>
            <!-- <div class="sm:col-span-3">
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
            <div class="sm:col-span-3">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                {{ $t('Status') }}
              </label>
              <MultiSelect
                v-model="form.status"
                :options="statusOptions"
                trackBy="id"
                valueProp="id"
                label="value"
                :placeholder="$t('Select')"
                open-direction="bottom"
                class="mt-1"
              >
              </MultiSelect>
                <FieldAudit :entry="fieldAudit.status" />
              <div class="text-sm text-red-600" v-if="form.errors['customer.is_testing']">
                {{ form.errors['customer.is_testing'] }}
              </div>
            </div>
            <div class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Model') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <!-- Chiller: the model is derived from CityBox's `type` (visual-2 → F5, visual-8 → C5)
                     at provisioning and re-read every poll — a hand edit would be overwritten. -->
                <input
                  v-if="isChiller"
                  type="text"
                  :value="form.vend_model_id ? form.vend_model_id.name : (vend.vend_model_name || '—')"
                  disabled
                  class="mt-1 block w-full rounded-md border-gray-300 bg-gray-100 text-gray-700 shadow-sm sm:text-sm"
                />
                <MultiSelect
                  v-else
                  v-model="form.vend_model_id"
                  :options="vendModelOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <p v-if="isChiller" class="mt-1 text-xs text-blue-600">{{ $t('From CityBox (`type`) — not editable.') }}</p>
                <FieldAudit :entry="fieldAudit.vend_model_id" />
                <div class="text-sm text-red-600" v-if="form.errors.simcard_id">
                  {{ form.errors.vend_model_id }}
                </div>
            </div>
            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Machine Sticker') }}
                </label>
                <MultiSelect
                  v-model="form.sticker_id"
                  :options="stickerOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.sticker_ids" />
            </div>
            <div v-if="!isChiller" class="sm:col-span-3">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                <div class="flex space-x-2 items-center">
                    <span>
                      {{ $t('Serial Number') }}
                    </span>
                    <span v-if="form.vend_serial_number_id && form.vend_serial_number_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/vend-serial-numbers?id=' + form.vend_serial_number_id.id">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.vend_serial_number_id"
                  :options="vendSerialNumberOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.vend_serial_number_id" />
                <div class="text-sm text-red-600" v-if="form.errors.key_id">
                  {{ form.errors.key_id }}
                </div>
            </div>
            <div v-if="!isChiller" class="sm:col-span-3">
              <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Machine Key') }}
                </label>
                <MultiSelect
                  v-model="form.key_id"
                  :options="keyOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.key_id" />
                <div class="text-sm text-red-600" v-if="form.errors.key_id">
                  {{ form.errors.key_id }}
                </div>
            </div>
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
                <FieldAudit :entry="fieldAudit.operator_id" />
                <div class="text-sm text-red-600" v-if="form.errors.operator_id">
                  {{ form.errors.operator_id }}
                </div>
                <div class="sm:col-span-3 text-blue-600 text-xs">
                  {{ $t('** If change Operator, the Binded Site\'s Operator will be changed as well') }}
                </div>
            </div>


            <div class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Contract') }}
                </label>
                <MultiSelect
                  v-model="form.vend_contract_id"
                  :options="vendContractOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.vend_contract_id" />
                <div class="text-sm text-red-600" v-if="form.errors.vend_contract_id">
                  {{ form.errors.vend_contract_id }}
                </div>
            </div>

            <hr class="sm:col-span-6">
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2 items-center">
                    {{ $t('Setting Chart') }}
                    <span class="text-red-500">
                      *
                    </span>
                    <span v-if="form.vend_config_id && form.vend_config_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/vend-configs/' + form.vend_config_id.id + '/edit'">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.vend_config_id"
                  :options="vendConfigOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                  @selected="onVendConfigSelected"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.vend_config_id" />
                <div class="text-sm text-red-600" v-if="form.errors.vend_config_id">
                  {{ form.errors.vend_config_id }}
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Current Version') }}
                </label>
                <MultiSelect
                  v-model="form.vend_vend_config_version"
                  :options="versionOptions"
                  trackBy="id"
                  valueProp="id"
                  label="value"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.vend_vend_config_version" />
                <div class="text-sm text-red-600" v-if="form.errors.vend_vend_config_version">
                  {{ form.errors.vend_vend_config_version }}
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Latest Version') }}
                </label>
                <input
                  type="text"
                  class="shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md bg-gray-200 hover:cursor-not-allowed mt-1"
                  :value="latestVersion ?? ''"
                  disabled
                />
            </div>
            <div class="sm:col-span-3" v-if="isVendingMachine && form.vend_config_id">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2 items-center">
                    {{ $t('Machine Prefix') }}
                    <span class="text-red-500" v-if="!isVendConfigNA">
                      *
                    </span>
                    <span v-if="form.vend_prefix_id && form.vend_prefix_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/vend-prefixes?vendPrefixes%5B0%5D=' + form.vend_prefix_id.id">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.vend_prefix_id"
                  :options="vendPrefixOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                  @selected="onVendPrefixSelected"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.vend_prefix_id" />
                <div class="text-sm text-red-600" v-if="form.errors.vend_prefix_id">
                  {{ form.errors.vend_prefix_id }}
                </div>
            </div>

            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Simcard & Number') }}
                </label>
                <MultiSelect
                  v-model="form.simcard_id"
                  :options="simcardOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.simcard_id" />
                <div class="text-sm text-red-600" v-if="form.errors.simcard_id">
                  {{ form.errors.simcard_id }}
                </div>
            </div>

            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2">
                    {{ $t('Card Terminal Company') }}
                    <span v-if="form.card_terminal_id && form.card_terminal_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/card-terminals'">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.card_terminal_id"
                  :options="cardTerminalOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.card_terminal_id" />
                <div class="text-sm text-red-600" v-if="form.errors.card_terminal_id">
                  {{ form.errors.card_terminal_id }}
                </div>
            </div>

            <!--
              Card terminal binding. THIS is the only place a terminal is put on
              a machine — Data Management → Card Terminal maintains the terminal
              list itself and cannot bind. Saving a different terminal closes the
              current binding and opens a new one, so card settlement can still
              resolve last month's report to last month's machine.
            -->
            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2">
                    {{ $t('Card Terminal (Terminal ID)') }}
                    <span>
                      <a class="text-blue-700" target="_blank" :href="'/card-terminal-units'">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.card_terminal_unit_id"
                  :options="cardTerminalUnitOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <!--
                  Who fitted the terminal now on this machine, and when the
                  binding was RECORDED (not the date it covers — a back-dated
                  binding differs). Read off the binding row itself rather than
                  the vend audit, because the Card Settlement page can move a
                  terminal without ever touching this form; those show as "sys".
                  Hover for the machine's last three bindings.
                -->
                <p v-if="cardTerminalBinding?.bound_at" class="mt-1 text-xs text-blue-600 italic" :title="bindingHistoryTitle">
                  {{ $t('bound :time · by :name', { time: fmtBoundAt(cardTerminalBinding.bound_at), name: cardTerminalBinding.bound_by }) }}
                </p>
                <div class="text-sm text-red-600" v-if="form.errors.card_terminal_unit_id">
                  {{ form.errors.card_terminal_unit_id }}
                </div>
            </div>

            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Card Terminal Bound From') }}
                </label>
                <input
                  type="datetime-local"
                  v-model="form.card_terminal_bound_from"
                  class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                />
                <p class="mt-1 text-xs text-gray-500">
                  {{ $t('Leave blank to bind from the moment you save. Only used when the terminal above changes — set the time the terminal was actually fitted if that was earlier.') }}
                  <span v-if="cardTerminalBinding?.bound_from">{{ $t('Current terminal bound from :time.', { time: cardTerminalBinding.bound_from }) }}</span>
                </p>
                <div class="text-sm text-red-600" v-if="form.errors.card_terminal_bound_from">
                  {{ form.errors.card_terminal_bound_from }}
                </div>
            </div>

            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2">
                    {{ $t('Modem Model') }}
                    <span v-if="form.modem_type_id && form.modem_type_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/modem-types?id=' + form.modem_type_id.id">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.modem_type_id"
                  :options="modemTypeOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.modem_type_id" />
                <div class="text-sm text-red-600" v-if="form.errors.modem_type_id">
                  {{ form.errors.modem_type_id }}
                </div>
            </div>
            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2">
                    <span>
                      {{ $t('Modem IMEI') }}
                    </span>
                    <span v-if="form.modem_unit_id && form.modem_unit_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/modem-units?id=' + form.modem_unit_id.id">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.modem_unit_id"
                  :options="modemUnitOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.modem_unit_id" />
                <div class="text-sm text-red-600" v-if="form.errors.modem_unit_id">
                  {{ form.errors.modem_unit_id }}
                </div>
            </div>
            </fieldset>
            <div v-if="isVendingMachine" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Menu Frame') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <MultiSelect
                  v-model="form.menu_frame_id"
                  :options="menuFrameOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.menu_frame_id" />
                <div class="text-sm text-red-600" v-if="form.errors.modem_frame_id">
                  {{ form.errors.modem_frame_id }}
                </div>
            </div>
            <!-- hardcode form.vend_model_id is equals to claw -->
            <div class="sm:col-span-3" v-if="form.vend_model_id && form.vend_model_id.id == 5">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Claw Machine Body') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <MultiSelect
                  v-model="form.claw_machine_body_id"
                  :options="clawMachineBodyOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.claw_machine_body_id" />
                <div class="text-sm text-red-600" v-if="form.errors.claw_machine_body_id">
                  {{ form.errors.claw_machine_body_id }}
                </div>
            </div>
            <div class="sm:col-span-3" v-if="form.vend_model_id && form.vend_model_id.id == 5">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Claw Machine Board') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <MultiSelect
                  v-model="form.claw_machine_board_id"
                  :options="clawMachineBoardOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.claw_machine_board_id" />
                <div class="text-sm text-red-600" v-if="form.errors.claw_machine_board_id">
                  {{ form.errors.claw_machine_board_id }}
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('LCD Monitor') }}
                  <span class="text-red-500">
                    *
                  </span>
                </label>
                <MultiSelect
                  v-model="form.lcd_monitor_id"
                  :options="lcdMonitorOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.lcd_monitor_id" />
                <div class="text-sm text-red-600" v-if="form.errors.lcd_monitor_id">
                  {{ form.errors.lcd_monitor_id }}
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('LED Matrix Panel') }}
                </label>
                <MultiSelect
                  v-model="form.led_matrix_panel_id"
                  :options="ledMatrixPanelOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <FieldAudit :entry="fieldAudit.led_matrix_panel_id" />
                <div class="text-sm text-red-600" v-if="form.errors.led_matrix_panel_id">
                  {{ form.errors.led_matrix_panel_id }}
                </div>
            </div>
            <div v-if="!isChiller" class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Is Server Price?') }}
                </label>
                <MultiSelect
                  v-model="form.is_using_server_price"
                  :options="serverPriceOptions"
                  trackBy="id"
                  valueProp="id"
                  label="value"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                  :disabled="isSmartFreezer"
                  :canClear="!isSmartFreezer"
                >
                </MultiSelect>
                <p v-if="isSmartFreezer" class="mt-1 text-xs text-gray-500">
                  {{ $t('A Smart Freezer always uses Server Price — it has no machine price.') }}
                </p>
                <!-- Server Price = the Site's Reference Price Type (Site edit page, which carries the same
                     switch — one column on the machine, so the two pages always agree). Only the case that
                     needs action is spelled out. -->
                <p v-if="serverPriceNoSite || (!vend.customer && form.is_using_server_price && form.is_using_server_price.id === 'true')" class="mt-1 rounded bg-red-50 px-2 py-1 text-xs font-medium text-red-700">
                  {{ $t('No Site bound: the machine sells at its own controller prices until a Site is bound.') }}
                </p>
                <p v-else-if="!siteSellingPriceType" class="mt-1 text-xs text-amber-700">
                  {{ $t('No Site bound / no Reference Price Type on the Site — the machine uses its machine price until one is set.') }}
                </p>
                <FieldAudit :entry="fieldAudit.is_using_server_price" />
                <div class="text-sm text-red-600" v-if="form.errors.is_using_server_price">
                  {{ form.errors.is_using_server_price }}
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-3">
                <!-- Detected by the system, not chosen (Brian, 2026-10-19; App\Support\FanSignal): a fan is
                     detected once the board reports it running for 60 min in a row (2026-10-30), and stays detected — a fan
                     that later reads 0 is broken, which the 2A alarm is for. -->
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Fan speed signal') }}
                </label>
                <div class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                  <span v-if="fanDetected" class="inline-flex items-center rounded-md bg-green-100 px-2 py-1 font-medium text-green-800">
                    {{ $t('Detected') }}<template v-if="vend.fan_detected_at">&nbsp;{{ $t('since :time', { time: moment(vend.fan_detected_at).format('YYMMDD h:mm a') }) }}</template>
                  </span>
                  <span v-else class="inline-flex items-center rounded-md bg-gray-100 px-2 py-1 font-medium text-gray-700">{{ $t('Not detected') }}</span>
                  <button
                    v-if="fanDetected && canOperate"
                    type="button"
                    class="text-xs font-medium text-indigo-600 hover:underline disabled:text-gray-400"
                    :disabled="fanResetting"
                    @click="resetFanDetection"
                  >{{ $t('Reset fan detection') }}</button>
                </div>
                <p class="mt-1 text-xs text-gray-500">
                  {{ fanDetected
                    ? $t('Set by the system when the board reported a running fan. Reset only after a board or fan is changed or removed.')
                    : $t('Switches on by itself once the board reports a running fan (above 1000) for 60 minutes in a row. No fan alarm until then.') }}
                </p>
                <FieldAudit :entry="fieldAudit.is_fan_enabled" />
            </div>

            <hr class="sm:col-span-6">
            <div class="sm:col-span-6" v-if="form.machine_type && form.machine_type.id === 'smart_chiller'">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Citybox Equipment ID') }}
                </label>
                <!-- Bound at creation (Machine Management › Create › Smart Chiller) and read-only
                     from then on — there is no unbind/rebind for chillers. Editable only while
                     EMPTY, so a vend that lost its link can be repaired. -->
                <div v-if="vend.citybox_equipment_id" class="mt-1 flex flex-wrap items-center gap-2">
                  <span class="inline-flex items-center rounded-md bg-gray-100 px-3 py-2 font-mono text-sm text-gray-900 border border-gray-200">{{ vend.citybox_equipment_id }}</span>
                  <span v-if="vend.citybox_status_json && vend.citybox_status_json.name" class="text-xs text-gray-600">{{ vend.citybox_status_json.name }} · {{ vend.citybox_status_json.device_type }}</span>
                  <span class="text-xs" :class="vend.is_online ? 'text-green-700' : 'text-gray-500'">{{ vend.is_online ? 'online' : 'offline' }}</span>
                </div>
                <template v-else>
                  <!-- Repair picker: the unlinked CityBox fleet, pre-selected to the device whose
                       name this vend last saw (citybox_status_json.name). Falls back to typing. -->
                  <select
                    v-if="cbRepair.devices.length && !cbRepair.manual"
                    v-model="form.citybox_equipment_id"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                  >
                    <option :value="null">{{ $t('— pick the CityBox device —') }}</option>
                    <option v-for="d in cbRepair.devices" :key="d.equipment_id" :value="d.equipment_id">
                      {{ d.name }} · {{ d.equipment_id }} · {{ d.model }} · {{ d.online ? 'online' : 'offline' }}
                    </option>
                  </select>
                  <input
                    v-else
                    v-model="form.citybox_equipment_id"
                    type="text"
                    :placeholder="$t('e.g. ICB23EHWFC5B')"
                    class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
                  />
                  <p class="mt-1 text-xs" :class="cbRepair.matched ? 'text-green-700' : 'text-gray-500'">
                    <span v-if="cbRepair.loading">{{ $t('Loading the CityBox fleet…') }}</span>
                    <span v-else-if="cbRepair.matched">{{ $t('Pre-selected') }} <b>{{ cbRepair.matched.name }}</b> ({{ cbRepair.matched.equipment_id }}) {{ $t('— the device this vend was last synced with. Save to re-link.') }}</span>
                    <span v-else-if="cbRepair.devices.length">{{ $t(':count unlinked device(s) in the CityBox fleet.', { count: cbRepair.devices.length }) }}</span>
                    <span v-else-if="cbRepair.error">{{ cbRepair.error }}</span>
                    <a v-if="cbRepair.devices.length" href="#" class="ml-1 text-indigo-600 hover:underline" @click.prevent="cbRepair.manual = !cbRepair.manual">{{ cbRepair.manual ? $t('pick from list') : $t('type it instead') }}</a>
                  </p>
                </template>
                <p class="mt-1 text-xs text-blue-600">
                  <template v-if="vend.citybox_equipment_id">{{ $t('Linked to this CityBox device at creation · last synced :time · not editable.', { time: vend.citybox_synced_at ? formatDatetime(vend.citybox_synced_at) : $t('never') }) }}</template>
                  <template v-else>{{ $t('Device serial from Citybox (设备号). Normally set automatically when the vend is created from the CityBox fleet — set it here only to repair a lost link.') }}</template>
                </p>
                <FieldAudit :entry="fieldAudit.citybox_equipment_id" />
                <div class="text-sm text-red-600" v-if="form.errors.citybox_equipment_id">
                  {{ form.errors.citybox_equipment_id }}
                </div>
            </div>

            <!-- Recognition check (Brian, 2026-09-21): our mapping is the planogram, but their AI
                 only recognises SKUs loaded on the machine in OPS Pro. Anything we map that their
                 Pre-Stock Setup lacks is listed here, and the Stock In push refuses it. -->
            <div class="sm:col-span-6" v-if="isChiller && chillerUnrecognisable.length">
              <label class="flex justify-start text-sm font-medium text-gray-700">{{ $t('Not loaded in CityBox') }}</label>
              <div class="mt-1 rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-900">
                <div class="font-semibold">
                  {{ $tc(':count mapped channel carry a product this machine does not have in CityBox.|:count mapped channels carry a product this machine does not have in CityBox.', chillerUnrecognisable.length) }}
                </div>
                <div class="mt-1">
                  {{ $tc('Channel|Channels', chillerUnrecognisable.length) }}
                  <b>{{ chillerUnrecognisable.map(c => c.code).join(', ') }}</b> —
                  {{ $t("add the product to this machine's Pre-Stock Setup in OPS Pro, or their AI cannot recognise it when a customer takes one. Stock In refuses to push until then.") }}
                </div>
              </div>
            </div>

            <div class="sm:col-span-6" v-if="isChiller && chillerUnrecognisableUpcoming.length">
              <label class="flex justify-start text-sm font-medium text-gray-700">{{ $t('Upcoming mapping — not loaded in CityBox yet') }}</label>
              <div class="mt-1 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                {{ $tc('Channel|Channels', chillerUnrecognisableUpcoming.length) }}
                <b>{{ chillerUnrecognisableUpcoming.map(c => c.code).join(', ') }}</b> {{ $t("of the upcoming mapping carry a product this machine does not have in CityBox. Add it to the machine's Pre-Stock Setup in OPS Pro") }}
                <b>{{ $t('before') }}</b> {{ $t('the changeover job, or Stock In will withhold those channels.') }}
              </div>
            </div>

            <!-- CityBox status layer: THEIR view of the device (ops status, online, heartbeat), from the
                 last poll on this row — no API call. Sits beside mark1's own Status; neither writes
                 the other (mark1's Status also carries factory/disposed/sold, which their API has no
                 opinion about). -->
            <div class="sm:col-span-6" v-if="isChiller && chillerStatus">
              <label class="flex justify-start text-sm font-medium text-gray-700">{{ $t('CityBox status') }}</label>
              <div class="mt-1 rounded-md border p-3 text-sm"
                   :class="!chillerStatus.is_known ? 'border-gray-200 bg-gray-50' : chillerStatus.is_stale ? 'border-amber-300 bg-amber-50' : chillerStatus.is_retired ? 'border-red-300 bg-red-50' : 'border-gray-200 bg-white'">
                <div class="flex flex-wrap gap-x-6 gap-y-1 items-center">
                  <span>
                    <span class="text-gray-500">{{ $t('Ops status:') }}</span>
                    <span :class="chillerStatus.is_running ? 'text-green-700 font-medium' : 'text-red-700 font-medium'">{{ chillerStatus.ops_label }}</span>
                  </span>
                  <span>
                    <span class="text-gray-500">{{ $t('Connection:') }}</span>
                    <span :class="chillerStatus.online ? 'text-green-700' : 'text-gray-700'">{{ chillerStatus.online ? $t('online') : $t('offline') }}</span>
                    <span v-if="!chillerStatus.online && chillerStatus.heartbeat_last_offline" class="text-xs text-gray-500"> {{ $t('since :time', { time: chillerStatus.heartbeat_last_offline }) }}</span>
                  </span>
                  <span v-if="chillerStatus.device_state">
                    <span class="text-gray-500">{{ $t('Machine:') }}</span>
                    <span :class="chillerStatus.device_state === 'FREE' ? 'text-green-700' : chillerStatus.device_state === 'NOT_FOUND' ? 'text-gray-600' : 'text-indigo-700 font-medium'">{{ chillerStatus.device_state_label }}</span>
                    <span class="text-xs text-gray-500"> ({{ chillerStatus.device_state }})</span>
                  </span>
                  <span><span class="text-gray-500">{{ $t('Model:') }}</span> {{ chillerStatus.model }}</span>
                  <span v-if="chillerStatus.name"><span class="text-gray-500">{{ $t('CityBox name:') }}</span> {{ chillerStatus.name }}</span>
                  <span class="text-xs" :class="chillerStatus.is_stale ? 'text-amber-800 font-medium' : 'text-gray-500'">
                    <template v-if="!chillerStatus.is_known">{{ $t('Not polled yet.') }}</template>
                    <template v-else-if="chillerStatus.is_stale">{{ $t('Stale — last sync :time. Press Pull.', { time: formatDatetime(chillerStatus.synced_at) }) }}</template>
                    <template v-else>{{ $t('Synced :time', { time: formatDatetime(chillerStatus.synced_at) }) }}</template>
                  </span>
                </div>
                <p v-if="chillerStatus.poll" class="mt-2 text-xs" :class="chillerStatus.poll.ok ? 'text-gray-500' : 'text-amber-800'">
                  {{ $t('Last poll :time', { time: chillerStatus.poll.at }) }} · {{ chillerStatus.poll.ok ? $t(':count SKU seen, :ms ms', { count: chillerStatus.poll.products_seen, ms: chillerStatus.poll.duration_ms }) : $t('failed: :error', { error: chillerStatus.poll.error || $t('error') }) }}
                  <span v-if="chillerStatus.last_ops_open"> · {{ $t('Last ops door-open :time', { time: chillerStatus.last_ops_open.at }) }}</span>
                </p>
                <p v-if="chillerStatus.is_retired" class="mt-2 text-xs text-red-700">{{ $t('CityBox reports this unit as removed (已撤机). Set ConnectVend\'s Status to Inactive if it is no longer in service.') }}</p>
              </div>
            </div>
            <!-- DEPRECATED (2026-07): prefix→mapping binding retired — this dropdown now
                 lists ALL active mappings (name asc) and no longer depends on the prefix,
                 so the v-if="form.vend_prefix_id" gate was removed. -->
            <div class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2 items-center">
                    {{ $t('Product Mapping (current)') }}
                    <span class="text-red-500" v-if="isVendingMachine && !isVendConfigNA">
                      *
                    </span>
                    <span v-if="form.product_mapping_id && form.product_mapping_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/product-mappings/' + form.product_mapping_id.id + '/edit'">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                  </div>
                </label>
                <!-- A chiller's planogram is ours since 2026-09-21: it is bound here like any other
                     machine's (the option list already offers Smart Chiller mappings only), and one
                     mapping can serve several chillers. -->
                <MultiSelect
                  v-model="form.product_mapping_id"
                  :options="filteredProductMappingOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <!-- Stays visible for as long as the mismatch does, not just at the
                     moment of choosing — 2487's wrong mapping sat here for six days and
                     the page gave no hint on any of the visits in between. -->
                <div v-if="currentMappingCoversNothing" class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-xs text-amber-800">
                  <span class="font-semibold">{{ $t('Covers 0 of :count active slot(s).', { count: activeChannelCount }) }}</span>
                  {{ $t('This mapping holds no product for any slot this machine reports, which usually means it belongs to a different machine model. Sales will record no product and no cost, so gross profit will read as 100%.') }}
                </div>
                <FieldAudit :entry="fieldAudit.product_mapping_id" />
                <div class="text-sm text-red-600" v-if="form.errors.vend_prefix_id">
                  {{ form.errors.vend_prefix_id }}
                </div>
                <div class="text-sm text-red-600" v-if="form.errors.product_mapping_id">
                  {{ form.errors.product_mapping_id }}
                </div>
            </div>
            <div class="sm:col-span-3">
                <label for="text" class="flex justify-start text-sm font-medium text-gray-700">
                  <div class="flex space-x-2 items-center">
                    {{ $t('Product Mapping (upcoming)') }}
                    <span v-if="form.upcoming_product_mapping_id && form.upcoming_product_mapping_id.id">
                      <a class="text-blue-700" target="_blank" :href="'/product-mappings/' + form.upcoming_product_mapping_id.id + '/edit'">
                        <ArrowTopRightOnSquareIcon class="w-4 h-4"></ArrowTopRightOnSquareIcon>
                      </a>
                    </span>
                    <span v-if="presetUpcomingName" class="text-xs font-normal text-blue-600">
                      {{ $t('Pre-set upcoming: :name', { name: presetUpcomingName }) }}
                    </span>
                  </div>
                </label>
                <MultiSelect
                  v-model="form.upcoming_product_mapping_id"
                  :options="filteredUpcomingProductMappingOptions"
                  trackBy="id"
                  valueProp="id"
                  label="name"
                  :placeholder="$t('Select')"
                  open-direction="bottom"
                  class="mt-1"
                >
                </MultiSelect>
                <!-- Stays visible for as long as the mismatch does, not just at the
                     moment of choosing — 2487's wrong mapping sat here for six days and
                     the page gave no hint on any of the visits in between. -->
                <div v-if="upcomingMappingCoversNothing" class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-xs text-amber-800">
                  <span class="font-semibold">{{ $t('Covers 0 of :count active slot(s).', { count: activeChannelCount }) }}</span>
                  {{ $t('This mapping holds no product for any slot this machine reports, which usually means it belongs to a different machine model. Sales will record no product and no cost, so gross profit will read as 100%.') }}
                </div>
                <FieldAudit :entry="fieldAudit.upcoming_product_mapping_id" />
                <div class="text-sm text-red-600" v-if="form.errors.upcoming_product_mapping_id">
                  {{ form.errors.upcoming_product_mapping_id }}
                </div>
                <!-- <div class="flex justify-end mt-2" v-if="showPromoteUpcoming">
                  <Button
                    type="button"
                    :class="[
                      'bg-blue-500 hover:bg-blue-600 text-white flex space-x-1',
                      isPromoting ? 'opacity-50 cursor-not-allowed' : '',
                    ]"
                    :disabled="isPromoting"
                    @click.prevent="promoteUpcomingProductMapping"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      Update Product Mapping
                    </span>
                  </Button>
                </div> -->
            </div>

            <!-- Smart Freezer: the mapping is a basket planogram, so draw the door (the same grid the
                 Ops Dashboard popup, the ProductMapping editor and the kiosk show) instead of a row
                 list. It follows the mapping picked above, before save. Price = the Site's RP tier,
                 which is what a freezer sells at (it has no board price). -->
            <div v-if="isSmartFreezer" class="sm:col-span-6">
              <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <span class="text-sm font-medium text-gray-700">
                  {{ $t('Planogram') }}
                  <span class="text-xs font-normal text-gray-500">
                    · {{ $t(':count of :total bound', { count: freezerPlanogramItems.length, total: freezerSlotCount }) }}
                    <template v-if="vend?.customer?.selling_price_type"> · {{ $t('prices at RP:type', { type: vend.customer.selling_price_type }) }}</template>
                    {{ $t('· qty on hand now') }}
                  </span>
                </span>
                <button type="button" class="text-xs text-blue-600 hover:underline" @click="loadStock" :disabled="stockLoading">
                  {{ stockLoading ? $t('Loading…') : $t('Refresh qty') }}
                </button>
              </div>
              <p v-if="stockRefusal" class="mb-2 text-xs text-amber-700">{{ stockRefusal }}</p>
              <div v-if="!freezerPlanogramItems.length" class="rounded-md border border-dashed border-gray-300 py-8 text-center text-sm text-gray-500">
                {{ $t('No products mapped yet.') }}
              </div>
              <!-- On-hand qty sits in each cell and is overwritten there (no separate Stock Qty
                   table for a freezer — Brian, 2026-10-03). It is the SAVED machine's stock, so a
                   cell whose product differs from the saved mapping shows a dash until Save. -->
              <SmartFreezerPlanogramGrid
                v-else
                :basket-layout="freezerBasketLayout"
                :items="freezerPlanogramItems"
                :format-price="formatFreezerPrice"
                show-qty
              >
                <template #qty="{ item }">
                  <StockQtyInline
                    v-if="item.stock"
                    compact
                    :vend-id="vend.id"
                    :channel="item.stock"
                    :can-edit="canEditStock"
                    @saved="loadStock"
                  />
                  <span
                    v-else
                    class="inline-flex items-center rounded bg-gray-100 px-1.5 py-0.5 text-xs font-bold text-gray-400"
                    v-tooltip="stockLoading ? $t('Loading…') : $t('Not on the saved machine yet — Save to stock this division')"
                  >—</span>
                </template>
                <template #cell-footer="{ item }">
                  <div
                    v-if="item.stock?.history?.length"
                    class="mt-1.5 truncate text-[11px] italic text-blue-600"
                    v-tooltip="item.stock.history.map(stockQtyLine).join('  |  ')"
                  >
                    {{ stockQtyLine(item.stock.history[0]) }}
                  </div>
                </template>
              </SmartFreezerPlanogramGrid>
            </div>

            <!-- Mock menu card (Brian, 2026-12-15): the SAVED mapping drawn as this machine's menu screen, at the prices
                 it charges (MachineMenuPreview). Every machine but a chiller; the freezer's real picture follows. -->
            <div v-if="machineMenuPreview && !isChiller" class="sm:col-span-6">
              <MenuScreenPreview
                :items="machineMenuPreview.items || []"
                :isSmart="!!machineMenuPreview.is_smart"
                :basketLayout="machineMenuPreview.basket_layout || []"
                :machine="machineMenuPreview"
              />
            </div>

            <!-- The freezer's own picture of its shop page, taken after each mapping push (app 70+). -->
            <FreezerMenuScreenshot
              v-if="isSmartFreezer && vend && vend.id"
              :vend-id="vend.id"
              :can-request="canOperate"
            />

            <!-- Vend Channels Section -->
              <div v-if="!isSmartFreezer" class="flex flex-col sm:col-span-5">
                <!-- A chiller's on-hand qty sits in its own columns of this table and is overwritten
                     there (no separate Stock Qty table — Brian, 2026-10-08, as the freezer's planogram). -->
                <div v-if="isChiller" class="mb-3">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-gray-500">
                      {{ $t('Qty = on hand now (CityBox\'s count, refreshed every minute)') }}
                    </span>
                    <button type="button" class="text-xs text-blue-600 hover:underline" @click="loadStock" :disabled="stockLoading">
                      {{ stockLoading ? $t('Loading…') : $t('Refresh qty') }}
                    </button>
                  </div>
                  <p v-if="stockRefusal" class="mt-1 text-xs text-amber-700">{{ stockRefusal }}</p>
                  <p v-else-if="canEditStock" class="mt-1 text-xs text-gray-500">
                    {{ $t('An Adjust is sent to CityBox straight away (on the chiller\'s last door-open session) and read back.') }}
                  </p>
                </div>
                <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
                  <div class="inline-block min-w-full py-2 align-middle md:px-4 lg:px-6">
                    <div class="overflow-hidden shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                      <table class="min-w-full divide-y divide-gray-300">
                        <thead class="bg-gray-50">
                          <tr>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900"> {{ $t('Channel Code') }} </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" v-if="form.product_mapping_id && form.product_mapping_id.name !== 'N/A'"> {{ $t('Thumbnail') }} </th>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" v-if="form.product_mapping_id && form.product_mapping_id.name !== 'N/A'"> {{ $t('Product') }} </th>
                            <!-- P1/P2 are VMC price levels. A CityBox chiller has no VMC and
                                 sells at one price their portal sets, so it gets a single column. -->
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" v-if="isChiller">
                              <div class="flex justify-center">
                                <span> {{ $t('CityBox Price') }} </span>
                                <span v-if="profile && profile.base_currency">
                                  ({{ profile.base_currency.currency_symbol }})
                                </span>
                                <ExclamationCircleIcon class="w-5 h-5 self-center pl-1" v-tooltip="$t('Selling price from CityBox — the promo price when their portal sets one, otherwise the list price. Read-only.')"></ExclamationCircleIcon>
                              </div>
                            </th>
                            <!-- A Smart Freezer has no board price either: it always sells at the Ref Price. -->
                            <template v-else-if="isVendingMachine">
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900">
                                <div class="flex justify-center">
                                  <span> P1 </span>
                                  <span v-if="profile && profile.base_currency">
                                    ({{ profile.base_currency.currency_symbol }})
                                  </span>
                                  <ExclamationCircleIcon class="w-5 h-5 self-center pl-1" v-tooltip="$t('Actual Price on Vending Machine')"></ExclamationCircleIcon>
                                </div>
                              </th>
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900" v-if="vendChannels.some(channel => 'amount2' in channel)">
                                <div class="flex justify-center">
                                  <span> P2 </span>
                                  <span v-if="profile && profile.base_currency">
                                    ({{ profile.base_currency.currency_symbol }})
                                  </span>
                                  <ExclamationCircleIcon class="w-5 h-5 self-center pl-1" v-tooltip="$t('Discounted Price on 2nd Purchase')"></ExclamationCircleIcon>
                                </div>
                              </th>
                            </template>
                            <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900"> {{ $t('Ref Price') }}<template v-if="!isChiller"> {{ vend?.customer?.selling_price_type }}</template> </th>
                            <template v-if="isChiller">
                              <th scope="col" class="px-3 py-3.5 text-center text-sm font-semibold text-gray-900"> {{ $t('Qty') }} </th>
                              <th scope="col" class="px-3 py-3.5 text-left text-sm font-semibold text-gray-900"> {{ $t('Last changed by hand') }} </th>
                            </template>
                          </tr>
                        </thead>
                        <tbody class="bg-white">
                          <tr v-for="(channel, channelIndex) in vendChannels" :key="channel.id" :class="channelIndex % 2 === 0 ? undefined : 'bg-gray-50'">
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-center"> {{ channel.code }} </td>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center" v-if="form.product_mapping_id && form.product_mapping_id.name !== 'N/A'">
                              <div class="flex justify-center">
                                <img class="h-24 w-24 md:h-20 md:w-20 rounded-lg object-contain bg-white border border-gray-200 p-1" :src="channel.product.thumbnail.full_url" alt="" v-if="channel.product && channel.product.thumbnail"/>
                              </div>
                            </td>
                            <td class="py-4 pl-4 pr-3 text-sm font-semibold text-gray-900 sm:pl-6 text-left" v-if="form.product_mapping_id && form.product_mapping_id.name !== 'N/A'">
                              <span v-if="channel.product && channel.product.code"> {{ channel.product.code }} - </span>
                              <span v-if="channel.product && channel.product.name"> {{ channel.product.name }} </span>
                            </td>
                            <td
                              class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center"
                              v-if="isChiller"
                              v-tooltip="channel.amount2 != null && channel.amount2 !== channel.amount ? $t('CityBox list price :price', { price: formatCurrency(channel.amount2) }) : ''"
                            >
                              {{ formatCurrency(channel.amount) }}
                            </td>
                            <template v-else-if="isVendingMachine">
                              <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                                {{ formatCurrency(channel.amount) }}
                              </td>
                              <td
                                class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center"
                                v-if="vendChannels.some(channel => 'amount2' in channel)"
                              >
                                {{ formatCurrency(channel.amount2) }}
                              </td>
                            </template>
                            <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium text-gray-900 sm:pl-6 text-center">
                              {{ channel.product && channel.product.selling_prices[0] ? (channel.product.selling_prices[0].amount/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) : null }}
                            </td>
                            <template v-if="isChiller">
                              <td class="whitespace-nowrap px-3 py-4 text-sm text-gray-900 text-center">
                                <!-- Stock is per SKU: a SKU on several codes is one stock row, so only its
                                     first row here can Adjust it; the others show the same figure. -->
                                <StockQtyInline
                                  v-if="chillerStockRows[channelIndex]?.stock"
                                  :vend-id="vend.id"
                                  :channel="chillerStockRows[channelIndex].stock"
                                  :can-edit="canEditStock && chillerStockRows[channelIndex].primary"
                                  is-chiller
                                  @saved="loadStock"
                                />
                                <span
                                  v-else-if="channel.product"
                                  class="text-gray-400"
                                  v-tooltip="stockLoading ? $t('Loading…') : $t('Not on the saved machine yet — Save to stock this product')"
                                >—</span>
                                <div
                                  v-if="chillerStockRows[channelIndex]?.stock && !chillerStockRows[channelIndex].primary"
                                  class="text-[11px] text-gray-400"
                                >{{ $t('same stock as :code', { code: chillerStockRows[channelIndex].primaryCode }) }}</div>
                              </td>
                              <td class="px-3 py-4 text-xs text-blue-600 italic">
                                <template v-if="chillerStockRows[channelIndex]?.primary && chillerStockRows[channelIndex].stock.history.length">
                                  <div>{{ stockQtyLine(chillerStockRows[channelIndex].stock.history[0]) }}</div>
                                  <div
                                    v-if="chillerStockRows[channelIndex].stock.history.length > 1"
                                    class="not-italic text-gray-500"
                                    v-tooltip="chillerStockRows[channelIndex].stock.history.slice(1).map(stockQtyLine).join('  |  ')"
                                  >{{ $t('earlier (:count)', { count: chillerStockRows[channelIndex].stock.history.length - 1 }) }}</div>
                                </template>
                              </td>
                            </template>
                          </tr>
                          <tr v-if="!vendChannels || !vendChannels.length">
                            <td :colspan="isVendingMachine ? 6 : (isChiller ? 7 : 5)" class="whitespace-nowrap py-4 text-sm font-medium text-gray-600 text-center"> {{ $t('No Records Found') }} </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </div>
              </div>

            <hr class="sm:col-span-6">

            <!-- Validation error summary — always visible when save fails -->
            <div
              id="vend-error-summary"
              v-if="form && form.errors && Object.keys(form.errors).length > 0"
              class="sm:col-span-6 rounded-md border border-red-300 bg-red-50 p-4"
            >
              <div class="flex items-start space-x-2">
                <ExclamationCircleIcon class="w-5 h-5 text-red-500 mt-0.5 flex-shrink-0" />
                <div class="flex-1">
                  <p class="text-sm font-semibold text-red-700 mb-1">{{ $t('Please fix the following errors before saving:') }}</p>
                  <ul class="list-disc list-inside space-y-0.5">
                    <li
                      v-for="(message, field) in form.errors"
                      :key="field"
                      class="text-sm text-red-600"
                    >
                      {{ message }}
                    </li>
                  </ul>
                </div>
              </div>
            </div>

            <!-- Save / Replace Mapping — floating footer (same pattern as
                 Customer/Edit) so the machine save stays reachable on this
                 very long form. The Site section below keeps its own inline
                 Save Site / Unbind buttons: they act on the site, not the vend. -->
            <FloatingActionBar>
              <template #left>
                <Button
                  type="button"
                  class="bg-blue-500 hover:bg-blue-600 text-white flex space-x-1"
                  v-if="canOperate && form.upcoming_product_mapping_id"
                  @click.prevent="replaceProductMapping(vend.id)"
                >
                  <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                  <span>
                    {{ $t('Replace Current Product Mapping') }}
                  </span>
                </Button>
              </template>
              <Button
                type="button"
                class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1"
                @click.prevent="goBack"
              >
                <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                <span> {{ $t('Back') }} </span>
              </Button>
              <Button
                type="button"
                class="bg-green-500 hover:bg-green-600 text-white flex space-x-1"
                v-if="canOperate"
                @click.prevent="saveVend(vend.id)"
              >
                <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                <span>
                  {{ $t('Save :kind', { kind: machineKindLabel }) }}
                </span>
              </Button>
            </FloatingActionBar>
            </div>
            <div>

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
                    v-if="vend.customer && vend.customer.person_id"
                >
                    <div class="flex flex-col">
                      {{ $t('From CMS') }}
                    </div>
                </div>
                <!-- <div
                    class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border w-fit bg-gray-300"
                    v-if="!vend.customer || !vend.customer.id"
                >
                    <div class="flex flex-col">
                      No Site Binding
                    </div>
                </div> -->
              </div>
              <!-- {{ Boolean((form.customer.id && !form.customer.person_id) || !form.customer.id) }} <br>
              {{ Boolean(form.customer.id && !form.customer.person_id) }}
              {{ Boolean(!form.customer.id) }} -->
              <fieldset class="sm:col-span-6" v-if="!vend.customer">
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
                  <FieldAudit :entry="fieldAudit.customer_id" />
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
                <FieldAudit :entry="fieldAudit.customer_id" />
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
                <FieldAudit :entry="fieldAudit.customer_id" />
              </div>

              <!-- <div class="sm:col-span-6 grid grid-cols-1 gap-3 sm:grid-cols-6" v-if="(vend.customer.id && !vend.customer.person_id) || (!vend.customer.id && isExisting != 1)"> -->
                <!-- <div class="sm:col-span-2">
                  <FormInput v-model="form.customer.code" :error="form.errors['customer.code']" :disabled="form.customer.person_id">
                    Cust Code
                  </FormInput>
                </div>
                <div class="sm:col-span-3">
                  <FormInput v-model="form.customer.name" :error="form.errors['customer.name']" required="true" :disabled="form.customer.person_id">
                    Cust Name
                  </FormInput>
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

            <div v-if="grabSiteNotice" class="sm:col-span-6 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                {{ grabSiteNotice.waiting
                  ? $t('Grab store :ref: the new address has been sent to Grab and is waiting for it.', { ref: grabSiteNotice.merchant_id })
                  : $t('This machine sells Grab store :ref, which was set up at :site. Grab may still show that address.', { ref: grabSiteNotice.merchant_id, site: grabSiteNotice.old_site }) }}
                <a :href="grabSiteNotice.url" target="_blank" class="underline font-medium">{{ $t('Open it on Grab Stores') }}</a>
            </div>

            <div class="sm:col-span-6 pt-3">
                <span class="flex space-x-1">
                  <span class="flex space-x-1">
                    <Button
                      type="button"
                      class="bg-green-500 hover:bg-green-600 text-white flex space-x-1"
                      v-if="permissions.includes('update vend-settings') && !vend.customer"
                      @click.prevent="saveCustomer(form.customer_id)"
                    >
                      <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                      <span>
                        {{ $t('Save Site') }}
                      </span>
                    </Button>
                    <Button
                      type="button"
                      class="bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1"
                      @click.prevent="goBack"
                    >
                      <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                      <span>
                        {{ $t('Back') }}
                      </span>
                    </Button>
                  </span>
                  <Button
                    type="button"
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                    v-if="vend && vend.customer && permissions.includes('update vend-settings')"
                    @click.prevent="unbindCustomer(form.id)"
                  >
                    <XCircleIcon class="w-4 h-4"></XCircleIcon>
                    <span>
                      {{ $t('Unbind Machine & Site') }}
                    </span>
                  </Button>
                  <Button
                    type="button"
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                    v-if="vend && vend.customer && permissions.includes('update vend-settings')"
                    @click.prevent="unbindCustomerDeactivate(form.id)"
                  >
                    <XCircleIcon class="w-4 h-4"></XCircleIcon>
                    <span>
                      {{ $t('Unbind Machine & Deactivate Site') }}
                    </span>
                  </Button>
                </span>
              </div>
          </div>
          </div>

          <div class="relative mb-5">
            <div class="absolute inset-0 flex items-center" aria-hidden="true">
              <div class="w-full border-t border-gray-300"></div>
            </div>
            <div class="relative flex justify-start">
              <span class="px-2 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Site Binding History') }} </span>
            </div>
          </div>
          <nav :aria-label="$t('Progress')">
            <ol role="list" class="overflow-hidden">
              <li v-for="(customerVendBinding, customerVendBindingIndex) in customerVendBindings" :key="customerVendBinding.id" :class="[customerVendBindingIndex !== customerVendBindings.length - 1? 'pb-3' : 'relative bg-gray-300 rounded']">
                <template v-if="true">
                  <span class="group relative flex items-start">
                    <span class="flex h-9 items-center">
                      <span class="relative z-10 flex h-8 w-8 items-center justify-center rounded-full" :class="[customerVendBinding.is_binding ? 'bg-green-600' : 'bg-red-600']">
                        <LockClosedIcon class="h-5 w-5 text-white" aria-hidden="true" v-if="customerVendBinding.is_binding"/>
                        <LockOpenIcon class="h-5 w-5 text-white" aria-hidden="true" v-if="!customerVendBinding.is_binding"/>
                      </span>
                    </span>
                    <span class="ml-4 flex min-w-0 flex-col">
                      <span class="text-sm font-medium">
                        <span v-if="customerVendBinding.customer?.virtual_customer_prefix">
                          ({{ customerVendBinding.customer.id + 20000 }}{{ vend.vend_prefix_name ? ' - ' + vend.vend_prefix_name : '' }})
                        </span>
                        {{ customerVendBinding?.customer?.name }}
                      </span>
                      <span class="text-sm text-gray-500">
                        {{ customerVendBinding.created_at ? formatDatetime(customerVendBinding.created_at) : '' }}
                        <!-- Who did it. Rows before 2025-01-15 have no user_id
                             (the column was added later), so fall back to a
                             dash rather than showing nothing. -->
                        <span class="ml-1">&middot; {{ $t('by :name', { name: customerVendBinding.user ? customerVendBinding.user.name : '—' }) }}</span>
                      </span>
                    </span>
                  </span>
                </template>
              </li>
            </ol>
          </nav>
          <template v-if="!customerVendBindings || !customerVendBindings.length">
            <span class="group relative flex items-start">
              <span class="flex h-9 items-center">
                <span class="relative z-10 flex h-8 w-8 items-center justify-center rounded-full bg-red-600">
                  <MinusCircleIcon class="h-5 w-5 text-white" aria-hidden="true"/>
                </span>
              </span>
              <span class="ml-4 flex min-w-0 flex-col pt-2">
                <span class="text-sm font-medium">
                  {{ $t('No Records Found') }}
                </span>
              </span>
            </span>
          </template>

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-6 pb-5 mb-3">
            <div v-if="isVendingMachine" class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('APK Logs') }} </span>
                </div>
              </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-6 flex justify-between">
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
            <div v-if="isVendingMachine" class="sm:col-span-6 flex flex-col mt-3">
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

            <div v-if="isVendingMachine" class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('APK Parameter') }} </span>
                </div>
              </div>
            </div>

             <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Grab Enabled?') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.is_enable_grab_collection)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.is_enable_grab_collection)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Display Screen Available?') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.has_display_screen)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.has_display_screen)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('QR Payment Method') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.is_enable_soft_keyboard_qr_pay)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.is_enable_soft_keyboard_qr_pay)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Cash Payment Method') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.is_enable_soft_keyboard_cash_pay)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.is_enable_soft_keyboard_cash_pay)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>
             <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('Credit Card Payment Method') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.is_enable_soft_keyboard_credit_card_pay)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.is_enable_soft_keyboard_credit_card_pay)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>
            <div v-if="isVendingMachine" class="sm:col-span-2">
                <label class="flex justify-start text-sm font-medium text-gray-700">
                  {{ $t('HID Payment Method') }}
                </label>
                <div class="mt-2 block sm:text-sm flex items-center">
                   <CheckIcon v-if="isApkParamTrue(vend.is_enable_soft_keyboard_hid_pay)" class="w-5 h-5 text-green-500" />
                   <XMarkIcon v-else-if="isApkParamFalse(vend.is_enable_soft_keyboard_hid_pay)" class="w-5 h-5 text-red-500" />
                   <span v-else>{{ $t('Not Detected') }}</span>
                </div>
            </div>

            <div class="sm:col-span-6 pt-2 pb-1 md:pt-5 md:pb-3">
              <div class="relative">
                <div class="absolute inset-0 flex items-center" aria-hidden="true">
                  <div class="w-full border-t border-gray-300"></div>
                </div>
                <div class="relative flex justify-start">
                  <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded"> {{ $t('Advance Control') }} </span>
                </div>
              </div>
            </div>

            <div v-if="isVendingMachine" class="sm:col-span-6 mb-4 rounded-md bg-blue-50 p-4 shadow-sm border border-blue-200">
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
                  <p>
                    {{ $t('Remotely restart VMC and APK to address issues of Card Terminal not responding and Alert on Lost of Transaction/Sales from Cash Sales/ Card Terminal /via QR / No Digital Screen Activity.') }}
                  </p>
                  <div class="mt-3 text-blue-800">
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

            <!-- Smart Chiller (CityBox) ops actions — only rendered for that machine type. -->
            <div class="sm:col-span-6" v-if="vend.machine_type === 'smart_chiller'">
              <!-- The ONE Open Door / Pull pair on this page (the copy beside the Equipment ID
                   was removed 2026-09-02 — do not add another). Open Door is gated on what
                   CityBox last reported: offline, or a session in progress, and their API
                   refuses anyway — say why instead of failing. -->
              <div class="rounded-md bg-indigo-50 p-3 mb-2 text-xs text-indigo-800">
                <span class="font-semibold">{{ $t('CityBox Smart Chiller.') }}</span>
                {{ $t('Open Door unlocks the cabinet for restocking (ops open — not a customer session). Pull refreshes status and live stock from CityBox now.') }}
                <span v-if="!vend.citybox_equipment_id" class="text-red-600 font-semibold">{{ $t('Set the Citybox Equipment ID above and save first.') }}</span>
                <span v-else-if="openDoorBlockedReason" class="text-amber-800 font-semibold">{{ openDoorBlockedReason }}</span>
              </div>
              <span class="flex space-x-1" v-if="permissions.includes('update operations')">
                <Button
                    class="bg-indigo-600 hover:bg-indigo-700 text-white flex space-x-1 disabled:opacity-50 disabled:cursor-not-allowed"
                    :disabled="!vend.citybox_equipment_id || !!openDoorBlockedReason"
                    v-tooltip="openDoorBlockedReason || $t('Unlock the cabinet for restocking')"
                    @click.prevent="cityboxOpenDoor(vend.id)"
                  >
                    <LockOpenIcon class="w-4 h-4"></LockOpenIcon>
                    <span>{{ $t('Open Door (Restock)') }}</span>
                </Button>
                <Button
                    class="bg-indigo-500 hover:bg-indigo-600 text-white flex space-x-1"
                    :disabled="!vend.citybox_equipment_id"
                    @click.prevent="cityboxPull(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>{{ $t('Pull from CityBox') }}</span>
                </Button>
              </span>
            </div>

            <SmartFreezerRemoteControls
              v-if="isSmartFreezer && vend && vend.id && permissions.includes('read machine-settings')"
              :vend-id="vend.id"
            />

            <RemoteCardTerminalPanel
              v-if="isSmartFreezer && vend && vend.id && permissions.includes('read machine-settings')"
              :vend-id="vend.id"
              :bound-unit-id="cardTerminalBinding?.card_terminal_unit_id ?? null"
            />

            <!-- Smart Freezer: no VMC, and its APK ignores RESET / REBOOTANDROID, so only the two
                 nudges it does act on are offered (TYPESYNCAPICHANNELSLOTLIST → re-fetch /menu,
                 TYPESYNCSETTINGSPARAM → re-read settings). -->
            <div v-if="isSmartFreezer" class="sm:col-span-6 rounded-md bg-blue-50 p-3 text-xs text-blue-800 border border-blue-200">
              <span class="font-semibold">{{ $t('Smart Freezer.') }}</span>
              {{ $t("Push Products Info makes the kiosk re-fetch its menu now; Sync APK Settings makes it re-read its settings. Remote restart is not available — use Restart app in the kiosk's maintenance menu on site.") }}
              <span class="text-red-500 font-semibold">{{ $t('Not delivered to machines with \'offline\' status.') }}</span>
            </div>

            <div v-if="!isChiller" class="sm:col-span-6">
              <span class="flex space-x-1">
                <Button
                    v-if="isVendingMachine"
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                    @click.prevent="restartVMC(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      {{ $t('Restart VMC') }}
                    </span>
                </Button>
                <Button
                    v-if="isVendingMachine"
                    class="bg-red-500 hover:bg-red-600 text-white flex space-x-1"
                    @click.prevent="restartAPK(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      {{ $t('Restart APK') }}
                    </span>
                </Button>
                <Button
                    class="bg-yellow-500 hover:bg-yellow-600 text-black flex space-x-1"
                    @click.prevent="syncChannels(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <span>
                      {{ $t('Push Products Info to Machine') }}
                    </span>
                </Button>
                <Button
                    class="bg-yellow-500 hover:bg-yellow-600 text-black flex space-x-1"
                    @click.prevent="syncApkSettings(vend.id)"
                  >
                    <ArrowPathIcon class="w-4 h-4"></ArrowPathIcon>
                    <div class="flex flex-col text-left">
                      <span>
                        {{ $t('Sync APK Settings') }}
                      </span>
                      <span class="text-xs" v-if="vend.latest_sync_apk_setting_job && vend.latest_sync_apk_setting_job.response_at">
                        {{ $t('(last response at: :time)', { time: formatDatetime(vend.latest_sync_apk_setting_job.response_at) }) }}
                      </span>
                    </div>
                </Button>
              </span>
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

  <!-- Remote screen capture result. The <img> src points at a permission-checked
       endpoint, not a public URL, and the server sends no-store so it never lands
       in a shared cache. -->
  <Modal :open="screenshotModalOpen" @modalClose="closeScreenshot()">
    <template #header>
      {{ $t('Machine Screen - #:code', { code: vendCodeLabel(vend) }) }}
    </template>

    <div class="flex flex-col items-center">
      <!-- At the top: under a tall picture and the history strip it fell below the fold. -->
      <div class="mb-3 flex justify-end w-full">
        <Button type="button" :disabled="screenshotBusy || !screenshotSupported" @click="openScreenshot()">
          <ArrowPathIcon v-if="screenshotBusy" class="w-4 h-4 mr-1 animate-spin" />
          {{ screenshotBusy ? $t('Waiting for machine...') : $t('Capture again') }}
        </Button>
      </div>

      <div v-if="screenshotState === 'pending'" class="py-16 flex flex-col items-center text-gray-600">
        <ArrowPathIcon class="w-10 h-10 animate-spin text-sky-500" />
        <p class="mt-4 text-base">{{ $t('Asking the machine...') }}</p>
        <p class="mt-1 text-sm text-gray-400 text-center max-w-md">
          {{ $t('Nothing appears on the machine\'s own screen. If someone is using it, it waits until they finish (up to a minute).') }}
        </p>
      </div>

      <div v-else-if="screenshotState === 'busy'" class="py-16 flex flex-col items-center text-gray-600">
        <ExclamationCircleIcon class="w-10 h-10 text-amber-500" />
        <p class="mt-4 text-base">{{ $t('The machine is in use, so no screenshot was taken.') }}</p>
        <p v-if="screenshotMessage" class="mt-1 text-sm text-gray-500 text-center max-w-md">{{ screenshotMessage }}</p>
        <p class="mt-1 text-sm text-gray-400 text-center max-w-md">{{ $t('A sale is never interrupted. Try again in a minute.') }}</p>
      </div>

      <div v-else-if="screenshotState === 'failed'" class="py-16 flex flex-col items-center text-gray-600">
        <ExclamationCircleIcon class="w-10 h-10 text-red-500" />
        <p class="mt-4 text-base">{{ $t('No screenshot.') }}</p>
        <p v-if="screenshotMessage" class="mt-1 text-sm text-gray-500 text-center max-w-md">{{ screenshotMessage }}</p>
      </div>

      <div v-else-if="screenshotState === 'timeout'" class="py-16 flex flex-col items-center text-gray-600">
        <ExclamationCircleIcon class="w-10 h-10 text-amber-500" />
        <p class="mt-4 text-base">{{ $t('The machine did not answer.') }}</p>
        <p class="mt-1 text-sm text-gray-400 text-center max-w-md">
          {{ $t('It may be offline or on a weak connection. Check that it is online and try again.') }}
        </p>
      </div>

      <div v-else-if="screenshotState === 'ready'" class="w-full flex flex-col items-center">
        <img
          :src="screenshotUrl"
          :alt="$t('Machine screen')"
          class="max-h-[70vh] w-auto rounded border border-gray-300 shadow-sm"
        />
        <p class="mt-3 text-xs text-gray-500">
          {{ $t('Captured :time', { time: screenshotCapturedAt }) }}<template v-if="screenshotViewingId"> {{ $t('(from history)') }}</template> - {{ $t("only this machine's last :count pictures are kept; older ones are deleted. The system also takes one at 07:00 and 17:00.", { count: screenshotHistoryKeep }) }}
        </p>
      </div>

      <!-- History: the machine's last five pictures (VendScreenshotHistory), each served through
           the same permission-checked route as the live one. -->
      <div v-if="screenshotHistory.length" class="mt-5 w-full border-t border-gray-200 pt-3">
        <p class="mb-2 text-xs font-medium text-gray-600">{{ $t('Last :count pictures', { count: screenshotHistoryKeep }) }}</p>
        <div class="flex gap-2 overflow-x-auto pb-1">
          <button
            v-for="shot in screenshotHistory"
            :key="shot.id"
            type="button"
            class="flex-none flex flex-col items-center rounded border p-1"
            :class="screenshotViewingId === shot.id ? 'border-sky-500 ring-1 ring-sky-500' : 'border-gray-200 hover:border-gray-400'"
            @click="viewScreenshotFromHistory(shot)"
          >
            <img :src="shot.image_url" loading="lazy" alt="" class="h-24 w-auto rounded" />
            <span class="mt-1 text-[11px] text-gray-600">{{ shot.captured_at }}</span>
            <span v-if="shot.auto" class="text-[11px] text-gray-400">{{ $t('Auto') }}</span>
            <span v-else-if="shot.requested_by" class="text-[11px] text-gray-400">{{ shot.requested_by }}</span>
          </button>
        </div>
      </div>

    </div>
  </Modal>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
  import { vendCodeLabel } from '@/utils/vendCode'
import AttachmentList from '@/Components/AttachmentList.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import FloatingActionBar from '@/Components/FloatingActionBar.vue';
import DatePicker from '@/Components/DatePicker.vue';

import FormInput from '@/Components/FormInput.vue';
import FieldAudit from '@/Components/FieldAudit.vue';
import StockQtyInline from '@/Components/StockQtyInline.vue';
import { stockQtyLine, useStockQty } from '@/composables/useStockQty';
import Modal from '@/Components/Modal.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import SearchAddressInput from '@/Components/SearchAddressInput.vue';
import FreezerPasscodeButton from '@/Components/FreezerPasscodeButton.vue';
import SmartFreezerPlanogramGrid from '@/Components/SmartFreezerPlanogramGrid.vue';
import FreezerMenuScreenshot from '@/Components/SmartFreezer/FreezerMenuScreenshot.vue';
import MenuScreenPreview from '@/Components/ProductMapping/MenuScreenPreview.vue';
import SmartFreezerRemoteControls from '@/Components/SmartFreezerRemoteControls.vue';
import RemoteCardTerminalPanel from '@/Components/RemoteCardTerminalPanel.vue';
import { ArrowPathIcon, ArrowUpTrayIcon, ArrowTopRightOnSquareIcon, ArrowUturnLeftIcon, CheckCircleIcon, MinusCircleIcon, CheckIcon, LockClosedIcon, LockOpenIcon, ExclamationCircleIcon, ExclamationTriangleIcon, PaperClipIcon, XCircleIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import { ref, reactive, onMounted, onUnmounted, computed, watch, nextTick } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { fromPairs } from 'lodash';
import moment from 'moment';
import { useToast } from "vue-toastification";
import { t, tc } from '@/i18n';

const props = defineProps({
    // The machine moved to another Site; its HIPL Grab store still has the old one (GrabStoreChangeRequests::siteNoticeFor).
    grabSiteNotice: { type: Object, default: null },
    adminCustomerOptions: Object,
    cardTerminalOptions: Object,
    cardTerminalUnitOptions: Object,
    cardTerminalBinding: Object,
    cashlessTerminalOptions: Object,
    machineJumpOptions: Array,
    clawMachineBoardOptions: [Array, Object],
    clawMachineBodyOptions: [Array, Object],
    countries: Object,
    keyOptions: Object,
    lcdMonitorOptions: [Array, Object],
    ledMatrixPanelOptions: [Array, Object],
    menuFrameOptions: [Array, Object],
    modemTypeOptions: [Array, Object],
    modemUnitOptions: [Array, Object],
    operatorOptions: Object,
    machineTypeOptions: Object,
    productMappingOptions: Object,
    simcardOptions: Object,
    type: String,
    upcomingProductMappingOptions: Object,
    mappingChannelCoverage: Object,
    vend: Object,
    selectedProductMapping: Object,
    vendConfigOptions: Object,
    vendContractOptions: Object,
    vendModelOptions: Object,
    vendPrefixOptions: Object,
    vendSerialNumberOptions: Object,
    stickerOptions: Object,
    versionOptions: [Array, Object],
    // ChillerStatus::toArray() — null for anything but a Smart Chiller.
    chillerStatus: Object,
    // null = this machine answers "View Screen"; else why not (ScreenshotEligibility).
    screenshotUnavailableReason: { type: String, default: null },
    chillerUnrecognisable: { type: Array, default: () => [] },
    chillerUnrecognisableUpcoming: { type: Array, default: () => [] },
    // MachineMenuPreview::forVend — the mock menu card; null for a chiller or no mapping.
    machineMenuPreview: { type: Object, default: null },
  })

// One question, asked once: is this a CityBox Smart Chiller? Every
// vending-machine-only block on this page (hardware pickers, APK sections,
// VMC/APK buttons, unbind) is gated on it. Keyed on the persisted vend, not the
// form, so a mis-set picker can never expose or hide the wrong controls.
const isChiller = computed(() => props.vend && props.vend.machine_type === 'smart_chiller')
// Pricing source is locked to "Yes" for a freezer (Vend::requiresServerPrice()).
const isSmartFreezer = computed(() => props.vend && props.vend.machine_type === 'smart_freezer')
// VMC-board-only controls (setting chart, prefix, menu frame, LCD / LED panel, fan signal,
// P1/P2 board prices, APK Parameter readout, log upload, Restart VMC/APK, View Screen).
// A Smart Freezer runs our APK on a Zijia board with no VMC, and its APK does not handle
// RESET / REBOOTANDROID / UPDATELOG / screenshot frames. VendController::update relaxes
// the matching `required` rules for both kinds.
const isVendingMachine = computed(() => !isChiller.value && !isSmartFreezer.value)
const machineKindLabel = computed(() => isChiller.value ? t('Smart Chiller') : (isSmartFreezer.value ? t('Smart Freezer') : t('Vending Machine')))

// Why Open Door cannot be pressed right now, from CityBox's last poll (ChillerStatus):
// null = go ahead. Only a KNOWN busy state blocks (door open / customer session /
// maintenance). NOT_FOUND is not a block: prod 2026-09-02 shows units online per
// box_list yet NOT_FOUND on get_device_status_new (C6001/C6002, no planogram yet) —
// their open-door API is the arbiter there, and a refusal comes back as a toast.
const DOOR_BUSY_STATES = ['OPENING', 'BUSY', 'MAINTENANCE']
const openDoorBlockedReason = computed(() => {
  const s = props.chillerStatus
  if (!isChiller.value || !s || !s.is_known) return null
  if (!s.online) return t('Offline — CityBox cannot open the door. Pull to re-check.')
  if (s.device_state && DOOR_BUSY_STATES.includes(String(s.device_state).toUpperCase())) {
    return t('CityBox reports the machine is :state — try again when idle.', { state: (s.device_state_label || s.device_state).toLowerCase() })
  }
  return null
})

const form = ref(
  useForm(getDefaultForm())
)

const machineJumpKey = ref(0)
const currentMachineOption = computed(() => props.machineJumpOptions?.find(option => option.id === props.vend?.id) ?? null)

function onMachineJump(option) {
  if (!option || option.id === props.vend?.id) {
    return
  }
  if (form.value.isDirty && !confirm(t('You have unsaved changes on this machine. Leave without saving?'))) {
    // Remount: the dropdown keeps showing the machine just picked otherwise.
    machineJumpKey.value++
    return
  }
  router.visit(route('settings.edit', option.id))
}

// Back to wherever this page was opened from. A new tab has nowhere to go back
// to, so it falls back to the Machine Settings list.
function goBack() {
  const canGoBack = window.navigation?.canGoBack ?? window.history.length > 1
  if (!canGoBack) {
    router.visit('/settings')
    return
  }
  // History restores the page as it was; reload so it shows what was just saved.
  const stopListening = router.on('navigate', () => {
    stopListening()
    router.reload()
  })
  window.history.back()
}

const page = usePage();
const adminCustomerOptions = ref([])

const booleanStrictOptions = ref([
    {id: 'true', value: t('Yes')},
    {id: 'false', value: t('No')},
])
const booleanStrictLEDOptions = ref([
    {id: 'true', value: t('Yes -> Hard')},
    {id: 'false', value: t('No -> Soft')},
])
const statusOptions = ref([
    {id: 'factory', value: t('Factory (JB)')},
    {id: 'active', value: t('Active')},
    {id: 'inactive', value: t('Inactive')},
    {id: 'disposed', value: t('Disposed')},
    {id: 'sold', value: t('Sold')},
])

const cardTerminalOptions = ref([])

// "bound <when> by <who>" under the Card Terminal picker, plus the machine's
// last three bindings on hover. bound_at is when the binding was RECORDED;
// bound_from (its own field above) is the date it covers.
const fmtBoundAt = (iso) => (iso ? moment(iso).format('YYMMDD hh:mm a') : '')
const bindingHistoryTitle = computed(() => {
  const rows = props.cardTerminalBinding?.history ?? []
  if (!rows.length) {
    return ''
  }

  return tc('Last :count binding on this machine:|Last :count bindings on this machine:', rows.length) + '\n'
    + rows.map((r) => r.terminal_id
      + ' · ' + (r.bound_from ?? t('open')) + ' → ' + (r.bound_until ?? t('open'))
      + ' · ' + t('recorded :time by :name', { time: fmtBoundAt(r.bound_at), name: r.bound_by })).join('\n')
})
const cardTerminalUnitOptions = ref([])
const cashlessTerminalOptions = ref([])
const clawMachineBoardOptions = ref([])
const clawMachineBodyOptions = ref([])
const countryOptions = ref([])
const customerVendBindings = ref([])
const lcdMonitorOptions = ref([])
const ledMatrixPanelOptions = ref([])
const menuFrameOptions = ref([])
const modemTypeOptions = ref([])
const modemUnitOptions = ref([])
const operatorCountry = page.props.auth.operatorCountry;
const keyOptions = ref([])
const isExisting = ref(1)
const operatorOptions = ref([])
const permissions = page.props.auth.permissions
// HappyIce staff edit the whole machine. An operator (Brian, 2026-12-10) views the machine's own record
// (Begin Date to Modem IMEI) and changes the rest: label, mapping, server price, Site, stock, View Screen,
// everyday freezer controls. The server enforces both (App\Support\MachineSettingsAccess).
const canEditMachine = permissions.includes('update machine-settings')
const canOperate = canEditMachine || permissions.includes('operator-update machine-settings')
const machineTypeOptions = ref([])
const productMappingOptions = ref([])

// Mapping choices follow the machine's identity (2026-08-12): a Smart Freezer lists only
// smart-freezer mappings, a chiller only chiller mappings, a VM only vending mappings.
// Placeholder rows ("--- Clear ---", the global N/A) and the currently-assigned mapping stay
// visible regardless, so a legacy mismatch can be SEEN and corrected rather than silently hidden.
// The server enforces the same rule in VendController::update — this filter is UX, not the guard.
function currentMachineTypeId() {
  return form.value && form.value.machine_type && form.value.machine_type.id
    ? form.value.machine_type.id
    : 'vending_machine'
}
function mappingOptionMatchesMachineType(option, selectedId) {
  if (!option.id || option.name === 'N/A' || option.id === selectedId) return true
  return (option.machine_type || 'vending_machine') === currentMachineTypeId()
}
const filteredProductMappingOptions = computed(() => {
  const selectedId = form.value && form.value.product_mapping_id ? form.value.product_mapping_id.id : null
  return productMappingOptions.value.filter(o => mappingOptionMatchesMachineType(o, selectedId))
})
const filteredUpcomingProductMappingOptions = computed(() => {
  const selectedId = form.value && form.value.upcoming_product_mapping_id ? form.value.upcoming_product_mapping_id.id : null
  return upcomingProductMappingOptions.value.filter(o => mappingOptionMatchesMachineType(o, selectedId))
})

// ---------------------------------------------------------------------------
// "This mapping covers none of this machine's slots"
// ---------------------------------------------------------------------------
// Machine 2487 ran six days on a planogram from a different machine family
// (channels 31-38/61-66 against its real 11-19/40-49 — zero overlap). Nothing
// refused it and nothing said a word, while every sale was booked with no
// product and no COGS. See UNATTRIBUTED_SALES_AUDIT_2026-09-23.md.
//
// The server sends a covered-slot count per offered mapping, vending machines
// only (a freezer's and a chiller's channels are CREATED from the mapping, so
// coverage there is tautological) — an empty payload therefore means "cannot
// judge", and every helper below answers false rather than warning blindly.
const activeChannelCount = computed(() => props.mappingChannelCoverage?.active_channels || 0)

function coveredSlots(mappingId) {
  const covered = props.mappingChannelCoverage?.covered
  if (!covered || mappingId == null) return null
  const n = covered[mappingId]
  return n === undefined ? null : n
}

// A real mapping (not the N/A placeholder) that holds nothing for any live slot.
function coversNothing(selection) {
  if (!selection || !selection.id || selection.name === 'N/A') return false
  if (!activeChannelCount.value) return false
  return coveredSlots(selection.id) === 0
}

const currentMappingCoversNothing = computed(() => coversNothing(form.value?.product_mapping_id))
const upcomingMappingCoversNothing = computed(() => coversNothing(form.value?.upcoming_product_mapping_id))

// Ask once, at the moment of choosing — the banner below keeps saying it
// afterwards, so declining is the only thing that needs handling here.
// `reverting` guards the watcher against its own rollback write, and
// `prompted` against asking twice for the same mapping: saving redirects back
// and rebuilds the form, which moves this ref again without the user touching
// anything.
let reverting = false
const prompted = {}

function confirmMappingChoice(field, label) {
  return (selection, previous) => {
    if (reverting) {
      reverting = false
      return
    }
    // Only judge an actual user switch; the form's first build has no previous.
    if (previous === undefined) return
    const newId = selection?.id ?? null
    const oldId = previous?.id ?? null
    if (newId === oldId || !coversNothing(selection)) return
    if (prompted[field] === newId) return
    prompted[field] = newId

    const ok = window.confirm(
      t('":name" covers 0 of this machine\'s :count active slot(s).', { name: selection.name, count: activeChannelCount.value }) + '\n\n' +
      t('That usually means it belongs to a different machine model. If you save it, sales will still take money but will be recorded with no product and no cost, so gross profit will read as 100%.') +
      '\n\n' + (label === 'current' ? t('Set it as the current mapping anyway?') : t('Set it as the upcoming mapping anyway?'))
    )

    if (!ok) {
      reverting = true
      form.value[field] = previous
    }
  }
}

watch(() => form.value?.product_mapping_id, confirmMappingChoice('product_mapping_id', 'current'))
watch(() => form.value?.upcoming_product_mapping_id, confirmMappingChoice('upcoming_product_mapping_id', 'upcoming'))

// When the user actively switches machine type, drop selections that no longer match so the
// server guard is never hit by accident. First assignment (form build on load) has no previous
// value and is left alone — a grandfathered legacy mismatch stays selected and visible.
watch(
  () => (form.value && form.value.machine_type ? form.value.machine_type.id : null),
  (newType, oldType) => {
    if (!newType || !oldType || newType === oldType) return
    const stillValid = (sel) =>
      !sel || !sel.id || sel.name === 'N/A' || (sel.machine_type || 'vending_machine') === newType
    if (!stillValid(form.value.product_mapping_id)) form.value.product_mapping_id = null
    if (!stillValid(form.value.upcoming_product_mapping_id)) form.value.upcoming_product_mapping_id = null
  }
)
// Pricing source per machine. The tier (RP1–RP5) is never chosen here — it is
// the Site's selling_price_type; the machine only follows it or not.
const serverPriceOptions = ref([
  {id: 'true', value: t('Server Price')},
  {id: 'false', value: t('Machine Price')},
])
// Saved state, what the machine runs on now (MachinePriceDelivery::noSiteServerPrice).
const serverPriceNoSite = computed(() => !isChiller.value && !props.vend?.customer && ['1', 'true'].includes(String(props.vend?.is_using_server_price)))
const siteSellingPriceType = computed(() => props.vend?.selling_price_type ?? props.vend?.customer?.selling_price_type ?? null)
const simcardOptions = ref([])
const upcomingProductMappingOptions = ref([])
const toast = useToast()

// ── Remote screen capture ────────────────────────────────────────────────────
// One frame per click. The server publishes a SCREENSHOT frame on the machine's
// MQTT command topic with a single-use token, the machine captures silently and
// POSTs the image back, and we poll until it lands. The live picture is held in
// cache for 10 minutes; the machine's last five are also kept privately as history
// (VendScreenshotHistory). Both are served through permission-checked endpoints.
// Which machines answer the SCREENSHOT frame is decided server-side, once
// (App\Support\ScreenshotEligibility: big board app 317+, freezer app 12+, never
// a small board or a chiller), and arrives as a reason string - null = supported.
// The server refuses an unsupported machine with the same text.
const screenshotUnavailableReason = computed(() => props.screenshotUnavailableReason || null)

const screenshotSupported = computed(() => !screenshotUnavailableReason.value)

const screenshotTooltip = computed(() => screenshotSupported.value
  ? t('Show this machine\'s latest screenshot (taken automatically at 07:00 and 17:00, or by an earlier click). Capture again asks the machine for a fresh one: it waits until nobody is using it (up to a minute), and nothing appears on its screen.')
  : screenshotUnavailableReason.value)

const screenshotModalOpen = ref(false)
const screenshotBusy = ref(false)
const screenshotState = ref('idle')   // idle | pending | ready | busy | failed | timeout
const screenshotMessage = ref(null)   // the machine's own reason on busy / failed
const screenshotUrl = ref(null)
const screenshotCapturedAt = ref(null)
const screenshotHistory = ref([])     // newest first, at most screenshotHistoryKeep
const screenshotHistoryKeep = ref(5)
const screenshotViewingId = ref(null) // a history picture shown in the big frame
let screenshotPoll = null
let screenshotDeadline = 0
// Every second: each poll is one cache read, and a 2 s interval cost the operator ~1 s on average
// once the picture had landed.
const SCREENSHOT_POLL_MS = 1000

function stopScreenshotPoll() {
  if (screenshotPoll) {
    clearTimeout(screenshotPoll)
    screenshotPoll = null
  }
}

// Chained, not setInterval: a slow answer never stacks a second request behind it.
function scheduleScreenshotPoll() {
  stopScreenshotPoll()
  if (pageUnmounted) {
    return
  }
  screenshotPoll = setTimeout(pollScreenshot, SCREENSHOT_POLL_MS)
}

function loadScreenshotHistory(newerThan = null, retries = 2) {
  if (!props.vend || !props.vend.id) {
    return Promise.resolve()
  }
  return axios.get(`/vends/${props.vend.id}/screenshots`)
    .then(({ data }) => {
      screenshotHistoryKeep.value = data.keep || 5
      screenshotHistory.value = data.items || []
      // The server answers the live view first and files the history copy just after, so a
      // fetch right on "ready" can miss the newest one: look again shortly.
      const newest = screenshotHistory.value[0]?.captured_at
      if (newerThan && (!newest || newest < newerThan) && retries > 0 && screenshotModalOpen.value) {
        setTimeout(() => loadScreenshotHistory(newerThan, retries - 1), 1500)
      }
    })
    .catch(() => {})
}

function viewScreenshotFromHistory(shot) {
  if (screenshotBusy.value) {
    return
  }
  screenshotViewingId.value = shot.id
  screenshotUrl.value = shot.image_url
  screenshotCapturedAt.value = shot.captured_at
  screenshotMessage.value = null
  screenshotState.value = 'ready'
}

function closeScreenshot() {
  screenshotModalOpen.value = false
  stopScreenshotPoll()
  screenshotBusy.value = false
  // Drop the reference so the browser stops holding the image once the operator
  // is done looking at it.
  screenshotUrl.value = null
  screenshotState.value = 'idle'
  screenshotHistory.value = []
  screenshotViewingId.value = null
}

// "View Screen" opens on the newest kept picture (the 07:00 / 17:00 auto capture or an earlier
// click); "Capture again" in the popup asks the machine for a fresh one. A machine with no
// picture yet is asked at once.
function viewScreen() {
  if (!props.vend || !props.vend.id || screenshotBusy.value || !screenshotSupported.value) {
    return
  }
  screenshotModalOpen.value = true
  screenshotState.value = 'idle'
  screenshotMessage.value = null
  screenshotUrl.value = null
  screenshotViewingId.value = null
  loadScreenshotHistory().then(() => {
    if (!screenshotModalOpen.value) {
      return
    }
    const newest = screenshotHistory.value[0]
    if (newest) {
      viewScreenshotFromHistory(newest)
    } else {
      openScreenshot()
    }
  })
}

function openScreenshot() {
  if (!props.vend || !props.vend.id || screenshotBusy.value || !screenshotSupported.value) {
    return
  }

  screenshotModalOpen.value = true
  screenshotState.value = 'pending'
  screenshotMessage.value = null
  screenshotUrl.value = null
  screenshotViewingId.value = null
  screenshotBusy.value = true
  const history = loadScreenshotHistory()

  axios.post(`/vends/${props.vend.id}/screenshot`)
    .then(() => {
      // Give the machine two minutes: the MQTT round trip plus a capture and an
      // upload over cellular. The server's token expires on the same schedule.
      screenshotDeadline = Date.now() + 120000
      scheduleScreenshotPoll()
    })
    .catch((e) => {
      screenshotBusy.value = false
      const msg = e?.response?.data?.message
      if (e?.response?.status === 429) {
        // Server-side cooldown. The machine is fine - we simply asked too soon,
        // so don't tell the operator it failed to answer. Keep the popup on the
        // newest kept picture when there is one; close it when there is none.
        toast.info(msg || t('Give the machine a few seconds before asking again.'))
        history.then(() => {
          const newest = screenshotHistory.value[0]
          if (newest && screenshotModalOpen.value) {
            viewScreenshotFromHistory(newest)
          } else {
            screenshotState.value = 'idle'
            screenshotModalOpen.value = false
          }
        })
        return
      }
      if (e?.response?.status === 422) {
        // Not supported (old build, small board) - the button's hover says the same.
        screenshotState.value = 'failed'
        screenshotMessage.value = msg || t('This machine cannot take a screenshot.')
        return
      }
      screenshotState.value = 'timeout'
      toast.error(msg || t('Could not ask the machine for a screenshot.'))
    })
}

// A modal left open while the operator navigates away would otherwise leave
// the poll timer running against a dead component.
// A poll still in flight when the page closes must not schedule the next one.
let pageUnmounted = false
onUnmounted(() => {
  pageUnmounted = true
  stopScreenshotPoll()
})

function pollScreenshot() {
  if (!props.vend || !props.vend.id) {
    return
  }

  if (Date.now() > screenshotDeadline) {
    stopScreenshotPoll()
    screenshotBusy.value = false
    screenshotState.value = 'timeout'
    return
  }

  axios.get(`/vends/${props.vend.id}/screenshot`)
    .then(({ data }) => {
      // Closed while this poll was in flight: nothing to show, nothing to reschedule.
      if (!screenshotModalOpen.value) {
        return
      }
      if (data.status === 'ready') {
        stopScreenshotPoll()
        screenshotBusy.value = false
        screenshotUrl.value = data.image_url
        screenshotCapturedAt.value = data.captured_at
        screenshotState.value = 'ready'
        loadScreenshotHistory(data.captured_at)
      } else if (data.status === 'busy' || data.status === 'failed') {
        // The machine answered, but without a picture - say why instead of timing out.
        stopScreenshotPoll()
        screenshotBusy.value = false
        screenshotMessage.value = data.message || null
        screenshotState.value = data.status
      } else if (data.status === 'timeout') {
        stopScreenshotPoll()
        screenshotBusy.value = false
        screenshotState.value = 'timeout'
      } else if (data.status === 'pending') {
        scheduleScreenshotPoll()
      }
    })
    .catch(() => {
      stopScreenshotPoll()
      screenshotBusy.value = false
      screenshotState.value = 'timeout'
    })
}
const vendChannels = ref([]);
const originalVendChannels = ref([]);
const selectedProductMapping = ref(props.selectedProductMapping ?? null);
// Mapping ids whose FULL record (with productMappingItems) we've already pulled
// from the server. The dropdown's option objects carry only id/name, so an empty
// item list there means "not loaded yet", not "this mapping is empty" — we fetch
// once to tell the two apart. Remembering what we fetched is what stops a
// genuinely item-less mapping from looping fetch → empty → fetch.
const fetchedMappingPreviewIds = new Set();
const vendConfigOptions = ref([])
const vendContractOptions = ref([])
const vendModelOptions = ref([])
const vendPrefixOptions = ref([])
const vendSerialNumberOptions = ref([])
const stickerOptions = ref([])
const fieldAudit = ref({})
// Setting-chart versions are letters in alphabetical sequence (VendConfig::VERSION).
// "Latest Version" is whatever the selected Setting Chart carries; "Current Version"
// is what the technician flashed onto the machine, so it can never legitimately be
// AHEAD of the chart's latest. The dropdown is therefore bounded to <= latest so a
// technician who just upgraded a->b cannot pick c by mistake (Setting/Index and the
// customer list paint current != latest red). No chart / N/A chart = no bound.
const latestVersion = computed(() => {
  const v = form.value?.vend_config_id?.version
  return v ? String(v) : null
})
const versionLetters = computed(() => Object.values(props.versionOptions || {}).map(String))
const versionRank = (v) => versionLetters.value.indexOf(String(v))
const versionOptions = computed(() => {
  const all = versionLetters.value.map(version => ({id: version, value: version}))
  const latestRank = latestVersion.value ? versionRank(latestVersion.value) : -1
  const allowed = latestRank < 0 ? all : all.filter(o => versionRank(o.id) <= latestRank)
  return [{ id: '-', value: '-'}, ...allowed]
})
// Switching the Setting Chart after load can leave the flashed version above the new
// chart's latest; drop it so the save cannot carry a version ahead of the chart.
// First assignment (form build on load) is left alone: a stored legacy mismatch stays
// visible instead of being silently rewritten by opening the page.
watch(latestVersion, (newLatest, oldLatest) => {
  if (!hasMounted || newLatest === oldLatest || !newLatest) return
  const current = form.value?.vend_vend_config_version?.id
  if (!current || current === '-') return
  if (versionRank(current) > versionRank(newLatest)) form.value.vend_vend_config_version = null
})
const isPromoting = ref(false)
let hasMounted = false;

// Reorders an options array so any "N/A" entry sits last, keeping the
// relative order of all other options unchanged. Matches on the common
// label keys used across the dropdowns (name / value / full_name).
function moveNaLast(options) {
  if (!Array.isArray(options)) return options
  const isNa = (o) => {
    const label = o?.name ?? o?.value ?? o?.full_name
    return typeof label === 'string' && label.trim().toUpperCase() === 'N/A'
  }
  const naItems = options.filter(isNa)
  if (!naItems.length) return options
  return [...options.filter((o) => !isNa(o)), ...naItems]
}

const isVendConfigNA = computed(() => {
  return form.value.vend_config_id && form.value.vend_config_id.name === 'N/A';
})

const showPromoteUpcoming = computed(() => {
  const upcomingId = form.value?.upcoming_product_mapping_id?.id
  const currentId = form.value?.product_mapping_id?.id

  if (upcomingId === undefined || upcomingId === null || upcomingId === '') {
    return false
  }

  return String(upcomingId) !== String(currentId ?? '')
})

// Name of the preset/bound upcoming mapping configured on the CURRENTLY-selected
// mapping (set in the Product Mapping edit page). Since the "upcoming" field is
// now a free-select dropdown of ALL active mappings, the user can lose track of
// what the current mapping's own preset upcoming was — this label surfaces it.
// Prefer the name shipped on the option (upcoming_product_mapping_name, loaded
// via the upcomingProductMapping relation); fall back to resolving the id.
const presetUpcomingName = computed(() => {
  const current = form.value?.product_mapping_id
  const presetId = current?.upcoming_product_mapping_id
  if (!current || !presetId) {
    return null
  }
  if (current.upcoming_product_mapping_name) {
    return current.upcoming_product_mapping_name
  }
  const match = upcomingProductMappingOptions.value.find(
    (option) => String(option.id) === String(presetId)
  )
  return match ? (match.name || null) : null
})

function getDefaultForm() {
  return {
    id: '',
    begin_date: '',
    machine_type: null,
    card_terminal_id: '',
    card_terminal_unit_id: '',
    card_terminal_bound_from: '',
    cashless_terminal_id: '',
    claw_machine_board_id: '',
    claw_machine_body_id: '',
    code: '',
    customer_id: '',
    label_name: '',
    lcd_monitor_id: '',
    led_matrix_panel_id: '',
    customer: {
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
    menu_frame_id: '',
    modem_type_id: '',
    modem_unit_id: '',
    operator_id: '',
    key_id: '',
    product_mapping_id: '',
    simcard_id: '',
    status: '',
    termination_date: '',
    trigger_log_date: moment().format('YYYY-MM-DD'),
    is_testing: '',
    is_active: '',
    is_using_server_price: '',
    upcoming_product_mapping_id: '',
    vend_config_id: '',
    vend_contract_id: '',
    vend_model_id: '',
    vend_prefix_id: '',
    vend_serial_number_id: '',
    vend_vend_config_version: '',
  }
}

// Repair picker for a Smart Chiller that lost its CityBox link (see the field above).
const cbRepair = reactive({ devices: [], loading: false, error: null, matched: null, manual: false });
async function loadCityboxRepairDevices() {
  if (props.vend.machine_type !== 'smart_chiller' || props.vend.citybox_equipment_id) return;
  cbRepair.loading = true;
  try {
    const { data } = await axios.get('/citybox/devices', { params: { fresh: 1 } });
    cbRepair.devices = data.unlinked || [];
    if (data.error) cbRepair.error = data.error;
    const remembered = props.vend.citybox_status_json && props.vend.citybox_status_json.name;
    cbRepair.matched = remembered ? (cbRepair.devices.find(d => d.name === remembered) || null) : null;
    if (cbRepair.matched && !form.value.citybox_equipment_id) form.value.citybox_equipment_id = cbRepair.matched.equipment_id;
  } catch (e) {
    cbRepair.error = e?.response?.status === 403 ? t('No permission to list the CityBox fleet — type the serial.') : t('Could not load the CityBox fleet — type the serial.');
  } finally { cbRepair.loading = false; }
}

// Per-field audit (who/when) for this machine, derived from user_logs. Re-read
// after every successful save: the page stays mounted across Inertia's
// redirect-back, so onMounted alone would leave the lines a save behind.
// Fan detection is the system's (App\Support\FanSignal); a person can only reset it after a
// board or fan change. The page is not reloaded, so an unsaved form survives.
const fanDetected = computed(() => [true, 1, '1', 'true'].includes(props.vend.is_fan_enabled))
const fanResetting = ref(false)
function resetFanDetection() {
  if (!confirm(t('Reset fan detection for this machine?') + '\n\n' + t('Use this only after its board or fan was changed or removed. It shows no fan (and no fan alarm) until the board reports a running fan for 60 minutes in a row again.'))) return
  fanResetting.value = true
  axios.post(`/vends/${props.vend.id}/fan-detection/reset`)
    .then(() => { props.vend.is_fan_enabled = false; props.vend.fan_detected_at = null; loadFieldAudit() })
    .catch(() => alert(t('Could not reset fan detection. Please try again.')))
    .finally(() => { fanResetting.value = false })
}

function loadFieldAudit() {
  if (!props.vend || !props.vend.id) {
    return;
  }
  axios.get('/vends/' + props.vend.id + '/field-audit')
    .then((res) => { fieldAudit.value = res.data || {} })
    .catch(() => {})
}

onMounted(() => {
  loadCityboxRepairDevices();
  stickerOptions.value = [{ id: '', name: t('--- Clear ---') }, ...(((props.stickerOptions && props.stickerOptions.data) ? props.stickerOptions.data : []).map(s => ({ id: s.id, name: s.name })))]

  loadFieldAudit();

  // Card Terminal COMPANY (Nayax / Nets / Nets-Auresys / PAX / MLS / HID) —
  // populated from CardTerminalResource::collection in SettingController@edit.
  cardTerminalOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...((props.cardTerminalOptions?.data) ?? []).map(terminal => ({
      id: terminal.id,
      name: terminal.name,
    })),
  ]
  // The physical terminals themselves (Data Management → Card Terminal).
  // Labelled "TID — Company" so a NETS and an Auresys unit are distinguishable
  // in a list of 300-odd bare 8-digit numbers.
  cardTerminalUnitOptions.value = [
    { id: '', name: t('--- Clear ---')},
    // A Payrallel (T05) unit is offered on smart freezers only — no other machine's app can use it.
    ...((props.cardTerminalUnitOptions?.data) ?? [])
      .filter(unit => isSmartFreezer.value || !unit.is_remote_terminal)
      .map(unit => ({
        id: unit.id,
        name: unit.is_remote_terminal
          ? `${unit.terminal_id} — ${unit.card_terminal_name}${unit.has_access_token ? '' : ' (no token yet)'}`
          : (unit.card_terminal_name ? `${unit.terminal_id} — ${unit.card_terminal_name}` : unit.terminal_id),
      })),
  ]
  cashlessTerminalOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.cashlessTerminalOptions.data.map(terminal => ({
      id: terminal.id,
      name: terminal.code
    })),
  ]
  clawMachineBoardOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...Object.entries(props.clawMachineBoardOptions).map(([id, name]) => ({ id: id, name: name }))
  ];
  countryOptions.value = props.countries.data
  clawMachineBodyOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...Object.entries(props.clawMachineBodyOptions).map(([id, name]) => ({ id: id, name: name }))
  ];
  lcdMonitorOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...Object.entries(props.lcdMonitorOptions).map(([id, name]) => ({ id: id, name: name }))
  ];
  ledMatrixPanelOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...Object.entries(props.ledMatrixPanelOptions).map(([id, name]) => ({ id: id, name: name }))
  ];
  keyOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.keyOptions.data,
  ]
  menuFrameOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...Object.entries(props.menuFrameOptions).map(([id, name]) => ({ id: id, name: name }))
  ];
  modemTypeOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.modemTypeOptions.data.map(modemType => ({
      id: modemType.id,
      name: modemType.name,
    }))
  ];

  modemUnitOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.modemUnitOptions.data.filter(modemUnit => modemUnit.modem_type_id == props.vend.modem_type_id).map(modemUnit => ({
      id: modemUnit.id,
      name: modemUnit.imei,
      modem_type_id: modemUnit.modem_type_id
    }))
  ];
  operatorOptions.value = props.operatorOptions.data
  productMappingOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.productMappingOptions.data,
  ]
  machineTypeOptions.value = Object.entries(props.machineTypeOptions).map(([id, name]) => ({id: id, value: name}))
  simcardOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.simcardOptions.data.map(simcard => ({
      id: simcard.id,
      name: simcard.telco ? `${simcard.telco.name} - ${simcard.code}` : simcard.code,
    }))
  ]
  upcomingProductMappingOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.upcomingProductMappingOptions.data,
  ]
  vendConfigOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.vendConfigOptions.data,
  ]
  vendContractOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.vendContractOptions.data,
  ]
  vendModelOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.vendModelOptions.data,
  ]
  vendPrefixOptions.value = props.vendPrefixOptions ? [
    { id: '', name: t('--- Clear ---')},
    ...props.vendPrefixOptions.data,
  ] : []

  vendSerialNumberOptions.value = [
    { id: '', name: t('--- Clear ---')},
    ...props.vendSerialNumberOptions.data.map(vendSerialNumber => ({
      id: vendSerialNumber.id,
      name: vendSerialNumber.code,
    }))
  ]
  // Keep any "N/A" choice at the bottom of every dropdown that has one
  // (Product Mapping, Machine Prefix, Setting Chart, etc.). No-op for
  // lists without an N/A entry. Relative order of the other options is
  // preserved, so the "--- Clear ---" placeholder stays on top.
  const naOrderedDropdowns = [
    cardTerminalOptions, cashlessTerminalOptions, clawMachineBoardOptions,
    clawMachineBodyOptions, lcdMonitorOptions, ledMatrixPanelOptions,
    keyOptions, menuFrameOptions, modemTypeOptions, modemUnitOptions,
    operatorOptions, productMappingOptions,
    simcardOptions, upcomingProductMappingOptions, vendConfigOptions,
    vendContractOptions, vendModelOptions, vendPrefixOptions,
    vendSerialNumberOptions,
  ]
  naOrderedDropdowns.forEach((optionsRef) => {
    optionsRef.value = moveNaLast(optionsRef.value)
  })

  form.value = props.vend ? useForm({
    ...props.vend,
    card_terminal_id: props.vend.card_terminal_id ? cardTerminalOptions.value.find(t => t.id == props.vend.card_terminal_id) : null,
    // Binding state comes from card_terminal_bindings, not from the vend row.
    card_terminal_unit_id: props.cardTerminalBinding?.card_terminal_unit_id
      ? cardTerminalUnitOptions.value.find(u => u.id == props.cardTerminalBinding.card_terminal_unit_id)
      : null,
    // Never pre-filled with the CURRENT terminal's start: a technician who
    // swapped terminals and left it alone back-dated the new one over the old
    // one's whole history (13 of 18 human bindings, up to 470 days, 2026-09-25).
    card_terminal_bound_from: '',
    cashless_terminal_id: props.vend.cashless_terminal_id ? cashlessTerminalOptions.value.find(t => t.id == props.vend.cashless_terminal_id) : null,
    claw_machine_board_id: props.vend.claw_machine_board_id ? clawMachineBoardOptions.value.find(clawMachineBoard => clawMachineBoard.id == props.vend.claw_machine_board_id) : null,
    claw_machine_body_id: props.vend.claw_machine_body_id ? clawMachineBodyOptions.value.find(clawMachineBody => clawMachineBody.id == props.vend.claw_machine_body_id) : null,
    is_using_server_price: serverPriceOptions.value.find(option => option.id == ((isSmartFreezer.value || ['1', 'true'].includes(String(props.vend.is_using_server_price))) ? 'true' : 'false')),
    lcd_monitor_id: props.vend.lcd_monitor_id ? lcdMonitorOptions.value.find(lcdMonitor => lcdMonitor.id == props.vend.lcd_monitor_id) : null,
    led_matrix_panel_id: props.vend.led_matrix_panel_id ? ledMatrixPanelOptions.value.find(ledMatrixPanel => ledMatrixPanel.id == props.vend.led_matrix_panel_id) : null,
    key_id: props.vend.key_id ? keyOptions.value.find(keyModel => keyModel.id === props.vend.key_id) : null,
    menu_frame_id: props.vend.menu_frame_id ? menuFrameOptions.value.find(menuFrame => menuFrame.id == props.vend.menu_frame_id) : null,
    modem_type_id: props.vend.modem_type_id ? modemTypeOptions.value.find(modemType => modemType.id == props.vend.modem_type_id) : null,
    modem_unit_id: props.vend.modem_unit_id ? modemUnitOptions.value.find(modemUnit => modemUnit.id == props.vend.modem_unit_id) : null,
    machine_type: machineTypeOptions.value.find(machineType => machineType.id == (props.vend.machine_type || 'vending_machine')) || null,
    citybox_equipment_id: props.vend.citybox_equipment_id || null,
    product_mapping_id: props.vend.product_mapping_id ? productMappingOptions.value.find(productMapping =>    productMapping.id == props.vend.product_mapping_id) : null,
    simcard_id: props.vend.simcard_id ? simcardOptions.value.find(simcard => simcard.id == props.vend.simcard_id) : null,
    status: statusOptions.value.find(status => status.id == (props.vend.is_sold == 1 ? 'sold' : (props.vend.is_disposed == 1 ? 'disposed' : (props.vend.is_testing == 1 ? 'factory' : props.vend.is_active == 1 ? 'active' : 'inactive')))),
    operator_id: props.vend ? props.vend.operator_id ? operatorOptions.value.find(operator => operator.id == props.vend.operator_id) : null : null,
    trigger_log_date: moment().format('YYYY-MM-DD'),
    upcoming_product_mapping_id: computeUpcomingSelection(props.vend.upcoming_product_mapping_id),
    vend_config_id: props.vend ? props.vend.vend_config_id ? vendConfigOptions.value.find(vendConfig => vendConfig.id == props.vend.vend_config_id) : null : null,
    vend_contract_id: props.vend ? props.vend.vend_contract_id ? vendContractOptions.value.find(vendContract => vendContract.id == props.vend.vend_contract_id) : null : null,
    vend_model_id: props.vend ? props.vend.vend_model_id ? vendModelOptions.value.find(vendModel => vendModel.id == props.vend.vend_model_id) : null : null,
    vend_prefix_id: props.vend ? props.vend.vend_prefix_id ? vendPrefixOptions.value.find(vendPrefix => vendPrefix.id == props.vend.vend_prefix_id) : null : null,
    vend_serial_number_id: props.vend ? props.vend.vend_serial_number_id ? vendSerialNumberOptions.value.find(vendSerialNumber => vendSerialNumber.id == props.vend.vend_serial_number_id) : null : null,
    sticker_id: props.vend && props.vend.stickers && props.vend.stickers.length ? (stickerOptions.value.find(o => o.id === props.vend.stickers[0].id) || null) : null,
    vend_vend_config_version: props.vend.vend_vend_config_version ? {id: props.vend.vend_vend_config_version, value: props.vend.vend_vend_config_version} : null,
    customer: {
      ...JSON.parse(JSON.stringify(props.vend.customer)),
      code: props.vend.customer && props.vend.customer.person_id && props.vend.customer.virtual_customer_code ? props.vend.customer.virtual_customer_code + ' (' + props.vend.customer.virtual_customer_prefix + ')' : (props.vend.customer ? props.vend.customer.code : null),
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


  customerVendBindings.value = props.vend.customer_vend_bindings

  adminCustomerOptions.value = props.adminCustomerOptions.data.map(customer => ({
    id: customer.id,
    full_name: customer.person_id && customer.virtual_customer_code ? (customer.id + 20000) + ' - ' + customer.name + ' [cms]'  : customer.name,
  }))

  const initialChannels = props.vend && Array.isArray(props.vend.vend_channels) ? props.vend.vend_channels : [];
  originalVendChannels.value = initialChannels ? JSON.parse(JSON.stringify(initialChannels)) : [];
  vendChannels.value = Array.isArray(originalVendChannels.value) ? [...originalVendChannels.value] : [];

  // On a fresh load the dropdown always resets to the vend's SAVED (bound)
  // mapping -- an unsaved preview selection does not persist across a refresh --
  // yet the URL may still carry a previously-previewed product_mapping_id (the
  // preview reload rewrites it). Drive the initial table from the dropdown value
  // (form.product_mapping_id) so the menu returns to the bound mapping on
  // refresh, instead of rendering the stale URL-param preview and leaving the
  // table inconsistent with the dropdown.
  if (form.value && form.value.product_mapping_id) {
    applyMappingPreview(form.value.product_mapping_id);
  } else if (selectedProductMapping.value) {
    applyMappingPreview(selectedProductMapping.value);
  }

  // Defer flipping hasMounted until AFTER the watchers scheduled by the
  // `form.value = useForm(...)` reassignment above have flushed. Reassigning
  // form.value changes form.value.product_mapping_id (default '' -> loaded
  // option), which triggers the product_mapping_id watcher below. If hasMounted
  // were already true when that initial trigger runs, the watcher would treat it
  // as a user-initiated mapping change and overwrite the freshly-loaded
  // upcoming_product_mapping_id with the current mapping's preset (or null) --
  // making a saved "upcoming" appear unbound after refresh. nextTick resolves
  // after the watcher flush, so the initial trigger sees hasMounted === false
  // and correctly skips; only genuine user changes take effect afterwards.
  nextTick(() => {
    hasMounted = true;
  })
})

watch(() => form.value.product_mapping_id, (newVal) => {
  // When the current mapping changes, pre-fill "upcoming" with that mapping's
  // preset upcoming as a sensible DEFAULT. The field is now a user-editable
  // dropdown, so we resolve the derived id to a full option object (MultiSelect
  // binds objects), and the user can still override the pick afterwards.
  if (hasMounted && newVal && newVal.upcoming_product_mapping_id) {
    const derived = upcomingProductMappingOptions.value.find(
      (option) => String(option.id) === String(newVal.upcoming_product_mapping_id)
    )
    form.value.upcoming_product_mapping_id = derived || null
  } else if (hasMounted) {
    form.value.upcoming_product_mapping_id = null
  }

  if (hasMounted) {
    applyMappingPreview(newVal)
  }
})

function compareSellingPrice(channel) {
  if (channel.product && channel.product.selling_prices[0] && channel.product.selling_prices[0].amount) {
    if (channel.amount != channel.product.selling_prices[0].amount) {
      return 'text-red-500';
    }
  }
  return 'text-gray-800';
}

function formatCurrency(amount) {
  if (amount === null || amount === undefined) {
    return '-';
  }

  const numericAmount = Number(amount);

  if (Number.isNaN(numericAmount)) {
    return '-';
  }

  const exponent = operatorCountry?.currency_exponent ?? 0;
  const divisor = Math.pow(10, exponent);
  const minimumFractionDigits = operatorCountry?.is_currency_exponent_hidden ? 0 : exponent;
  const maximumFractionDigits = operatorCountry?.is_currency_exponent_hidden ? 0 : exponent;

  return (numericAmount / divisor).toLocaleString(undefined, {
    minimumFractionDigits,
    maximumFractionDigits,
  });
}

function formatDatetime(datetime) {
  return datetime ? moment(datetime).format('YYYY-MM-DD hh:mm a') : ''
}

function isApkParamTrue(value) {
    return value === true || value === 1 || value === '1';
}

function isApkParamFalse(value) {
    return value === false || value === 0 || value === '0';
}

function formatApkParameter(value) {
  if (value === true || value === 1 || value === '1') {
    return t('Yes')
  } else if (value === false || value === 0 || value === '0') {
    return t('No')
  }
  return t('Not Detected')
}

function computeUpcomingSelection(existingId = null) {
  const normalizedId = existingId ? existingId : null
  if (normalizedId) {
    const matched = upcomingProductMappingOptions.value.find(
      (option) => option.id !== '' && String(option.id) === String(normalizedId)
    )
    if (matched) {
      return matched
    }
  }

  const available = upcomingProductMappingOptions.value.filter((option) => option.id)

  if (available.length === 1) {
    return available[0]
  }

  return null
}

function refreshUpcomingSelection() {
  const currentId = form.value.upcoming_product_mapping_id?.id || null
  form.value.upcoming_product_mapping_id = computeUpcomingSelection(currentId)
}

function extractOptionId(option) {
  if (!option) {
    return null;
  }

  if (typeof option === 'object') {
    if (option.id !== undefined && option.id !== null && option.id !== '') {
      return option.id;
    }

    if (option.value !== undefined && option.value !== null && option.value !== '') {
      return option.value;
    }

    return null;
  }

  if (option === '') {
    return null;
  }

  return option;
}

function normalizeProductForChannel(product) {
  if (!product) {
    return null;
  }

  const sellingPrices = product.selling_prices ?? product.sellingPrices ?? [];

  return {
    ...product,
    selling_prices: sellingPrices,
  };
}

function buildChannelFromMappingItem(item, index) {
  if (!item) {
    return null;
  }

  const sellingPrice = item.sellingPrice ?? item.selling_price ?? null;
  const amount = item.server_amount ?? sellingPrice?.amount ?? null;

  return {
    id: `mapping-${item.id ?? index}`,
    code: item.channel_code,
    amount,
    amount2: item.server_amount2 ?? null,
    product: normalizeProductForChannel(item.product),
  };
}

function applyMappingPreview(mapping) {
  if (!mapping) {
    resetMappingPreview();
    return;
  }

  // The server ships the single ProductMapping preview inside a Laravel resource
  // envelope (ProductMappingResource::make -> { data: {...} }), whereas the
  // dropdown option objects are already unwrapped. Without normalizing, the
  // reloaded { data } object has no top-level productMappingItems, so the block
  // below treated it as an empty mapping and resetMappingPreview() snapped the
  // table back to the bound mapping (the "select -> flashes -> jumps back" bug).
  // Unwrap here so both the wrapped reload payload and the plain option object
  // (which has id/name at the top level and no `data` key) are handled.
  if (mapping.data && typeof mapping.data === 'object' && mapping.data.id !== undefined && mapping.id === undefined) {
    mapping = mapping.data;
  }

  // For the vend's CURRENTLY-BOUND mapping, keep showing the live vend_channels,
  // which carry the machine's actual P1/P2 server prices. A product-mapping
  // *template* has no per-vend server prices, so previewing the bound mapping
  // from its template would blank P1/P2 for the default view. Only *other*
  // (candidate) mappings fall through to the template preview below.
  //
  // ...but ONLY when the vend actually has live channels. Smart freezers and
  // smart chillers never report vend_channels upward (channel config is
  // top-down from mark1), so for those this shortcut swapped a perfectly good
  // 18-row planogram for an empty list and the table read "No Results Found".
  // With no live channels there is nothing to preserve, so fall through to the
  // template preview — blank P1/P2 beats showing nothing at all.
  const boundMappingId = props.vend?.product_mapping_id;
  const hasLiveVendChannels = Array.isArray(originalVendChannels.value) && originalVendChannels.value.length > 0;
  if (hasLiveVendChannels && boundMappingId != null && mapping.id != null && String(mapping.id) === String(boundMappingId)) {
    resetMappingPreview();
    return;
  }

  const items = Array.isArray(mapping.productMappingItems)
    ? mapping.productMappingItems
    : Array.isArray(mapping.product_mapping_items)
      ? mapping.product_mapping_items
      : [];

  if (!items.length) {
    if (mapping.name === 'N/A') {
      selectedProductMapping.value = mapping;
      vendChannels.value = [];
      return;
    }

    // No items here can mean either "this mapping really is empty" or "this is
    // just the dropdown's {id, name} option object, which never carries items".
    // On a fresh load with no ?product_mapping_id in the URL the server ships no
    // selectedProductMapping, so the bound mapping arrives in exactly that
    // stripped form — resetting here is what left a smart freezer's table empty.
    // Pull the full record once; the guard set keeps a truly empty mapping from
    // looping.
    const mappingId = mapping.id != null ? String(mapping.id) : null;
    if (mappingId && !fetchedMappingPreviewIds.has(mappingId)) {
      fetchProductMappingPreviewById(mappingId);
      return;
    }

    resetMappingPreview();
    return;
  }

  if (selectedProductMapping.value !== mapping) {
    selectedProductMapping.value = mapping;
  }

  const channels = items
    .map((item, index) => buildChannelFromMappingItem(item, index))
    .filter((channel) => channel && channel.code);

  vendChannels.value = channels;
}

// ── Smart Freezer planogram (drawn from vendChannels, i.e. the mapping currently picked) ──
const FREEZER_BASKETS = 6

const freezerPlanogramItems = computed(() => vendChannels.value
  .filter(channel => channel && channel.code != null && channel.product)
  .map(channel => ({
    channel_code: String(channel.code),
    product_id: channel.product.id ?? null,
    product_code: channel.product.code ?? null,
    product_name: channel.product.name ?? null,
    thumbnail: channel.product.thumbnail?.full_url ?? null,
    // Site-tier selling price, integer cents (selling_prices is pre-filtered to that tier).
    price_cents: channel.product.selling_prices?.[0]?.amount ?? null,
  }))
  .map(item => {
    // Only when the saved channel holds the same product: a mapping picked but not yet saved
    // must not show (or overwrite) another SKU's stock.
    const row = freezerStockByCode.value[item.channel_code]
    const stock = row && row.product?.id === item.product_id ? row : null
    return { ...item, stock, qty: stock?.qty, capacity: stock?.capacity }
  }))

// The SAVED machine's on-hand qty per SKU, overwritable by hand: drawn into a freezer's planogram
// cells, or into a chiller's mapping table columns. A vending machine's qty is its VMC's, so neither.
const {
  channels: stockChannels,
  refusal: stockRefusal,
  loading: stockLoading,
  load: loadStock,
} = useStockQty(() => props.vend?.id)

const canEditStock = computed(() => canOperate && !stockRefusal.value)

const freezerStockByCode = computed(() => {
  const map = {}
  for (const row of stockChannels.value) map[String(row.code)] = row
  return map
})

// A chiller's stock row for each row of the mapping table (by index), matched by PRODUCT: a
// chiller is SKU-stocked, so one row per SKU however many codes it sits on. The first table row
// of a SKU is its `primary` (Adjust + history); later facings show the same qty read-only.
// A product the saved machine does not hold (mapping picked, not yet saved) gets no stock.
const chillerStockRows = computed(() => {
  if (!isChiller.value) return []
  const byProduct = {}
  for (const row of stockChannels.value) {
    if (row.product?.id != null && !byProduct[row.product.id]) byProduct[row.product.id] = row
  }
  const firstCode = {}
  return vendChannels.value.map(channel => {
    const productId = channel.product?.id
    const stock = productId != null ? byProduct[productId] ?? null : null
    if (!stock) return { stock: null, primary: false, primaryCode: null }
    if (firstCode[productId] === undefined) {
      firstCode[productId] = channel.code
      return { stock, primary: true, primaryCode: channel.code }
    }
    return { stock, primary: false, primaryCode: firstCode[productId] }
  })
})

onMounted(() => {
  if (isSmartFreezer.value || isChiller.value) loadStock()
})

// A full Save reloads `vend`; the saved channels may have moved with a new mapping.
watch(() => props.vend, () => {
  if (isSmartFreezer.value || isChiller.value) loadStock()
})

// Divisions per basket, mirroring VendController::smartBasketLayout: every basket has at
// least one slot, widened by the mapping's basket_layout_json and by any channel code
// (`<basket><division>`) that reaches further.
const freezerBasketLayout = computed(() => {
  const divisions = {}
  for (let basket = 1; basket <= FREEZER_BASKETS; basket++) divisions[basket] = 1

  const mapping = selectedProductMapping.value?.data ?? selectedProductMapping.value ?? form.value?.product_mapping_id
  const layout = Array.isArray(mapping?.basket_layout_json) ? mapping.basket_layout_json : []
  for (const entry of layout) {
    const basket = Number(entry?.basket)
    if (basket >= 1) divisions[basket] = Math.max(divisions[basket] ?? 1, Number(entry?.divisions) || 1)
  }

  for (const item of freezerPlanogramItems.value) {
    const code = item.channel_code
    if (!/^\d{2,}$/.test(code)) continue
    const basket = Number(code.slice(0, 1))
    const division = Number(code.slice(1))
    if (basket >= 1 && division >= 1) divisions[basket] = Math.max(divisions[basket] ?? 1, division)
  }

  return Object.keys(divisions)
    .map(Number)
    .sort((a, b) => a - b)
    .map(basket => ({ basket, divisions: divisions[basket], groups: layout.find(e => Number(e?.basket) === basket)?.groups ?? [] }))
})

const freezerSlotCount = computed(() => freezerBasketLayout.value.reduce((sum, basket) => sum + basket.divisions, 0))

function formatFreezerPrice(cents) {
  return (operatorCountry?.currency_symbol ?? '') + formatCurrency(cents)
}

function resetMappingPreview() {
  selectedProductMapping.value = null;
  vendChannels.value = Array.isArray(originalVendChannels.value) ? [...originalVendChannels.value] : [];
}

function fetchProductMappingPreviewById(mappingId) {
  if (!mappingId) {
    resetMappingPreview();
    return;
  }

  // Mark before the round-trip, not in onSuccess: if the mapping comes back with
  // no items we re-enter applyMappingPreview, and the flag has to already be set
  // there or that path would fetch again.
  fetchedMappingPreviewIds.add(String(mappingId));

  const data = {
    product_mapping_id: mappingId,
  };

  const vendPrefixId = extractOptionId(form.value.vend_prefix_id);
  if (vendPrefixId) {
    data.vend_prefix_id = vendPrefixId;
  }

  const vendConfigId = extractOptionId(form.value.vend_config_id);
  if (vendConfigId) {
    data.vend_config_id = vendConfigId;
  }

  router.reload({
    only: ['selectedProductMapping'],
    data,
    replace: true,
    preserveState: true,
    onSuccess: (page) => {
      applyMappingPreview(page.props.selectedProductMapping ?? null);
    },
    onError: () => {
      resetMappingPreview();
    },
  });
}

watch(
  () => extractOptionId(form.value.product_mapping_id),
  (newId, oldId) => {
    if (!hasMounted) {
      return;
    }

    const normalizedNew = newId ? String(newId) : null;
    const normalizedOld = oldId ? String(oldId) : null;

    if (normalizedNew === normalizedOld) {
      return;
    }

    if (!normalizedNew) {
      resetMappingPreview();
      return;
    }

    fetchProductMappingPreviewById(normalizedNew);
  }
);

watch(
  () => page.props.selectedProductMapping,
  (mapping) => {
    if (!hasMounted || mapping === undefined) {
      return;
    }

    if (!mapping) {
      resetMappingPreview();
      return;
    }

    applyMappingPreview(mapping);
  }
);

watch(
  () => page.props.vend?.vend_channels,
  (channels) => {
    if (channels === undefined) {
      return;
    }

    const snapshot = Array.isArray(channels) ? JSON.parse(JSON.stringify(channels)) : [];
    originalVendChannels.value = snapshot;

    if (!selectedProductMapping.value) {
      vendChannels.value = [...snapshot];
    }
  },
  { deep: true }
);

watch(
  () => props.adminCustomerOptions,
  (newVal) => {
    if (newVal && newVal.data) {
      adminCustomerOptions.value = newVal.data.map(customer => ({
        id: customer.id,
        full_name: customer.person_id && customer.virtual_customer_code ? (customer.id + 20000) + ' - ' + customer.name + ' [cms]'  : customer.name,
      }))
    }
  },
  { deep: true }
);

function onVendConfigSelected() {
  // DEPRECATED (2026-07): prefix→mapping binding retired — changing the Setting
  // Chart no longer clears the chosen Product Mapping (only the prefix, which
  // still depends on the config). Mapping options are prefix-independent now.
  form.value.vend_prefix_id = ''
  vendPrefixOptions.value = []
  router.reload({
    only: ['vendPrefixOptions'],
    data: {
      vend_config_id: form.value.vend_config_id.id,
    },
    replace: true,
    preserveState: true,
    onSuccess: page => {
      vendPrefixOptions.value = page.props.vendPrefixOptions
        ? [
            { id: '', name: t('--- Clear ---')},
            ...page.props.vendPrefixOptions.data,
          ]
        : []
    }
  })
}

function onVendPrefixSelected() {
  // DEPRECATED (2026-07): prefix→mapping binding retired — the Product Mapping
  // dropdown lists ALL active mappings regardless of prefix, so changing the
  // prefix no longer clears the mapping or reloads its options.
}

function promoteUpcomingProductMapping() {
  const upcomingSelection = form.value.upcoming_product_mapping_id

  if (isPromoting.value || !upcomingSelection || !upcomingSelection.id) {
    return
  }

  const approval = confirm(t('Are you sure you want to update the current product mapping to the selected upcoming product mapping?'))
  if (!approval) {
    return
  }

  const upcomingId = upcomingSelection.id
  const upcomingName = upcomingSelection.name || upcomingSelection.value || ''

  isPromoting.value = true

  router.post('/vends/' + form.value.id + '/promote-upcoming-product-mapping', {
    upcoming_product_mapping_id: upcomingId,
  }, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      if (!productMappingOptions.value.some((option) => String(option.id) === String(upcomingId))) {
        productMappingOptions.value.push({
          id: upcomingId,
          name: upcomingName,
        })
      }

      const matchedCurrentOption = productMappingOptions.value.find(
        (option) => String(option.id) === String(upcomingId)
      )

      if (matchedCurrentOption) {
        form.value.product_mapping_id = matchedCurrentOption
      } else {
        form.value.product_mapping_id = {
          id: upcomingId,
          name: upcomingName,
        }
      }

      form.value.upcoming_product_mapping_id = null
      upcomingProductMappingOptions.value = upcomingProductMappingOptions.value.filter((option) => {
        if (!option.id) {
          return true
        }
        return String(option.id) !== String(upcomingId)
      })

      refreshUpcomingSelection()

      toast.success(t('Product mapping updated successfully.'), {
        timeout: 3000,
      })
    },
    onError: () => {
      toast.error(t('Failed to update product mapping. Please try again.'), {
        timeout: 3000,
      })
    },
    onFinish: () => {
      isPromoting.value = false
    },
  })
}

function replaceProductMapping(vendID) {
  const approval = confirm(t('Are you sure to replace the current product mapping to upcoming product mapping?'));
  if (!approval) {
      return;
  }

  form.value.clearErrors()

  form.value
    .post('/vends/' + vendID + '/replace-product-mapping', {
    onSuccess: () => {
      // preserveState keeps this page mounted, so the mapping's audit line
      // would otherwise still name whoever changed it last.
      loadFieldAudit();
    },
    preserveState: true,
    replace: true,
  })

}

function cityboxOpenDoor(vendID) {
  if (!confirm(t('Open this chiller door for restocking now?'))) return
  router.post('/vends/' + vendID + '/citybox-open-door', {}, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => toast.success(t('Door opened'), { timeout: 3000 }),
    onError: (errors) => toast.error(errors.citybox || t('Door open failed'), { timeout: 6000 }),
  })
}

function cityboxPull(vendID) {
  router.post('/vends/' + vendID + '/citybox-pull', {}, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => toast.success(t('Pulled from CityBox'), { timeout: 3000 }),
    onError: (errors) => toast.error(errors.citybox || t('Pull failed'), { timeout: 6000 }),
  })
}

function restartAPK(vendID) {
  router.post('/vends/' + vendID + '/restart-apk', {}, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      emit('modalClose')
    }
  })
}

function restartVMC(vendID) {
  router.post('/vends/' + vendID + '/restart-vmc', {}, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      emit('modalClose')
    }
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
      card_terminal_id: data.card_terminal_id ? data.card_terminal_id.id : null,
      // '' (the "--- Clear ---" option) means "no terminal on this machine",
      // which closes the open binding server-side.
      card_terminal_unit_id: data.card_terminal_unit_id && data.card_terminal_unit_id.id ? data.card_terminal_unit_id.id : null,
      card_terminal_bound_from: data.card_terminal_bound_from && data.card_terminal_bound_from != 'Invalid date' ? data.card_terminal_bound_from : null,
      cashless_terminal_id: data.cashless_terminal_id ? data.cashless_terminal_id.id : null,
      claw_machine_board_id: data.claw_machine_board_id ? data.claw_machine_board_id.id : null,
      claw_machine_body_id: data.claw_machine_body_id ? data.claw_machine_body_id.id : null,
      lcd_monitor_id: data.lcd_monitor_id ? data.lcd_monitor_id.id : null,
      led_matrix_panel_id: data.led_matrix_panel_id ? data.led_matrix_panel_id.id : null,
      begin_date: data.begin_date && data.begin_date != 'Invalid date' ? data.begin_date : null,
      key_id: data.key_id ? data.key_id.id : null,
      is_using_server_price: data.is_using_server_price ? data.is_using_server_price.id === 'true' : false,
      menu_frame_id: data.menu_frame_id ? data.menu_frame_id.id : null,
      // A cleared/unmatched picker must NOT silently demote the machine to a vending
      // machine (that would also wipe a CityBox serial server-side): fall back to the
      // vend's current type.
      machine_type: data.machine_type ? data.machine_type.id : (props.vend.machine_type || 'vending_machine'),
      // Linkage travels with the type: switching a vend away from Smart Chiller
      // drops the Citybox serial rather than tripping the server-side guard.
      citybox_equipment_id: ((data.machine_type ? data.machine_type.id : props.vend.machine_type) === 'smart_chiller')
        ? (data.citybox_equipment_id || null)
        : null,
      modem_type_id: data.modem_type_id ? data.modem_type_id.id : null,
      modem_unit_id: data.modem_unit_id ? data.modem_unit_id.id : null,
      simcard_id: data.simcard_id ? data.simcard_id.id : null,
      termination_date: data.termination_date && data.termination_date != 'Invalid date' ? data.termination_date : null,
      operator_id: data.operator_id ? data.operator_id.id : null,
      product_mapping_id: data.product_mapping_id ? data.product_mapping_id.id : null,
      status: data.status.id,
      upcoming_product_mapping_id: data.upcoming_product_mapping_id ? data.upcoming_product_mapping_id.id : null,
      vend_config_id: data.vend_config_id ? data.vend_config_id.id : null,
      vend_contract_id: data.vend_contract_id ? data.vend_contract_id.id : null,
      vend_model_id: data.vend_model_id ? data.vend_model_id.id : null,
      vend_prefix_id: data.vend_prefix_id ? data.vend_prefix_id.id : null,
      vend_serial_number_id: data.vend_serial_number_id ? data.vend_serial_number_id.id : null,
      sticker_ids: data.sticker_id && data.sticker_id.id ? [data.sticker_id.id] : [],
      vend_vend_config_version: data.vend_vend_config_version ? data.vend_vend_config_version.id : null,
    }))
    .post('/vends/' + vendID + '/update', {
    onSuccess: () => {
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
      loadFieldAudit();
    },
    onError: (errors) => {
      const errorCount = Object.keys(errors).length;
      toast.error(
        tc(':count validation error — see details below|:count validation errors — see details below', errorCount),
        { timeout: 5000 }
      );
      nextTick(() => {
        const el = document.getElementById('vend-error-summary');
        if (el) {
          el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    },
    preserveState: true,
    replace: true,
  })
}

function submit() {
  saveVend(form.value.id)
}

function syncApkSettings(vendID) {
  router.post('/vends/' + vendID + '/sync-apk-settings', {}, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
        toast.success(t('Sync APK Settings command sent successfully'), {
            timeout: 3000
        });
    }
  })
}

function syncChannels(vendID) {
  router.post('/vends/' + vendID + '/sync-vend-channels', {}, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      emit('modalClose')
    }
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
  const approval = confirm(t('Are you sure to unbind this customer?'));
  if (!approval) {
    return;
  }
  form.value
      .post('/vends/' + vendID + '/unbind-customer/settings', {
        onSuccess: () => {
        },
        preserveState: true,
        replace: true,
      })
}

function unbindCustomerDeactivate(vendID) {
  const approval = confirm(t('Are you sure to unbind this customer and deactivate it ?'));
  if (!approval) {
    return;
  }

  form.value
      .post('/vends/' + vendID + '/unbind-customer-deactivate/settings', {
        onSuccess: () => {
        },
        preserveState: true,
        replace: true,
      })
}

</script>
