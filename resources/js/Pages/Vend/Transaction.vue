
<template>

  <Head :title="$t('VM Transactions')" />

  <BreezeAuthenticatedLayout>
      <template #header>
          <h2 class="font-semibold text-xl text-gray-800 leading-tight">
              {{ $t('Sales Transactions') }}
          </h2>
      </template>

      <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
        <div class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border my-3 px-3 md:px-3 py-3 ">
          <!-- <div class="flex flex-col md:flex-row md:space-x-3 space-y-1 md:space-y-0"> -->
          <div class="grid grid-cols-1 md:grid-cols-5 gap-2">
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <SearchInput :placeholderStr="$t('Order ID')" v-model="filters.order_id" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Order ID') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1">
                <SearchInput :placeholderStr="$t('Machine ID')" v-model="filters.codes" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Machine ID') }}
                    <span class="text-[9px]">
                        {{ $t('("," for multiple)') }}
                    </span>
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1">
                <SearchInput :placeholderStr="$t('Channel ID')" v-model="filters.channel_codes" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Channel ID') }}
                    <span class="text-[9px]">
                        {{ $t('("," for multiple)') }}
                    </span>
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1">
                <DatePicker
                    v-model="filters.date_from"
                >
                    {{ $t('From') }}
                </DatePicker>
            </div>
            <div class="col-span-5 md:col-span-1">
                <DatePicker
                    v-model="filters.date_to"
                    :minDate="filters.date_from"
                >
                    {{ $t('To') }}
                </DatePicker>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Channel Errors') }}
                </label>
                <MultiSelect
                    v-model="filters.errors"
                    :options="vendChannelErrorOptions"
                    valueProp="id"
                    label="desc"
                    mode="tags"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                   {{ $t('Payment Method') }}
                </label>
                <MultiSelect
                    v-model="filters.paymentMethods"
                    :options="paymentMethodOptions"
                    valueProp="id"
                    label="name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                    mode="tags"
                >
                </MultiSelect>
            </div>
            <!-- Card Terminal filter retired on 2026-05-16 — its options
                 were folded into Payment Method as "Credit Card (<terminal>)"
                 synthetic entries. See paymentMethodOptions below. -->
            <!-- <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Category') }}
                </label>
                <MultiSelect
                    v-model="filters.categories"
                    :options="categoryOptions"
                    trackBy="id"
                    valueProp="id"
                    label="name"
                    mode="tags"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Group') }}
                </label>
                <MultiSelect
                    v-model="filters.categoryGroups"
                    :options="categoryGroupOptions"
                    trackBy="id"
                    valueProp="id"
                    label="name"
                    mode="tags"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div> -->
            <!-- <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('Cust ID')" v-model="filters.customer_code" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Cust ID') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('Cust Name')" v-model="filters.customer_name" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Cust Name') }}
                </SearchInput>
            </div> -->
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('Site name / ID')" v-model="filters.customer" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Site') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('Product ID')" v-model="filters.product_code" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Product ID') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('Product Name')" v-model="filters.product_name" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Product Name') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="permissions.includes('admin-access transactions')">
                <OperatorFilter v-model="filters.operators" />
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters && permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Site Binded?') }}
                </label>
                <MultiSelect
                    v-model="filters.is_binded_customer"
                    :options="booleanOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Payment Status') }}
                </label>
                <MultiSelect
                    v-model="filters.payment_status"
                    :options="paymentStatusOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Dispense Status') }}
                </label>
                <!-- Request key stays is_payment_received (bookmarked URLs); it has
                     always filtered on the dispense outcome — see the scope. -->
                <MultiSelect
                    v-model="filters.is_payment_received"
                    :options="successfulOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters && permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Location Type') }}
                </label>
                <MultiSelect
                    v-model="filters.location_type_id"
                    :options="locationTypeOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters && permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Machine Prefix') }}
                </label>
                <MultiSelect
                    v-model="filters.vendPrefixes"
                    :options="vendPrefixOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                    mode="tags"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Auto Refunded?') }}
                </label>
                <MultiSelect
                    v-model="filters.is_refunded"
                    :options="refundedOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Settle Sync?') }}
                </label>
                <MultiSelect
                    v-model="filters.settle_sync"
                    :options="booleanOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <SearchInput :placeholderStr="$t('Refund Request')" v-model="filters.refund_request" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Refund Request') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters && permissions.includes('admin-access transactions')">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('TXN_SRC') }}
                </label>
                <MultiSelect
                    v-model="filters.interface_type"
                    :options="vmcByteOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Is Multiple?') }}
                </label>
                <MultiSelect
                    v-model="filters.is_multiple"
                    :options="booleanOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters && permissions.includes('admin-access transactions')">
                <SearchInput :placeholderStr="$t('APK Ver')" v-model="filters.apk_ver" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('APK Ver') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Machine Contract') }}
                </label>
                <MultiSelect
                    v-model="filters.vendContracts"
                    :options="vendContractOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    mode="tags"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Is Member?') }}
                </label>
                <MultiSelect
                    v-model="filters.is_member"
                    :options="booleanOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <SearchInput :placeholderStr="$t('Member ID')" v-model="filters.member_code" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('Member ID') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <SearchInput :placeholderStr="$t('HID Card ID')" v-model="filters.hid_card_id" @keyup.enter="onSearchFilterUpdated()">
                    {{ $t('HID Card ID') }}
                </SearchInput>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Is Voucher?') }}
                </label>
                <MultiSelect
                    v-model="filters.is_voucher"
                    :options="booleanOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Cash Back?') }}
                </label>
                <MultiSelect
                    v-model="filters.cash_back"
                    :options="cashBackOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label for="text" class="block text-sm font-medium text-gray-700">
                    {{ $t('Machine Model') }}
                </label>
                <MultiSelect
                    v-model="filters.vendModels"
                    :options="vendModelOptions"
                    trackBy="id"
                    valueProp="id"
                    label="value"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                    mode="tags"
                >
                </MultiSelect>
            </div>
            <div class="col-span-5 md:col-span-1" v-if="showAllFilters">
                <label class="block text-sm font-medium text-gray-700">
                    {{ $t('Campaign Label(s)') }}
                </label>
                <MultiSelect
                    v-model="filters.tag"
                    :options="tagOptions"
                    valueProp="id"
                    label="name"
                    :placeholder="$t('Select')"
                    open-direction="bottom"
                    class="mt-1"
                />
            </div>
        </div>

          <div class="flex flex-col space-y-3 md:flex-row md:space-y-0 justify-between mt-5">
                <div class="mt-3">
                    <div class="flex flex-col space-y-1 md:flex-row md:space-y-0 md:space-x-1">
                        <Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-white shadow-sm hover:bg-green-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        @click.prevent="onSearchFilterUpdated()"
                        >
                            <MagnifyingGlassIcon class="h-4 w-4" aria-hidden="true"/>
                            <span>
                                {{ $t('Search') }}
                            </span>
                        </Button>
                        <Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-gray-300 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-gray-800 shadow-sm hover:bg-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        v-if="permissions.includes('read transactions-all-filters')"
                        @click.prevent="onShowAllFiltersClicked()"
                        >
                            <span v-if="!showAllFilters" class="flex">
                                <ChevronDoubleDownIcon class="h-4 w-4" aria-hidden="true"/>
                                {{ $t('Show') }}
                            </span>
                            <span v-if="showAllFilters" class="flex">
                                <ChevronDoubleUpIcon class="h-4 w-4" aria-hidden="true"/>
                                {{ $t('Hide') }}
                            </span>
                            <span>
                                {{ $t('All Filters') }}
                            </span>
                        </Button>
                        <Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-gray-300 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-gray-800 shadow-sm hover:bg-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        @click.prevent="resetFilters()"
                        >
                            <BackspaceIcon class="h-4 w-4" aria-hidden="true"/>
                            <span>
                                {{ $t('Reset') }}
                            </span>
                        </Button>
                        <!-- <Button type="button" class="rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-400 hover:bg-gray-100"
                            @click.prevent="onExportExcelClicked()"
                            v-if="permissions.includes('export transactions')">
                            <div class="flex space-x-1">
                                <div>
                                    <ArrowDownTrayIcon v-if="!loading" class="h-4 w-4" aria-hidden="true"/>
                                    <svg v-if="loading" aria-hidden="true" class="mr-2 w-4 h-4 text-gray-200 animate-spin dark:text-gray-400 fill-red-600" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="currentColor"/>
                                        <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentFill"/>
                                    </svg>
                                </div>
                                <span>
                                    {{ $t('Export Excel') }}
                                </span>
                            </div>
                        </Button> -->
                        <Button
                            type="button"
                            class="rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-400 hover:bg-gray-100"
                            @click.prevent="onExportCsvClicked()"
                            v-if="permissions.includes('export transactions')"
                        >
                            <div class="flex space-x-1">
                                <ArrowDownTrayIcon v-if="!loading" class="h-4 w-4" aria-hidden="true"/>
                                <svg v-if="loadingCsv" aria-hidden="true" class="mr-2 w-4 h-4 text-gray-200 animate-spin dark:text-gray-400 fill-red-600" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908Z" fill="currentColor"/>
                                    <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentFill"/>
                                </svg>
                                <span>{{ $t('Export CSV') }}</span>
                            </div>
                        </Button>
                    </div>
                </div>
                <div class="flex flex-col space-y-2">
                    <p class="text-sm text-gray-700 leading-5 flex space-x-1">
                        <span>{{ $t('Showing') }}</span>
                        <span class="font-medium">{{ vendTransactions.meta.from ?? 0 }}</span>
                        <span>{{ $t('to') }}</span>
                        <span class="font-medium">{{ vendTransactions.meta.to ?? 0 }}</span>
                        <span>{{ $t('of') }}</span>
                        <span class="font-medium">{{ vendTransactions.meta.total }}</span>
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

            <div v-if="latestExports.length" class="m-2 max-w-full md:max-w-2xl lg:max-w-xl mx-start">
            <h4 class="text-md font-semibold text-gray-900 mt-2">{{ $t('Recent CSV Exports') }}</h4>
            <ul role="list" class="space-y-1">
                <li
                v-for="latestExport in latestExports"
                :key="latestExport.id"
                class="relative flex items-center gap-x-2"
                >
                <div class="flex-shrink-0 pt-1">
                    <CheckCircleIcon
                    v-if="latestExport.status === 'completed'"
                    class="h-5 w-5 text-green-500"
                    aria-hidden="true"
                    />
                    <div
                    v-else
                    class="h-2 w-2 mt-1 rounded-full bg-gray-300 ring-1 ring-gray-400"
                    ></div>
                </div>

                <div class="flex-1 flex items-center justify-between rounded-md bg-white px-3 py-3 shadow ring-1 ring-gray-200 ring-inset">
                    <div class="flex items-center gap-x-2 overflow-hidden">
                    <p class="text-sm font-medium text-gray-900 truncate max-w-xs">
                        {{ latestExport.filename }}
                    </p>
                    <span v-if="latestExport.status === 'completed' && latestExport.attachment?.full_url" class="text-xs text-indigo-600 hover:underline">
                        <a :href="latestExport.attachment.full_url" target="_blank">{{ $t('Download') }}</a>
                    </span>
                    <span v-else-if="latestExport.status === 'failed'" class="text-xs text-red-500 italic">
                        {{ $t('Failed') }}
                    </span>
                    <span v-else class="text-xs italic text-gray-500">
                        {{ $t('Processing...') }}
                    </span>
                    </div>

                    <button
                    @click="deleteExport(latestExport.id)"
                    class="text-gray-400 hover:text-red-600 ml-2"
                    :title="$t('Remove')"
                    >
                    <XMarkIcon class="h-5 w-5" />
                    </button>
                </div>
                </li>
            </ul>
            </div>



        <!-- <dl class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-5"> -->
        <dl class="grid grid-cols-1 md:grid-cols-4 gap-2">
            <div class="col-span-1 overflow-hidden rounded-lg bg-gray-100 mt-1 px-4 py-3 shadow">
                <dt class="text-base font-bold text-gray-800">{{ $t('Total Sales') }} {{ operatorCountry.currency_symbol }}</dt>
                <dd class="mt-1 text-2xl font-semibold tracking-normal text-gray-900">
                    <div>
                        {{((totals['success_amount'] ? totals['success_amount'] : 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                    </div>
                    <!--
                      "Access Product(s)": a mixed basket is listed in full for
                      anyone who owns one of its items, so the figure above can
                      include another party's items. State the attributable
                      amount rather than quietly over-reporting.
                    -->
                    <div v-if="totals['product_restricted']" class="mt-1 rounded bg-amber-50 border border-amber-200 px-2 py-1">
                        <div class="text-xs font-medium text-amber-800">{{ $t('Your products only') }}</div>
                        <div class="text-base font-semibold text-amber-900">
                            {{((totals['product_attributed_amount'] || 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                        </div>
                        <!-- Only when a mixed basket actually contributed, or the line reads "0.00 belongs to other parties", which is noise. -->
                        <div class="text-xs font-normal text-amber-700 leading-snug" v-if="totals['product_excluded_amount'] > 0">
                            {{ $t(':amount of the listed baskets belongs to other parties. Mixed-basket rows below show the full basket amount.', { amount: ((totals['product_excluded_amount'] || 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }) }}
                        </div>
                    </div>
                    <div class="flex flex-col mt-2 space-y-2">
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Cash:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{((totals['cash_amount'] ? totals['cash_amount'] : 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_amount'] > 0 ? ((totals['cash_amount'] / totals['success_amount']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Cashless Terminal:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{((totals['cashless_terminal_amount'] ? totals['cashless_terminal_amount'] : 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_amount'] > 0 ? ((totals['cashless_terminal_amount'] / totals['success_amount']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                         <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('QR Payment Gateway:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{((totals['qr_payment_amount'] ? totals['qr_payment_amount'] : 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_amount'] > 0 ? ((totals['qr_payment_amount'] / totals['success_amount']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Delivery Platform (Grab):') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{((totals['delivery_platform_success_amount'] ? totals['delivery_platform_success_amount'] : 0)/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_amount'] > 0 ? ((totals['delivery_platform_success_amount'] / totals['success_amount']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                    </div>
                </dd>
            </div>
            <div class="col-span-1 overflow-hidden rounded-lg bg-gray-100 mt-1 px-4 py-3 shadow">
                <dt class="text-base font-bold text-gray-800">{{ $t('Transaction Count (Successful)') }}</dt>
                <dd class="mt-1 text-2xl font-semibold tracking-normal text-gray-900">
                    <div>
                        {{(totals['success_payment_count'] ? totals['success_payment_count'] : 0 ).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                        <span class="text-xs text-gray-500">
                            ({{ (totals['total_transaction_count'] > 0 ? ((totals['success_payment_count'] / totals['total_transaction_count']) * 100).toFixed(2) : '0.00') }}%)
                        </span>
                    </div>
                    <div class="flex flex-col mt-2 space-y-2">
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Cash:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['cash_count'] ? totals['cash_count'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_payment_count'] > 0 ? ((totals['cash_count'] / totals['success_payment_count']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Cashless Terminal:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['cashless_terminal_count'] ? totals['cashless_terminal_count'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_payment_count'] > 0 ? ((totals['cashless_terminal_count'] / totals['success_payment_count']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                         <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('QR Payment Gateway:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['qr_payment_count'] ? totals['qr_payment_count'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_payment_count'] > 0 ? ((totals['qr_payment_count'] / totals['success_payment_count']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Delivery Platform (Grab):') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['delivery_platform_success_count'] ? totals['delivery_platform_success_count'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ (totals['success_payment_count'] > 0 ? ((totals['delivery_platform_success_count'] / totals['success_payment_count']) * 100).toFixed(2) : '0.00') }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('Total Payment Count:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['total_transaction_count'] ? totals['total_transaction_count'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                            </span>
                        </div>
                    </div>
                </dd>
            </div>
            <div class="col-span-1 overflow-hidden rounded-lg bg-gray-100 mt-1 px-4 py-3 shadow">
                <dt class="text-base font-bold text-gray-800">{{ $t('Multiple Purchases Transaction Count') }}</dt>
                <dd class="mt-1 text-2xl font-semibold tracking-normal text-gray-900">
                    <div>
                        {{((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0)).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                        <span class="text-xs text-gray-500">
                            ({{ (totals['total_transaction_count'] > 0 ? ((((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0)) / totals['total_transaction_count']) * 100).toFixed(2) : '0.00') }}%)
                        </span>
                    </div>
                    <div class="flex flex-col mt-2 space-y-2">
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('From Machine:') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['multiple_count_machine'] ? totals['multiple_count_machine'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ ((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0)) > 0 ? ((totals['multiple_count_machine'] / ((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0))) * 100).toFixed(2) : '0.00' }}%)
                                </span>
                            </span>
                        </div>
                        <div class="flex flex-col border-b border-gray-200 pb-1 last:border-0 last:pb-0">
                            <span class="text-xs font-medium text-gray-500">{{ $t('From Delivery Platform (Grab):') }}</span>
                            <span class="text-lg font-semibold text-gray-800">
                                {{(totals['multiple_count_delivery_platform'] ? totals['multiple_count_delivery_platform'] : 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                                <span class="text-xs text-gray-500">
                                    ({{ ((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0)) > 0 ? ((totals['multiple_count_delivery_platform'] / ((totals['multiple_count_machine'] || 0) + (totals['multiple_count_delivery_platform'] || 0))) * 100).toFixed(2) : '0.00' }}%)
                                </span>
                            </span>
                        </div>
                    </div>
                </dd>
            </div>

            <div class="col-span-1 overflow-hidden rounded-lg bg-gray-100 mt-1 px-4 py-3 shadow">
                <dt class="text-base font-bold text-gray-800">{{ $t('Total Qty') }}</dt>
                <dd class="mt-1 text-2xl font-semibold tracking-normal text-gray-900">
                    <div class="flex flex-col">
                        <div class="flex justify-between items-center space-x-2">
                            <span class="text-xs font-medium text-gray-600">
                                {{ $t('Dispensed:') }}
                            </span>
                             <span class="text-lg">
                                {{Number(totals['success_total_qty'] ? totals['success_total_qty'] : 0 ).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                            </span>
                        </div>
                         <div class="flex justify-between items-center space-x-2">
                            <span class="text-xs font-medium text-gray-600">
                                {{ $t('Purchased:') }}
                            </span>
                             <span class="text-lg">
                                {{Number(totals['total_qty'] ? totals['total_qty'] : 0 ).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
                            </span>
                        </div>
                         <div class="flex justify-between items-center space-x-2 border-t pt-1 mt-1 border-gray-300">
                            <span class="text-xs font-medium text-gray-600">
                                {{ $t('Rate:') }}
                            </span>
                             <span class="text-lg">
                                {{(totals['success_total_qty_rate'] ? totals['success_total_qty_rate'] : 0).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}}%
                            </span>
                        </div>
                    </div>
                </dd>
            </div>
        </dl>
      </div>

       <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
          <div class="cv-scroll overflow-scroll max-h-[max(40rem,calc(100vh-1rem))] shadow-sm ring-1 ring-black ring-opacity-5">
              <table class="table-auto min-w-full border-separate" style="border-spacing: 0">
                  <thead class="">
                      <tr class="divide-x bg-gray-400">
                        <TableHead>
                            #
                        </TableHead>
                        <TableHead>
                            {{ $t('Order ID') }}
                        </TableHead>
                        <TableHeadSort modelName="transaction_datetime" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('transaction_datetime')">
                            {{ $t('Transaction DateTime') }}
                        </TableHeadSort>
                        <TableHead>
                            {{ $t('Machine ID') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Machine Prefix') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Site') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Operator') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Channel') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Product ID') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Product Name') }}
                        </TableHead>
                        <TableHeadSort modelName="amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('amount', true)">
                            {{ $t('Amount') }} {{ operatorCountry.currency_symbol }}
                        </TableHeadSort>
                        <TableHead>
                            {{ $t('Payment Method') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Payment Status') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Dispense Status') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Settle Sync') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Settlement Date') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('AI Recognition') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Channels Error') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Auto-refunded?') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Refund Request') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('TXN_SRC') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Campaign Label(s)') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('HID Card ID') }}
                        </TableHead>
                        <TableHead>
                            {{ $t('Voucher') }}
                        </TableHead>
                      </tr>
                  </thead>
                  <tbody class="bg-white">
                    <template v-for="(vendTransaction, vendTransactionIndex) in vendTransactions.data" :key="vendTransaction.id">
                      <tr class="divide-x divide-y-2 divide-gray-300" :class="vendTransaction.is_multiple ? 'divide-x divide-y-2 bg-gray-100' : ''">
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransactions.meta.from + vendTransactionIndex }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.order_id }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.transaction_datetime }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <MachineIdLink :code="vendTransaction.vend_code" />
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.vend_prefix_name }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-left">
                            <span v-if="vendTransaction.person_id">
                                <!-- {{ vendTransaction.virtual_customer_prefix }}- -->
                                {{ vendTransaction.customer_id ? vendTransaction.customer_id + 20000 : '' }} <br>
                                {{ vendTransaction.customer_name }}
                            </span>
                            <span v-else-if="!vendTransaction.person_id">
                                {{ vendTransaction.customer_name }}
                            </span>
                            <!-- What the machine runs now, coloured as on the Operation Dashboard (Brian, 2026-10-17). -->
                            <div v-if="vendTransaction.machine_campaigns" class="mt-0.5 flex flex-col gap-0.5">
                                <span v-if="vendTransaction.machine_campaigns.happy_hour" class="rounded px-0.5 py-0.5 text-xs border w-fit bg-amber-100 text-amber-800 border-amber-300 font-semibold">{{ $t('HappyHour') }}</span>
                                <span v-for="name in vendTransaction.machine_campaigns.campaigns" :key="name" class="rounded px-0.5 py-0.5 text-xs border w-fit bg-pink-100 text-pink-800 border-pink-300">{{ name }}</span>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.operator_code }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <span v-if="!vendTransaction.is_multiple">
                                {{ vendTransaction.vend_channel_code }}
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- A multiple's products are its item rows. A single the AI audit rebuilt into a
                                 basket keeps the paid product on its header, which read as a second unit
                                 at the same price (50001, 2026-11-03); the AI badge's tooltip names it. -->
                            <span v-if="!vendTransaction.is_multiple">
                                {{ vendTransaction.product_code }}
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-left">
                            <span v-if="!vendTransaction.is_multiple">
                                {{ vendTransaction.product_name }}
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-right">
                            <!-- A smart-freezer sale paid on a T05 is only a proposal until the
                                 camera AI has audited the door session: the charge follows that
                                 verdict, so the row is held out of Total Sales and Total Qty until
                                 it lands (App\Services\Freezer\FreezerSaleAudit). The cart the
                                 customer agreed to stays in the tooltip. QR and NETS freezer sales
                                 are charged in full at door close and are unaffected. -->
                            <!-- Smart Freezer Testing Mode (freezer app v45): a technician's test purchase at
                                 $0.20 a unit. Booked like any sale; mark1 moved no stock for it. -->
                            <span v-if="vendTransaction.is_test_sale"
                                class="mr-1 inline-flex items-center rounded border border-fuchsia-300 bg-fuchsia-100 px-1 text-[10px] font-bold text-fuchsia-800 hover:cursor-help"
                                :title="$t('Testing Mode sale: every item $0.20, no stock deducted')">{{ $t('TEST') }}</span>
                            <span v-if="vendTransaction.audit_pending"
                                class="inline-flex items-center justify-center gap-1 rounded border border-amber-300 bg-amber-100 px-1.5 py-0.5 text-center text-xs font-semibold text-amber-800 hover:cursor-help"
                                :title="auditPendingTooltip(vendTransaction)">
                                <svg class="h-3 w-3 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                </svg>
                                Pending AI
                            </span>
                            <span v-else class="inline-flex items-center justify-end gap-1">
                                {{ vendTransaction.amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
                                <!-- The camera AI's verdict changed this sale from the cart the
                                     customer agreed to, so the figure beside it is the AI's, not
                                     the machine's. Labelled rather than left to look like an
                                     ordinary sale (Brian, 2026-10-06). -->
                                <span v-if="vendTransaction.audit"
                                    class="rounded border border-sky-300 bg-sky-100 px-1 text-[10px] font-bold text-sky-800 hover:cursor-help"
                                    :title="auditLabelTooltip(vendTransaction.audit)">AI</span>
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- The bracket names the terminal's SUPPLIER when we know it
                                 (card_terminal_units → Card Terminal Company), not the board's
                                 own cashless_mfg, which reads "Nets" for every NETS-family
                                 reader — Auresys included, and Auresys is the one the NETS
                                 report only partly covers. -->
                            {{ vendTransaction.payment_method_name }}<span v-if="vendTransaction.card_terminal_company || vendTransaction.cashless_mfg"
                                :title="vendTransaction.card_terminal_company && vendTransaction.cashless_mfg && vendTransaction.card_terminal_company !== vendTransaction.cashless_mfg
                                    ? $t('Card terminal supplier: :supplier. The machine reports only \':mfg\' for the whole NETS family.', { supplier: vendTransaction.card_terminal_company, mfg: vendTransaction.cashless_mfg })
                                    : null"> ({{ vendTransaction.card_terminal_company || vendTransaction.cashless_mfg }})</span>
                            <!-- A CAPABILITY of the terminal that took this money: it voids a
                                 failed single-item sale by itself (Data Management → Card
                                 Terminal). Reads "Auto refund", never "Will refund" — the old
                                 wording made a whole page of ordinary sales look like pending
                                 refunds to anyone glancing at it (Brian, 2026-09-09). Shown only
                                 for a Yes terminal; No/unknown is the ordinary case. -->
                            <div v-if="vendTransaction.card_terminal_will_auto_refund === true" class="mt-1">
                                <span class="inline-flex items-center whitespace-nowrap rounded-full bg-green-100 px-2 py-0.5 text-[10px] font-semibold text-green-800"
                                    :title="$t('Terminal :terminal — the supplier\'s list says this terminal voids a failed single-item sale by itself. This is what the TERMINAL does in general, not a statement about this sale — whether THIS one was refunded is the Auto Refunded column.', { terminal: vendTransaction.card_terminal_unit_id + (vendTransaction.card_terminal_batch ? ' · ' + vendTransaction.card_terminal_batch : '') })">
                                    {{ $t('Auto refund') }}
                                </span>
                            </div>
                        </TableData>
                        <!-- Payment Status: did we keep the money (Paid / Refunded).
                             Dispense Status: the machine's verdict (Dispensed / Partial /
                             Failed); blank for a gateway sale with no TRADE — the Error
                             Code column ("Machine transaction not found (NA)") says why.
                             Both deduced server-side by App\Support\SaleStatus; the old
                             column mixed the two. -->
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- Blank = no rail has confirmed the money (cash; card before its report is synced).
                                 Retained-credit and Unpaid rows get a badge with the why (payment_note). -->
                            <span v-if="vendTransaction.payment_note"
                                  class="inline-flex rounded px-1.5 py-0.5 text-xs font-medium border cursor-help"
                                  :class="vendTransaction.payment_status === 'Unpaid' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-purple-50 text-purple-700 border-purple-200'"
                                  v-tooltip="vendTransaction.payment_note">
                                {{ $t(vendTransaction.payment_status) }}
                            </span>
                            <div v-else class="flex justify-center">
                                <CheckCircleIcon v-if="saleStatusIcon(vendTransaction.payment_status) === 'check'" class="h-4 w-4 text-green-500" aria-hidden="true" :title="$t(vendTransaction.payment_status)" />
                                <XCircleIcon v-else-if="saleStatusIcon(vendTransaction.payment_status) === 'cross'" class="h-4 w-4 text-red-500" aria-hidden="true" :title="$t(vendTransaction.payment_status)" />
                                <span v-else class="font-medium" :class="saleStatusClass(vendTransaction.payment_status)">
                                    {{ $t(vendTransaction.payment_status) }}
                                </span>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- Blank on a multiple purchase: each item row below carries its own verdict. -->
                            <div class="flex justify-center">
                                <CheckCircleIcon v-if="saleStatusIcon(vendTransaction.dispense_status) === 'check'" class="h-4 w-4 text-green-500" aria-hidden="true" :title="$t(vendTransaction.dispense_status)" />
                                <XCircleIcon v-else-if="saleStatusIcon(vendTransaction.dispense_status) === 'cross'" class="h-4 w-4 text-red-500" aria-hidden="true" :title="$t(vendTransaction.dispense_status)" />
                                <span v-else class="font-medium" :class="saleStatusClass(vendTransaction.dispense_status)">
                                    {{ $t(vendTransaction.dispense_status) }}
                                </span>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- Settle Sync = the payment rail itself confirmed the money.
                                 Card terminal: the uploaded acquirer report (Card Settlement page).
                                 Gateway (Omise / Midtrans): the gateway's own approve callback on
                                 the linked payment_gateway_log (2 = approved; 98 = approved, later
                                 refunded). Cash: nothing to confirm, blank. -->
                            <div class="flex justify-center" v-if="vendTransaction.payment_method_gateway_id === null && vendTransaction.payment_method_code > 0">
                                <CheckCircleIcon
                                    v-if="vendTransaction.card_settlement_synced_at"
                                    class="h-4 w-4 text-green-500"
                                    aria-hidden="true"
                                    :title="$t('Settlement synced :time', { time: vendTransaction.card_settlement_synced_at })"
                                />
                                <XMarkIcon
                                    v-else
                                    class="h-4 w-4 text-gray-400"
                                    aria-hidden="true"
                                    :title="$t('Not yet confirmed by a settlement report')"
                                />
                            </div>
                            <div class="flex justify-center" v-else-if="vendTransaction.payment_method_gateway_id !== null">
                                <CheckCircleIcon
                                    v-if="vendTransaction.payment_gateway_log_status === 2 || vendTransaction.payment_gateway_log_status === 98"
                                    class="h-4 w-4 text-green-500"
                                    aria-hidden="true"
                                    :title="vendTransaction.payment_gateway_log_status === 98 ? $t('Approved by gateway :time — later refunded', { time: vendTransaction.payment_gateway_approved_at || '' }) : $t('Approved by gateway :time', { time: vendTransaction.payment_gateway_approved_at || '' })"
                                />
                                <XMarkIcon
                                    v-else
                                    class="h-4 w-4 text-gray-400"
                                    aria-hidden="true"
                                    :title="vendTransaction.payment_gateway_log_status === 99 ? $t('Declined by gateway') : $t('No gateway approval on record')"
                                />
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- Settlement Date = the banking day the acquirer pays this sale
                                 out, and the gateway it comes through. Derived from the matched
                                 settlement report line: T+2 via DBS Card Centre for Visa /
                                 Mastercard, T+1 via COS or POS for NETS, FlashPay and the
                                 cross-border schemes, weekends and SG public holidays skipped.
                                 Blank when no report line claims the sale yet, or when the rail
                                 has no mapped schedule (gateway rails, non-SG acquirers) — the
                                 full derivation is in the tooltip. -->
                            <div v-if="vendTransaction.settlement_payout_date"
                                class="flex flex-col items-center leading-tight"
                                :title="vendTransaction.settlement_payout_note">
                                <span class="text-xs font-medium text-gray-900">
                                    {{ vendTransaction.settlement_payout_date }}
                                </span>
                                <span v-if="vendTransaction.settlement_gateway"
                                    class="text-[10px] font-semibold text-indigo-600">
                                    {{ vendTransaction.settlement_gateway }}
                                </span>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- AI Recognition = the AI check of this sale's door session (Smart
                                 Freezer today; a CityBox chiller once it has one). Blank on every
                                 other sale. Badges: the verdict (or where it stands), which opens this
                                 session on AI Recognition, how long the check took (videos received →
                                 result) and, under it, our wait vs the AI's own turnaround; the full
                                 timeline is in the tooltip. -->
                            <div v-if="vendTransaction.ai_recognition"
                                class="flex flex-col items-center space-y-0.5 leading-tight max-w-[6.5rem] mx-auto"
                                :title="aiRecognitionTooltip(vendTransaction.ai_recognition)">
                                <a :href="permissions.includes('read ai-recognition') ? '/ai-recognition?search=' + encodeURIComponent(vendTransaction.ai_recognition.trade_id) : null"
                                    target="_blank"
                                    class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-bold border whitespace-nowrap"
                                    :class="aiRecognitionBadge(vendTransaction.ai_recognition).cls">
                                    {{ aiRecognitionBadge(vendTransaction.ai_recognition).label }}
                                </a>
                                <span v-if="vendTransaction.ai_recognition.handled?.by"
                                    class="text-[10px] font-semibold break-words"
                                    :class="vendTransaction.ai_recognition.handled.kind === 'confirmed' ? 'text-gray-600' : 'text-blue-700'">
                                    {{ aiHandledByLabel(vendTransaction.ai_recognition.handled) }}
                                </span>
                                <span v-if="vendTransaction.ai_recognition.total_seconds !== null"
                                    class="inline-flex items-center rounded px-1 py-0.5 text-[10px] font-semibold border bg-sky-50 text-sky-800 border-sky-200 whitespace-nowrap">
                                    {{ formatDuration(vendTransaction.ai_recognition.total_seconds) }}
                                </span>
                                <!-- The split, on the page rather than only in the hover text (a title tooltip
                                     needs the pointer held still and was easy to miss, Brian 2026-10-02):
                                     our wait (videos in → sent) and the AI's own turnaround (sent → result). -->
                                <span v-if="vendTransaction.ai_recognition.ai_seconds !== null"
                                    class="text-[9px] text-gray-500 whitespace-nowrap">
                                    {{ $t('AI :duration', { duration: formatDuration(vendTransaction.ai_recognition.ai_seconds) }) }}<template
                                        v-if="vendTransaction.ai_recognition.total_seconds !== null && vendTransaction.ai_recognition.total_seconds > vendTransaction.ai_recognition.ai_seconds"> · {{ $t('wait :duration', { duration: formatDuration(vendTransaction.ai_recognition.total_seconds - vendTransaction.ai_recognition.ai_seconds) }) }}</template>
                                </span>
                            </div>
                            <!-- Our own recording of the door session (camera 5), uploaded by the
                                 freezer after the door closed — for our records, not for the AI. -->
                            <div v-if="vendTransaction.door_clips && permissions.includes('read ai-recognition')"
                                class="flex flex-col items-center mt-0.5">
                                <a v-for="clip in vendTransaction.door_clips" :key="clip.id" :href="clip.url"
                                    target="_blank" rel="noopener noreferrer"
                                    class="text-[10px] text-blue-600 hover:underline whitespace-nowrap"
                                    :title="$t('Our camera recording of this door visit')">
                                    {{ $t('▶ Cam :camera', { camera: clip.camera_id }) }}<span v-if="clip.seconds !== null"> · {{ formatDuration(clip.seconds) }}</span>
                                </a>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <span v-if="vendTransaction.vend_channel_error_desc && vendTransaction.vend_channel_error_code != 0 && vendTransaction.vend_channel_error_code != 6">
                                {{ vendTransaction.vend_channel_error_desc }}
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <!-- Tick on its own line, badge underneath: side by side the badge
                                 pushed the column wide and wrapped its own text on a phone. -->
                            <div class="flex flex-col items-center space-y-1">
                                <CheckCircleIcon
                                    v-if="vendTransaction.refund_type === 'auto' || vendTransaction.is_refunded"
                                    class="h-4 w-4 text-green-500"
                                    aria-hidden="true"
                                    :title="$t('Auto refund')
                                        + (vendTransaction.auto_refund_source_label ? ' — ' + vendTransaction.auto_refund_source_label : '')
                                        + (vendTransaction.refund_reference ? ' — ' + vendTransaction.refund_reference : '')"
                                />
                                <!-- Why the money came back, for the sources where the tick alone
                                     does not say it (autoRefundBadges). Full wording in the tooltip. -->
                                <span v-if="autoRefundBadges[vendTransaction.auto_refund_source]"
                                    class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="autoRefundBadges[vendTransaction.auto_refund_source].class"
                                    :title="vendTransaction.auto_refund_source_label">
                                    {{ autoRefundBadges[vendTransaction.auto_refund_source].text }}
                                </span>
                                <!-- Gateway (QR) refunds: WHO fired it. The card-terminal sources
                                     badge the report's evidence above instead. -->
                                <span v-if="vendTransaction.auto_refund_trigger"
                                    class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="vendTransaction.auto_refund_trigger === 'server' ? 'bg-sky-100 text-sky-800' : (vendTransaction.auto_refund_trigger === 'customer' ? 'bg-rose-100 text-rose-800' : 'bg-violet-100 text-violet-800')"
                                    :title="vendTransaction.auto_refund_source_label">
                                    {{ autoRefundTriggerLabel(vendTransaction.auto_refund_trigger) }}
                                </span>
                                <!-- "NA in NETS": both NETS files that could carry this failed vend
                                     are synced and neither has a line for it, so no money was taken —
                                     the sale is counted as already refunded (the tick above). -->
                                <span v-if="vendTransaction.na_in_nets"
                                    class="inline-flex items-center whitespace-nowrap rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800"
                                    :title="$t('No line in the NETS report for this failed vend, on a terminal the report fully covers — the charge was voided before batch upload, so it counts as already refunded.')">
                                    {{ $t('NA in NETS') }}
                                </span>
                            </div>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <a
                                v-if="vendTransaction.refund_request_reference && !vendTransaction.refund_request_on_items"
                                :href="'/refunds/' + vendTransaction.refund_request_id"
                                target="_blank"
                                class="inline-flex flex-col items-center gap-0.5 group"
                                :title="$t('View refund request :reference', { reference: vendTransaction.refund_request_reference })"
                            >
                                <span
                                    class="text-xs font-semibold text-indigo-600 group-hover:underline"
                                    :class="{ 'line-through opacity-60': vendTransaction.refund_request_is_dropped }"
                                >
                                    {{ vendTransaction.refund_request_reference }}
                                </span>
                                <span
                                    class="inline-block text-[10px] font-bold px-1.5 py-0.5 rounded-full whitespace-nowrap"
                                    :class="refundStatusClass(vendTransaction.refund_request_status)"
                                >
                                    {{ refundStatusLabel(vendTransaction.refund_request_status) }}
                                </span>
                            </a>
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.interface_type }}
                        </TableData>
                        <TableData
                        :currentIndex="vendTransactionIndex"
                        :totalLength="vendTransactions.length"
                        inputClass="text-left"
                        >
                        <!-- Happy Hour is a campaign label too (CampaignLabelFilter): its chip leads. A basket
                             carries it on the item row that was discounted, not here. -->
                        <template v-if="vendTransaction.happy_hour || vendTransaction.prepaid_voucher || vendTransaction.cash_back_spent || vendTransaction.cash_back_earned || normalizedLabels(vendTransaction).length">
                            <div class="flex flex-wrap gap-1">
                            <HappyHourBadge :hh="vendTransaction.happy_hour" :exponent="operatorCountry.currency_exponent" />
                            <!-- Next-visit voucher (Brian, 2026-11-20): this sale BOUGHT one (revenue now, nothing dropped),
                                 or USED one (the item at $0, or the balance paid). -->
                            <span v-if="vendTransaction.prepaid_voucher"
                                class="inline-flex items-center rounded px-1.5 py-0.5 text-xs border w-fit font-semibold"
                                :class="vendTransaction.prepaid_voucher.role === 'purchase' ? 'bg-teal-100 text-teal-800 border-teal-300' : 'bg-fuchsia-100 text-fuchsia-800 border-fuchsia-300'"
                                :title="vendTransaction.prepaid_voucher.role === 'purchase'
                                    ? $t('Voucher #:id bought: paid now, the item is collected on a later visit', { id: vendTransaction.prepaid_voucher.id ?? '' })
                                    : $t('Voucher #:id used for this item', { id: vendTransaction.prepaid_voucher.id ?? '' })">
                                {{ vendTransaction.prepaid_voucher.role === 'purchase' ? $t('Voucher sold') : $t('Voucher used') }}
                            </span>
                            <!-- Cash Back (Brian 2026-12-12; own colours 2026-12-24): violet box = a code USED on this sale, green box = a
                                 code EARNED by it. Every code, order and machine in it is a link: the code
                                 opens the Cash Back page on that code, an order or machine opens Sales Transactions searched for it. -->
                            <div v-if="vendTransaction.cash_back_spent || vendTransaction.cash_back_earned"
                                class="basis-full flex flex-col gap-1 text-xs text-left leading-tight">
                                <div v-if="vendTransaction.cash_back_spent" class="flex flex-col gap-0.5 rounded border border-violet-300 bg-violet-50 px-1.5 py-1">
                                    <div class="font-semibold text-violet-800">{{ $t('Cash Back') }}</div>
                                    <div :title="cashBackTooltip(vendTransaction.cash_back_spent)">
                                        <span class="font-semibold" :class="cashBackBadge(vendTransaction.cash_back_spent).text">{{ cashBackBadge(vendTransaction.cash_back_spent).label }}</span>
                                        <template v-if="vendTransaction.cash_back_spent.code">
                                            · <a v-if="permissions.includes('read cash-backs')" :href="cashBackLink(vendTransaction.cash_back_spent.code)" target="_blank" class="font-mono font-semibold text-blue-700 underline">{{ groupedCode(vendTransaction.cash_back_spent.code) }}</a><span v-else class="font-mono font-semibold">{{ groupedCode(vendTransaction.cash_back_spent.code) }}</span>
                                        </template>
                                    </div>
                                    <div v-if="vendTransaction.cash_back_spent.from_order" class="text-gray-600">
                                        {{ $t('from order') }}
                                        <a :href="orderLink(vendTransaction.cash_back_spent.from_order, vendTransaction.cash_back_spent.from_date)" target="_blank" class="text-blue-700 underline">{{ vendTransaction.cash_back_spent.from_order }}</a>
                                        <template v-if="vendTransaction.cash_back_spent.from_vend">
                                            · <a :href="machineLink(vendTransaction.cash_back_spent.from_vend_code || vendTransaction.cash_back_spent.from_vend, vendTransaction.cash_back_spent.from_date)" target="_blank" class="text-blue-700 underline">{{ vendTransaction.cash_back_spent.from_vend }}</a>
                                        </template>
                                    </div>
                                </div>
                                <div v-if="vendTransaction.cash_back_earned" class="flex flex-col gap-0.5 rounded border border-emerald-300 bg-emerald-50 px-1.5 py-1">
                                    <div class="font-semibold text-emerald-800">{{ $t('Cash Back') }}</div>
                                    <div :title="cashBackEarnedTooltip(vendTransaction.cash_back_earned)">
                                        <span class="font-semibold" :class="cashBackEarnedBadge(vendTransaction.cash_back_earned).text">{{ cashBackEarnedBadge(vendTransaction.cash_back_earned).label }}</span><span v-if="vendTransaction.cash_back_earned.src === 'keypad'" class="ml-1 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-800">{{ $t('Keypad') }}</span><span v-else-if="vendTransaction.cash_back_earned.src === 'freezer'" class="ml-1 rounded bg-sky-100 px-1 text-[10px] font-semibold text-sky-800">{{ $t('Smart Freezer') }}</span>
                                        <template v-if="vendTransaction.cash_back_earned.code">
                                            · <a v-if="permissions.includes('read cash-backs')" :href="cashBackLink(vendTransaction.cash_back_earned.code)" target="_blank" class="font-mono font-semibold text-blue-700 underline">{{ groupedCode(vendTransaction.cash_back_earned.code) }}</a><span v-else class="font-mono font-semibold">{{ groupedCode(vendTransaction.cash_back_earned.code) }}</span>
                                        </template>
                                    </div>
                                    <div v-if="vendTransaction.cash_back_earned.used_order" class="text-gray-600">
                                        {{ $t('used on order') }}
                                        <a :href="orderLink(vendTransaction.cash_back_earned.used_order, vendTransaction.cash_back_earned.used_date)" target="_blank" class="text-blue-700 underline">{{ vendTransaction.cash_back_earned.used_order }}</a>
                                        <template v-if="vendTransaction.cash_back_earned.used_vend">
                                            · <a :href="machineLink(vendTransaction.cash_back_earned.used_vend_code || vendTransaction.cash_back_earned.used_vend, vendTransaction.cash_back_earned.used_date)" target="_blank" class="text-blue-700 underline">{{ vendTransaction.cash_back_earned.used_vend }}</a>
                                        </template>
                                    </div>
                                    <div v-if="vendTransaction.cash_back_earned.status === 'voided' && vendTransaction.cash_back_earned.void_reason" class="text-red-700">
                                        {{ vendTransaction.cash_back_earned.void_reason }}
                                    </div>
                                </div>
                            </div>
                            <div
                                v-for="tag in normalizedLabels(vendTransaction)"
                                :key="(tag.id ?? tag.slug ?? tag) + '-' + vendTransaction.id"
                                class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs border w-fit hover:cursor-default border-indigo-300 bg-indigo-100 text-indigo-800"
                                :title="$t('Label')"
                            >
                                <span class="font-semibold grow-0">
                                {{ displayTagName(tag) }}
                                </span>
                            </div>
                            </div>
                        </template>
                        <!-- else: render nothing (empty cell) -->
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            {{ vendTransaction.metaJson && vendTransaction.metaJson['hid_card_id'] ? vendTransaction.metaJson['hid_card_id'] : null }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionIndex" :totalLength="vendTransactions.length" inputClass="text-center">
                            <div
                                class="inline-flex rounded px-0.5 py-0.5 text-xs border w-fit bg-blue-100 text-blue-800 border-blue-300"
                                v-if="vendTransaction.metaJson && vendTransaction.metaJson['vouchers']"
                            >
                                <div class="flex space-x-1">
                                    <span class="font-semibold grow-0">
                                        {{ vendTransaction.metaJson['vouchers'][0].code }}
                                    </span>
                                </div>
                            </div>

                        </TableData>

                      </tr>
                      <tr v-if="vendTransaction.vendTransactionItems" v-for="(vendTransactionItem, vendTransactionItemIndex) in vendTransaction.vendTransactionItems" class="divide-x">
                        <td v-if="vendTransactionItemIndex == 0" class="border-b border-gray-200" colspan="7" :rowspan="vendTransaction.vendTransactionItems.length"></td>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            {{ vendTransactionItem.vend_channel_code ? vendTransactionItem.vend_channel_code : null }}
                        </TableData>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            <span v-if="vendTransactionItem.product">
                                {{ vendTransactionItem.product.code }}
                            </span>
                            <span v-else></span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-left bg-gray-100">
                            <span v-if="vendTransactionItem.product">
                                {{ vendTransactionItem.product.name }}
                            </span>
                            <span v-else></span>
                        </TableData>
                        <!-- Amount: what THIS line sold for — the actual price, a Happy Hour line at its promo
                             (Brian, 2026-10-19). A line that failed to dispense books no revenue (0), greyed. -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-right bg-gray-100">
                            <span v-if="vendTransactionItem.amount !== null && vendTransactionItem.amount !== undefined"
                                :class="vendTransactionItem.amount === 0 ? 'text-gray-400' : ''"
                                :title="vendTransactionItem.amount === 0 ? $t('Not dispensed: no revenue booked for this line') : (vendTransactionItem.happy_hour ? $t('Happy Hour price') : $t('Selling price of this item'))">
                                {{ vendTransactionItem.amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
                            </span>
                        </TableData>
                        <!-- Payment Method: header-level only -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                        </TableData>
                        <!-- Payment Status: header-level only, blank on item rows -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                        </TableData>
                        <!-- Dispense Status: this line's own verdict -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            <div class="flex justify-center">
                                <CheckCircleIcon v-if="saleStatusIcon(vendTransactionItem.dispense_status) === 'check'" class="h-4 w-4 text-green-500" aria-hidden="true" :title="$t(vendTransactionItem.dispense_status)" />
                                <XCircleIcon v-else-if="saleStatusIcon(vendTransactionItem.dispense_status) === 'cross'" class="h-4 w-4 text-red-500" aria-hidden="true" :title="$t(vendTransactionItem.dispense_status)" />
                                <span v-else class="font-medium" :class="saleStatusClass(vendTransactionItem.dispense_status)">
                                    {{ $t(vendTransactionItem.dispense_status) }}
                                </span>
                            </div>
                        </TableData>
                        <!-- Settle Sync column: header-level only, blank on item rows -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                        </TableData>
                        <!-- Settlement Date: one payout per sale, so header-level only -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                        </TableData>
                        <!-- AI Recognition: one door session per sale, so header-level only -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                        </TableData>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            <span v-if="vendTransactionItem.vendChannelError && (vendTransactionItem.vendChannelError.code != 0 && vendTransactionItem.vendChannelError.code != 6)">
                                {{ vendTransactionItem.vendChannelError ? vendTransactionItem.vendChannelError.desc : null }}
                            </span>
                            <span v-if="!vendTransactionItem.vendChannelError && vendTransactionItem.vend_channel_error_code && vendTransactionItem.vend_channel_error_code != 0 && vendTransactionItem.vend_channel_error_code != 6">
                                ({{ vendTransactionItem.vend_channel_error_code }})
                            </span>
                        </TableData>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            <div class="flex justify-center">
                                <CheckCircleIcon class="h-4 w-4 text-green-500" aria-hidden="true" v-if="vendTransactionItem.is_refunded"/>
                            </div>
                        </TableData>
                        <!-- Refund Request: for a multiple purchase where the customer
                             asked to refund a specific SKU, the badge lives on that
                             item's row (backend stamps refund_request_* onto the matched
                             item and suppresses the parent header badge). Other item
                             rows stay empty. -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            <a
                                v-if="vendTransactionItem.refund_request_reference"
                                :href="'/refunds/' + vendTransactionItem.refund_request_id"
                                target="_blank"
                                class="inline-flex flex-col items-center gap-0.5 group"
                                :title="$t('View refund request :reference', { reference: vendTransactionItem.refund_request_reference })"
                            >
                                <span
                                    class="text-xs font-semibold text-indigo-600 group-hover:underline"
                                    :class="{ 'line-through opacity-60': vendTransactionItem.refund_request_is_dropped }"
                                >
                                    {{ vendTransactionItem.refund_request_reference }}
                                </span>
                                <span
                                    class="inline-block text-[10px] font-bold px-1.5 py-0.5 rounded-full whitespace-nowrap"
                                    :class="refundStatusClass(vendTransactionItem.refund_request_status)"
                                >
                                    {{ refundStatusLabel(vendTransactionItem.refund_request_status) }}
                                </span>
                            </a>
                        </TableData>
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-center bg-gray-100">
                            {{ vendTransaction.interface_type }}
                        </TableData>
                        <!-- Campaign Label(s): this line's Happy Hour -->
                        <TableData :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="text-left bg-gray-100">
                            <HappyHourBadge :hh="vendTransactionItem.happy_hour" :exponent="operatorCountry.currency_exponent" />
                        </TableData>
                        <!-- HID Card ID / Voucher: header-level only -->
                        <TableData v-for="n in 2" :key="'pad-' + n" :currentIndex="vendTransactionItemIndex" :totalLength="vendTransaction.vendTransactionItems.length" inputClass="bg-gray-100">
                        </TableData>
                      </tr>
                    </template>
                    <tr v-if="!vendTransactions || !vendTransactions.data.length">
                        <td colspan="24" class="relative whitespace-nowrap py-4 pr-4 pl-3 text-sm font-medium sm:pr-6 lg:pr-8 text-center">
                            {{ $t('No Results Found') }}
                        </td>
                    </tr>
                  </tbody>
              </table>
              <Paginator v-if="vendTransactions.data.length" :links="vendTransactions.links" :meta="vendTransactions.meta"></Paginator>
          </div>
      </div>
      </div>
  </div>
  </BreezeAuthenticatedLayout>
</template>

<style>
/* PERF (scroll): same treatment as the Operation Dashboard grid. The shared
   TableHead applies `backdrop-blur-3xl` + a translucent bg to the sticky
   header. A backdrop-filter re-samples and re-blurs everything behind it on
   EVERY scroll frame as rows pass under the header — across a header this
   wide that is the dominant scroll cost. Scoped to this page's table only
   (via .cv-scroll), so the shared component and every other table that uses
   it are untouched. We drop the blur and make the header opaque (visually
   near-identical, just not see-through). */
.cv-scroll thead th {
	-webkit-backdrop-filter: none !important;
	backdrop-filter: none !important;
}
.cv-scroll thead th.bg-opacity-75 {
	--tw-bg-opacity: 1 !important;
	background-color: rgb(249 250 251) !important; /* solid gray-50 */
}
</style>

<script setup>
import { t } from '@/i18n';
import HappyHourBadge from '@/Components/HappyHourBadge.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import DatePicker from '@/Components/DatePicker.vue';
import Paginator from '@/Components/Paginator.vue';
import { MagnifyingGlassIcon, BackspaceIcon, CheckCircleIcon, XCircleIcon, ArrowDownTrayIcon, XMarkIcon, ChevronDoubleDownIcon, ChevronDoubleUpIcon } from '@heroicons/vue/20/solid';
import MultiSelect from '@/Components/MultiSelect.vue';
import OperatorFilter from '@/Components/OperatorFilter.vue';
import moment from 'moment';
import SearchInput from '@/Components/SearchInput.vue';
import TableData from '@/Components/TableData.vue';
import TableHead from '@/Components/TableHead.vue';
import TableHeadSort from '@/Components/TableHeadSort.vue';
import { ref, onMounted, onUnmounted, watch } from 'vue';
import { Head, usePage, router, usePoll } from '@inertiajs/vue3';
import { hiplDefaultOperators } from '@/constants/defaultOperators';
import axios from 'axios';
import fileDownload from 'js-file-download'
import { useToast } from "vue-toastification";

const props = defineProps({
    cardTerminalOptions: Object,
    categories: Object,
    categoryGroups: Object,
    operatorOptions: Object,
    latestExports: Object,
    locationTypeOptions: Object,
    paymentMethods: Object,
    tagOptions: Object,
    happyHourLabelOptions: { type: Array, default: () => [] },
    vends: Object,
    vendTransactions: Object,
    totals: [Object, Array],
    vendChannelErrors: Object,
    vendContractOptions: Object,
    vendModelOptions: Object,
    vendPrefixOptions: Object,
})
const authOperator = usePage().props.auth.operator
const booleanOptions = ref([])
// "Cash Back?" filter (Brian 2026-12-15): request key cash_back = earned / spent / any / none.
const cashBackOptions = ref([])
const refundedOptions = ref([])

// Refund-request status → label/colour, mirrored from the Refund pages so the
// "Refund Request" column stays visually in sync with the refund status page.
const refundStatusLabels = {
    submitted: t('Received'),
    auto_resolved: t('Auto-resolved'),
    verified: t('Verified'),
    rejected: t('Rejected'),
    approved: t('Approved'),
    pending_transfer_info: t('Pending info'),
    scheduled: t('Scheduled'),
    completed: t('Completed'),
}
const refundStatusLabel = (s) => refundStatusLabels[s] || s

// Badge under the Auto-refunded tick, keyed on vend_transactions.auto_refund_source
// (App\Support\AutoRefundSource). Only the settlement-report sources carry one: on a
// card sale the tick alone does not say whether NETS returned the money (a reversal
// line) or never took it (the terminal voided before batch). Gateway refunds keep
// just the tick and its tooltip — the rail is already obvious from Payment Status.
const autoRefundBadges = {
    settlement_report_reversal: { text: t('NETS reversal'), class: 'bg-green-100 text-green-800' },
}

// WHO fired a gateway refund (App\Support\AutoRefundSource::trigger): our own
// rules, a person on our side, or the customer forcing it through a chargeback.
const autoRefundTriggerLabel = (trigger) => ({
    server: t('Server'),
    admin: t('By admin'),
    customer: t('By user'),
}[trigger] ?? '')
// Payment Status / Dispense Status cell colour. Labels come from
// App\Support\SaleStatus: Paid / Settled + Dispensed green, Refunded + Failed
// red, Re-vended amber (blank = unconfirmed payment, or no TRADE for dispense).
// Tick / cross rendering for the clear-cut verdicts; anything else (Re-vended,
// Retained credit) stays as text, and blank stays blank.
// AI Recognition cell. The verdict when there is one, else where the check stands.
const aiVerdictBadges = {
    match: { label: t('Correct'), cls: 'bg-green-100 text-green-800 border-green-300' },
    took_more: { label: t('Took extra'), cls: 'bg-red-100 text-red-800 border-red-300' },
    took_less: { label: t('Took less'), cls: 'bg-amber-100 text-amber-800 border-amber-300' },
    mixed: { label: t('Items differ'), cls: 'bg-red-100 text-red-800 border-red-300' },
    unrecognised: { label: t('Can\'t tell'), cls: 'bg-gray-100 text-gray-700 border-gray-300' },
    incomplete: { label: t('Can\'t check'), cls: 'bg-gray-100 text-gray-700 border-gray-300' },
}
const aiStatusBadges = {
    pending: { label: t('Not checked yet'), cls: 'bg-gray-100 text-gray-700 border-gray-300' },
    submitting: { label: t('Checking…'), cls: 'bg-amber-100 text-amber-800 border-amber-300' },
    submitted: { label: t('Checking…'), cls: 'bg-blue-100 text-blue-800 border-blue-300' },
    completed: { label: t('Checked'), cls: 'bg-blue-100 text-blue-800 border-blue-300' },
    failed: { label: t('Check failed'), cls: 'bg-red-100 text-red-800 border-red-300' },
}
// Blue = a person has dealt with it (Brian, 2026-11-04): red only ever means nobody has yet.
const aiHandledBadges = {
    adjusted: { label: t('Adjusted'), cls: 'bg-blue-600 text-white border-blue-700' },
    // A person's count equal to the AI's: they confirmed it, the AI was right (Brian, 2026-11-12). Not blue.
    confirmed: { label: t('Confirmed'), cls: 'bg-white text-gray-700 border-gray-300' },
    keyed_in: { label: t('Keyed in'), cls: 'bg-blue-600 text-white border-blue-700' },
}
// A released hold charged nothing, so nobody has anything to do: grey, not the verdict's colour (Brian, 2026-11-04).
const aiHandledByLabel = (handled) => ({
    adjusted: t('Adjusted by :name', { name: handled.by }),
    confirmed: t('Confirmed by :name', { name: handled.by }),
}[handled.kind] ?? t('Keyed in by :name', { name: handled.by }))
const aiReleasedBadge = { label: t('Hold released'), cls: 'bg-gray-100 text-gray-700 border-gray-300' }
const aiRecognitionBadge = (ai) => (ai.handled && aiHandledBadges[ai.handled.kind])
    || (ai.released && aiReleasedBadge)
    || (ai.verdict && aiVerdictBadges[ai.verdict])
    || aiStatusBadges[ai.status]
    || { label: ai.status, cls: 'bg-gray-100 text-gray-700 border-gray-300' }
const formatDuration = (seconds) => {
    if (seconds === null || seconds === undefined) return ''
    if (seconds < 60) return seconds + 's'
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60
    return h ? h + 'h ' + m + 'm' : m + 'm ' + String(s).padStart(2, '0') + 's'
}
const aiRecognitionTooltip = (ai) => [
    (ai.handled || ai.released) && ai.verdict && aiVerdictBadges[ai.verdict] ? t('AI verdict: :verdict', { verdict: aiVerdictBadges[ai.verdict].label }) : null,
    t('Camera check of door opening :trade', { trade: ai.trade_id }),
    ai.received_at ? t('Video received :time', { time: ai.received_at }) : null,
    ai.submitted_at ? t('Sent for checking :time', { time: ai.submitted_at }) : null,
    ai.completed_at ? t('Result back :time', { time: ai.completed_at }) : null,
    ai.total_seconds !== null ? t('Took :duration in total', { duration: formatDuration(ai.total_seconds) }) : null,
    ai.total_seconds !== null && ai.ai_seconds !== null ? '  · ' + t('waiting before check: :duration', { duration: formatDuration(ai.total_seconds - ai.ai_seconds) }) : null,
    ai.ai_seconds !== null ? '  · ' + t('checking: :duration', { duration: formatDuration(ai.ai_seconds) }) : null,
    ...(ai.mismatch || []).map((l) => t(':product: paid for :paid, camera saw :taken taken', { product: l.code || t('product :id', { id: l.product_id }), paid: l.paid, taken: l.taken })),
    ai.reason,
].filter(Boolean).join('\n')

const saleStatusIcon = (s) => ({
    'Paid': 'check',
    'Settled': 'check',
    'Dispensed': 'check',
    'Refunded': 'cross',
    'Failed': 'cross',
}[s] || null)

const saleStatusClass = (s) => ({
    'Paid': 'text-green-700',
    'Settled': 'text-green-700',
    'Dispensed': 'text-green-700',
    'Refunded': 'text-red-700',
    'Failed': 'text-red-700',
    'Re-vended': 'text-amber-700',
    'Unpaid': 'text-amber-700',
}[s] || 'text-gray-500')

const refundStatusClass = (s) => ({
    submitted: 'bg-yellow-100 text-yellow-800',   // Received
    auto_resolved: 'bg-purple-100 text-purple-800',
    rejected: 'bg-red-100 text-red-800',
    approved: 'bg-green-100 text-green-800',
    completed: 'text-gray-500',                    // Completed = no colour
}[s] || 'bg-gray-100 text-gray-700')
const successfulOptions = ref([])
const paymentStatusOptions = ref([])
const categoryOptions = ref([])
const categoryGroupOptions = ref([])
const latestExports = ref([])
const loadingCsv = ref(false)
const locationTypeOptions = ref([])
const operatorCountry = usePage().props.auth.operatorCountry
const centsText = (cents) => operatorCountry.currency_symbol + ((cents || 0) / Math.pow(10, operatorCountry.currency_exponent))
    .toLocaleString(undefined, { minimumFractionDigits: operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent })
// Cash Back spent on the order (CashBackRedeemer::settle outcome): used, given back when nothing dropped, or a code
// the order could not take (another machine held it, or mark1 did not know it).
const cashBackBadge = (cb) => {
    if (['restored', 'released'].includes(cb.outcome)) {
        return { label: t('Used: given back'), text: 'text-gray-600' }
    }
    if (['conflict', 'unknown'].includes(cb.outcome)) {
        return { label: t('Used: check'), text: 'text-amber-700' }
    }
    return { label: t('Used -:amount', { amount: centsText(cb.used) }), text: 'text-violet-800' }
}
const cashBackLink = (code) => '/cash-backs?code=' + encodeURIComponent(code)
// An order or machine opens Sales Transactions searched for it, on the day it happened (the page shows today by default).
const dayRange = (date) => date ? { date_from: date, date_to: moment(date).add(1, 'day').format('YYYY-MM-DD') } : {}
const orderLink = (order, date) => '/vends/transactions?' + new URLSearchParams({ order_id: order, ...dayRange(date) }).toString()
const machineLink = (code, date) => '/vends/transactions?' + new URLSearchParams({ codes: code, ...dayRange(date) }).toString()
const groupedCode = (code) => (code || '').toUpperCase().replace(/^(.{3})(.{3})$/, '$1-$2')
const cashBackEarnedBadge = (cb) => {
    if (cb.status === 'voided') {
        return { label: t('Earned :amount, void', { amount: centsText(cb.cents) }), text: 'text-red-700' }
    }
    if (cb.full) {
        return { label: t('Earned :amount (was :full)', { amount: centsText(cb.cents), full: centsText(cb.full) }), text: 'text-amber-700' }
    }
    return { label: t('Earned :amount', { amount: centsText(cb.cents) }), text: 'text-emerald-800' }
}
const cashBackEarnedTooltip = (cb) => [
    t('This order earned Cash Back code :code', { code: groupedCode(cb.code) }),
    cb.status === 'voided' ? t('Void: :reason', { reason: cb.void_reason || '' }) : t('Worth: :amount', { amount: centsText(cb.cents) }),
    cb.full ? t('Part of the basket did not drop: earned on what dropped (the screen showed :full)', { full: centsText(cb.full) }) : null,
].filter(Boolean).join('\n')
const cashBackTooltip = (cb) => [
    t('Cash Back code #:id keyed in on this order', { id: cb.id }),
    cb.code ? t('Code :code, earned :amount on order :order', { code: groupedCode(cb.code), amount: centsText(cb.earned_cents), order: cb.from_order || '' }) : null,
    ['restored', 'released'].includes(cb.outcome) ? null : t('Taken off: :amount', { amount: centsText(cb.used) }),
    cb.lost ? t('Left unused (lost): :amount', { amount: centsText(cb.lost) }) : null,
    cb.outcome === 'partly_restored' ? t('Part of the basket failed: that share went back to the code') : null,
    ['restored', 'released'].includes(cb.outcome) ? t('Nothing dropped: the code went back as it was') : null,
    ['conflict', 'unknown'].includes(cb.outcome) ? t('The code could not be spent on this order: check it on the Cash Back page') : null,
].filter(Boolean).join('\n')

// Amount cell of a sale held for its camera-AI audit (smart freezer on a T05). Says what is
// being waited for, what the customer agreed to pay, and since when — the figure itself is not
// final, so it is deliberately not printed in the cell.
// The "AI" label beside a corrected amount: what was charged against what the cart said.
const auditLabelTooltip = (a) => {
    const money = (v) => v.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})
    return [
        'Corrected by the camera AI after the door closed.',
        'Cart the customer agreed: ' + money(a.cart),
        'Charged: ' + money(a.charged),
        a.units_paid !== null && a.units_charged !== null
            ? 'Units: paid for ' + a.units_paid + ', charged for ' + a.units_charged
            : null,
        a.reason,
    ].filter(Boolean).join('\n')
}

const auditPendingTooltip = (t) => [
    'Waiting for the camera AI to audit this door opening.',
    'The card is on hold and the final charge follows the AI verdict, so this sale is not counted'
        + ' in Total Sales or Total Qty yet.',
    'Cart the customer agreed: ' + t.amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}),
    t.audit_pending_at ? 'On hold since ' + t.audit_pending_at : null,
].filter(Boolean).join('\n')
const operatorOptions = ref([])
const permissions = usePage().props.auth.permissions
const tagOptions = ref([]);
const toast = useToast()
const vendContractOptions = ref([])
const vendPrefixOptions = ref([])
const vmcByteOptions = ref([])
const showAllFilters = ref(false)

let intervalId = null;

onMounted(() => {
    // intervalId = setInterval(fetchLatestExports, 15000);
    filters.value.visited = true
    vendChannelErrorOptions.value = [
        {'id': 'errors_only', 'desc': t('Errors Only')},
        ...props.vendChannelErrors.data.map((error) => {return {id: error.id, desc: error.desc}})
    ]
    // The standalone "Credit Card" entry is replaced by one synthetic
    // entry per card terminal — "Credit Card (Nayax)", "Credit Card (Nets)"
    // etc. — using ids of the form "cc:<terminal>". The backend
    // scopeFilterTransactionIndex decodes these into
    // (payment_method = Credit Card AND cashless_mfg = <terminal>).
    // The standalone Card Terminal filter was removed as part of this change.
    const terminalNames = (props.cardTerminalOptions?.data ?? [])
    paymentMethodOptions.value = [
        {id: 'all', name: t('All')},
        ...props.paymentMethods.data
            .filter((pm) => pm.name !== 'Credit Card')
            .map((pm) => ({id: pm.id, name: pm.name})),
        ...terminalNames.map((terminal) => ({id: `cc:${terminal}`, name: t('Credit Card (:terminal)', { terminal })})),
    ]
    numberPerPageOptions.value = [
        { id: 50, value: 50 },
        { id: 100, value: 100 },
        { id: 200, value: 200 },
        { id: 500, value: 500 },
        { id: 'All', value: t('All') },
    ]
    filters.value.numberPerPage = numberPerPageOptions.value[0]
    filters.value.paymentMethods = [paymentMethodOptions.value[0]]

    booleanOptions.value = [
        {id: 'all', value: t('All')},
        {id: 'true', value: t('Yes')},
        {id: 'false', value: t('No')},
    ]
    cashBackOptions.value = [
        {id: '', value: t('All')},
        {id: 'earned', value: t('Earned a code')},
        {id: 'earned_keypad', value: t('Earned a code on the keypad')},
        {id: 'spent', value: t('Used a code')},
        {id: 'any', value: t('Earned or used')},
        {id: 'none', value: t('No Cash Back')},
    ]
    refundedOptions.value = [
        {id: 'all', value: t('All')},
        {id: 'true', value: t('Refunded (any)')},
        {id: 'auto', value: t('Auto')},
        {id: 'manual', value: t('Manual (RF)')},
        {id: 'false', value: t('Not refunded')},
    ]
    categoryOptions.value = props.categories.data.map((data) => {return {id: data.id, name: data.name}})
    categoryGroupOptions.value = props.categoryGroups.data.map((data) => {return {id: data.id, name: data.name}})
    latestExports.value = props.latestExports
    locationTypeOptions.value = [
        {id: 'all', value: t('All')},
        ...props.locationTypeOptions.data.map((data) => {return {id: data.id, value: data.name}})
    ]
    operatorOptions.value = [
        {id: 'all', full_name: t('All')},
        ...props.operatorOptions.data.map((data) => {return {id: data.id, code:data.code, full_name: data.full_name}})
    ]
    successfulOptions.value = [
        {id: 'all', value: t('All')},
        {id: 'true', value: t('Dispensed')},
        {id: 'false', value: t('Failed')},
        // Both render a blank Dispense cell; the ids are the request contract (bookmarked URLs).
        {id: 'pending', value: t('No TRADE yet (payment pending)')},
        {id: 'no_report', value: t('No TRADE (Error Code NA)')},
    ]
    // Mirrors App\Support\SaleStatus payment labels (VendTransaction scope `payment_status`).
    paymentStatusOptions.value = [
        {id: 'all', value: t('All')},
        {id: 'paid', value: t('Paid')},
        {id: 'settled', value: t('Settled')},
        {id: 'refunded', value: t('Refunded')},
        {id: 'unpaid', value: t('Unpaid (goods taken, not paid)')},
        {id: 'unconfirmed', value: t('Unconfirmed (blank)')},
        {id: 'retained_credit', value: t('Retained credit')},
        {id: 're_vended', value: t('Re-vended')},
    ]
    filters.value.payment_status = paymentStatusOptions.value[0]
    tagOptions.value = [
        { id: 'all', name: t('All') },       // default
        { id: 'any', name: t('Any') },
        // Happy Hour first: "★ Happy Hour (all)", then one "★ <campaign name>" per campaign (CampaignLabelFilter).
        ...props.happyHourLabelOptions,
        ...props.tagOptions.data.map(t => ({ id: t.id, name: t.name }))
    ];
    vendContractOptions.value = [
      {id: 'all', value: t('All')},
      ...props.vendContractOptions.data.map((data) => {return {id: data.id, value: data.name}})
    ]
    vendModelOptions.value = [
		{id: 'all', value: t('All')},
		...props.vendModelOptions.data.map((data) => {return {id: data.id, value: data.name}})
    ]
    vendPrefixOptions.value = [
        {id: 'all', value: t('All')},
        {id: 'single-ud', value: t('Single UD')},
        ...props.vendPrefixOptions.data.map((data) => {return {id: data.id, value: data.name}})
    ]
    vmcByteOptions.value = [
        {id: 'all', value: t('All')},
        {id: '0', value: '0'},
        {id: '1', value: '1'},
        {id: '50', value: '50'},
    ]
    filters.value.location_type_id = locationTypeOptions.value[0]
    filters.value.operators = authOperator ? [
		operatorOptions.value.find(operator => operator.id === authOperator.id),
		...hiplDefaultOperators(authOperator, operatorOptions.value),
	].filter(operator => operator !== undefined) : [operatorOptions.value[0]]
    filters.value.interface_type = vmcByteOptions.value[0]
    filters.value.is_binded_customer = booleanOptions.value[0]
    filters.value.is_member = booleanOptions.value[0]
    filters.value.is_multiple = booleanOptions.value[0]
    filters.value.is_payment_received = booleanOptions.value[0]
    filters.value.is_refunded = refundedOptions.value[0]
    filters.value.settle_sync = booleanOptions.value[0]
    filters.value.tag = tagOptions.value[0];

    // Hydrate the filter panel from the query string so a deep link (e.g. the
    // Today sales / 1d error-rate figures on the Operation Dashboard, which
    // link here with ?codes=<machine>&date_from=&date_to=) shows the filters it
    // actually applied. Without this the boxes read blank while the rows are
    // filtered, and the next filter change silently drops the machine.
    // Only these three are hydrated - the rest of the panel is option objects,
    // not raw values, and no caller deep-links them.
    const urlParams = new URLSearchParams(window.location.search)
    for (const key of ['codes', 'date_from', 'date_to', 'order_id']) {
        if (urlParams.has(key)) {
            filters.value[key] = urlParams.get(key)
        }
    }
})

onUnmounted(() => {
    clearInterval(intervalId);
});

const filters = ref({
    apk_ver: '',
    codes: '',
    channel_codes: '',
    categories: [],
    categoryGroups: [],
    customer_code: '',
    customer_name: '',
    product_code: '',
    product_name: '',
    errors: [],
    location_type_id: '',
    member_code: '',
    operators: [],
    order_id: '',
    interface_type: '',
    is_binded_customer: '',
    is_member: '',
    is_multiple: '',
    is_payment_received: '',
    is_refunded: '',
    settle_sync: '',
    refund_request: '',
    is_voucher: '',
    cash_back: '',
    paymentMethods: [],
    date_from: moment().format('YYYY-MM-DD'),
    date_to: moment().format('YYYY-MM-DD'),
    sortKey: '',
    sortBy: false,
    numberPerPage: 50,
    tag: '',  // 👈 default
    // tag_match_all: false,
    vendContracts: [],
    vendModels: [],
    vendPrefixes: [],
    visited: true,
})

watch(() => filters.value.operators, (newVal, oldVal) => {
    if (newVal.length > 1) {
        const hasAllNew = newVal.some(o => (o.id ?? o) === 'all');
        const hasAllOld = oldVal.some(o => (o.id ?? o) === 'all');

        if (hasAllNew && !hasAllOld) {
            filters.value.operators = operatorOptions.value.filter(o => o.id === 'all');
        } else if (hasAllNew && hasAllOld) {
            filters.value.operators = newVal.filter(o => (o.id ?? o) !== 'all');
        }
    }
}, { deep: true });

watch(() => filters.value.paymentMethods, (newVal, oldVal) => {
    if (newVal.length > 1) {
        const hasAllNew = newVal.some(pm => (pm.id ?? pm) === 'all');
        const hasAllOld = oldVal.some(pm => (pm.id ?? pm) === 'all');

        if (hasAllNew && !hasAllOld) {
            filters.value.paymentMethods = paymentMethodOptions.value.filter(pm => pm.id === 'all');
        } else if (hasAllNew && hasAllOld) {
            filters.value.paymentMethods = newVal.filter(pm => (pm.id ?? pm) !== 'all');
        }
    }
}, { deep: true });

// const vendOptions = ref([])
const vendChannelErrorOptions = ref([])
const loading = ref(false)
const paymentMethodOptions = ref([])
const numberPerPageOptions = ref([])
const vendModelOptions = ref([])

// let {start, stop} = usePoll(2000, {
//     only: ['latestExports']
// }, {
//     autoStart: false,
// })

// function onExportExcelClicked() {
//     // window.open('/vends/transactions/excel', '_blank');
//     loading.value = true
//     axios({
//         method: 'get',
//         url: '/vends/transactions/excel',
//         params: {
//             ...filters.value,
//             categories: filters.value.categories.map((category) => { return category.id }),
//             categoryGroups: filters.value.categoryGroups.map((categoryGroup) => { return categoryGroup.id }),
//             channel_code: filters.value.channel_code,
//             errors: filters.value.errors.map((error) => { return error.id }),
//             operator_id: filters.value.operator.id,
//             paymentMethod: filters.value.paymentMethod.id,
//             numberPerPage: filters.value.numberPerPage.id,
//         },
//         responseType: 'blob',
//     }).then(response => {
//         fileDownload(response.data, 'Vending_Transaction_' + moment().format('YYMMDDhhmmss') +'.xlsx')
//         loading.value = false
//     }).catch(error => {
//         console.log(error.message)
//         loading.value = false
//     }).finally(() => {
//         loading.value = false
//     })
// }

const deleteExport = (id) => {
    latestExports.value = latestExports.value.filter(e => e.id !== id)
    axios.delete(`/vends/transactions/latest-exports/${id}`)
}

// function fetchLatestExports() {
//     axios.get('/vends/transactions/latest-exports').then(response => {
//         latestExports.value = response.data;
//     });
// }

function onExportCsvClicked() {
    loadingCsv.value = true
    axios({
        method: 'get',
        url: '/vends/transactions/export-csv',
        params: {
            ...filters.value,
            categories: filters.value.categories.map(c => c.id),
            categoryGroups: filters.value.categoryGroups.map(cg => cg.id),
            channel_codes: filters.value.channel_codes,
            location_type_id: filters.value.location_type_id.id,
            operators: filters.value.operators.filter(operator => operator).map(o => o.id),
            interface_type: filters.value.interface_type.id,
            is_binded_customer: filters.value.is_binded_customer.id,
            is_member: filters.value.is_member.id,
            is_multiple: filters.value.is_multiple.id,
            is_payment_received: filters.value.is_payment_received.id,
            payment_status: filters.value.payment_status ? filters.value.payment_status.id : 'all',
            is_refunded: filters.value.is_refunded.id,
            settle_sync: filters.value.settle_sync.id,
            is_voucher: filters.value.is_voucher ? filters.value.is_voucher.id : '',
            cash_back: filters.value.cash_back ? filters.value.cash_back.id : '',
            paymentMethods: filters.value.paymentMethods.map(pm => pm.id),
            numberPerPage: filters.value.numberPerPage.id,
            tag: filters.value.tag ? filters.value.tag.id : '',
            vendContracts: filters.value.vendContracts.map(vc => vc.id),
            vendModels: filters.value.vendModels.map(vm => vm.id),
            vendPrefixes: filters.value.vendPrefixes.map(vp => vp.id),
            errors: filters.value.errors.map(e => e.id),
        },
        responseType: 'blob',
    })
    .then(response => {
        toast.success(t('Exporting, please visit back or refresh after a while'), {
        timeout: 5000
      });

        // Start polling for latest exports
        // start()

        router.reload({
            only: ['latestExports'],
            replace: true,
            preserveState: true,
            onSuccess: page => {
                latestExports.value = page.props.latestExports
            }
        })
        // fileDownload(response.data, 'Vending_Transaction_' + moment().format('YYMMDDhhmmss') + '.csv')
    })
    .catch(error => {
        console.error(error)
    })
    .finally(() => {
        loadingCsv.value = false
    })
}

function chipClass(tag) {
  const raw = (typeof tag === 'object' && tag)
    ? (tag.slug ?? tag.name ?? String(tag.id ?? ''))
    : String(tag ?? '');
  const keyStr = raw.toLowerCase();

  // special labels
  if (keyStr.includes('priority') || keyStr.includes('urgent')) {
    return 'bg-red-100 text-red-800 border-red-300';
  }
  if (keyStr.includes('promo') || keyStr.includes('voucher')) {
    return 'bg-green-100 text-green-800 border-green-300';
  }

  // much larger palette (20+)
  const palettes = [
    'bg-gray-100 text-gray-800 border-gray-300',
    'bg-blue-100 text-blue-800 border-blue-300',
    'bg-green-100 text-green-800 border-green-300',
    'bg-yellow-100 text-yellow-800 border-yellow-300',
    'bg-purple-100 text-purple-800 border-purple-300',
    'bg-pink-100 text-pink-800 border-pink-300',
    'bg-indigo-100 text-indigo-800 border-indigo-300',
    'bg-amber-100 text-amber-800 border-amber-300',
    'bg-lime-100 text-lime-800 border-lime-300',
    'bg-teal-100 text-teal-800 border-teal-300',
    'bg-cyan-100 text-cyan-800 border-cyan-300',
    'bg-sky-100 text-sky-800 border-sky-300',
    'bg-violet-100 text-violet-800 border-violet-300',
    'bg-fuchsia-100 text-fuchsia-800 border-fuchsia-300',
    'bg-rose-100 text-rose-800 border-rose-300',
    'bg-orange-100 text-orange-800 border-orange-300',
    'bg-emerald-100 text-emerald-800 border-emerald-300',
    'bg-stone-100 text-stone-800 border-stone-300',
    'bg-slate-100 text-slate-800 border-slate-300',
    'bg-neutral-100 text-neutral-800 border-neutral-300',
  ];

  let hash = 0;
  for (let i = 0; i < keyStr.length; i++) {
    hash = (hash * 31 + keyStr.charCodeAt(i)) >>> 0;
  }
  return palettes[hash % palettes.length];
}



function normalizedLabels(tx) {
  // Accept: array of objects, array of IDs, or JSON string
  let raw = tx.label_json ?? tx.labelJson;


  if (!raw) return [];

  // If it’s a JSON string, parse it
  if (typeof raw === 'string') {
    try { raw = JSON.parse(raw); } catch { return []; }
  }

  // If it’s array of objects: [{id, slug, name}], return as-is
  if (Array.isArray(raw) && raw.length && typeof raw[0] === 'object') {
    return raw;
  }

  // If it’s array of IDs: [1,2,3] – we can't resolve names here.
  // Still return IDs so at least something shows up.
  if (Array.isArray(raw)) {
    return raw;
  }

  return [];
}

function displayTagName(tag) {
  // Prefer name → slug → id
  const val = typeof tag === 'object' && tag !== null
    ? (tag.name ?? tag.slug ?? tag.id ?? '')
    : tag;

  const res = prettify(val);
  // User request: format (33) -> (id:33)
  return res.replace(/\((\d+)\)$/, ' (id:$1)');
}

function prettify(str) {
  if (!str) return '';
  // Your Tag::name mutator uses lowercase_with_underscores – prettify it:
  return String(str)
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase());
}


function onExportExcelClicked() {
    // window.open('/vends/transactions/excel', '_blank');
    loading.value = true
    axios({
        method: 'get',
        url: '/vends/transactions/excel',
        params: {
            ...filters.value,
            categories: filters.value.categories.map((category) => { return category.id }),
            categoryGroups: filters.value.categoryGroups.map((categoryGroup) => { return categoryGroup.id }),
            channel_codes: filters.value.channel_codes,
            errors: filters.value.errors.map((error) => { return error.id }),
            location_type_id: filters.value.location_type_id.id,
            operators: filters.value.operators.filter(operator => operator).map((operator) => { return operator.id }),
            interface_type: filters.value.interface_type.id,
            is_binded_customer: filters.value.is_binded_customer.id,
            is_member: filters.value.is_member.id,
            is_multiple: filters.value.is_multiple.id,
            is_payment_received: filters.value.is_payment_received.id,
            payment_status: filters.value.payment_status ? filters.value.payment_status.id : 'all',
            is_refunded: filters.value.is_refunded.id,
            settle_sync: filters.value.settle_sync.id,
            is_voucher: filters.value.is_voucher ? filters.value.is_voucher.id : '',
            cash_back: filters.value.cash_back ? filters.value.cash_back.id : '',
            paymentMethods: filters.value.paymentMethods.map((paymentMethod) => { return paymentMethod.id }),
            numberPerPage: filters.value.numberPerPage.id,
            vendContracts: filters.value.vendContracts.map((vendContract) => { return vendContract.id }),
            vendModels: filters.value.vendModels.map(vm => vm.id),
            vendPrefixes: filters.value.vendPrefixes.map((vendPrefix) => { return vendPrefix.id }),
        },
        responseType: 'blob',
    }).then(response => {
        fileDownload(response.data, 'Vending_Transaction_' + moment().format('YYMMDDhhmmss') +'.xlsx')
    }).catch(error => {
        console.log(error)
    }).finally(() => {
        loading.value = false
    })
}

function onSearchFilterUpdated() {
    router.get('/vends/transactions', {
        ...filters.value,
        categories: filters.value.categories.map((category) => { return category.id }),
        categoryGroups: filters.value.categoryGroups.map((categoryGroup) => { return categoryGroup.id }),
        channel_codes: filters.value.channel_codes,
        errors: filters.value.errors.map((error) => { return error.id }),
        location_type_id: filters.value.location_type_id.id,
        operators: filters.value.operators.filter(operator => operator).map((operator) => { return operator.id }),
        interface_type: filters.value.interface_type.id,
        is_binded_customer: filters.value.is_binded_customer.id,
        is_member: filters.value.is_member.id,
        is_multiple: filters.value.is_multiple.id,
        is_payment_received: filters.value.is_payment_received.id,
        payment_status: filters.value.payment_status ? filters.value.payment_status.id : 'all',
        is_refunded: filters.value.is_refunded.id,
        settle_sync: filters.value.settle_sync.id,
        is_voucher: filters.value.is_voucher ? filters.value.is_voucher.id : '',
        cash_back: filters.value.cash_back ? filters.value.cash_back.id : '',
        paymentMethods: filters.value.paymentMethods.map((paymentMethod) => { return paymentMethod.id }),
        numberPerPage: filters.value.numberPerPage.id,
        tag: filters.value.tag ? filters.value.tag.id : '',
        vendContracts: filters.value.vendContracts.map((vendContract) => { return vendContract.id }),
        vendModels: filters.value.vendModels.map(vm => vm.id),
        vendPrefixes: filters.value.vendPrefixes.map((vendPrefix) => { return vendPrefix.id }),
    }, {
        preserveState: true,
        replace: true,
    })
}

function onTagsChanged(val) {
  const hasAll = val.some(t => (t.id ?? t) === 'all');
  const hasAny = val.some(t => (t.id ?? t) === 'any');

  if (hasAll && val.length > 1) {
    filters.value.tags = [{ id: 'all', name: t('All') }];
  } else if (hasAny && val.length > 1) {
    filters.value.tags = [{ id: 'any', name: t('Any') }];
  }
}


function resetFilters() {
    router.get('/vends/transactions')
}

function onShowAllFiltersClicked() {
    showAllFilters.value = !showAllFilters.value
}

function sortTable(sortKey, inverse = false) {
  filters.value.sortBy = !filters.value.sortBy
  if(inverse && filters.value.sortKey != sortKey) {
      filters.value.sortBy = !filters.value.sortBy
  }
  filters.value.sortKey = sortKey
  onSearchFilterUpdated()
}
</script>
