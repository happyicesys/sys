
<template>
	<Head :title="$t('Operation Dashboard - Live Status')" />

<BreezeAuthenticatedLayout>
	<template #header>
		<h2 class="font-semibold text-xl text-gray-800 leading-tight">
				{{ $t('Operation Dashboard (Live Status)') }}
		</h2>
	</template>

	<div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
	<div class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border my-3 px-3 md:px-3 py-3 ">
			<div class="grid grid-cols-1 md:grid-cols-5 gap-2">
				<SearchInput :placeholderStr="$t('4 to 5 Digits Number')" v-model="filters.codes" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Machine ID') }}
					<span class="text-[9px]">
							{{ $t('("," for multiple)') }}
					</span>
				</SearchInput>
				<SearchInput v-if="showAllFilters" :placeholderStr="$t('Channel ID')" v-model="filters.channel_codes" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Channel ID') }}
					<span class="text-[9px]">
							{{ $t('("," for multiple)') }}
					</span>
				</SearchInput>
				<SearchInput v-if="showAllFilters && permissions.includes('admin-access vend-customers')"  :placeholderStr="$t('Serial Num')" v-model="filters.serialNum" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Serial Num') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Number')" v-model="filters.tempHigherThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					{{ $t('T1 >>') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Number')" v-model="filters.t2HigherThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					{{ $t('T2 >>') }}
				</SearchInput>
				<SearchInput v-if="showAllFilters && permissions.includes('admin-access vend-customers')"  :placeholderStr="$t('Number')" v-model="filters.tempDeltaHigherThan" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('T1-T2 Delta >>') }}
				</SearchInput>
				<div v-if="showAllFilters">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Channel Errors') }}
					</label>
					<MultiSelect
							v-model="filters.errors"
							:options="vendChannelErrorsOptions"
							valueProp="id"
							label="desc"
							mode="tags"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
					>
					</MultiSelect>
				</div>
				<!-- <SearchInput class="md:block" :class="[showAllFilters ? 'block' : 'hidden']" placeholderStr="Cust ID" v-model="filters.customer_code" v-if="permissions.includes('admin-access vend-customers')" @keyup.enter="onSearchFilterUpdated()">
						Cust ID
				</SearchInput> -->
				<SearchInput :placeholderStr="$t('Site name / ID')" v-model="filters.customer" v-if="permissions.includes('admin-access vend-customers')" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Site') }}
				</SearchInput>
				<div v-if="showAllFilters">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Is Online?') }}
					</label>
					<MultiSelect
						v-model="filters.is_online"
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
				<div>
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
						mode="tags"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers') && indexType === 'customers'">
						<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Site Status') }}
						</label>
						<MultiSelect
							v-model="filters.customer_status"
							:options="customerStatusOptions"
							trackBy="id"
							valueProp="id"
							label="value"
							mode="tags"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
						>
						</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Machine Status') }}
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
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Sensor Status') }}
						</label>
						<MultiSelect
							v-model="filters.is_sensor"
							:options="enableOptions"
							trackBy="id"
							valueProp="id"
							label="value"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
						>
						</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Is Door Open') }}
						</label>
						<MultiSelect
							v-model="filters.is_door_open"
							:options="doorOptions"
							trackBy="id"
							valueProp="id"
							label="value"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
						>
						</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Fan RPM') }}
					</label>
					<MultiSelect
						v-model="filters.fan_rpm"
						:options="fanRpmOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="permissions.includes('admin-access vend-customers')">
						<OperatorFilter v-model="filters.operators" />
				</div>
				<div v-if="indexType === 'customers' && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Location Type') }}
						</label>
						<MultiSelect
							v-model="filters.locationType"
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
				<div v-if="indexType === 'customers' && permissions.includes('admin-access vend-customers')">
					<label class="block text-sm font-medium text-gray-700">
						{{ $t('Machine with no Site') }}
					</label>
					<label class="mt-1 flex items-center gap-2 h-[38px] text-sm text-gray-700 cursor-pointer select-none"
						:title="$t('One row per machine, including machines not bound to any site (site columns blank, judged active by the machine\'s own flag). Sites with no machine drop out while this is on. Every other filter still applies.')">
						<input type="checkbox" v-model="filters.include_unbound_vends"
							class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
						<span class="flex flex-col leading-tight">
							<span>{{ $t('Include unbound?') }}</span>
							<span class="text-xs text-gray-500">{{ $t('(show all machines)') }}</span>
						</span>
					</label>
				</div>
				<SearchInput :placeholderStr="$t('How many Day(s)')" v-model="filters.lastVisitedGreaterThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && indexType === 'customers' && permissions.includes('admin-access vend-customers')">
					{{ $t('Last Visited Day >>') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Balance Stock Less Than')" v-model="filters.balanceStockLessThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					{{ $t('Balance Stock(%) <<') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Remaining Channel Less Than')" v-model="filters.remainingSkuLessThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					{{ $t('Remaining Channel(%) <<') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Firmware Ver')" v-model="filters.firmware_ver" v-if="showAllFilters && permissions.includes('admin-access vend-customers')" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Firmware Ver') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('APK Ver')" v-model="filters.apk_ver" v-if="showAllFilters && permissions.includes('admin-access vend-customers')" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('APK Ver') }}
				</SearchInput>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Android Device Type') }}
					</label>
					<MultiSelect
						v-model="filters.deviceType"
						:options="deviceTypeOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Card Terminal') }}
					</label>
					<MultiSelect
						v-model="filters.cashless_mfg"
						:options="cardTerminalOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<!-- Modem / LCD Monitor — the other two Payment Device badges
				     that had no filter. Both read a column on `vends`
				     (modem_type_id / lcd_monitor_id), so neither adds a join to
				     the Operation Dashboard query. "N/A" is the badge's own
				     wording for nothing bound. -->
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Modem') }}
					</label>
					<MultiSelect
						v-model="filters.modem_type_id"
						:options="modemTypeOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('LCD Monitor') }}
					</label>
					<MultiSelect
						v-model="filters.lcd_monitor_id"
						:options="lcdMonitorOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<!-- SimCard Package — the SIM card's data plan (telcos), matched
				     through vends.simcard_id. Multi-select; the "All" chip is the
				     default and means "don't filter". -->
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('SimCard Package') }}
					</label>
					<MultiSelect
						v-model="filters.telcos"
						:options="telcoOptions"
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
				<SearchInput :placeholderStr="$t('Avg Day Sales Less Than')" v-model="filters.vendRecordsThirtyDaysAmountAverageLessThan" v-if="showAllFilters && permissions.includes('admin-access vend-customers')" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Avg/Day Sales (30d) <<') }}
				</SearchInput>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Is MQTT?') }}
					</label>
					<MultiSelect
						v-model="filters.is_mqtt"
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Is MQTT Active?') }}
					</label>
					<MultiSelect
						v-model="filters.is_mqtt_active"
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
				<SearchInput :placeholderStr="$t('Account Manager')" v-model="filters.account_manager_name" v-if="showAllFilters && permissions.includes('admin-access vend-customers') && indexType === 'customers'" @keyup.enter="onSearchFilterUpdated()">
					{{ $t('Account Manager') }}
				</SearchInput>
				<SearchInput :placeholderStr="$t('Number')" v-model="filters.coinLessThan" @keyup.enter="onSearchFilterUpdated()" v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					{{ $t('Coin Amount <<') }}
				</SearchInput>
				<div v-if="showAllFilters && indexType === 'customers' && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Upcoming Job Driver') }}
					</label>
					<MultiSelect
						v-model="filters.next_planned_driver"
						:options="nextDeliveryDriverOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && indexType === 'customers' && permissions.includes('admin-access vend-customers')">
					<DatePicker
						v-model="filters.next_planned_date"
					>
					{{ $t('Upcoming Job Date') }}
					</DatePicker>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Ref Price Type') }}
					</label>
					<MultiSelect
						v-model="filters.selling_price_type"
						:options="sellingPriceTypeOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Refilling Routes') }}
					</label>
					<MultiSelect
						v-model="filters.zones"
						:options="zoneOptions"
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('Preferred Day(s)') }}
					</label>
					<MultiSelect
						v-model="filters.preferredDays"
						:options="dayOptions"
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
						{{ $t('#Refill per Week') }}
					</label>
					<MultiSelect
						v-model="filters.frequency_per_week_status"
						:options="frequencyPerWeekOptions"
						trackBy="id"
						valueProp="id"
						label="value"
						:placeholder="$t('Select')"
						open-direction="bottom"
						class="mt-1"
						mode="tags"
					></MultiSelect>
				</div>
				<!-- Grab Store (Brian, 2026-11-19): pick out the stores whose badge is red — paused, switched off,
				     machine on no Site or moved Site (GrabStoreHealth). Always shown, not behind "more filters". -->
				<div v-if="permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Grab Store') }}
					</label>
					<MultiSelect
							v-model="filters.grab_store_state"
							:options="grabStoreStateOptions"
							trackBy="id"
							valueProp="id"
							label="value"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
					<label for="text" class="block text-sm font-medium text-gray-700">
							{{ $t('Delivery Platform') }}
					</label>
					<MultiSelect
							v-model="filters.delivery_platform_id"
							:options="deliveryPlatformOptions"
							trackBy="id"
							valueProp="id"
							label="value"
							:placeholder="$t('Select')"
							open-direction="bottom"
							class="mt-1"
					>
					</MultiSelect>
				</div>
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
								{{ $t('Setting Chart') }}
						</label>
						<MultiSelect
								v-model="filters.vendConfigs"
								:options="vendConfigOptions"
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
								{{ $t('Product Mapping') }}
						</label>
						<MultiSelect
								v-model="filters.productMappings"
								:options="productMappingOptions"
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
				<!-- Upcoming Mapping — matches the mapping the machine is scheduled to
				     switch to, i.e. the same value the "New" badge / Upcoming Job column
				     shows: the machine's own upcoming first, else its current mapping's
				     preset upcoming. "— None —" lists machines with no upcoming at all. -->
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers')">
						<label for="text" class="block text-sm font-medium text-gray-700">
								{{ $t('Upcoming Mapping') }}
						</label>
						<MultiSelect
								v-model="filters.upcomingProductMappings"
								:options="upcomingProductMappingOptions"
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
				<div v-if="showAllFilters && permissions.includes('admin-access vend-customers') && indexType === 'customers'">
					<label class="block text-sm font-medium text-gray-700">
						{{ $t('Site Grouping') }}
					</label>
					<label class="mt-1 flex items-center gap-2 h-[38px] text-sm text-gray-700 cursor-pointer select-none"
						:title="$t('Show co-located sites as a group: if any member matches the filters, all its group-mates appear too, kept next to each other.')">
						<input type="checkbox" v-model="filters.group_siblings"
							class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
						{{ $t('Grouped? (show siblings together)') }}
					</label>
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
						<Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-gray-300 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-gray-800 shadow-sm hover:bg-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
						@click="onShowAllFiltersClicked()"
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
						<Button type="button" class="rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-400 hover:bg-gray-100"
						@click="onIsShowOperationDivButtonClicked()"
						v-if="permissions.includes('export vend-customers') && permissions.includes('admin-access vend-customers')">
							<div class="flex space-x-1">
									<div>
											<ChevronDoubleDownIcon class="h-4 w-4" aria-hidden="true" v-if="!isShowOperationDiv"/>
											<ChevronDoubleUpIcon class="h-4 w-4" aria-hidden="true" v-if="isShowOperationDiv"/>
									</div>
									<span>
											{{ $t('Operations') }}
									</span>
							</div>
						</Button>
						<!-- "Show Alert/Error" (Brian, 2026-10-19): one click instead of filters — the
						     machines with at least one red badge or Needs attention reason. -->
						<Button
							type="button"
							class="relative inline-flex space-x-1.5 items-center rounded-md px-8 py-3 md:px-5 text-sm font-semibold leading-4 shadow-sm focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2"
							:class="alertsOnly ? 'bg-red-600 text-white hover:bg-red-700' : 'bg-white text-red-700 ring-1 ring-inset ring-red-300 hover:bg-red-50'"
							@click="toggleAlertsOnly"
							v-if="indexType === 'customers'"
						>
							<ExclamationTriangleIcon class="h-4 w-4" aria-hidden="true" />
							<span>{{ alertsOnly ? $t('Showing Alert/Error · Show all') : $t('Show Alert/Error') }}</span>
							<!-- The count, like an unread badge (Brian, 2026-10-19). -->
							<span
								v-if="alertCount !== null"
								class="absolute -top-2 -right-2 inline-flex h-5 min-w-[1.25rem] items-center justify-center rounded-full px-1.5 text-[11px] font-bold leading-none tabular-nums shadow ring-2 ring-white"
								:class="alertCount === 0 ? 'bg-gray-400 text-white' : 'bg-red-600 text-white'"
								:aria-label="$t(':count machines with an alert or error', { count: alertCount })"
							>{{ alertCount > 999 ? '999+' : alertCount }}</span>
						</Button>
						<Button
							class="inline-flex space-x-1 items-center rounded-md border border-sky bg-sky-300 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-gray-800 shadow-sm hover:bg-sky-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
							@click.prevent="onMapAllMarkerClicked"
							v-if="vends.data && vends.data.some(vend => vend.deliveryAddress && vend.deliveryAddress.latitude && vend.deliveryAddress.longitude)"
						>
							<MapPinIcon class="h-4 w-4" aria-hidden="true" />
							<span>{{ $t('Show Map Markers') }}</span>
						</Button>
					</div>
				</div>
				<div class="flex flex-col space-y-1">
					<span class="text-sm text-gray-700 leading-5">
						<p>{{ $t('Last loaded: :time', { time: now }) }}</p>
					</span>
					<p class="text-sm text-gray-700 leading-5 flex space-x-1">
						<span>{{ $t('Showing') }}</span>
						<span class="font-medium">{{ vends.meta.from ?? 0 }}</span>
						<span>{{ $t('to') }}</span>
						<span class="font-medium">{{ vends.meta.to ?? 0 }}</span>
						<span>{{ $t('of') }}</span>
						<span class="font-medium">{{ vends.meta.total }}</span>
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
			<div v-if="isShowOperationDiv">
				<!-- <hr class="mt-2"> -->
				<div class="flex flex-col space-y-3 md:flex-row md:space-y-0 space-x-1 mt-5">
					<Button type="button" class="rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-400 hover:bg-gray-100"
					@click="onExportChannelExcelClicked()"
					v-if="permissions.includes('export vend-customers')">
						<div class="flex space-x-1">
							<div>
									<ArrowDownTrayIcon v-if="!loading" class="h-4 w-4" aria-hidden="true"/>
									<svg v-if="loading" aria-hidden="true" class="mr-2 w-4 h-4 text-gray-200 animate-spin dark:text-gray-400 fill-red-600" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
											<path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="currentColor"/>
											<path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentFill"/>
									</svg>
							</div>
							<span>
									{{ $t('Export Channels Excel') }}
							</span>
						</div>
					</Button>
					<Button class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-white shadow-sm hover:bg-green-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
					:class="{ 'opacity-50 cursor-not-allowed': selectedVends.length === 0 }"
					@click="onGeneratePickListClicked()"
					:disabled="selectedVends.length === 0"
					>
						<ClipboardDocumentCheckIcon class="h-4 w-4" aria-hidden="true"/>
						<span class="flex flex-col space-y-1">
							<span>
									{{ $t('Generate Pick List') }}
							</span>
							<span class="text-xs leading-3">
								{{ $t('(Checkbox)') }}
							</span>
						</span>
					</Button>
					<a :href="'/products/availability'" target="_blank" class="inline-flex space-x-1 items-center rounded-md border border-sky bg-sky-500 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-white shadow-sm hover:bg-sky-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
					>
					<!-- @click="onProductAvailableModalClicked()" -->
						<PlayCircleIcon class="h-4 w-4" aria-hidden="true"/>
						<span class="flex flex-col space-y-1">
							<span>
									{{ $t('Set Product Availability') }}
							</span>
						</span>
					</a>

					<!-- if there is any checkbox selected (vend.is_selected) -->
					<Button class="inline-flex space-x-1 items-center rounded-md border border-sky bg-sky-500 px-8 py-3 md:px-5 text-sm font-medium leading-4 text-black shadow-sm hover:bg-sky-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
					:class="{ 'opacity-50 cursor-not-allowed': selectedVends.length === 0 }"
					@click="onAssignJobClicked()"
					:disabled="selectedVends.length === 0"
					>
						<ClipboardDocumentCheckIcon class="h-4 w-4" aria-hidden="true"/>
						<span class="flex flex-col space-y-1">
							<span>
									{{ $t('Assign Job(s)') }}
							</span>
							<span class="text-xs leading-3">
									{{ $t('(Checkbox)') }}
							</span>
						</span>
					</Button>
				</div>
			</div>
			<!-- Two groups: stacked on mobile/tablet, side-by-side on desktop
			     (lg+) split 50/50 — widened from the original 3:2 so the five
			     Refillable counts in Current fit on one line. -->
			<!-- Cards render pre-Search too (backend initialStats over ALL
			     filtered rows); the table below still loads only on Search. -->
			<!-- Fine print — init view only: tells the user the card totals span
			     the FULL filtered fleet, not the 50-per-page table scope they'll
			     get after clicking Search. -->
			<div v-if="!hasSearched && initialStats" class="mt-4 text-xs italic text-gray-500">
				{{ $t('Based on all :count units matching the current filters', { count: (initialStats.vmCount ?? 0).toLocaleString() }) }}
			</div>
			<div v-if="hasSearched || initialStats" :class="(!hasSearched && initialStats) ? 'mt-2' : 'mt-4'" class="grid grid-cols-1 gap-3 lg:grid-cols-2 items-start">
				<!-- ============ Group 1: Last 30 days (Total / Avg per VM) ============
				     Framed panel; each stat is a cell in a 5-up grid. The gap-px on a
				     gray backing renders hairline separators between the white cells.
				     Each cell: big Total + small darker (Avg/VM) in parens. -->
				<section class="overflow-hidden rounded-xl bg-sky-50 ring-1 ring-gray-300 shadow-sm">
					<header class="flex items-baseline gap-2 border-b border-gray-300 bg-sky-100 px-4 py-2.5">
						<h3 class="text-sm font-semibold text-gray-800">{{ $t('Last 30 days') }}</h3>
						<span class="text-xs font-medium text-sky-700">{{ $t('Total (Avg / VM)') }}</span>
					</header>
					<dl class="grid grid-cols-2 gap-px bg-gray-300 sm:grid-cols-3 lg:grid-cols-3 [&>div]:bg-sky-50">
						<!-- 1. Stock-in Value $ -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('Stock-in Value $') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums text-gray-900">
								{{cardTotals['thirthyDaysStockIn'].toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ (cardTotals['thirthyDaysStockIn'] / vmCount).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }})</span>
							</dd>
						</div>
						<!-- 2. Sales $ -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('Sales $') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums text-gray-900">
								{{cardTotals['thirtyDays'].toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ (cardTotals['thirtyDays'] / vmCount).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }})</span>
							</dd>
						</div>
						<!-- 3. VendEarning $ = Gross − Location Fees (mirrors Site Summary "Total Vend Earnings"). -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('VendEarning $') }}</dt>
							<dd
								class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums"
								:class="(cardTotals['thirtyDaysVendingEarning'] || 0) >= 0 ? 'text-gray-900' : 'text-red-700'"
							>
								{{(cardTotals['thirtyDaysVendingEarning'] || 0).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ ((cardTotals['thirtyDaysVendingEarning'] || 0) / vmCount).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }})</span>
							</dd>
						</div>
						<!-- 4. LocEarning $ = Location Fees (mirrors Site Summary "Total Location Fees"). Emerald when negative = subsidy. -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('Loc Fees') }}</dt>
							<dd
								class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums"
								:class="(cardTotals['thirtyDaysLocationFees'] || 0) < 0 ? 'text-emerald-700' : 'text-gray-900'"
							>
								{{(cardTotals['thirtyDaysLocationFees'] || 0).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ ((cardTotals['thirtyDaysLocationFees'] || 0) / vmCount).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }})</span>
							</dd>
						</div>
						<!-- 5. # of Job done = completed ops_job_items L30d. Integer total; Avg/VM to 1 dp. -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('# of Job done') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums text-gray-900">
								{{(cardTotals['thirtyDaysJobsDone'] || 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ ((cardTotals['thirtyDaysJobsDone'] || 0) / vmCount).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 1}) }})</span>
							</dd>
						</div>
						<!-- 6. % of VM, Sales L30D > LMonth — share of machines whose rolling
							30-day sales beat the last full calendar month. Client-side
							(currentStats), shown as % with (count/total). -->
						<div class="px-4 py-3">
							<dt class="text-xs font-medium leading-tight text-gray-500">{{ $t('% of VM, Sales L30D > LMth') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tracking-tight tabular-nums text-gray-900">
								{{ currentStats.salesUpPct.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) }}%
								<span class="text-sm font-semibold tabular-nums text-gray-600">({{ currentStats.salesUpCount }}/{{ currentStats.salesUpTotal }})</span>
							</dd>
						</div>
					</dl>
				</section>

				<!-- ============ Group 2: Current (Avg) ============
				     Same framed-panel + 5-up grid styling as Last 30 days, but the
				     figures are current-snapshot rates averaged over the filtered
				     machines (currentStats computed). -->
				<section class="overflow-hidden rounded-xl bg-indigo-50 ring-1 ring-gray-300 shadow-sm">
					<header class="flex items-baseline gap-2 border-b border-gray-300 bg-indigo-100 px-4 py-2.5">
						<h3 class="text-sm font-semibold text-gray-800">{{ $t('Current') }}</h3>
						<span class="text-xs font-medium text-indigo-700">{{ $t('Avg') }}</span>
					</header>
					<dl class="grid grid-cols-2 gap-px bg-gray-300 sm:grid-cols-3 lg:grid-cols-3 [&>div]:bg-indigo-50">
						<!-- Stock Qty Bal — avg balance_percent over rows with stock data -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('Stock Qty Bal') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tabular-nums text-gray-800">{{ currentStats.stockQtyBal.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1}) }}%</dd>
						</div>
						<!-- Stock SKU Bal — avg (100 − out_of_stock_sku_percent) -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('Stock SKU Bal') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tabular-nums text-gray-800">{{ currentStats.stockSkuBal.toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1}) }}%</dd>
						</div>
						<!-- % of VM, Avg Daily Sales L30D >= Avg/Day — % of machines whose
							L30D avg daily sales are at/above the fleet-wide overall avg/day
							(currentStats baseline). Label may wrap to 2 lines. -->
						<div class="px-4 py-3">
							<dt class="text-xs font-medium leading-tight text-gray-500">{{ $t('% of VM, Avg Daily Sales L30D >= Avg/Day') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tabular-nums text-green-700">{{ currentStats.greenPct.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) }}% <span class="text-xs font-normal text-gray-400">({{ currentStats.greenCount }}/{{ currentStats.greenTotal }})</span></dd>
						</div>
						<!-- # of VM (# of Job Next Day), Refillable > $120/$150/$200/$250 —
							per threshold: count of ALL filtered machines whose Refillable
							Value exceeds it, with the subset of those that have an ops job
							scheduled TOMORROW in parentheses. -->
						<div class="px-3 py-3">
							<dt class="text-xs font-medium leading-tight text-gray-500">{{ $t('>Refillable $: # of VM') }} <span class="text-blue-600 text-[0.625rem]">{{ $t('(# of Job Next Day)') }}</span></dt>
							<dd class="mt-1 grid grid-cols-2 gap-x-4 gap-y-1 text-sm leading-5 font-semibold tracking-tight tabular-nums text-gray-800">
								<span class="whitespace-nowrap">&gt;$120: {{ currentStats.refillableOver120 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver120 }})</span></span><span class="whitespace-nowrap">&gt;$150: {{ currentStats.refillableOver150 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver150 }})</span></span><span class="whitespace-nowrap">&gt;$200: {{ currentStats.refillableOver200 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver200 }})</span></span><span class="whitespace-nowrap">&gt;$250: {{ currentStats.refillableOver250 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver250 }})</span></span>
							</dd>
						</div>
						<!-- # of VM (# of Job Next Day), Refillable > $300/$350/$400/$450 —
							same concept as the $120–$250 tile, higher thresholds: total
							count over each threshold with the next-day-job subset in
							parentheses. -->
						<div class="px-3 py-3">
							<dt class="text-xs font-medium leading-tight text-gray-500">{{ $t('>Refillable $: # of VM') }} <span class="text-blue-600 text-[0.625rem]">{{ $t('(# of Job Next Day)') }}</span></dt>
							<dd class="mt-1 grid grid-cols-2 gap-x-4 gap-y-1 text-sm leading-5 font-semibold tracking-tight tabular-nums text-gray-800">
								<span class="whitespace-nowrap">&gt;$300: {{ currentStats.refillableOver300 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver300 }})</span></span><span class="whitespace-nowrap">&gt;$350: {{ currentStats.refillableOver350 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver350 }})</span></span><span class="whitespace-nowrap">&gt;$400: {{ currentStats.refillableOver400 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver400 }})</span></span><span class="whitespace-nowrap">&gt;$450: {{ currentStats.refillableOver450 }}<span class="text-blue-600 text-xs">({{ currentStats.nextDayRefillableOver450 }})</span></span>
							</dd>
						</div>
						<!-- # of Job, next day — machines with a scheduled ops job dated tomorrow -->
						<div class="px-4 py-3">
							<dt class="truncate text-xs font-medium text-gray-500">{{ $t('# of Job, next day') }}</dt>
							<dd class="mt-1 text-[1.375rem] leading-7 font-semibold tabular-nums text-blue-600">{{ currentStats.nextDayJobCount }} <span class="text-xs font-normal text-gray-600">/ {{ currentStats.total }}</span></dd>
						</div>
					</dl>
				</section>
			</div>
			<!-- Pre-Search only: machines that need someone now (Brian, 2026-10-17). -->
			<CriticalAttentionPanel
				v-if="!hasSearched"
				class="mt-3"
				:params="attentionParams"
				@loaded="onAttentionLoaded"
				@show="showAttentionMachines"
			/>
	</div>

	<div class="mt-6 flex flex-col" v-if="hasSearched || attention.rows">
	<!-- Before Search: the full rows of the machines that need attention (Brian, 2026-10-18), most
	     urgent first. The section above narrows them; Search replaces them as usual. -->
	<div v-if="!hasSearched && attention.rows" ref="attentionTableTop" class="mb-2 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-900">
		<span class="font-semibold">{{ $t('Needs attention') }}</span>
		<span v-if="attention.title">{{ attention.title }} · {{ $tc(':count machine|:count machines', vends.data.length) }}</span>
		<span v-else-if="attention.rows.length < attention.total">{{ $t('The :count most urgent of :total machines · open a category above for the rest', { count: attention.rows.length, total: attention.total }) }}</span>
		<span v-else>{{ $t('All :total machines, most urgent first', { total: attention.total }) }}</span>
		<button v-if="attention.title" type="button" class="font-medium text-indigo-600 hover:underline" @click="showAllAttentionRows">{{ $t('Show all loaded') }}</button>
		<span v-if="attention.loading" class="text-xs text-rose-700">{{ $t('Loading…') }}</span>
	</div>
	<div v-else-if="!hasSearched && attention.loading" class="mb-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-900">{{ $t('Loading the machines that need attention…') }}</div>
	<!-- "Show Alert/Error": how many machines, and a count per reason; a reason narrows the list. -->
	<div v-if="hasSearched && machineAlerts" class="mb-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-900">
		<div class="flex flex-wrap items-baseline gap-x-2">
			<span class="font-semibold">{{ $t('Alert/Error') }}</span>
			<span>{{ $t(':count of :total machines have at least one', { count: machineAlerts.total, total: machineAlerts.machine_count }) }}</span>
			<button type="button" class="ml-auto text-xs font-medium text-indigo-600 hover:underline" @click="toggleAlertsOnly">{{ $t('Show all machines') }}</button>
		</div>
		<div class="mt-1.5 flex flex-wrap gap-1.5">
			<button
				type="button"
				class="rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
				:class="!machineAlerts.reason ? 'bg-red-600 text-white ring-red-600' : 'bg-white text-red-800 ring-red-200 hover:bg-red-100'"
				@click="filterAlertReason('')"
			>{{ $t('All :count', { count: machineAlerts.total }) }}</button>
			<button
				v-for="reason in machineAlerts.reasons"
				:key="reason.key"
				type="button"
				class="rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
				:class="machineAlerts.reason === reason.key
					? 'bg-red-600 text-white ring-red-600'
					: (reason.severity === 'critical' ? 'bg-white text-red-800 ring-red-200 hover:bg-red-100' : 'bg-white text-amber-800 ring-amber-200 hover:bg-amber-50')"
				@click="filterAlertReason(reason.key)"
			>{{ reason.short }} {{ reason.count }}</button>
		</div>
	</div>
	<!-- Deferred-load notice: heavy $/stock/job columns stream in via a 2nd
	     request after the table paints; this tells the user those cells (and
	     the matching cards) are still populating so brief 0s aren't mistaken
	     for real values. -->
	<div v-if="aggregatesLoading" class="mb-2 flex items-center gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-800">
		<svg class="h-4 w-4 animate-spin text-sky-500" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
			<circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
			<path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
		</svg>
		<span>{{ $t('Loading financial & stock columns…') }}</span>
	</div>
	<div class="relative mt-9 -mb-2 -mx-3 sm:-mx-6 lg:-mx-8">
	<!-- A tab on the box's top edge: stays in view however far the table is scrolled sideways, and covers no label or row.
	     The box stops 3rem short of the screen so the tab is still on screen at the page's last scroll position. -->
	<button
		v-if="vends.data.length"
		type="button"
		class="absolute bottom-full right-2 md:right-5 z-40 inline-flex items-center gap-1.5 rounded-t-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-md transition hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300"
		@click="isTableHeaderHidden = !isTableHeaderHidden"
	>
		<ChevronDoubleDownIcon v-if="isTableHeaderHidden" class="h-4 w-4" aria-hidden="true" />
		<ChevronDoubleUpIcon v-else class="h-4 w-4" aria-hidden="true" />
		{{ isTableHeaderHidden ? $t('Show header') : $t('Hide header') }}
	</button>
	<div class="cv-scroll overflow-scroll max-h-[max(40rem,calc(100vh-3rem))] shadow-sm ring-1 ring-black ring-opacity-5">
		<table class="min-w-full border-separate" style="border-spacing: 0">
			<thead class="ops-head bg-gray-100">
				<!-- collapse, not display:none: the columns keep the widths the header gives them. -->
				<tr class="divide-x divide-gray-200" :class="{ collapse: isTableHeaderHidden && vends.data.length }">
					<TableHead v-if="isShowOperationDiv">
						<input
								id="isSelectedAll"
								type="checkbox"
								v-model="isSelectedAll"
								@change="toggleSelectAll"
								class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600"
						>
					</TableHead>
					<TableHead>
						#
					</TableHead>
					<TableHeadSort modelName="vends.code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vends.code')" v-if="indexType !== 'customers'">
						{{ $t('Machine ID') }}
					</TableHeadSort>
					<TableHead>
						<div class="flex flex-col space-y-2 max-w-[150px] mx-auto">
							<SingleSortItem modelName="vends.code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vends.code')">
								{{ $t('Machine ID') }}
							</SingleSortItem>
							<SingleSortItem modelName="vend_configs.name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vend_configs.name', false)">
								{{ $t('Setting Chart') }}
							</SingleSortItem>
							<SingleSortItem modelName="vend_prefixes.name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vend_prefixes.name', false)">
								{{ $t('Machine Prefix') }}
							</SingleSortItem>
							<SingleSortItem modelName="product_mappings.name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('product_mappings.name', false)">
								{{ $t('Product Mapping') }}
							</SingleSortItem>
							<SingleSortItem modelName="customers.virtual_customer_code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('customers.virtual_customer_code')">
								{{ $t('Site') }}
							</SingleSortItem>
							<SingleSortItem modelName="postcode" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('postcode')">
								{{ $t('Postcode') }}
							</SingleSortItem>
							<SingleSortItem modelName="customers.selling_price_type" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('customers.selling_price_type', false)">
								{{ $t('Ref Price') }}
							</SingleSortItem>
							<span class="text-gray-700">
								{{ $t('Campaign') }}
							</span>
							<span class="text-gray-700">
								{{ $t('Happy Hour') }}
							</span>
						</div>
					</TableHead>
					<TableHead>
						<div class="flex flex-col space-y-2">
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="temp" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('temp', true)">
									{{ $t('T1: Machine') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Temp Probe Located at the Top of the Freezer <br> Red: > -12c <br> Blue: -12c to -18c <br> Green: < -18c'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="parameter_json->t2" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('parameter_json->t2', true)">
								{{ $t('T2: Evaporator') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Temp Probe Located at the Top of the Evaporator <br> Red: > -12c <br> Blue: -12c to -18c <br> Green: < -18c'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="temp_updated_at" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('temp_updated_at', true)">
									{{ $t('Updated') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Last Updated Timestamp <br> (every 3 mins)'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="t1_lowest_48h" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('t1_lowest_48h', true)">
									{{ $t('T1 lowest L48hr') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Lowest T1 Temp Last 48h <br> Red: > -18c <br> Blue: -21c to -18c <br> Green: < -21c'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="temp_diff" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('temp_diff', true)">
									&Delta;T1-T2
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Delta of T1 and T2 <br> Under normal condition, 1.5C to 3.5C'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="parameter_json->fan" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('parameter_json->fan', false)">
									{{ $t('Fan RPM') }}
								</SingleSortItem>
							</div>
							<!-- SIM Card block — telco (or Wi-Fi/LAN) the machine reports,
							     plus its signal strength pill. Data renders at the bottom
							     of the cell below. -->
							<hr class="border-t border-gray-300 my-1 w-full" />
							<div class="flex justify-center items-center">
								<span class="text-[11px] font-semibold text-gray-900">{{ $t('SIM Card') }}</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Internet link the machine itself reports (VENDER packet, big board v302+ / smart freezer): the SIM card\'s telco (or Wi-Fi / LAN) and its signal strength.<br>Signal: 1-2 red, 3 yellow, 4-5 green.'), html: true }"></ExclamationCircleIcon>
							</div>
						</div>
					</TableHead>
					<TableHead>
						<div class="flex flex-col space-y-2">
							<div class="flex justify-center items-center">
								<span class="flex flex-col space-y-1">
									<span>
										{{ $t('Inventory Status') }}
									</span>
									<span class="block max-w-[190px]">
										{{ $t('#Channel, Required, Balance/Capacity (LastStockIn)') }}
									</span>
								</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('#Channel <br> Black = P1 same as RP, correct <br> Red = P1 not same with RP <br><br> Balance/Capacity <br> Green = Balance > 2 <br> Blue = Balance 1 & 2 <br> Red = Balance = 0'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex flex-wrap justify-center items-center gap-x-2 gap-y-0.5">
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="total_stock_cost" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('total_stock_cost')">
									{{ $t('Stock Cost') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Exclusive GST or VAT'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="total_stock_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('total_stock_amount')">
									{{ $t('Stock Value') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Inclusive GST or VAT'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="total_full_load_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('total_full_load_amount')">
									{{ $t('Full Load Value') }}
								</SingleSortItem>
							</div>
							</div>
							<div class="flex flex-wrap justify-center items-center gap-1 w-full">
								<span class="w-full">
									{{ $t('Refill Planning') }}
								</span>
								<div class="bg-gray-300 px-1 py-0.5 rounded text-[10px] text-gray-800 w-fit">
									{{ $t('Grey: Capped Qty (Next Day)') }}
								</div>
								<div class="bg-red-200 px-1 py-0.5 rounded text-[10px] text-gray-800 w-fit flex items-center space-x-1">
									<span>{{ $t('Red: Not Available') }}</span>
								</div>
							</div>
						</div>
					</TableHead>
					<TableHead>
						<div class="flex flex-col space-y-0.5">
							<span>
								{{ $t('Error') }}
							</span>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="vend_channel_error_logs_json" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vend_channel_error_logs_json')">
									{{ $t('Uncleared Error(s)') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Error(s) occurred before and need to be cleared in VMC'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="totals_json->one_day_error_rate" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->one_day_error_rate', false)">
									{{ $t('1d Rate') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Today error rates <br> Green: < 2% <br> Red: >= 2%'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="totals_json->two_days_error_rate" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->two_days_error_rate', false)">
									{{ $t('2d Rate') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Last 2 days error rates <br> Green: < 2% <br> Red: >= 2%'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="totals_json->seven_days_error_rate" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->seven_days_error_rate', false)">
									{{ $t('7d Rate') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Last 7 days error rates <br> Green: < 2% <br> Red: >= 2%'), html: true }"></ExclamationCircleIcon>
							</div>
							<!-- "# of Refund" 1d/2d/3d block (Daniel, 2026-08-24) — RF tickets
							     submitted for this machine per day (any status), counted from
							     refund_tickets by vend_id. Per-day sort handles hit the
							     refund_{1,2,3}d_count aliases exposed conditionally by
							     VendController::indexCustomer. Data renders at the bottom of
							     the cell below. (SIM Card moved to the bottom of the Temperature
							     column, PWRON to the Machine Status column.) -->
							<hr class="border-t border-gray-300 my-1 w-full" />
							<div class="flex justify-center items-center">
								<span class="text-[11px] font-semibold text-gray-900">{{ $t('# of Refund') }}</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Refund requests (RF tickets) submitted for this machine per day, whatever their status. 1d = today, 2d = yesterday, 3d = day before (baseline).<br>1d color vs 2d, 2d color vs 3d — red if higher, green if lower, black if equal.'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center space-x-1">
								<SingleSortItem modelName="refund_1d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('refund_1d_count', false)">
									1d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="refund_2d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('refund_2d_count', false)">
									2d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="refund_3d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('refund_3d_count', false)">
									3d
								</SingleSortItem>
							</div>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<span>
								{{ $t('Stock') }}
							</span>
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="balance_percent" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('balance_percent', true)">
									{{ $t('Balance Qty') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Balance Qty % <br> Red: < 30% <br> Blue: >= 30% and < 50% <br> Green: >= 50%'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center border-b border-gray-300 pb-1 w-full">
								<SingleSortItem modelName="out_of_stock_sku_percent" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('out_of_stock_sku_percent', false)">
									{{ $t('Remaining Channel#') }}
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Sellable Channels / Total Channels <br> A channel is excluded when it is empty (qty 0) <b>or</b> has an uncleared error, so a machine with no empty channel can still be below full count. <br> Hover the number for the per-channel breakdown. <br><br> Channel Availability % <br> Red: < 50% <br> Blue: >= 50% and < 75% <br> Green: >= 75%'), html: true }"></ExclamationCircleIcon>
							</div>
							<span>
									{{ $t('Refill Planning') }}
							</span>
							<SingleSortItem modelName="actual_stock_in_value" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('actual_stock_in_value')">
								{{ $t('Refillable Value') }}
							</SingleSortItem>
							<SingleSortItem modelName="actual_stock_in_qty" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('actual_stock_in_qty')">
								{{ $t('Refillable Qty') }}
							</SingleSortItem>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						{{ $t('Sales(qty)') }}
						<div class="grid grid-cols-[auto_auto] justify-center gap-x-2 gap-y-0.5 whitespace-nowrap">
						<SingleSortItem modelName="totals_json->today_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->today_amount', false)">
							{{ $t('Today') }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->yesterday_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->yesterday_amount', false)">
							{{ $t("Y'day") }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->seven_days_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->seven_days_amount', false)">
							{{ $t('Last7d') }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->thirty_days_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->thirty_days_amount', false)">
							{{ $t('Last30d') }}
						</SingleSortItem>
						</div>
						<!-- Mthly Sales $ — calendar-month split sitting under the rolling
							Today/Yday/Last7d/Last30d block. Four sub-rows (Current Mth /
							Last Mth / Last 2Mth / Last 3Mth) sourced from vend_records
							(cheaper than re-aggregating vend_transactions) and synced via
							SyncVendTransactionTotalsJson. Up/down arrow chips on the data
							side compare each row to the previous month. -->
						<hr class="border-t border-gray-300 my-2" />
						<span class="text-[11px] font-semibold text-gray-900">{{ $t('Mthly Sales $') }}</span>
						<SingleSortItem modelName="totals_json->current_mth_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->current_mth_amount', false)">
							{{ $t('Current Mth') }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->last_mth_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->last_mth_amount', false)">
							{{ $t('Last Mth') }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->last_2_mth_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->last_2_mth_amount', false)">
							{{ $t('Last 2Mth') }}
						</SingleSortItem>
						<SingleSortItem modelName="totals_json->last_3_mth_amount" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->last_3_mth_amount', false)">
							{{ $t('Last 3Mth') }}
						</SingleSortItem>
						<!-- Avg Mthly Sales $ — true average monthly sales over the
							machine's operating lifetime: lifetime sales
							(totals_json.vend_records_amount_latest) ÷ months operating,
							counted from begin_date but floored at 2023-01-01. Computed
							client-side (avgMthlySales helper); it is a derived figure, not a
							stored totals_json field, so the label carries no dedicated sort
							key. Matching <hr>/figure sits in the TableData below. -->
						<hr class="border-t border-gray-300 my-2" />
						<span class="text-[11px] font-semibold text-gray-900">{{ $t('Avg Mthly Sales $') }}</span>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2 max-w-28 mx-auto">
							<span>
								{{ $t('Last Job') }}
							</span>
							<span>
								{{ $t('Stock In Value:currency', { currency: operatorCountry.currency_symbol }) }}
							</span>
							<span>
								{{ $t('Qty') }}
							</span>
							<span>
								{{ $t('Transaction:currency (Qty)', { currency: operatorCountry.currency_symbol }) }}
							</span>
							<div class="border-t border-gray-300 my-1 pt-1">
								<span>
									{{ $t('Last 2 Job') }}
								</span>
							</div>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')" inputClass="!px-1">
						<div class="flex flex-col space-y-2 max-w-[84px] mx-auto">
							<span>
								{{ $t('Upcoming Job') }}
							</span>
							<span>
								{{ $t('Picked Value:currency', { currency: operatorCountry.currency_symbol }) }}
							</span>
							<span>
								{{ $t('Qty') }}
							</span>
							<!-- # of Job Done L30d — count of completed ops_job_items
								for this customer in the trailing 30 days. Sortable
								via the last_thirty_days_jobs_done_count key (shares the
								last_thirty_days_stock_in subquery in the backend). Only
								rendered on the customers index, where the value is
								computed; the matching <hr>/value sits at the bottom of
								this column's TableData. -->
							<div v-if="indexType === 'customers'" class="border-t border-gray-300 pt-1 flex flex-col space-y-1">
								<SingleSortItem modelName="last_thirty_days_jobs_done_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('last_thirty_days_jobs_done_count', true)">
									{{ $t('# of Job Done L30d') }}
								</SingleSortItem>
								<!-- Avg $ per Job = L30d stock-in value ÷ # of Job Done L30d.
									Display-only (derived in the cell from two already-exposed
									fields); the matching value sits directly below the count
									at the bottom of this column's TableData. -->
								<span>
									{{ $t('Avg :currency per Job', { currency: operatorCountry.currency_symbol }) }}
								</span>
							</div>
						</div>
					</TableHead>
					<TableHead v-if="indexType === 'customers' && !roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<SingleSortItem modelName="zone_name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('zone_name')">
								{{ $t('Refilling Routes') }}
							</SingleSortItem>
							<div>
								{{ $t('Preferred Day(s)') }}
							</div>
							<SingleSortItem modelName="frequency_per_week_status" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('frequency_per_week_status')">
								{{ $t('#Refill per Week') }}
							</SingleSortItem>
							<div>
								{{ $t('Ops Note') }}
							</div>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<SingleSortItem modelName="totals_json->vend_records_amount_latest" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->vend_records_amount_latest', true)">
								{{ $t('Lifetime Sales') }}
							</SingleSortItem>
							<SingleSortItem class="whitespace-nowrap" modelName="accumulate_vending_earning_cents" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('accumulate_vending_earning_cents', true)">
								{{ $t('Accum VendEarning') }}
							</SingleSortItem>
							<!-- Section divider — visually groups the sales metrics
								above (Lifetime / Accumulated) from the contract /
								date cluster that starts at Begin Dt. The matching
								<hr> sits at the same position in the TableData. -->
							<hr class="border-t border-gray-300 my-2" />
							<SingleSortItem modelName="begin_date" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('begin_date', false)">
								{{ $t('Begin Dt') }}
							</SingleSortItem>
							<!-- Contract End Date — moved out of the Contract Type
								column so it sits beside Begin Dt, which makes the
								start/end dates easier to read together at a glance.
								The auto-renewal icon travels with it (see the
								matching span in the TableData below). -->
							<SingleSortItem modelName="customers.contract_until" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('customers.contract_until', false)">
								{{ $t('Contract End Date') }}
							</SingleSortItem>
							<!-- Notice Period — string column (e.g. "1 mth"). Pairs
								with Contract End Date so the contract summary reads
								end-date + notice together. Same column as Site
								Summary's Contract terms cluster. -->
							<SingleSortItem modelName="customers.contract_notice_period" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('customers.contract_notice_period', false)">
								{{ $t('Notice Period') }}
							</SingleSortItem>
							<!-- Section divider — closes off the contract/date
								cluster (Begin Dt → Contract End Date → Notice
								Period) before the daily-sales pair (Avg Sales/Day
								→ AvgDailySales). Matching <hr> in the TableData. -->
							<hr class="border-t border-gray-300 my-2" />
							<SingleSortItem modelName="totals_json->vend_records_amount_average_day" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->vend_records_amount_average_day', true)">
								{{ $t('Avg Sales/ Day') }}
							</SingleSortItem>
							<SingleSortItem class="whitespace-nowrap" modelName="virtual_vend_records_thirty_days_amount_average" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('virtual_vend_records_thirty_days_amount_average', true)">
								{{ $t('AvgDailySales L30d') }}
							</SingleSortItem>
							<!-- Section divider — separates the daily-sales pair
								from the VM Binding History block below. Matching
								<hr> in the TableData. Gated on indexType so the
								line only appears when the block is shown. -->
							<hr v-if="indexType === 'customers'" class="border-t border-gray-300 my-2" />
							<!-- VM Binding History — the machine on this site now
								and the one it replaced, from customer_vend_bindings
								(same log as the Site Edit page's "Machine Binding
								History" panel). Lets ops spot a model swap without
								opening the site. Values render at the matching
								position in this column's TableData. -->
							<span v-if="indexType === 'customers'" class="whitespace-nowrap">
								{{ $t('VM Binding History') }}
							</span>
							<!-- Section divider — closes the VM Binding History
								block before the Site Tag chips. Matching <hr>
								in the TableData. -->
							<hr v-if="indexType === 'customers'" class="border-t border-gray-300 my-2" />
							<!-- Site Tag — chips render at the bottom of this
								column's TableData, mirroring the Site Summary
								"Site Tag" row. Header label only shows on the
								customers-index path because tag_bindings is empty
								on the regular /vends rows. -->
							<span v-if="indexType === 'customers'">
								{{ $t('Site Tag') }}
							</span>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<SingleSortItem class="whitespace-nowrap" modelName="customers.contract_commission_type" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('customers.contract_commission_type', false)">
								{{ $t('Contract Type') }}
							</SingleSortItem>
							<!-- External Subsidize + Net Loc Fee replace the old
								"Location Fees" line (Net Loc Fee already nets out
								to Location Fees when no subsidy applies). Both
								sortable server-side via SQL aliases. -->
							<SingleSortItem modelName="external_subsidize" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('external_subsidize', true)">
								{{ $t('Ext Subsidize') }}
							</SingleSortItem>
							<SingleSortItem modelName="net_loc_fee" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('net_loc_fee', true)">
								{{ $t('Loc Fees') }}
							</SingleSortItem>
							<!-- Section divider — splits the contract terms
								(Contract Type / Net Loc Fee) from the L30d
								earnings cluster (GrossEarning / VendEarning).
								Matching <hr> in the TableData. -->
							<hr class="border-t border-gray-300 my-2" />
							<SingleSortItem class="whitespace-nowrap" modelName="totals_json->thirty_days_gross_profit" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('totals_json->thirty_days_gross_profit', true)">
								{{ $t('L30d GrossEarning') }}
							</SingleSortItem>
							<SingleSortItem class="whitespace-nowrap" modelName="thirty_days_vending_earning_cents" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('thirty_days_vending_earning_cents', true)">
								{{ $t('L30d VendEarning') }}
							</SingleSortItem>
							<!-- Section divider — splits the L30d earnings pair
								from the Loc Grading + Site Note cluster
								below. Matching <hr> in the TableData. -->
							<hr class="border-t border-gray-300 my-2" />
							<div class="flex justify-center items-center">
								<span>
									{{ $t('Loc Grading') }}
								</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: '<div class=&quot;text-left&quot;><b>' + $t('Machine placement & removal') + '</b><br>' + $t('A = Smooth surface, 1 person can perform') + '<br>' + $t('B = Smooth surface, need 2 persons to perform') + '<br>' + $t('C = Not smooth surface, need min 2 persons to perform') + '<br><br><b>' + $t('Easy access & refill') + '</b><br>' + $t('A = Low/Free parking and easy access') + '<br>' + $t('B = Low/Free parking, but need to pre-apply entry') + '<br>' + $t('C = No proper parking space; need guide to go in') + '<br><br><b>' + $t('Flexible to terminate/ or replace with another machine later') + '</b><br>' + $t('A = Less than 1 week') + '<br>' + $t('B = Less than 2 week') + '<br>' + $t('C = 2 weeks and above') + '</div>', html: true }"></ExclamationCircleIcon>
							</div>
							<!-- Site Note — inline-editable textarea renders at
								the bottom of this column's TableData, mirroring the
								Site Summary "Note" row. Header label hidden on
								the regular /vends path since notes aren't loaded
								for vend rows. -->
							<span v-if="indexType === 'customers'">
								{{ $t('Site Note') }}
							</span>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<div>{{ $t('Machine Status') }}</div>
							<!-- PWRON 1d/2d/3d trend block — moved here from the T1 column to
							     shorten the header (Brian, 2026-11-05). Per-day sort handles hit the
							     `pwron_{1,2,3}d_count` aliases exposed conditionally by
							     VendController::indexCustomer (single leftJoin against
							     vend_daily_stats). Actual counts render at the bottom of
							     the data cell below. -->
							<hr class="border-t border-gray-300 my-1 w-full" />
							<div class="flex justify-center items-center">
								<span class="text-[11px] font-semibold text-gray-900">PWRON</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Stability of connectivity. PWRON = Count of machine auto reconnect to server after dropline.<br>1d color vs 2d, 2d color vs 3d — red if higher, green if lower, black if equal. 3d is the baseline.'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center space-x-1">
								<SingleSortItem modelName="pwron_1d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('pwron_1d_count', false)">
									1d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="pwron_2d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('pwron_2d_count', false)">
									2d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="pwron_3d_count" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('pwron_3d_count', false)">
									3d
								</SingleSortItem>
							</div>
							<!-- MQTT Offline 1d/2d/3d — minutes per day with no subscribed MQTT
							     session, measured on the machine itself (big 306+ / small
							     v14+, P heartbeat -> vend_daily_stats metric=mqtt_offline_s).
							     Sort hits the mqtt_offline_{1,2,3}d_s aliases; machines that
							     do not report sort last. Data renders at the bottom of the cell. -->
							<hr class="border-t border-gray-300 my-1 w-full" />
							<div class="flex justify-center items-center">
								<span class="text-[11px] font-semibold text-gray-900 whitespace-nowrap">{{ $t('MQTT Offline (min)') }}</span>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Minutes per day the machine had no working MQTT session (QR payments and remote commands unavailable), measured by the machine itself. Includes outages still in progress. Hover today\'s value for drops / client recycles / failed connects.<br>Green under 10 min, amber 10-59, red 60+. “–” = no data: the machine runs a build older than big 306 / small v14.'), html: true }"></ExclamationCircleIcon>
							</div>
							<div class="flex justify-center items-center space-x-1">
								<SingleSortItem modelName="mqtt_offline_1d_s" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('mqtt_offline_1d_s', false)">
									1d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="mqtt_offline_2d_s" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('mqtt_offline_2d_s', false)">
									2d
								</SingleSortItem>
								<span class="text-gray-400">/</span>
								<SingleSortItem modelName="mqtt_offline_3d_s" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('mqtt_offline_3d_s', false)">
									3d
								</SingleSortItem>
							</div>
							<!-- Unsent Sales — TRADEs the machine holds on disk that mark1 has
							     not accepted yet (big 307+ / small v15+ TradeOutbox, P heartbeat
							     TrdQ/TrdQAge -> vend_daily_stats metric=trade_queue). Sort hits
							     the trade_queue alias; machines that do not report sort last. -->
							<hr class="border-t border-gray-300 my-1 w-full" />
							<div class="flex justify-center items-center">
								<SingleSortItem modelName="trade_queue" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('trade_queue', false)">
									<span class="text-[11px] font-semibold text-gray-900">{{ $t('Unsent Sales') }}</span>
								</SingleSortItem>
								<ExclamationCircleIcon class="min-w-5 w-5 h-5 self-center pl-1 text-sky-500" v-tooltip="{ content: $t('Sales the machine has saved on its own storage that mark1 has not received yet, with how long the oldest has waited. The machine keeps resending them until mark1 confirms, so a number that stays above 0 means sales are happening that mark1 cannot see yet (poor signal, server unreachable).<br>Green 0, amber waiting under 30 min, red 30 min+. “–” = no data today: the machine runs a build older than big 307 / small v15.'), html: true }"></ExclamationCircleIcon>
							</div>
						</div>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<span class="block max-w-[60px] mx-auto">{{ $t('Payment Device') }}</span>
					</TableHead>
					<TableHead v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2 whitespace-nowrap">
							<SingleSortItem modelName="operator_code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('operator_code')">
								{{ $t('Operator') }}
							</SingleSortItem>
							<SingleSortItem modelName="account_manager_name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('account_manager_name')">
								{{ $t('Acc Manager') }}
							</SingleSortItem>
							<SingleSortItem modelName="location_type_name" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('location_type_name')">
								{{ $t('Location') }}
							</SingleSortItem>
							<!-- Section divider — splits the operator/location
								cluster (Operator / Acc Manager / Location) from
								the hardware-version cluster below (VMC / Firmware
								/ Android / APK / ACB). Matching <hr> in the
								TableData. -->
							<hr class="border-t border-gray-300 my-2" />
							<span>
								{{ $t('VMC Board') }}
							</span>
							<span class="text-blue-600">
								{{ $t('Firmware Rev') }}
							</span>
							<span>
								{{ $t('Android Board') }}
							</span>
							<span>
								{{ $t('APK Ver') }}
							</span>
							<span class="text-green-600">
								{{ $t('ACB Rev') }}
							</span>
							<span>
								{{ $t('Screen') }}
							</span>
						</div>
					</TableHead>
				</tr>
			</thead>
			<tbody class="bg-white">
				<tr v-for="(vend, vendIndex) in vends.data" :key="vendIndex"
					class="cv-row divide-x divide-y-2 divide-gray-300 odd:bg-white even:bg-gray-100"
					:style="groupRowStyle(vend)">
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="isShowOperationDiv">
						<input type="checkbox" v-model="vend.is_selected" :disabled="!vend.customer_id" :title="vend.customer_id ? '' : $t('Unbound machine — no site to assign a job to')" class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600 disabled:opacity-40">
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center">
						{{ (vends.meta ? vends.meta.from : 1) + vendIndex }}
						<!-- Why this machine needs attention (only on the pre-Search attention rows). -->
						<div v-if="!hasSearched && attention.byVend[vend.vend_id]" class="mt-1 flex flex-col items-center gap-0.5">
							<span
								v-for="tag in attention.byVend[vend.vend_id]"
								:key="tag.key"
								class="whitespace-nowrap rounded px-1 text-[10px] font-semibold leading-4 ring-1 ring-inset"
								:class="tag.severity === 'critical' ? 'bg-red-50 text-red-800 ring-red-200' : 'bg-amber-50 text-amber-800 ring-amber-200'"
								:title="tag.label + ' · ' + tag.detail"
							>{{ tag.short }}</span>
						</div>
						<!-- Why this machine is on the "Show Alert/Error" list. -->
						<div v-if="hasSearched && machineAlerts && machineAlerts.by_vend[vend.vend_id]" class="mt-1 flex flex-col items-center gap-0.5">
							<span
								v-for="tag in machineAlerts.by_vend[vend.vend_id]"
								:key="tag.key"
								class="whitespace-nowrap rounded px-1 text-[10px] font-semibold leading-4 ring-1 ring-inset"
								:class="tag.severity === 'critical' ? 'bg-red-50 text-red-800 ring-red-200' : 'bg-amber-50 text-amber-800 ring-amber-200'"
								:title="tag.detail ? tag.short + ' · ' + tag.detail : tag.short"
							>{{ tag.short }}</span>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="indexType !== 'customers'">
						<div class="flex flex-col space-y-2 items-center">
							<Link :href="'/settings/vend/' + vend.vend_id + '/update'" :class="[vend.is_active || vend.is_testing ? 'text-blue-600' : 'text-gray-400']" v-tooltip="$t('Open this machine\'s settings')">
							{{ vendCodeLabel(vend) }}
							</Link>
							<div
								class="inline-flex rounded px-0.5 py-0.5 text-xs border w-fit bg-yellow-100 text-yellow-800 border-yellow-300 max-w-48"
								v-if="vend.label_name"
							>
								{{ vend.label_name }}
							</div>
						</div>
					</TableData>
					<!-- Smart Chiller (CityBox): its machine cells (ID, telemetry, inventory, error, stock)
					     and status cells (status, payment device, operator) are its own; the money and
					     ops cells between them are shared with every machine below. -->
					<SmartChillerRowCells v-if="isChiller(vend)" part="lead" :vend="vend" :vendIndex="vendIndex" :totalLength="vends.length" page="customers" :indexType="indexType" :isDriver="roles.includes('operator_driver')" :currencySymbol="operatorCountry.currency_symbol" @overview="onChannelOverviewClicked" />
					<template v-else>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-left">
						<div class="flex flex-col space-y-1 max-w-[150px]">
							<Link :href="'/settings/vend/' + vend.vend_id + '/update'" :class="[vend.is_active || vend.is_testing ? 'text-blue-600' : 'text-gray-400']" class="text-left hover:underline" v-if="permissions.includes('admin-access vend-customers') || permissions.includes('update machine-settings')" v-tooltip="$t('Open this machine\'s settings')">
								{{ vendCodeLabel(vend) }}
							</Link>
							<span v-if="!(permissions.includes('admin-access vend-customers') || permissions.includes('update machine-settings'))">
								{{ vendCodeLabel(vend) }}
							</span>
							<div
								class="text-left"
								:class="[
									settingChartIsOutdated(vend) ? 'text-red-600' : 'text-gray-800',
									settingChartSkippedVersion(vend) ? 'w-fit border border-red-600 rounded px-1' : '',
								]"
								v-if="vend.vend_config_name"
								v-tooltip="settingChartVersionTooltip(vend)"
							>
								{{ settingChartLabel(vend) }}
							</div>
							<div class="text-left text-blue-700 cursor-default select-none">
								{{ vend.vend_prefix_name }}
							</div>
							<span class="flex flex-col space-y-0.5" v-if="vend.vend">
								<span class="flex items-start space-x-1">
									<a v-if="vend.vend.productMapping" :href="'/product-mappings/' + vend.vend.productMapping.id + '/edit'" target="_blank" :title="vend.vend.productMapping.name" class="text-gray-800 text-xs font-medium underline decoration-gray-400 underline-offset-2 min-w-0 break-all">
										{{ vend.vend.productMapping.name }}
									</a>
									<span v-else-if="vend.product_mapping_name" :title="vend.product_mapping_name" class="text-xs text-gray-800 min-w-0 break-all">
										{{ vend.product_mapping_name }}
									</span>
									<!-- "New" badge: machine has an upcoming new mapping. Tooltip names it;
									     clicking opens THAT mapping (not the current one) in a new tab, the
									     same target the current-mapping link above uses.

									     Rendered as <a> only when the resolved mapping carries an id. Both
									     upcoming relations are eager-loaded `:id,name` so it always does
									     today — the <span> branch exists so a future select-trim degrades
									     to the old non-clickable badge instead of linking to
									     /product-mappings/undefined/edit.

									     target="_blank" matches the current-mapping link beside it. No
									     permission gate for the same reason: /product-mappings/{id}/edit is
									     auth-only, and the current-mapping link next to it is ungated too. -->
									<a
										v-if="getUpcomingMappingName(vend.vend) && getUpcomingMapping(vend.vend).id"
										:href="'/product-mappings/' + getUpcomingMapping(vend.vend).id + '/edit'"
										target="_blank"
										class="inline-flex shrink-0 items-center rounded px-1 py-0.5 text-[10px] font-semibold border w-fit bg-indigo-100 text-indigo-800 border-indigo-400 leading-none hover:bg-indigo-200 hover:underline cursor-pointer"
										:title="$t('Upcoming new mapping: :name — click to open in a new tab', { name: getUpcomingMappingName(vend.vend) })"
									>
										{{ $t('New') }}
									</a>
									<span
										v-else-if="getUpcomingMappingName(vend.vend)"
										class="inline-flex shrink-0 items-center rounded px-1 py-0.5 text-[10px] font-semibold border w-fit bg-indigo-100 text-indigo-800 border-indigo-400 leading-none"
										:title="$t('Upcoming new mapping: :name', { name: getUpcomingMappingName(vend.vend) })"
									>
										{{ $t('New') }}
									</span>
								</span>
								<!-- Mapping implementation date + age, so Ops can see how long the
								     current mapping has run and plan the next implementation. -->
								<span
									v-if="getMappingDateInfo(vend.vend)"
									class="text-[10px] text-gray-500 leading-none w-fit"
									:title="getMappingDateInfo(vend.vend).title"
								>
									{{ $t('Mapped :date · :age', { date: getMappingDateInfo(vend.vend).date, age: getMappingDateInfo(vend.vend).ageLabel }) }}
								</span>

							</span>
							<!-- Machine name (vends.name) — free text, usually blank.
							     Sits above the Site id so a named machine is
							     identifiable even before the site line. -->
							<div
								v-if="vend.vend_name"
								class="inline-flex rounded px-0.5 py-0.5 text-xs border w-fit bg-cyan-100 text-cyan-800 border-cyan-300"
								v-tooltip="$t('Machine name')"
							>
								{{ vend.vend_name }}
							</div>
							<!-- Unbound machine (Include unbound? on): no site row at all, so
							     no site link, no CMS badge and no site-keyed editors. -->
							<span v-if="!vend.customer_id"
								class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-semibold border w-fit bg-amber-100 text-amber-800 border-amber-400"
								v-tooltip="$t('This machine is not bound to any site')">
								{{ $t('No site (unbound)') }}
							</span>
							<span v-else-if="vend.person_id" class="flex flex-col">
								<span v-if="permissions.includes('admin-access vend-customers')">
									<a :class="[vend.person_id && vend.customer_is_active || vend.is_testing ? 'text-blue-700' : 'text-gray-400']" class="hover:underline" target="_blank" :href="'/customers/' + vend.customer_id + '/edit'" v-tooltip="$t('Open this site in the Site editor')">
											{{ vend.customer_id + 20000 }}
											<br>
											{{ vend.customer_name }}
									</a>
								</span>
								<span v-else :class="[vend.customer_is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									{{ vend.customer_name }}
								</span>
							</span>
							<span v-else-if="!vend.person_id">
								<span v-if="permissions.includes('admin-access vend-customers')" :class="[vend.customer_is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									<a class="text-blue-700 hover:underline" target="_blank" :href="'/customers/' + vend.customer_id + '/edit'" v-tooltip="$t('Open this site in the Site editor')">
											{{ vend.customer_name }}
									</a>
								</span>
								<span v-else :class="[vend.customer_is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									<a class="text-blue-700 hover:underline" target="_blank" :href="'/customers/' + vend.customer_id + '/edit'" v-tooltip="$t('Open this site in the Site editor')">
									{{ vend.customer_name }}
									</a>
								</span>
							</span>
							<!-- CMS, delivery platform, postcode, RP, map pin and GPS share one wrapping row
							     (Brian, 2026-11-07: one line per pill made every row tall). 8rem holds
							     "CMS Grab 518239" on one line and "RP2 pin GPS" on the next. -->
							<div class="flex flex-wrap items-center gap-1 min-w-[8rem]">
								<a
									v-if="vend.customer_id && vend.person_id && permissions.includes('admin-access vend-customers')"
									target="_blank"
									:href="cmsEndpoint + '/person/' + vend.person_id + '/edit'"
									class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] border border-blue-300 bg-blue-200 text-gray-800 hover:bg-blue-300"
									v-tooltip="$t('Open this customer in CMS')"
								>
									{{ $t('CMS') }}
								</a>
								<!-- Grab store(s) of the machine (GrabStoreHealth, Brian 2026-11-19): green while it sells, red
								     when paused, switched off, or its machine is on no Site / left the Site the store was set up
								     at (a Site change pauses it). Hover for the merchant ID and why. -->
								<template v-for="store in (vend.grab_stores || [])" :key="'grab-' + store.id">
									<a
										:href="'/grab-stores?codes=' + (vend.code ?? '') + ','"
										target="_blank"
										class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-medium border"
										:class="store.state === 'problem' ? 'bg-red-500 text-white border-red-600' : 'text-gray-800 bg-green-400'"
										v-tooltip="{ html: true, content: grabStoreTooltip(store) }"
									>
										{{ store.platform }}<span v-if="store.state === 'problem'" class="ml-0.5">!</span>
									</a>
								</template>
								<span
									class="inline-flex items-center rounded px-0.5 py-0.5 text-xs border bg-gray-100 text-gray-800 border-gray-300"
									v-if="vend.postcode"
								>
									{{ vend.postcode }}
								</span>
								<span
									class="inline-flex items-center rounded px-0.5 py-0.5 text-xs border bg-indigo-100 text-indigo-800 border-indigo-300"
									v-if="vend.selling_price_type"
								>
									RP{{ vend.selling_price_type }}
								</span>
								<Button
									type="button" class="bg-sky-300 hover:bg-sky-400 px-1.5 py-1 text-xs text-sky-800 flex w-fit"
									@click="onMapMarkerClicked(vend)"
									v-if="vend.deliveryAddress && vend.deliveryAddress.latitude && vend.deliveryAddress.longitude"
								>
									<MapPinIcon class="h-3 w-3" aria-hidden="true"/>
								</Button>
								<a
									:href="vend.deliveryAddress && vend.deliveryAddress.map_url
										? vend.deliveryAddress.map_url
										: (vend.deliveryAddress && vend.deliveryAddress.latitude && vend.deliveryAddress.longitude
											? 'https://www.google.com/maps/search/?api=1&query=' + vend.deliveryAddress.latitude + ',' + vend.deliveryAddress.longitude
											: '')"
									target="_blank"
									rel="noopener noreferrer"
									class="bg-green-300 hover:bg-green-400 px-1.5 py-0.5 text-xs w-fit rounded shadow font-bold"
									v-tooltip="$t('Open this location in Google Maps')"
								>
									<span class="text-blue-800 underline">GPS</span>
								</a>
							</div>
							<div
								v-for="campaign in (vend.vend && vend.vend.campaigns) ? vend.vend.campaigns : []"
								:key="campaign.id"
								class="inline-flex flex-col rounded px-0.5 py-0.5 text-xs border w-fit bg-pink-100 text-pink-800 border-pink-300"
							>
								<span>{{ campaign.name }}</span>
								<span v-if="campaign.end_at" class="text-pink-600">
									{{ $t('Exp: :date', { date: campaign.end_at }) }}
								</span>
								<span v-if="campaign.l7d_units !== null && campaign.l7d_units !== undefined" class="text-red-600 font-semibold">
									{{ $t('L7d: :count pcs sold', { count: campaign.l7d_units }) }}
								</span>
							</div>
							<div
								v-for="hh in (vend.vend && vend.vend.happy_hour_campaigns) ? vend.vend.happy_hour_campaigns : []"
								:key="'hh-' + hh.id"
								class="inline-flex flex-col rounded px-0.5 py-0.5 text-xs border w-fit bg-amber-100 text-amber-800 border-amber-300 cursor-help"
								v-tooltip="happyHourTooltip(hh)"
							>
								<!-- No days / time line (Brian, 2026-10-23); the schedule stays in the hover. -->
								<span class="font-semibold">{{ $t('★ HH −:pct%', { pct: hh.discount_pct }) }} {{ hh.name }}</span>
								<span v-if="hh.starts_on" class="text-amber-700">
									{{ $t('Starts: :date', { date: hh.starts_on }) }}
								</span>
								<span v-if="hh.ends_on" class="text-amber-700">
									{{ $t('Exp: :date', { date: hh.ends_on }) }}
								</span>
								<span v-if="hh.l7d_units !== null && hh.l7d_units !== undefined" class="text-red-600 font-semibold">
									{{ $t('L7d: :count pcs sold', { count: hh.l7d_units }) }}
								</span>
								<!-- The machine's L7d Non-HH % (Brian, 2026-10-23): the campaign page's formula, in $ —
								     how much other spending its Happy Hour sales brought along. -->
								<span v-if="happyHourTrend(vend) && happyHourTrend(vend).non_hh_pct_7d !== null" class="font-semibold text-amber-900"
									v-tooltip="{ content: nonHhTooltip(happyHourTrend(vend)), html: true }">
									{{ $t('L7d Non-HH: :pct%', { pct: happyHourTrend(vend).non_hh_pct_7d }) }}
								</span>
								<span v-if="hh.ineligible" class="text-red-600 font-semibold">
									{{ $t('⚠ Not running') }}
								</span>
								<span v-else-if="hh.ignored_by" class="text-red-600 font-semibold">
									{{ $t('⚠ Ignored: UI Setting') }}
								</span>
							</div>
							<!-- Daily HH sold qty, L30d → today (Brian, 2026-10-23). -->
							<TrendSparkline
								v-if="happyHourTrend(vend) && vend.vend && vend.vend.happy_hour_campaigns && vend.vend.happy_hour_campaigns.length"
								class="max-w-[9rem]"
								:title="$t('Daily HH sold qty')"
								:percent="false"
								:hint="$t('Happy Hour pieces sold per day; L30d and L7d are the average over the days it ran Happy Hour')"
								:points="happyHourQtyPoints(happyHourTrend(vend))"
							/>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center">
						<div class="flex flex-col items-center space-y-1">
							<a :href="'/vends/' + vend.vend_id + '/temp/' + 1 " target="_blank" class="w-full" v-tooltip="$t('Open T1 temperature history')">
									<button
									type="button"
									class="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs tracking-wide focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 text-black w-full text-right justify-center"
									:class="[(vend.is_online || vend.is_testing) && vend.is_temp_active ? (vend.temp > -15 ? 'bg-red-400 active:bg-red-500 hover:bg-red-600' : 'bg-green-400 active:bg-green-500 hover:bg-green-600') : 'bg-gray-300 active:bg-gray-500 hover:bg-gray-600']"
									v-if="vend.temp_updated_at"
									>
											<div class="flex items-center justify-center w-full">
												<span class="text-blue-800 underline">{{ vend.is_temp_error ? $t('Error') : vend.temp }}</span>
											</div>
									</button>
							</a>
							<!-- <button
									type="button"
									class="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs tracking-wide focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 w-4/5 text-right justify-center"
									:class="[vend.is_online && vend.is_active ? (vend.temp > -15 ? 'bg-red-400 active:bg-red-500 hover:bg-red-600 text-black' : 'bg-green-400 active:bg-green-500 hover:bg-green-600 text-black') : 'bg-gray-300 active:bg-gray-500 hover:bg-gray-600 text-gray-700']"
									@click="onVendTempClicked(vend.id, 1)"
									v-if="vend.temp_updated_at"
							>
									{{ vend.is_temp_error ? 'Error' : vend.temp }}
							</button> -->
							<a :href="'/vends/' + vend.vend_id + '/temp/' + 2 " target="_blank" class="w-full" v-tooltip="$t('Open T2 temperature history')">
									<button
											type="button"
											class="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs tracking-wide focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 text-black w-full text-right justify-center"
											:class="[(vend.is_online || vend.is_testing) && vend.is_temp_active ? (vend.temp > -15 || vend.parameterJson['t2'] == constTempError ? 'bg-red-400 active:bg-red-500 hover:bg-red-600' : 'bg-green-400 active:bg-green-500 hover:bg-green-600') : 'bg-gray-300 active:bg-gray-500 hover:bg-gray-600']"
											v-if="vend.parameterJson && 't2' in vend.parameterJson"
									>
											<div class="flex items-center justify-center w-full">
												<span class="text-blue-800 underline">{{ vend.parameterJson['t2'] == constTempError ? $t('Error') : vend.parameterJson['t2']/10 }}(t2)</span>
											</div>
									</button>
							</a>
							<a :href="'/vends/' + vend.vend_id + '/temp/' + 3 " target="_blank" class="w-full" v-tooltip="$t('Open T3 temperature history')">
									<button
											type="button"
											class="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs tracking-wide focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 text-black w-full text-right justify-center"
											:class="[(vend.is_online || vend.is_testing) && vend.is_temp_active ? (vend.temp > -15 || vend.parameterJson['t3'] == constTempError ? 'bg-red-400 active:bg-red-500 hover:bg-red-600' : 'bg-green-400 active:bg-green-500 hover:bg-green-600') : 'bg-gray-300 active:bg-gray-500 hover:bg-gray-600']"
											v-if="vend.parameterJson && vend.parameterJson['t3'] && vend.parameterJson['t3'] != constTempError"
									>
											<div class="flex items-center justify-center w-full">
												<span class="text-blue-800 underline">{{ vend.parameterJson['t3'] == constTempError ? $t('Error') : vend.parameterJson['t3']/10 }}(t3)</span>
											</div>
									</button>
							</a>
							<a :href="'/vends/' + vend.vend_id + '/temp/' + 4 " target="_blank" class="w-full" v-tooltip="$t('Open T4 temperature history')">
									<button
											type="button"
											class="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs tracking-wide focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 text-black w-full text-right justify-center"
											:class="[(vend.is_online || vend.is_testing) && vend.is_temp_active ? (vend.temp > -15 || vend.parameterJson['t4'] == constTempError ? 'bg-red-400 active:bg-red-500 hover:bg-red-600' : 'bg-green-400 active:bg-green-500 hover:bg-green-600') : 'bg-gray-300 active:bg-gray-500 hover:bg-gray-600']"
											v-if="vend.parameterJson && vend.parameterJson['t4'] && vend.parameterJson['t4'] != constTempError"
									>
											<div class="flex items-center justify-center w-full">
												<span class="text-blue-800 underline">{{ vend.parameterJson['t4'] == constTempError ? $t('Error') : vend.parameterJson['t4']/10 }}(t4)</span>
											</div>
									</button>
							</a>
							<span class="mt-1">
									{{ shortTimeAgo(vend.temp_updated_at) }}
							</span>
							<span
									class="mt-1 text-xs font-semibold"
									:class="[vend.is_active || vend.is_testing ? (vend.t1_lowest_48h > -18 ? 'text-red-600' : (vend.t1_lowest_48h < -21 ? 'text-green-600' : 'text-blue-600')) : 'text-gray-400' ]"
									v-if="vend.t1_lowest_48h !== null && vend.t1_lowest_48h !== undefined"
							>
									{{ vend.t1_lowest_48h }}
							</span>
							<span
									class="mt-1"
									:class="[vend.is_active || vend.is_testing ? (((vend.temp - vend.parameterJson['t2']/10).toFixed(1) >= 4 || (vend.temp - vend.parameterJson['t2']/10).toFixed(1) <= 0) ? 'text-red-700' : 'text-green-700') : 'text-gray-400' ]"
									v-if="vend.parameterJson && vend.parameterJson['t2'] && vend.parameterJson['t2'] != constTempError && !vend.is_temp_error"
							>
									{{ (vend.temp - vend.parameterJson['t2']/10).toFixed(1) }}
							</span>
							<!-- Fan RPM Section -->
							<div
								v-if="!vend.is_fan_enabled"
								class="flex flex-col items-center justify-center border border-gray-400 rounded-md p-1 min-w-[80px] bg-white text-gray-800"
								v-tooltip="{ content: $t('Fan Speed Signal Disabled') }"
							>
								<span class="text-[10px] font-bold">{{ $t('Fan RPM') }}</span>
								<span>N/A</span>
							</div>
							<a
								v-else-if="vend.parameterJson && 'fan' in vend.parameterJson"
								:href="'/vends/' + vend.vend_id + '/temp/' + 1 "
								target="_blank"
								class="w-full mt-1"
							>
								<button
									type="button"
									class="flex flex-col items-center justify-center border border-transparent rounded-md p-1 min-w-[80px] w-full focus:outline-none disabled:opacity-25 transition ease-in-out duration-150"
									:class="[
										(vend.is_online || vend.is_testing)
											? (vend.parameterJson['fan'] !== null && vend.parameterJson['fan'] !== undefined && vend.parameterJson['fan'] !== 'NaN'
												? (vend.parameterJson['fan'] > 0 ? 'bg-green-200 active:bg-green-300 hover:bg-green-300 text-gray-800' : 'bg-red-200 active:bg-red-300 hover:bg-red-300 text-gray-800')
												: 'bg-gray-200 text-gray-500')
											: 'bg-gray-300 text-gray-600'
									]"
									v-tooltip="{ content: $t('Fan Speed Signal exists') }"
								>
									<span class="text-[10px] font-bold">{{ $t('Fan RPM') }}</span>
									<div class="flex items-center justify-center w-full">
										<span class="text-blue-800 underline">{{ vend.parameterJson['fan'] }}</span>
									</div>
								</button>
							</a>
							<a
								v-else
								:href="'/vends/' + vend.vend_id + '/temp/' + 1 "
								target="_blank"
								class="w-full mt-1"
							>
								<button
									type="button"
									class="flex flex-col items-center justify-center border border-transparent rounded-md p-1 min-w-[80px] w-full focus:outline-none disabled:opacity-25 transition ease-in-out duration-150 bg-gray-300 hover:bg-gray-400 active:bg-gray-500 text-gray-600"
									v-tooltip="{ content: $t('Fan Speed Signal Missing') }"
								>
									<span class="text-[10px] font-bold">{{ $t('Fan RPM') }}</span>
									<div class="flex items-center justify-center w-full">
										<span class="text-blue-800 underline">--</span>
									</div>
								</button>
							</a>
								<!-- Consolidated Machine Health Alerts (1, 2, 3) -->
								<div v-if="getMachineAlertsGroup(vend, [1, 2, 3]).length > 0" class="mt-2 w-full flex flex-wrap gap-1 items-center justify-center">
									<span v-for="alert in getMachineAlertsGroup(vend, [1, 2, 3])" :key="alert.type + alert.group"
										class="inline-flex justify-center items-center rounded-md px-1 py-0.5 text-[10px] font-bold border cursor-help shadow-sm min-w-[28px]"
										:class="getAlertClass(alert)"
										v-tooltip="getAlertTooltip(alert)"
									>
										({{ getAlertLabel(alert) }})
									</span>
								</div>
							<!-- SIM Card — moved here from the Machine Status column (Daniel,
							     2026-08-24). Telco/Wi-Fi/LAN title + signal pill (1-2 red,
							     3 yellow, 4-5 green — shared constants/internetLink.js).
							     Hidden (not N/A) when the machine has never reported a link:
							     during rollout that is the normal state for older APKs. -->
							<template v-if="vend.internet_source">
								<hr class="border-t border-gray-300 my-2 w-full" />
								<div class="flex flex-col items-center space-y-1">
									<span class="text-xs font-bold" :class="(vend.is_active || vend.is_testing) ? 'text-gray-900' : 'text-gray-400'">
										{{ internetLinkTitle(vend) }}
									</span>
									<span
										v-if="signalBars(vend) || vend.internet_source === 'none'"
										class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border"
										:class="[(vend.is_active || vend.is_testing) ? signalBadgeClass(vend) : 'bg-gray-200 text-gray-400']"
									>
										{{ signalBars(vend) || $t('No Link') }}
									</span>
									<span class="text-xs text-gray-500" v-if="vend.internet_updated_at">
										{{ shortTimeAgo(vend.internet_updated_at) }}
									</span>
								</div>
							</template>
							<!-- "more" sits here, under the SIM, since 2026-11-07 (Brian), to keep the Machine ID cell short. -->
							<Link :href="'/vends/' + vend.vend_id + '/edit'" v-if="permissions.includes('admin-access vend-customers')" class="pt-1" v-tooltip="$t('Open the full machine record')">
								<Button
									type="button" class="bg-blue-300 hover:bg-blue-400 px-3 py-2 text-xs text-gray-800 flex space-x-1"
								>
									<EllipsisHorizontalCircleIcon class="w-4 h-4"></EllipsisHorizontalCircleIcon>
									<span class="text-blue-800 underline">
										{{ $t('more') }}
									</span>
								</Button>
							</Link>
						</div>
					</TableData>
					<!-- class="sm:grid sm:grid-cols-[105px_minmax(110px,_1fr)_100px] hover:cursor-pointer" -->
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-left">
						<div class="flex flex-col space-y-2 hover:bg-gray-100 p-2 rounded cursor-pointer transition duration-150 ease-in-out border border-transparent hover:border-gray-200" @click="onChannelOverviewClicked(vend)" v-tooltip="$t('View Channel Status')">
							<!--
								A Smart Freezer's channels are written from its planogram by
								FreezerChannelSync (it sends no CHANNEL frame of its own), so from
								2026-09-16 it reads here exactly like a vending machine: code, product,
								price and OUR qty — the ledger is ops-job topup in, each sale out.
								Until its first sync lands there is nothing to list, so the cell still
								names what the click opens.
							-->
							<div v-if="isFreezer(vend) && !vend.vendChannelsJson" class="flex flex-col items-center gap-1 py-1">
								<span class="inline-flex items-center rounded-md bg-indigo-600 px-2 py-1 text-xs font-medium text-white">{{ $t('View planogram') }}</span>
								<span v-if="vend.product_mapping_name" class="text-xs text-gray-500">{{ vend.product_mapping_name }}</span>
							</div>
							<ul
							class="sm:grid sm:grid-cols-[1fr_1fr]"
							v-else-if="vend && vend.vendChannelsJson"
							>
								<li v-for="(channel, channelIndex) in vend.vendChannelsJson"
										class="quick-look"
										:class="[
											channelIndex > 0 && (String(channel.code)[0] !== String(vend.vendChannelsJson[channelIndex - 1]['code'])[0]) ? 'col-start-1' : '',
											channel.product && !channel.product.is_available ? 'bg-red-200' : '',
											channel.product && channel.product.limit_qty > 0 && !channel.product.limit_is_created_by_system ? 'bg-gray-300' : ''
										]"
								>
									<span :class="[channelIndex > 0 && (String(channel.code)[0] !== String(vend.vendChannelsJson[channelIndex - 1]['code'])[0]) ? 'border-t-4 pt-1' : '']">
											<span :class="[vend.is_active || vend.is_testing ? compareRefPrice(vend, channel) : 'text-gray-600']">
													#{{channel.code}}
											</span>,
											<span :class="[vend.is_active || vend.is_testing ? 'text-blue-600' : 'text-gray-500']">
													<!-- Capacity 0 = par not measured (a freezer SKU with no freezer_slot_qty), not "room for none". -->
													{{ channel.capacity ? channel.capacity - channel.qty : '—' }},
											</span>
											<span :class="[vend.is_active || vend.is_testing ? (channel['qty'] <= 2 && channel['qty'] > 0 ? 'text-blue-700' : (channel['qty'] == 0 ? 'text-red-700' : 'text-green-700')) : 'text-gray-400']">
													{{channel.qty}}/{{ channel.capacity || '—' }}
											</span>
											<span class="text-gray-500">
													({{channel.last_stock_in_qty}})
											</span>
									</span>
								</li>
							</ul>
							<div class="flex flex-col space-y-1 pl-2 text-center">
								<span>
									<div
										class="text-gray-800"
									>
										{{ $t('Cost:') }} {{ operatorCountry.currency_symbol }}{{ vend.total_stock_cost ? vend.total_stock_cost.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</div>
								</span>
								<span>
									<div
										class="text-gray-800"
									>
										{{ $t('Value:') }} {{ operatorCountry.currency_symbol }}{{ vend.total_stock_amount ? vend.total_stock_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</div>
								</span>
								<span>
									<div
										class="text-gray-800"
									>
										{{ $t('Full Load Value:') }} {{ operatorCountry.currency_symbol }}{{ vend.total_full_load_amount ? vend.total_full_load_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</div>
								</span>
								<!-- Smart Alerts (Stockout - Hidden per user request for only 1-5) -->
							</div>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center">
						<div class="flex flex-col space-y-2">
							<span v-for="vendChannelErrorLog in vend.vendChannelErrorLogsJson" :key="vendChannelErrorLog.id" class="inline-flex items-center rounded px-2.5 py-0.5 text-xs font-medium border"
							:class="[
								vendChannelErrorLog['vendChannelError'] ?
								(
										vendChannelErrorLog['vendChannelError']['code'] == 4 ||
										vendChannelErrorLog['vendChannelError']['code'] == 5 ||
										vendChannelErrorLog['vendChannelError']['code'] == 7 ?
										'bg-blue-100 text-blue-800' :
										'bg-red-100 text-red-800'
								) :
								(
										vendChannelErrorLog['vend_channel']['code'] == 4 ||
										vendChannelErrorLog['vend_channel']['code'] == 5 ||
										vendChannelErrorLog['vend_channel']['code'] == 7 ?
										'bg-blue-100 text-blue-800' :
										'bg-red-100 text-red-800'
								)]">
								<div class="flex flex-col">
										<div>
												#{{vendChannelErrorLog['vendChannel'] ? vendChannelErrorLog['vendChannel']['code'] : vendChannelErrorLog['vend_channel']['code']}},
												<span class="font-bold">
												({{ vendChannelErrorLog['vendChannelError'] ? vendChannelErrorLog['vendChannelError']['code'] : vendChannelErrorLog['vend_channel_error']['code'] }})
												</span>
										</div>
										<div>
												{{vendChannelErrorLog['created_at']}}
										</div>
								</div>
							</span>
							<!-- 1d rate is today's window (see todayTransactionsUrl), so it
							     drills into today's transactions for this machine. -->
							<a
							v-if="vend.vendTransactionTotalsJson && 'one_day_error_rate' in vend.vendTransactionTotalsJson"
							:href="todayTransactionsUrl(vend)"
							target="_blank"
							class="hover:underline"
							v-tooltip="$t('Open today\'s transactions for this machine')"
							:class="[
									vend.is_active || vend.is_testing ?
									(vend.vendTransactionTotalsJson['one_day_error_rate'] >= 3 ? 'text-red-700' : 'text-green-700') :
									'text-gray-400'
							]">
									{{vend.vendTransactionTotalsJson['one_day_error_rate'].toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1})}}%
									({{vend.vendTransactionTotalsJson['one_day_error_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}}/{{vend.vendTransactionTotalsJson['one_day_all_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
							</a>
							<span
							v-if="vend.vendTransactionTotalsJson && 'two_days_error_rate' in vend.vendTransactionTotalsJson"
							:class="[
									vend.is_active || vend.is_testing ?
									(vend.vendTransactionTotalsJson['two_days_error_rate'] >= 3 ? 'text-red-700' : 'text-green-700') :
									'text-gray-400'
							]">
									{{vend.vendTransactionTotalsJson['two_days_error_rate'].toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1})}}%
									({{vend.vendTransactionTotalsJson['two_days_error_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}}/{{vend.vendTransactionTotalsJson['two_days_all_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
							</span>
							<span
							v-if="vend.vendTransactionTotalsJson && 'seven_days_error_rate' in vend.vendTransactionTotalsJson"
							:class="[
									vend.is_active || vend.is_testing ?
									(vend.vendTransactionTotalsJson['seven_days_error_rate'] >= 3 ? 'text-red-700' : 'text-green-700') :
									'text-gray-400'
							]">
									{{vend.vendTransactionTotalsJson['seven_days_error_rate'].toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits: 1})}}%
									({{vend.vendTransactionTotalsJson['seven_days_error_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}}/{{vend.vendTransactionTotalsJson['seven_days_all_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
							</span>
							<!-- "# of Refund" 1d/2d/3d (RF tickets submitted per day, any
							     status - counted from refund_tickets by vend_id; Daniel 2026-08-24).
							     Coloring mirrors the PWRON block (now in the Machine Status column):
							       - 1d: red if 1d > 2d, green if 1d < 2d, black if equal
							       - 2d: red if 2d > 3d, green if 2d < 3d, black if equal
							       - 3d: always black (baseline)
							     Inactive machines stay gray. Hidden when the controller has not
							     enriched the counts (e.g. older /vends path). -->
							<template v-if="vend.refund_1d_count !== null && vend.refund_1d_count !== undefined">
								<hr class="border-t border-gray-300 my-2 w-full" />
								<div class="flex justify-center items-center space-x-1 text-sm">
									<span
										:class="
											(vend.is_active || vend.is_testing) ?
											(
												vend.refund_1d_count > vend.refund_2d_count ? 'text-red-700' :
												(vend.refund_1d_count < vend.refund_2d_count ? 'text-green-700' : 'text-gray-900')
											) :
											'text-gray-400'
										"
									>
										{{ vend.refund_1d_count }}
									</span>
									<span class="text-gray-400">/</span>
									<span
										:class="
											(vend.is_active || vend.is_testing) ?
											(
												vend.refund_2d_count > vend.refund_3d_count ? 'text-red-700' :
												(vend.refund_2d_count < vend.refund_3d_count ? 'text-green-700' : 'text-gray-900')
											) :
											'text-gray-400'
										"
									>
										{{ vend.refund_2d_count }}
									</span>
									<span class="text-gray-400">/</span>
									<span :class="(vend.is_active || vend.is_testing) ? 'text-gray-900' : 'text-gray-400'">
										{{ vend.refund_3d_count }}
									</span>
								</div>
							</template>
						</div>
						<!-- Machine Health Alerts (5) removed per user request — redundant with vendChannelErrorLogs shown above in the same column -->
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<!-- Spacer mirroring the header's "Stock" section label so the
								 border-b divider below aligns vertically with the header's
								 divider (header has 3 rows above / 3 below; data needs the
								 same). Without this, the divider drifts upward. -->
							<span>&nbsp;</span>
							<span
									v-if="vend.vendChannelTotalsJson"
									:class="[vend.is_active || vend.is_testing ? (vend.balance_percent <= 20 ? 'text-red-700' : (vend.balance_percent > 50 ? 'text-green-700' : 'text-blue-700')) : 'text-gray-400']"
							>
									{{ vend.vendChannelTotalsJson['qty'] }}/ {{ vend.vendChannelTotalsJson['capacity'] }} <br>
									({{ vend.balance_percent }}%)
							</span>

							<div class="flex justify-center border-b border-gray-300 pb-2 mb-2 w-full">
								<div
									v-if="vend.vendChannelTotalsJson"
									v-tooltip="remainingChannelTooltip(vend)"
									class="flex justify-center items-center cursor-help"
								>
									<span
										:class="[vend.is_active || vend.is_testing ? (100 - vend.out_of_stock_sku_percent <= 40 ? 'text-red-700' : (100 - vend.out_of_stock_sku_percent > 70 ? 'text-green-700' : 'text-blue-700')) : 'text-gray-400']"
									>
											{{ vend.vendChannelTotalsJson['count'] - vend.vendChannelTotalsJson['outOfStockSku'] }}/ {{ vend.vendChannelTotalsJson['count'] }} <br>
											({{ 100 - vend.out_of_stock_sku_percent }}%)
									</span>
									<ExclamationTriangleIcon v-if="hasErrorLockedChannels(vend)" class="min-w-5 w-5 h-5 self-center pl-1 text-yellow-500" />
								</div>
							</div>
							<span>&nbsp;</span>
							<span :class="[vend.actual_stock_in_value < 100 ? 'text-red-500' : 'text-gray-800']" v-if="vend.actual_stock_in_value">
								{{ operatorCountry.currency_symbol }}{{(vend.actual_stock_in_value ? vend.actual_stock_in_value : 0).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
							</span>
							<span :class="[vend.actual_stock_in_value < 100 ? 'text-red-500' : 'text-gray-800']" v-if="vend.actual_stock_in_value">
								{{vend.actual_stock_in_qty ? vend.actual_stock_in_qty.toLocaleString(undefined, {minimumFractionDigits: 0}) : 0}}
							</span>
						</div>
					</TableData>
					</template>
					<!-- Sales(qty) → Contract Type: the SAME cells for every machine kind. A chiller's
					     CityBox orders are vend_transactions since 2026-10-13, so its Site rollups,
					     ops-job sales and earnings are real; these cells read only Site-level data. -->
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<a
						v-if="vend.vendTransactionTotalsJson && 'today_amount' in vend.vendTransactionTotalsJson"
						:href="todayTransactionsUrl(vend)"
						target="_blank"
						class="hover:underline"
						v-tooltip="$t('Open today\'s transactions for this machine')"
						:class="[
								vend.is_active || vend.is_testing ?
								((vend.vendTransactionTotalsJson['today_amount']/ (Math.pow(10, operatorCountry.currency_exponent))) >= 30 ? 'text-green-700' : 'text-red-700') :
								'text-gray-400'
						]">
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['today_amount'] / (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								({{vend.vendTransactionTotalsJson['today_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
						</a>
						<span
						v-if="vend.vendTransactionTotalsJson && 'yesterday_amount' in vend.vendTransactionTotalsJson"
						:class="[
								vend.is_active || vend.is_testing ?
								((vend.vendTransactionTotalsJson['yesterday_amount']/ (Math.pow(10, operatorCountry.currency_exponent))) >= 30 ? 'text-green-700' : 'text-red-700') :
								'text-gray-400'
						]">
								<br>
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['yesterday_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								({{vend.vendTransactionTotalsJson['yesterday_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
						</span>
						<span
						v-if="vend.vendTransactionTotalsJson && 'seven_days_amount' in vend.vendTransactionTotalsJson"
						:class="[
								vend.is_active || vend.is_testing ?
								((vend.vendTransactionTotalsJson['seven_days_amount']/ (Math.pow(10, operatorCountry.currency_exponent))) > 200 ? 'text-green-700' : 'text-red-700') :
								'text-gray-400'
						]">
								<br>
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['seven_days_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}({{vend.vendTransactionTotalsJson['seven_days_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
						</span>
						<span
						v-if="vend.vendTransactionTotalsJson && 'thirty_days_amount' in vend.vendTransactionTotalsJson"
						:class="[
								vend.is_active || vend.is_testing ?
								((vend.vendTransactionTotalsJson['thirty_days_amount']/ (Math.pow(10, operatorCountry.currency_exponent))) > 1000 ? 'text-green-700' : 'text-red-700') :
								'text-gray-400'
						]">
								<br>
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['thirty_days_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}({{vend.vendTransactionTotalsJson['thirty_days_count'].toLocaleString(undefined, {minimumFractionDigits: 0})}})
						</span>
						<!-- Machine Health Alerts (4) — sits between Last30d and the
							Mthly Sales $ block (above the hr/border) per ops request,
							so the alert chips read as part of the rolling totals
							summary rather than under the calendar-month section. -->
						<div v-if="getMachineAlertsGroup(vend, [4]).length > 0" class="mt-2 w-full flex flex-wrap gap-1 items-center justify-center">
							<span v-for="alert in getMachineAlertsGroup(vend, [4])" :key="alert.type + alert.group"
								class="inline-flex justify-center items-center rounded-md px-1 py-0.5 text-[10px] font-bold border cursor-help shadow-sm min-w-[28px]"
								:class="getAlertClass(alert)"
								v-tooltip="getAlertTooltip(alert)"
							>
								({{ getAlertLabel(alert) }})
							</span>
						</div>
						<!-- Mthly Sales $ — calendar-month split (Current / Last / Last 2 / Last 3).
							Amount only (no qty) per ops request; current month already
							includes today via SyncVendTransactionTotalsJson. Each row
							shows a heroicon arrow chip comparing it to the previous
							month (green up = exceeded; red down = below). Last 3 Mth
							is the baseline so it carries no chip. Last 3 row is rendered
							only when last_3_mth_amount exists in the JSON, which handles
							rows synced before the column was added. -->
						<div
							v-if="vend.vendTransactionTotalsJson && 'current_mth_amount' in vend.vendTransactionTotalsJson"
							class="mt-1 pt-1 border-t border-gray-300 flex flex-col items-center gap-0.5"
						>
							<div class="flex items-center justify-center gap-1">
								<span :class="[vend.is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['current_mth_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								</span>
								<span
									v-if="vend.vendTransactionTotalsJson['current_mth_amount'] > vend.vendTransactionTotalsJson['last_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Higher than last month')"
								>
									<ArrowUpIcon class="h-4 w-4 text-green-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
								<span
									v-else-if="vend.vendTransactionTotalsJson['current_mth_amount'] < vend.vendTransactionTotalsJson['last_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Lower than last month')"
								>
									<ArrowDownIcon class="h-4 w-4 text-red-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
							</div>
							<div class="flex items-center justify-center gap-1">
								<span :class="[vend.is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['last_mth_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								</span>
								<span
									v-if="vend.vendTransactionTotalsJson['last_mth_amount'] > vend.vendTransactionTotalsJson['last_2_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Higher than 2 months ago')"
								>
									<ArrowUpIcon class="h-4 w-4 text-green-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
								<span
									v-else-if="vend.vendTransactionTotalsJson['last_mth_amount'] < vend.vendTransactionTotalsJson['last_2_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Lower than 2 months ago')"
								>
									<ArrowDownIcon class="h-4 w-4 text-red-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
							</div>
							<div class="flex items-center justify-center gap-1">
								<span :class="[vend.is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['last_2_mth_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								</span>
								<span
									v-if="'last_3_mth_amount' in vend.vendTransactionTotalsJson && vend.vendTransactionTotalsJson['last_2_mth_amount'] > vend.vendTransactionTotalsJson['last_3_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Higher than 3 months ago')"
								>
									<ArrowUpIcon class="h-4 w-4 text-green-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
								<span
									v-else-if="'last_3_mth_amount' in vend.vendTransactionTotalsJson && vend.vendTransactionTotalsJson['last_2_mth_amount'] < vend.vendTransactionTotalsJson['last_3_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Lower than 3 months ago')"
								>
									<ArrowDownIcon class="h-4 w-4 text-red-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
							</div>
							<div class="flex items-center justify-center gap-1" v-if="'last_3_mth_amount' in vend.vendTransactionTotalsJson">
								<span :class="[vend.is_active || vend.is_testing ? 'text-gray-800' : 'text-gray-400']">
									{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['last_3_mth_amount']/ (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
								</span>
								<span
									v-if="'last_4_mth_amount' in vend.vendTransactionTotalsJson && vend.vendTransactionTotalsJson['last_3_mth_amount'] > vend.vendTransactionTotalsJson['last_4_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Higher than 4 months ago')"
								>
									<ArrowUpIcon class="h-4 w-4 text-green-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
								<span
									v-else-if="'last_4_mth_amount' in vend.vendTransactionTotalsJson && vend.vendTransactionTotalsJson['last_3_mth_amount'] < vend.vendTransactionTotalsJson['last_4_mth_amount']"
									class="inline-flex items-center justify-center"
									v-tooltip="$t('Lower than 4 months ago')"
								>
									<ArrowDownIcon class="h-4 w-4 text-red-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true" />
								</span>
							</div>
						</div>
						<!-- Avg Mthly Sales $ — true average monthly sales over the
							machine's operating lifetime: lifetime sales
							(vend_records_amount_latest) ÷ months operating, where months
							are counted from begin_date but floored at 2023-01-01. See the
							avgMthlySales() helper for the rationale. This intentionally
							differs from Last30d sales. Rendered outside the calendar-month
							v-if so it shows even when the current_mth_amount split is
							absent. -->
						<hr class="border-t border-gray-300 my-1" />
						<div class="flex items-center justify-center">
							<span :class="[vend.is_active || vend.is_testing ? 'text-gray-800 font-semibold' : 'text-gray-400']">
								{{ operatorCountry.currency_symbol }}{{ avgMthlySales(vend).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
							</span>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="indexType == 'customers' && !roles.includes('operator_driver')">
						<div class="flex flex-col space-y-1 max-w-28 mx-auto">
							<div v-if="vend && vend.lastOpsJobItem" class="flex flex-col space-y-1">
								<span v-if="vend.lastOpsJobItem.sequence" class="font-semibold">
									({{ vend.lastOpsJobItem.sequence }})
								</span>
								<a :href="'/ops-jobs/items/' + vend.lastOpsJobItem.id + '/edit'" v-tooltip="$t('Open this ops job item')">
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900 bg-indigo-300"
									>
										<span class="text-blue-800 underline">
											{{ vend.lastOpsJobItem.ref_id }}
										</span>
									</div>
								</a>
								<span>
									{{ vend.lastOpsJobItem.opsJob.deliveredBy.name }}
								</span>
								<span class="flex flex-col space-y-1">
									<span>
										{{ vend.lastOpsJobItem.opsJob.date_formatted }}
									</span>
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900"
										:class="[(vend.lastOpsJobItem.opsJob.date_diff_count < 1 && vend.lastOpsJobItem.opsJob.date_diff_count > 0) ? 'bg-green-200' : ((vend.lastOpsJobItem.opsJob.date_diff_count > -1 && vend.lastOpsJobItem.opsJob.date_diff_count < 0) ? 'bg-yellow-200' : vend.lastOpsJobItem.opsJob.date_diff_count > 10 ? 'bg-red-300' : '') ]"
										v-if="vend.lastOpsJobItem.opsJob.date_diff_human"
									>
										<span>
											{{ vend.lastOpsJobItem.opsJob.date_diff_human }}
										</span>
									</div>
								</span>
								<span class="flex flex-col space-y-1"
									v-if="vend.lastOpsJobItem.status >= 3"
									:class="[vend.lastOpsJobItem.status == 4 ? 'text-green-700' : (vend.lastOpsJobItem.status == 98 ? 'text-red-700' : '')]"
								>
									<span>
										{{ operatorCountry.currency_symbol }}{{ vend.last_ops_job_amount ? vend.last_ops_job_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
									<span>
										{{ vend.last_ops_job_count ? vend.last_ops_job_count.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
								</span>
								<span>
									{{ operatorCountry.currency_symbol }}{{ vend.last_ops_job_acc_total_amount ? vend.last_ops_job_acc_total_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }} ({{ vend.last_ops_job_acc_total_count ? vend.last_ops_job_acc_total_count.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) : 0 }})
								</span>
								<!-- Stock Action Type Badges -->
								<div
									v-if="vend.lastOpsJobItem.stock_action_type === 'implement_new_mapping'"
									class="flex flex-col items-center mt-1 space-y-0.5"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-purple-100 text-purple-700 border-purple-300">
										{{ $t('Implement New Mapping') }}
									</span>
									<span class="text-[10px] text-purple-600 font-medium leading-tight text-center" v-if="lastJobMappingHas(vend.lastOpsJobItem)">
										{{ lastJobMappingCurrent(vend.lastOpsJobItem) }}
										<span v-if="lastJobMappingUpcoming(vend.lastOpsJobItem)">
											&RightArrow;
											{{ lastJobMappingUpcoming(vend.lastOpsJobItem) }}
										</span>
									</span>
								</div>
								<div
									v-else-if="vend.lastOpsJobItem.stock_action_type === 'return_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-orange-100 text-orange-700 border-orange-300">
										{{ $t('Return Stock') }}
									</span>
								</div>
								<div
									v-else-if="vend.lastOpsJobItem.stock_action_type === 'melted_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-rose-100 text-rose-700 border-rose-300">
										{{ $t('Melted Stock') }}
									</span>
								</div>
							</div>
							<!-- Divider between Last Job and Last 2 Job -->
							<div v-if="vend && vend.lastSecondOpsJobItem" class="border-t border-gray-300 my-2 pt-2"></div>
							<div v-if="vend && vend.lastSecondOpsJobItem" class="flex flex-col space-y-1">
								<span v-if="vend.lastSecondOpsJobItem.sequence" class="font-semibold">
									({{ vend.lastSecondOpsJobItem.sequence }})
								</span>
								<a :href="'/ops-jobs/items/' + vend.lastSecondOpsJobItem.id + '/edit'" v-tooltip="$t('Open this ops job item')">
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900 bg-indigo-300"
									>
										<span class="text-blue-800 underline">
											{{ vend.lastSecondOpsJobItem.ref_id }}
										</span>
									</div>
								</a>
								<span>
									{{ vend.lastSecondOpsJobItem.opsJob.deliveredBy.name }}
								</span>
								<span class="flex flex-col space-y-1">
									<span>
										{{ vend.lastSecondOpsJobItem.opsJob.date_formatted }}
									</span>
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900"
										:class="[(vend.lastSecondOpsJobItem.opsJob.date_diff_count < 1 && vend.lastSecondOpsJobItem.opsJob.date_diff_count > 0) ? 'bg-green-200' : ((vend.lastSecondOpsJobItem.opsJob.date_diff_count > -1 && vend.lastSecondOpsJobItem.opsJob.date_diff_count < 0) ? 'bg-yellow-200' : vend.lastSecondOpsJobItem.opsJob.date_diff_count > 10 ? 'bg-red-300' : '') ]"
										v-if="vend.lastSecondOpsJobItem.opsJob.date_diff_human"
									>
										<span>
											{{ vend.lastSecondOpsJobItem.opsJob.date_diff_human }}
										</span>
									</div>
								</span>
								<span class="flex flex-col space-y-1"
									v-if="vend.lastSecondOpsJobItem.status >= 3"
									:class="[vend.lastSecondOpsJobItem.status == 4 ? 'text-green-700' : (vend.lastSecondOpsJobItem.status == 98 ? 'text-red-700' : '')]"
								>
									<span>
										{{ operatorCountry.currency_symbol }}{{ vend.last_second_ops_job_amount ? vend.last_second_ops_job_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
									<span>
										{{ vend.last_second_ops_job_count ? vend.last_second_ops_job_count.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
								</span>
								<span>
									{{ operatorCountry.currency_symbol }}{{ vend.last_second_ops_job_acc_total_amount ? vend.last_second_ops_job_acc_total_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }} ({{ vend.last_second_ops_job_acc_total_count ? vend.last_second_ops_job_acc_total_count.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) : 0 }})
								</span>
								<!-- Stock Action Type Badges -->
								<div
									v-if="vend.lastSecondOpsJobItem.stock_action_type === 'implement_new_mapping'"
									class="flex flex-col items-center mt-1 space-y-0.5"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-purple-100 text-purple-700 border-purple-300">
										{{ $t('Implement New Mapping') }}
									</span>
									<span class="text-[10px] text-purple-600 font-medium leading-tight text-center" v-if="vend.lastSecondOpsJobItem.vend && (vend.lastSecondOpsJobItem.vend.upcomingProductMapping || (vend.lastSecondOpsJobItem.vend.productMapping && vend.lastSecondOpsJobItem.vend.productMapping.upcomingProductMapping))">
										{{ vend.lastSecondOpsJobItem.vend.productMapping ? vend.lastSecondOpsJobItem.vend.productMapping.name : '' }}
										<!-- Upcoming mapping name links to that mapping in a new tab, same as
										     the "New" badge in the machine column. Deliberately NO class: with
										     Tailwind preflight (a { color: inherit; text-decoration: inherit })
										     an unstyled <a> looks identical to the purple text around it, so
										     this adds the link without changing the appearance. The pointer
										     cursor on hover is the browser default for <a href> and is the only
										     affordance. <template v-else> keeps the plain text when no id. -->
										<span v-if="getUpcomingMappingName(vend.lastSecondOpsJobItem.vend)">
											&RightArrow;
											<a
												v-if="getUpcomingMapping(vend.lastSecondOpsJobItem.vend)?.id"
												:href="'/product-mappings/' + getUpcomingMapping(vend.lastSecondOpsJobItem.vend).id + '/edit'"
												target="_blank"
												:title="$t('Open :name in a new tab', { name: getUpcomingMappingName(vend.lastSecondOpsJobItem.vend) })"
											>{{ getUpcomingMappingName(vend.lastSecondOpsJobItem.vend) }}</a>
											<template v-else>{{ getUpcomingMappingName(vend.lastSecondOpsJobItem.vend) }}</template>
										</span>
									</span>
								</div>
								<div
									v-else-if="vend.lastSecondOpsJobItem.stock_action_type === 'return_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-orange-100 text-orange-700 border-orange-300">
										{{ $t('Return Stock') }}
									</span>
								</div>
								<div
									v-else-if="vend.lastSecondOpsJobItem.stock_action_type === 'melted_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-rose-100 text-rose-700 border-rose-300">
										{{ $t('Melted Stock') }}
									</span>
								</div>
							</div>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="indexType == 'customers' && !roles.includes('operator_driver')">
						<div class="flex flex-col space-y-1 max-w-28 mx-auto">
							<div v-if="vend && vend.nextOpsJobItem" class="flex flex-col space-y-1">
								<span v-if="vend.nextOpsJobItem.sequence && vend.nextOpsJobItem.status < 3" class="font-semibold">
									({{ vend.nextOpsJobItem.sequence }})
								</span>
								<a :href="'/ops-jobs/items/' + vend.nextOpsJobItem.id + '/edit'" v-tooltip="$t('Open this ops job item')">
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900 bg-indigo-300"
									>
										<span class="text-blue-800 underline">
											{{ vend.nextOpsJobItem.ref_id }}
										</span>
									</div>
								</a>
								<span>
									{{ vend.nextOpsJobItem.opsJob.deliveredBy.name }}
								</span>
								<span class="flex flex-col space-y-1">
									<span>
										{{ vend.nextOpsJobItem.opsJob.date_formatted }}
									</span>
									<div
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full text-gray-900"
										:class="[(vend.nextOpsJobItem.opsJob.date_diff_count < 1 &&  vend.nextOpsJobItem.opsJob.date_diff_count > 0) ? 'bg-green-200' : ((vend.nextOpsJobItem.opsJob.date_diff_count > -1 && vend.nextOpsJobItem.opsJob.date_diff_count < 0) ? 'bg-yellow-200' : '') ]"
										v-if="vend.nextOpsJobItem.opsJob.date_diff_human"
									>
										<span>
											{{ vend.nextOpsJobItem.opsJob.date_diff_human }}
										</span>
									</div>
								</span>
								<span class="flex flex-col space-y-1" v-if="vend.nextOpsJobItem.status == 2 && (vend.next_ops_job_amount > 0 || vend.next_ops_job_count > 0)"
									:class="[vend.nextOpsJobItem.status == 4 ? 'text-green-700' : (vend.nextOpsJobItem.status == 98 ? 'text-red-700' : '')]">
									<span>
										{{ operatorCountry.currency_symbol }}{{ vend.next_ops_job_amount ? vend.next_ops_job_amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
									<span>
										{{ vend.next_ops_job_count ? vend.next_ops_job_count.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 0 }}
									</span>
								</span>
								<div class="max-w-24 text-left bg-gray-100 px-1 py-1 rounded break-words shadow text-xs mt-1" v-if="vend.nextOpsJobItem.remarks">
									{{ vend.nextOpsJobItem.remarks }}
								</div>
								<!-- Stock Action Type Badges -->
								<div
									v-if="vend.nextOpsJobItem.stock_action_type === 'implement_new_mapping'"
									class="flex flex-col items-center mt-1 space-y-0.5"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-purple-100 text-purple-700 border-purple-300">
										{{ $t('Implement New Mapping') }}
									</span>
									<span class="text-[10px] text-purple-600 font-medium leading-tight text-center" v-if="vend.nextOpsJobItem.vend && (vend.nextOpsJobItem.vend.upcomingProductMapping || (vend.nextOpsJobItem.vend.productMapping && vend.nextOpsJobItem.vend.productMapping.upcomingProductMapping))">
										{{ vend.nextOpsJobItem.vend.productMapping ? vend.nextOpsJobItem.vend.productMapping.name : '' }}
										<!-- Same as the Last 2 Job block above: unstyled <a> so the link is
										     added without altering the look. See that comment for why. -->
										<span v-if="getUpcomingMappingName(vend.nextOpsJobItem.vend)">
											&RightArrow;
											<a
												v-if="getUpcomingMapping(vend.nextOpsJobItem.vend)?.id"
												:href="'/product-mappings/' + getUpcomingMapping(vend.nextOpsJobItem.vend).id + '/edit'"
												target="_blank"
												:title="$t('Open :name in a new tab', { name: getUpcomingMappingName(vend.nextOpsJobItem.vend) })"
											>{{ getUpcomingMappingName(vend.nextOpsJobItem.vend) }}</a>
											<template v-else>{{ getUpcomingMappingName(vend.nextOpsJobItem.vend) }}</template>
										</span>
									</span>
								</div>
								<div
									v-else-if="vend.nextOpsJobItem.stock_action_type === 'return_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-orange-100 text-orange-700 border-orange-300">
										{{ $t('Return Stock') }}
									</span>
								</div>
								<div
									v-else-if="vend.nextOpsJobItem.stock_action_type === 'melted_stock'"
									class="mt-1"
								>
									<span class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-bold border w-full bg-rose-100 text-rose-700 border-rose-300">
										{{ $t('Melted Stock') }}
									</span>
								</div>
							</div>
							<!-- # of Job Done L30d — sits at the bottom of the Upcoming
								Job column below a divider, mirroring the header label.
								Counts completed ops_job_items for this customer in the
								trailing 30 days. Locale-formatted (no decimals) to follow
								the rest of the index's number formatting. -->
							<hr class="border-t border-gray-300 !mt-5 mb-4" />
							<span :class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'">
								{{ (vend.last_thirty_days_jobs_done_count || 0).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) }}
							</span>
							<!-- Avg $ per Job = L30d stock-in value ÷ # of Job Done L30d.
								Both operands come from the backend already (stock-in value
								is in dollars). Guards against divide-by-zero when no jobs
								were done in the window. Locale currency format to match
								the other money cells on this page. -->
							<span :class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'">
								{{ operatorCountry.currency_symbol }}{{ (vend.last_thirty_days_jobs_done_count > 0 ? (vend.last_thirty_days_stock_in_amount / vend.last_thirty_days_jobs_done_count) : 0).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) }}
							</span>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="indexType === 'customers' && !roles.includes('operator_driver')">
						<span :class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'">
							<div class="flex flex-col space-y-2">
								<span>
									{{ vend.zone_name }}
								</span>
								<div class="flex flex-col space-y-1">
									<span
										v-for="(day, dayIndex) in dayOptions"
										:key="dayIndex"
										v-if="vend.preferred_visit_days_json"
									>
										<span v-if="vend.preferred_visit_days_json[dayIndex - 1] == true" class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800">
											{{ day.value }}
										</span>
									</span>
								</div>
								<span>
									{{ vend.frequency_per_week_status_name }}
								</span>
								<!--
									Ops Note — inline-editable textarea matching the
									Site Note pattern. Edits POST to
									/customers/{id}/update-ops-note and the page only
									reloads the `vends` prop so filters / scroll are
									preserved. The audit line beneath shows who last
									saved it and when, mirroring the Site Note
									footer for consistency. Gated on indexType ===
									'customers' because ops_note + its audit columns
									are only selected on the customers-index path.
								-->
								<!--
									w-28 (7rem) keeps the Ops Note textarea narrow
									so it lines up with the Sat / 1 Time markers
									above it in the Refilling Routes column. We
									intentionally drop the previous min-w-[180px]
									(which made the textarea push the column wide)
									but KEEP the rows=4 + autoGrowTextarea pair so
									the height can still grow with content — that's
									what "height remain" is referring to.
								-->
								<div v-if="indexType === 'customers' && vend.customer_id" class="mt-1 flex flex-col w-[82px]">
									<textarea
										v-model="vend.ops_note"
										@change="onOpsNoteChanged(vend)"
										@input="autoGrowTextarea($event.target)"
										:ref="(el) => autoGrowTextarea(el)"
										rows="4"
										class="text-xs text-gray-700 border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500 p-1 block w-full text-left resize-none overflow-hidden"
										:placeholder="$t('Ops Note')"
									></textarea>
									<span class="text-[10px] text-gray-500 mt-1" v-if="vend.ops_note_updated_by_user">
										{{ vend.ops_note_updated_by_user.name }} ({{ moment(vend.ops_note_updated_at).format('YYMMDD hh:mma') }})
									</span>
								</div>
							</div>
						</span>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<span
							v-if="vend.vendTransactionTotalsJson && 'vend_records_amount_latest' in vend.vendTransactionTotalsJson"
							:class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'"
							>
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['vend_records_amount_latest'] / (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0})}}
							</span>
							<!-- Accumulated VendingEarning — moved here from the Contract Type column.
								Formatted without decimals to match the Lifetime Sales row directly above it. -->
							<span v-if="vend.accumulate_vending_earning_cents != null" :class="vend.accumulate_vending_earning_cents >= 0 ? 'text-emerald-700 font-medium' : 'text-red-700 font-medium'">
								{{ operatorCountry.currency_symbol }}{{ (vend.accumulate_vending_earning_cents / Math.pow(10, operatorCountry.currency_exponent)).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0}) }}
							</span>
							<!-- Section divider — mirrors the <hr> in the TableHead
								between Accumulated VendEarning and Begin Dt so the
								eye reads the contract/date cluster as its own group. -->
							<hr class="border-t border-gray-300 my-2" />
							<span
								v-if="vend.begin_date"
								:class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'"
							>
								{{ vend.begin_date_short }}
							</span>
							<!-- Contract End Date (yymmdd) — moved here from the
								Contract Type column so it sits directly under
								Begin Dt. The auto-renewal icon (green check /
								red cross) travels with it, with an invisible
								left-side spacer to keep the date itself optically
								centered. -->
							<span v-if="vend.contract_until_short" class="text-gray-800 inline-flex items-center justify-center gap-1">
								<span
									v-if="vend.contract_auto_renewal === true || vend.contract_auto_renewal === false"
									class="h-4 w-4 inline-block"
									aria-hidden="true"
								></span>
								<span>{{ vend.contract_until_short }}</span>
								<CheckCircleIcon
									v-if="vend.contract_auto_renewal === true"
									class="h-4 w-4 text-green-600 shrink-0"
									aria-hidden="true"
									v-tooltip="$t('Auto Renewal: Yes')"
								/>
								<XCircleIcon
									v-else-if="vend.contract_auto_renewal === false"
									class="h-4 w-4 text-red-600 shrink-0"
									aria-hidden="true"
									v-tooltip="$t('Auto Renewal: No')"
								/>
							</span>
							<!-- Notice Period — free-text string column (e.g.
								"1 mth"). Renders directly under Contract End Date
								to mirror the header order. Em-dash placeholder when
								the field is blank keeps the column visually
								consistent across rows. -->
							<span
								v-if="vend.contract_notice_period"
								class="text-gray-900"
							>
								{{ vend.contract_notice_period }}
							</span>
							<span v-else class="text-gray-400">—</span>
							<!-- Section divider — mirrors the <hr> in the TableHead
								between Notice Period and Avg Sales/Day. -->
							<hr class="border-t border-gray-300 my-2" />
							<span
							v-if="vend.vendTransactionTotalsJson && 'vend_records_amount_average_day' in vend.vendTransactionTotalsJson"
							:class="[ vend.is_active || vend.is_testing ? getVendRecordsAmountAverageDayClass(vend.vendTransactionTotalsJson['vend_records_amount_average_day']) : 'text-gray-400']"
							>
								{{ operatorCountry.currency_symbol }}{{(vend.vendTransactionTotalsJson['vend_records_amount_average_day'] / (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
							</span>
							<span class="inline-flex items-center justify-center gap-1">
								<span :class="[(vend.is_active || vend.is_testing) && vend.vendTransactionTotalsJson && 'vend_records_amount_average_day' in vend.vendTransactionTotalsJson ? (vend.virtual_vend_records_thirty_days_amount_average >= vend.vendTransactionTotalsJson['vend_records_amount_average_day']/100 ? 'text-green-700' : 'text-red-700') : 'text-gray-400']">
									{{ operatorCountry.currency_symbol }}{{ vend.virtual_vend_records_thirty_days_amount_average.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
								</span>
								<template v-if="(vend.is_active || vend.is_testing) && vend.vendTransactionTotalsJson && 'vend_records_amount_average_day' in vend.vendTransactionTotalsJson">
									<ArrowUpIcon
										v-if="vend.virtual_vend_records_thirty_days_amount_average >= vend.vendTransactionTotalsJson['vend_records_amount_average_day']/100"
										class="h-4 w-4 text-green-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true"
										v-tooltip="$t('Above lifetime daily average')"
									/>
									<ArrowDownIcon
										v-else
										class="h-4 w-4 text-red-600" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round" aria-hidden="true"
										v-tooltip="$t('Below lifetime daily average')"
									/>
								</template>
							</span>
							<!-- Section divider — mirrors the <hr> in the TableHead
								between AvgDailySales (Last30d) and VM Binding
								History. Gated on indexType so the line only
								appears when the block is rendered below. -->
							<hr v-if="indexType === 'customers'" class="border-t border-gray-300 my-2" />
							<!-- VM Binding History — "now" is the machine bound to
								this site today (dated by its bind record; the bind
								log starts partway through the fleet's life, so most
								rows show the machine with no date), "was" is the
								machine it replaced. Plain dark text on purpose — no
								colour coding here. Both come pre-formatted from
								VendController::attachVmBindingHistory. -->
							<div v-if="indexType === 'customers'" class="flex flex-col gap-0.5 text-[11px] leading-tight text-gray-800 break-words whitespace-normal">
								<span v-if="vmBindingLabel(vend.vm_binding_now)">
									{{ $t('now: :machine', { machine: vmBindingLabel(vend.vm_binding_now) }) }}
								</span>
								<span v-if="vmBindingLabel(vend.vm_binding_was)">
									{{ $t('was: :machine', { machine: vmBindingLabel(vend.vm_binding_was) }) }}
								</span>
								<span v-if="!vmBindingLabel(vend.vm_binding_now) && !vmBindingLabel(vend.vm_binding_was)" class="text-gray-400">
									—
								</span>
							</div>
							<!-- Section divider — mirrors the <hr> in the TableHead
								between VM Binding History and Site Tag. -->
							<hr v-if="indexType === 'customers'" class="border-t border-gray-300 my-2" />
							<!-- Site Tag chips — sit under the column's
								AvgDailySales (Last30d) value to match the column
								header's "Site Tag" label. Mirrors the Site
								Summary chip treatment: alternating bg-blue-50 /
								bg-blue-100 with a darker blue-400 border so adjacent
								tags read as distinct chips. break-all wrapping keeps
								long tag names from blowing out the column width. -->
							<div v-if="indexType === 'customers'" class="flex flex-col gap-1 mt-1">
								<span
									v-for="(binding, tagIdx) in (vend.tag_bindings ?? [])"
									:key="binding.id"
									:class="[
										'inline-block w-28 px-2 py-0.5 rounded text-xs font-medium text-blue-900 border border-blue-400 break-words whitespace-normal leading-tight',
										tagIdx % 2 === 0 ? 'bg-blue-50' : 'bg-blue-100',
									]"
								>
									{{ binding.tag?.name }}
								</span>
							</div>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-2">
							<!-- Contract Type -->
							<span v-if="vend.contract_commission_type" class="font-semibold text-gray-800">
								{{ contractTypeLabel(vend.contract_commission_type) }}
								<span v-if="vend.contract_commission_value != null" class="block text-[11px] font-normal text-gray-600">
									<span v-if="['PS','PS+U','PSORU'].includes(vend.contract_commission_type)">
										{{ Number(vend.contract_commission_value) }}%<span
											v-if="vend.contract_commission_value2 != null && ['PS+U','PSORU'].includes(vend.contract_commission_type)"
										>{{ vend.contract_commission_type === 'PSORU' ? ' ' + $t('or') + ' ' : '+' }}{{ operatorCountry.currency_symbol }}{{ Number(vend.contract_commission_value2) }}</span>
									</span>
									<span v-else>
										{{ operatorCountry.currency_symbol }}{{ Number(vend.contract_commission_value).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 2}) }}<span
										v-if="vend.contract_commission_value2 != null && vend.contract_commission_type === 'R+U'"
									> + {{ operatorCountry.currency_symbol }}{{ Number(vend.contract_commission_value2).toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 2}) }}</span>
									</span>
								</span>
								<!-- PS Term only applies to placement-family contracts
									(PS / PS+U / PSORU). Hide it for R, R+U, etc. even if a
									stale ps_term value lingers on the contract. -->
								<span v-if="vend.contract_ps_term != null && ['PS','PS+U','PSORU'].includes(vend.contract_commission_type)" class="block text-[11px] font-normal text-gray-600">
									{{ $t('PS Term: :pct%', { pct: Number(vend.contract_ps_term) }) }}
								</span>
							</span>
							<!-- External Subsidize — number only (label lives in the
								header). Live from the customer's current contract
								(Customer/Edit.vue); dash when the toggle is off. -->
							<span class="text-gray-600">
								<template v-if="extSubCents(vend)">{{ fmtCents(extSubCents(vend)) }}</template><template v-else>—</template>
							</span>
							<!-- Net Loc Fee = Location Fees − Ext Subsidize (number
								only, no conditional coloring). Equals Location Fees
								when no subsidy applies. -->
							<span v-if="vend.location_fees_cents != null" class="text-gray-800">
								{{ fmtCents(netLocFeeCents(vend)) }}
							</span>
							<!-- Section divider — mirrors the <hr> in the
								TableHead between Net Loc Fee and L30d
								GrossEarning. -->
							<hr class="border-t border-gray-300 my-2" />
							<!-- L30d GrossEarning -->
							<span
								v-if="vend.vendTransactionTotalsJson && 'thirty_days_gross_profit' in vend.vendTransactionTotalsJson"
								:class="[vend.vendTransactionTotalsJson['thirty_days_gross_profit'] > 0 ? 'text-green-700' : 'text-red-700']"
							>
								{{ operatorCountry.currency_symbol }}{{ (vend.vendTransactionTotalsJson['thirty_days_gross_profit'] / (Math.pow(10, operatorCountry.currency_exponent))).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
							</span>
							<!-- L30d VendingEarning -->
							<span v-if="vend.thirty_days_vending_earning_cents != null" :class="[vend.thirty_days_vending_earning_cents >= 0 ? 'text-green-700' : 'text-red-700', 'text-base font-bold']">
								{{ operatorCountry.currency_symbol }}{{ (vend.thirty_days_vending_earning_cents / Math.pow(10, operatorCountry.currency_exponent)).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
							</span>
							<!-- Section divider — mirrors the <hr> in the
								TableHead between L30d VendEarning and Loc Grading. -->
							<hr class="border-t border-gray-300 my-2" />
							<!-- Location Grading -->
							<span
								v-if="vend.location_grading_placement || vend.location_grading_access || vend.location_grading_flexibility"
								class="text-gray-700"
								v-tooltip="{ content: $t('Placement / Access / Flexibility'), html: true }"
							>
								{{ vend.location_grading_placement || '-' }}, {{ vend.location_grading_access || '-' }}, {{ vend.location_grading_flexibility || '-' }}
							</span>
							<!--
								Site Note — inline-editable textarea matches the
								Site Summary "Note" row. Saves to the existing
								/customers/{id}/update-notes endpoint and only reloads
								the `vends` prop so filters / scroll are preserved.
								Gated on indexType === 'customers' because notes
								aren't selected on the regular /vends query.

								w-28 (7rem) keeps this textarea narrow so it stays
								within the Loc Grading column header width, matching
								the Ops Note sizing. rows=4 + autoGrowTextarea are
								preserved so the box still expands with content.
							-->
							<div v-if="indexType === 'customers' && vend.customer_id" class="mt-2 flex flex-col w-[82px]">
								<MentionTextarea
									:model-value="vend.notes"
									@update:model-value="vend.notes = $event"
									@change="onNotesChanged(vend)"
									:users="mentionableUsers"
									:rows="4"
									:autogrow="true"
									:placeholder="$t('Cust Notes')"
									textarea-class="text-xs text-gray-700 border border-gray-300 rounded-md shadow-sm focus:ring-blue-500 focus:border-blue-500 p-1 block w-full text-left resize-none overflow-hidden"
								/>
								<span class="text-[10px] text-gray-500 mt-1" v-if="vend.notes_updated_by_user">
									{{ vend.notes_updated_by_user.name }} ({{ moment(vend.notes_updated_at).format('YYMMDD hh:mma') }})
								</span>
							</div>
						</div>
					</TableData>
					<SmartChillerRowCells v-if="isChiller(vend)" part="tail" :vend="vend" :vendIndex="vendIndex" :totalLength="vends.length" page="customers" :indexType="indexType" :isDriver="roles.includes('operator_driver')" :currencySymbol="operatorCountry.currency_symbol" />
					<template v-else>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-1">
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.is_online ? 'bg-green-200' : 'bg-red-200') : 'bg-gray-200 text-gray-400']"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{vend.is_online ? $t('HTTP Online') : $t('HTTP Offline')}}
											</span>
											<span v-if="vend.last_online_at">
													{{ shortTimeAgo(vend.last_online_at) }}
											</span>
									</div>
							</div>
							<!-- Consolidated alerts moved to column 3 -->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.is_mqtt_active ? 'bg-green-200' : 'bg-gray-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.is_mqtt"
							>
									<div class="flex flex-col">
											<span class="font-bold">
												{{vend.is_mqtt_active ? $t('MQTT Online') : $t('MQTT Offline')}}
											</span>
											<span v-if="vend.mqtt_last_updated_at">
													{{ shortTimeAgo(vend.mqtt_last_updated_at) }}
											</span>
									</div>
							</div>
							<!--
								Smart-freezer health (Brian, 2026-09-17): mains, lock link,
								cameras, the controller's alarm bits and the daily self-check,
								from the freezer's own 15-min status — see freezerHealth.js.
							-->
							<template v-if="isFreezer(vend) && (vend.is_active || vend.is_testing)">
								<div
										v-for="badge in freezerHealthBadges(vend.freezer_health)"
										:key="badge.label"
										class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
										:class="badge.cls"
								>
										<div class="flex flex-col">
												<span class="font-bold">{{ badge.label }}</span>
												<span v-if="badge.detail">{{ badge.detail }}</span>
										</div>
								</div>
							</template>
							<!--
								SimCard Package — the data plan the machine's bound SIM
								card sits on (Data Management > SimCard Package, i.e.
								telcos.name), selected via the simcards/telcos joins in
								VendController::indexCustomer. Informational, not a
								status, so it carries no online/offline colouring —
								only the usual dimming when the machine is inactive.
								Hidden entirely when no SIM card is bound.

								The tint is the package's own colour (telcos.color,
								set on Data Management > SimCard Package), applied as
								an inline style because Tailwind purges class names it
								cannot see — see constants/telcoColors.js. A package
								with no colour keeps the blue this badge always had,
								and green / grey / red are not offered as package
								colours precisely because they mean online / N-A /
								offline in this column.
							-->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? '' : 'bg-gray-200 text-gray-400']"
									:style="vend.is_active || vend.is_testing ? telcoBadgeStyle(vend.telco_color) : null"
									v-if="vend.telco_name"
									@mouseenter="loadFieldAudit(vend.vend_id)"
									v-tooltip="{ content: fieldAuditTooltip(vend.vend_id, [{ key: 'simcard_id' }]), html: true }"
							>
									<div class="flex flex-col">
											<span class="font-bold">{{ $t('SimCard Package') }}</span>
											<span>{{ vend.telco_name }}</span>
									</div>
							</div>
							<!-- Internet-link badge moved to the Error column's "SIM Card" block
							     (Daniel, 2026-08-24) — see constants/internetLink.js. -->
							<!--
								Remote Modem — minimal badge, matches HTTP / MQTT styling.
								Modem type, IMEI and Reset button have been moved to
								Vend/Edit.vue (Advance Control) so this column stays
								narrow.

								Always rendered so the column is visually consistent
								across rows. When the vend has no modem unit bound,
								the badge falls back to a gray N/A — same pattern the
								Payment Device column uses for missing parameters.

								Coloring logic when a modem unit IS present mirrors
								HTTP / MQTT badges:
								  - green when modem reports online
								  - red when modem reports offline (last_updated_at present)
								  - gray when N/A (no last_updated_at) or vend inactive

								Source is the flat modem_unit_* columns (see
								VendController::indexCustomer) rather than the old
								`vend.vend.modemUnit` relation, which was always null
								for an unbound machine. modem_unit_last_updated_at
								arrives pre-formatted ("7s ago") from VendResource.
							-->
							<div
								class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
								:class="[
									(vend.is_active || vend.is_testing)
										? (vend.modem_unit_last_updated_at
											? (vend.modem_unit_is_online ? 'bg-green-200' : 'bg-red-200')
											: 'bg-gray-200')
										: 'bg-gray-200 text-gray-400'
								]"
							>
								<div class="flex flex-col">
									<span class="font-bold">{{ $t('Remote Modem') }}</span>
									<template v-if="vend.modem_unit_last_updated_at">
										<span class="font-bold">
											{{ vend.modem_unit_is_online ? $t('Online') : $t('Offline') }}
										</span>
										<span>
											{{ vend.modem_unit_last_updated_at }}
										</span>
									</template>
									<span v-else>
										N/A
									</span>
								</div>
							</div>
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.parameterJson['Sensor'] % 2 == 0 ? 'bg-red-200' : 'bg-green-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.parameterJson && 'Sensor' in vend.parameterJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Product Drop Sensor') }}
											</span>
											<span>
													{{vend.parameterJson['Sensor'] % 2 == 0 ? $t('Disabled') : $t('Enabled')}}
											</span>
									</div>
							</div>

							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.parameterJson['door'] == 'close' ? 'bg-green-200' : 'bg-red-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.parameterJson && vend.parameterJson['door']"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Dispensing Door') }}
											</span>
											<span>
													{{vend.parameterJson['door'] == 'open' ? $t('Open') : $t('Close')}}
											</span>
									</div>
							</div>
							<div
								class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full bg-green-200 text-gray-900"
								v-if="vend.acbVmcPaJson && 'TempLimit' in vend.acbVmcPaJson"
							>
											<div class="flex flex-col">
													<span class="font-bold">
															{{ $t('Temp Limit') }}
													</span>
													<span>
															{{vend.acbVmcPaJson['TempLimit']}}
													</span>
											</div>
							</div>
							<!-- PWRON 1d/2d/3d trend (counts from vend_daily_stats).
							     Coloring (inactive machines stay gray):
							       - 1d: red if 1d > 2d, green if 1d < 2d, black if equal
							       - 2d: red if 2d > 3d, green if 2d < 3d, black if equal
							       - 3d: always black (baseline for comparison)
							     v-if guards the block when the controller hasn't
							     attached the counts (e.g. older /vends path). -->
							<template v-if="vend.pwron_1d_count !== null && vend.pwron_1d_count !== undefined">
								<hr class="border-t border-gray-300 my-2 w-full" />
								<div class="flex justify-center items-center space-x-1 text-sm">
									<span
										:class="
											(vend.is_active || vend.is_testing) ?
											(
												vend.pwron_1d_count > vend.pwron_2d_count ? 'text-red-700' :
												(vend.pwron_1d_count < vend.pwron_2d_count ? 'text-green-700' : 'text-gray-900')
											) :
											'text-gray-400'
										"
									>
										{{ vend.pwron_1d_count }}
									</span>
									<span class="text-gray-400">/</span>
									<span
										:class="
											(vend.is_active || vend.is_testing) ?
											(
												vend.pwron_2d_count > vend.pwron_3d_count ? 'text-red-700' :
												(vend.pwron_2d_count < vend.pwron_3d_count ? 'text-green-700' : 'text-gray-900')
											) :
											'text-gray-400'
										"
									>
										{{ vend.pwron_2d_count }}
									</span>
									<span class="text-gray-400">/</span>
									<span :class="(vend.is_active || vend.is_testing) ? 'text-gray-900' : 'text-gray-400'">
										{{ vend.pwron_3d_count }}
									</span>
								</div>
							</template>
							<!-- MQTT Offline 1d/2d/3d in minutes (vend_daily_stats metric=
							     mqtt_offline_s). Absolute colouring, not trend: <10 green,
							     10-59 amber, 60+ red; inactive machines gray. "–" when the
							     machine sent no link health that day (older build). Shown
							     only once the controller has enriched the fields. -->
							<template v-if="vend.mqtt_offline_1d_s !== undefined">
								<hr class="border-t border-gray-300 my-2 w-full" />
								<div class="flex justify-center items-center space-x-1 text-sm">
									<span
										:class="mqttOfflineClass(vend, vend.mqtt_offline_1d_s)"
										v-tooltip="mqttLinkTooltip(vend)"
									>
										{{ mqttOfflineMinutes(vend.mqtt_offline_1d_s) }}
									</span>
									<span class="text-gray-400">/</span>
									<span :class="mqttOfflineClass(vend, vend.mqtt_offline_2d_s)">
										{{ mqttOfflineMinutes(vend.mqtt_offline_2d_s) }}
									</span>
									<span class="text-gray-400">/</span>
									<span :class="mqttOfflineClass(vend, vend.mqtt_offline_3d_s)">
										{{ mqttOfflineMinutes(vend.mqtt_offline_3d_s) }}
									</span>
								</div>
							</template>
							<!-- Unsent Sales: count · age of the oldest (vend_daily_stats
							     metric=trade_queue / trade_queue_age_s, today's latest reading). -->
							<template v-if="vend.trade_queue !== undefined">
								<hr class="border-t border-gray-300 my-2 w-full" />
								<div class="flex justify-center items-center space-x-1 text-sm">
									<span :class="tradeQueueClass(vend)" v-tooltip="tradeQueueTooltip(vend)">
										{{ tradeQueueLabel(vend) }}
									</span>
								</div>
							</template>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="!roles.includes('operator_driver')">
						<div class="flex flex-col space-y-1">
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.acbVmcPaJson['QRCode'] == 1 ? 'bg-green-200' : 'bg-gray-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.acbVmcPaJson && 'QRCode' in vend.acbVmcPaJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Keypad QR Code') }}
											</span>
											<span>
													{{vend.acbVmcPaJson['QRCode'] == 1 ? $t('Enabled') : $t('Disabled')}}
											</span>
									</div>
							</div>
							<!--
								Modem — short alias of the directly-bound modem
								type ("Modem Model" field), sourced from
								modem_types.alias (exposed through VendResource as
								modem_type_alias). The modem unit's online state and
								last-seen live on the Machine Status column's
								"Remote Modem" badge, not here (Brian, 2026-09-12).

								Always rendered so the Payment Device column lines
								up across rows. Colour is kept in sync with the
								MQTT badge in the Machine Status column: green when
								the vend is MQTT-active, gray otherwise — never red,
								same as MQTT. Machines without MQTT fall back to the
								HTTP online flag.
							-->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[
										(vend.is_active || vend.is_testing)
											? ((vend.is_mqtt ? vend.is_mqtt_active : vend.is_online) ? 'bg-green-200' : 'bg-gray-200')
											: 'bg-gray-200 text-gray-400'
									]"
							>
									<div class="flex flex-col">
										<span class="font-bold">
											{{ $t('Modem') }}
										</span>
										<span>
											{{ vend.modem_type_alias ? vend.modem_type_alias : 'N/A' }}
										</span>
									</div>
							</div>
							<!--
								LCD Monitor — short label sourced from
								Vend::LCD_MONITOR_SHORT_MAPPINGS (exposed through
								VendResource as `lcd_monitor_short`). Always rendered
								so the Payment Device column lines up across rows.

								Two paths produce an "N/A" display: the vend has no
								lcd_monitor_id bound, OR the user explicitly bound it
								to mapping id 99 (which the mapping itself labels
								'N/A'). Both should render the badge in the same
								Bill-Acceptor-style gray — bg-gray-200 with default
								dark text when the vend is active, dimmed only when
								the vend itself is inactive.
							-->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[
										(vend.vend && vend.vend.lcd_monitor_short && vend.vend.lcd_monitor_short !== 'N/A')
											? ((vend.is_active || vend.is_testing) ? 'bg-green-200' : 'bg-gray-200 text-gray-400')
											: ((vend.is_active || vend.is_testing) ? 'bg-gray-200' : 'bg-gray-200 text-gray-400'),
										railIdle(vend, 'qr') ? RAIL_IDLE_FRAME + ' cursor-pointer' : ''
									]"
									v-tooltip="railIdle(vend, 'qr') ? { content: railIdleTooltip(vend, 'qr'), html: true } : null"
									@click="openRailTransactions(vend, 'qr')"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('LCD Monitor') }}
											</span>
											<span>
													{{ vend.vend && vend.vend.lcd_monitor_short ? vend.vend.lcd_monitor_short : 'N/A' }}
											</span>
											<a v-if="railIdle(vend, 'qr')" :href="railTransactionsUrl(vend, 'qr')" target="_blank" rel="noopener" @click.stop
													class="mt-0.5 inline-flex items-center justify-center whitespace-nowrap rounded-full bg-red-600 px-1.5 text-[10px] font-semibold text-white hover:bg-red-700">
													{{ railIdleShort(vend, 'qr') }} ↗
											</a>
									</div>
							</div>
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.parameterJson['BILLStat'] == 3 ? 'bg-green-200' : (vend.parameterJson['BILLStat'] == 1 ? 'bg-red-200' : 'bg-gray-200')) : 'bg-gray-200 text-gray-400']"
									v-if="vend.parameterJson && 'BILLStat' in vend.parameterJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Bill Acceptor') }}
											</span>
											<span>
													{{vend.parameterJson['BILLStat'] == 3 ? $t('Active') : (vend.parameterJson['BILLStat'] == 1 ? $t('Inactive') : 'NA') }}
											</span>
									</div>
							</div>
							<!-- <div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.acbVmcPaJson['BILL_MFG'] ? 'bg-green-200' : 'bg-gray-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.acbVmcPaJson && 'BILL_MFG' in vend.acbVmcPaJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													Bill Mfg
											</span>
											<span>
													{{vend.acbVmcPaJson['BILL_MFG'] ? vend.acbVmcPaJson['BILL_MFG'] : 'NA' }}
											</span>
									</div>
							</div> -->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.parameterJson['CHGEStat'] == 3 ? 'bg-green-200' : (vend.parameterJson['CHGEStat'] == 1 ? 'bg-red-200' : 'bg-gray-200')) : 'bg-gray-200 text-gray-400']"
									v-if="vend.parameterJson && 'CHGEStat' in vend.parameterJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Coin Acceptor') }}
											</span>
											<span>
													{{vend.parameterJson['CHGEStat'] == 3 ? $t('Active') : (vend.parameterJson['CHGEStat'] == 1 ? $t('Inactive') : 'NA') }}
											</span>
									</div>
							</div>
							<div
							class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full cursor-pointer hover:ring-2 hover:ring-blue-400 transition"
							:class="[vend.is_active || vend.is_testing ? (vend.parameterJson['CoinCnt'] > COIN_FLOAT_LOW_THRESHOLD ? 'bg-green-200' : 'bg-red-200') : 'bg-gray-200 text-gray-400', railIdle(vend, 'cash') ? RAIL_IDLE_FRAME : '']"
							v-if="vend.parameterJson && vend.parameterJson['CoinCnt']"
							@click.stop="onCoinFloatClicked(vend)"
							v-tooltip="railIdle(vend, 'cash') ? { content: railIdleTooltip(vend, 'cash') + '<div class=&quot;mt-1 opacity-80&quot;>' + $t('Click the badge for the 14-day coin float history; the red tag opens the transactions.') + '</div>', html: true } : null"
							:title="railIdle(vend, 'cash') ? null : $t('Click to view 14-day coin float change history')"
							>
									<div class="flex flex-col">
											<span class="font-bold underline decoration-dotted">
													{{ $t('Coin Float') }}
											</span>
											<span>
													{{(vend.parameterJson['CoinCnt']/ (Math.pow(10, operatorCountry.currency_exponent))).toFixed(2)}}
											</span>
											<a v-if="railIdle(vend, 'cash')" :href="railTransactionsUrl(vend, 'cash')" target="_blank" rel="noopener" @click.stop
													class="mt-0.5 inline-flex items-center justify-center whitespace-nowrap rounded-full bg-red-600 px-1.5 text-[10px] font-semibold text-white no-underline hover:bg-red-700">
													{{ railIdleShort(vend, 'cash') }} ↗
											</a>
									</div>
							</div>
							<!-- <div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full bg-green-200 text-gray-800"
									v-if="vend.acbVmcPaJson && 'CoinLimit' in vend.acbVmcPaJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													Coin Limit
											</span>
											<span>
													{{vend.acbVmcPaJson['CoinLimit']}}
											</span>
									</div>
							</div> -->
							<!-- <div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.acbVmcPaJson['COIN_MFG'] ? 'bg-green-200' : 'bg-gray-200') : 'bg-gray-200 text-gray-400']"
									v-if="vend.acbVmcPaJson && 'COIN_MFG' in vend.acbVmcPaJson"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													Coin Mfg
											</span>
											<span>
													{{vend.acbVmcPaJson['COIN_MFG'] ? vend.acbVmcPaJson['COIN_MFG'] : 'NA' }}
											</span>
									</div>
							</div> -->
							<!-- Card Terminal (merged from former Cashless Status + Cashless Mfg badges):
								 user-defined value from vends.card_terminal_id -> card_terminals.name.
								 Green when set, gray "N/A" when null. -->
							<div
									class="inline-flex justify-center items-center rounded px-1.5 py-0.5 text-xs font-medium border min-w-full"
									:class="[vend.is_active || vend.is_testing ? (vend.card_terminal_name ? 'bg-green-200' : 'bg-gray-200') : 'bg-gray-200 text-gray-400', railIdle(vend, 'card') ? RAIL_IDLE_FRAME + ' cursor-pointer' : '']"
									@mouseenter="loadFieldAudit(vend.vend_id)"
									@click="openRailTransactions(vend, 'card')"
									v-tooltip="{ content: (railIdle(vend, 'card') ? railIdleTooltip(vend, 'card') + '<hr class=&quot;my-1.5 opacity-30&quot;>' : '') + fieldAuditTooltip(vend.vend_id, [{ key: 'card_terminal_id', label: $t('Company') }, { key: 'card_terminal_unit_id', label: $t('Terminal ID') }]), html: true }"
							>
									<div class="flex flex-col">
											<span class="font-bold">
													{{ $t('Card Terminal') }}
											</span>
											<span>
													{{ vend.card_terminal_name ? vend.card_terminal_name : 'N/A' }}
											</span>
											<!-- A bound T05's link as Payrallel last saw it; opens its online history (Brian, 2026-11-19). -->
											<T05StatusPill v-if="vend.t05_status" :status="vend.t05_status" @open="t05History = { vend_id: vend.vend_id, code: vend.code }" />
											<a v-if="railIdle(vend, 'card')" :href="railTransactionsUrl(vend, 'card')" target="_blank" rel="noopener" @click.stop
													class="mt-0.5 inline-flex items-center justify-center whitespace-nowrap rounded-full bg-red-600 px-1.5 text-[10px] font-semibold text-white hover:bg-red-700">
													{{ railIdleShort(vend, 'card') }} ↗
											</a>
											<!-- The TID fitted today voids a failed vend by itself
													 (card_terminal_units.is_will_auto_refund, seeded from the partner
													 workbook). Shown ONLY for a Yes terminal — No and unknown are the
													 ordinary case and carry no badge. -->
											<span v-if="vend.card_terminal_will_auto_refund === true"
													class="mt-0.5 inline-flex items-center justify-center whitespace-nowrap rounded-full bg-green-100 px-1.5 text-[10px] font-semibold text-green-800"
													:title="$t('Terminal :id — voids a failed single-item sale by itself. This is what the TERMINAL does in general, not a statement about this sale — whether THIS one was refunded is on Sales Transactions.', { id: vend.card_terminal_unit_id })">
													{{ $t('Auto refund') }}
											</span>
									</div>
							</div>
							<!-- Touch screen and cashless rates by transaction count, L30d → today (Brian, 2026-10-22/23). -->
							<TrendSparkline
								v-if="hasRate(totalsOf(vend).touch_usage, 'touch')"
								:title="$t('Touch screen')"
								:hint="$t('Transactions made on the touch screen ÷ all transactions')"
								:points="ratePoints(totalsOf(vend).touch_usage, 'touch')"
							/>
							<TrendSparkline
								v-if="hasRate(totalsOf(vend).cashless_usage, 'cashless')"
								:title="$t('Cashless')"
								:hint="$t('Transactions paid any way but cash ÷ all paid transactions')"
								:points="ratePoints(totalsOf(vend).cashless_usage, 'cashless')"
							/>
						</div>
					</TableData>
					<TableData :currentIndex="vendIndex" :totalLength="vends.length" inputClass="text-center" v-if="indexType === 'customers' && !roles.includes('operator_driver')">
						<span :class="vend.is_active || vend.is_testing ? 'text-gray-900' : 'text-gray-400'">
							<div class="flex flex-col space-y-2">
								<span class="flex flex-col space-y-1">
									<span>
										{{ vend.operator_code }}
									</span>
									<span>
										{{ vend.account_manager_name }}
									</span>
									<span>
										{{ vend.location_type_name }}
									</span>
									<!-- Section divider — mirrors the <hr> in the
										TableHead between Location and VMC Board,
										separating the operator/location cluster
										from the hardware-version cluster. -->
									<hr class="border-t border-gray-300 my-2" />
									<span class="text-blue-600" v-if="vend.acbVmcPaJson && 'VMC_MDL' in vend.acbVmcPaJson">
											{{ vend.acbVmcPaJson['VMC_MDL'] }}
									</span>
									<span class="text-blue-600">
										{{ vend.parameterJson && vend.parameterJson['Ver'] ? vend.parameterJson['Ver'].toString(16) : null }}
									</span>
									<span class="text-gray-900" v-if="vend.apkVerJson && 'deviceType' in vend.apkVerJson">
											{{ vend.apkVerJson['deviceType'] }}
									</span>
									<!-- Reported APK version. Merged server-side from BOTH
										report channels (PWRON frame + OTA check-in) by
										App\ValueObjects\ReportedApkVersion, so machines that
										only ever OTA - the smart freezers - show a version
										here instead of a blank. build_time is frame-only;
										checked_in_at is filled for the OTA-only case. -->
									<span class="text-gray-900" v-if="vend.apkVersion && vend.apkVersion.code">
										{{ $t('Apk: :code', { code: vend.apkVersion.code }) }}
										<span v-if="vend.apkVersion.build_time">
												{{ moment(new Date(vend.apkVersion.build_time)).format('YYMMDD HH:mm:ss')  }}
										</span>
										<span v-else-if="vend.apkVersion.checked_in_at" class="text-gray-500" :title="$t('Reported by OTA check-in at :time', { time: vend.apkVersion.checked_in_at })">
												OTA {{ vend.apkVersion.checked_in_at }}
										</span>
									</span>
									<span class="text-green-600" v-if="vend.acbVmcPaJson && 'ACBVer' in vend.acbVmcPaJson">
										{{ vend.acbVmcPaJson['ACBVer'] }}
									</span>
								</span>
								<!-- Newest View Screen picture (auto 07:00 / 17:00 or a click; attachLatestScreenshot),
									replacing the old Machine status badge (Brian, 2026-10-16). Click to enlarge. -->
								<button
									v-if="vend.latest_screenshot"
									type="button"
									class="flex flex-col items-center self-center rounded border border-gray-200 p-0.5 hover:border-sky-500"
									v-tooltip="vend.latest_screenshot.auto ? $t('Machine screen :time (auto) - click to enlarge', { time: vend.latest_screenshot.captured_at }) : $t('Machine screen :time - click to enlarge', { time: vend.latest_screenshot.captured_at })"
									@click="screenPreview = { url: vend.latest_screenshot.url, title: $t('Machine Screen - #:code - :time', { code: vendCodeLabel(vend), time: vend.latest_screenshot.captured_at }) }"
								>
									<img :src="vend.latest_screenshot.url" loading="lazy" :alt="$t('Machine screen')" class="h-16 w-auto rounded" />
									<span class="text-[10px] text-gray-500">{{ moment(vend.latest_screenshot.captured_at).format('YYMMDD HH:mm') }}</span>
								</button>

				</div>
			</span>
		</TableData>
					</template>
				</tr>
				<tr v-if="!vends.data.length">
					<td colspan="24" class="relative whitespace-nowrap py-4 pr-4 pl-3 text-sm font-medium sm:pr-6 lg:pr-8 text-center">
							{{ $t('No Results Found') }}
					</td>
				</tr>
			</tbody>
		</table>
		<!-- Inside the box: below it, its height would push the box's top off the screen. -->
		<Paginator class="py-14" v-if="vends.data.length && hasSearched" :links="vends.links" :meta="vends.meta"></Paginator>
	</div>
	</div>
	</div>
	</div>
	<div v-if="!hasSearched && !attention.rows && !attention.loading" class="mt-6 rounded-lg border border-dashed border-gray-300 bg-white px-6 py-12 text-center text-gray-500">
		{{ $t('Use the available filters and click') }} <span class="font-semibold">{{ $t('Search') }}</span> {{ $t('to load customer vending data.') }}
	</div>
	<T05HistoryModal :open="!!t05History" :vend="t05History" @close="t05History = null" />
	<ImagePreviewModal
		:open="!!screenPreview"
		:url="screenPreview ? screenPreview.url : ''"
		:title="screenPreview ? screenPreview.title : ''"
		@close="screenPreview = null"
	/>
	<ChannelOverview
		v-if="showChannelOverviewModal"
		:productOptions="productOptions"
	:vend="vend"
	:showModal="showChannelOverviewModal"
	@modalClose="onChannelOverviewClosed"
>
</ChannelOverview>
<SmartFreezerChannelOverview
	v-if="showSmartChannelOverviewModal"
	:vend="vend"
	:showModal="showSmartChannelOverviewModal"
	@modalClose="onSmartChannelOverviewClosed"
>
</SmartFreezerChannelOverview>
<SmartChillerChannelOverview
	v-if="showChillerChannelOverviewModal"
	:vend="vend"
	:showModal="showChillerChannelOverviewModal"
	@modalClose="onChillerChannelOverviewClosed"
>
</SmartChillerChannelOverview>
<Create
	v-if="showCreateModal"
	:showModal="showCreateModal"
	:permissions="permissions"
	:type="type"
	@modalClose="onCreateModalClose"
>
</Create>
<Form
	v-if="showEditModal"
	:vend="vend"
	:type="type"
	:showModal="showEditModal"
	:permissions="permissions"
	@modalClose="onModalClose"
>
</Form>
<PickList
	v-if="showPickListModal"
	:pickLists="pickLists"
	:showModal="showPickListModal"
	@modalClose="onPickListModalClose"
>
</PickList>
<!-- <ProductAvailability
v-if="showProductAvailabilityModal"
:products="productOptions"
:showModal="showProductAvailabilityModal"
@modalClose="onProductAvailabilityModalClose"
@productUpdated="refreshProductOptions"
>
</ProductAvailability> -->
<AssignJob
v-if="showAssignJobModal"
:driverOptions="driverOptions"
:showModal="showAssignJobModal"
@modalClose="onAssignJobModalClose"
@jobAssigned="onJobAssigned"
:vends="selectedVends"
>
</AssignJob>
<MapMarker
v-if="showMapMarkerModal"
:customers="customerModel"
:api-key="mapApiKey"
:showModal="showMapMarkerModal"
@modalClose="onMapMarkerModalClose"
>
</MapMarker>

<!-- Coin Float history pop-up. Self-contained overlay (no shared Modal dep):
     opens on the Coin Float badge, lazy-loads 14 days of change events, shows
     the latest 20 in a table and exports the full window as CSV. -->
<div
	v-if="showCoinFloatModal"
	class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
	@click.self="onCoinFloatModalClose"
>
	<div class="bg-white rounded-lg shadow-xl w-full max-w-2xl max-h-[85vh] flex flex-col">
		<div class="flex items-center justify-between border-b px-5 py-3">
			<div>
				<h3 class="text-base font-semibold text-gray-800">
					{{ $t('Coin Float History') }}
					<span class="text-gray-500 font-normal">— {{ $t('Machine :code', { code: vendCodeLabel(coinFloatVend) }) }}</span>
				</h3>
				<p class="text-xs text-gray-500">{{ $t('Latest 20 changes shown · last 14 days · :currency', { currency: operatorCountry.currency_symbol }) }}</p>
			</div>
			<button class="text-gray-400 hover:text-gray-700 text-xl leading-none" @click="onCoinFloatModalClose">&times;</button>
		</div>

		<div class="px-5 py-3 overflow-y-auto">
			<div v-if="coinFloatLoading" class="py-10 text-center text-gray-500 text-sm">{{ $t('Loading…') }}</div>
			<div v-else-if="coinFloatError" class="py-10 text-center text-red-600 text-sm">
				{{ coinFloatError }}
			</div>
			<div v-else-if="!coinFloatLogs.length" class="py-10 text-center text-gray-500 text-sm">
				{{ $t('No coin float changes recorded in the last 14 days.') }}
			</div>
			<table v-else class="w-full text-xs">
				<thead>
					<tr class="text-left text-gray-500 border-b">
						<th class="py-1.5 pr-2 font-semibold">{{ $t('Date / Time') }}</th>
						<th class="py-1.5 px-2 font-semibold text-right">{{ $t('Coin Float') }}</th>
						<th class="py-1.5 px-2 font-semibold text-right">{{ $t('Change') }}</th>
						<th class="py-1.5 pl-2 font-semibold">{{ $t('Coin Acceptor') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in coinFloatLogs.slice(0, 20)" :key="row.id" class="border-b last:border-0">
						<td class="py-1.5 pr-2 tabular-nums text-gray-700">{{ formatCoinFloatTime(row.created_at) }}</td>
						<td class="py-1.5 px-2 text-right tabular-nums font-medium">{{ coinFloatDisplay(row.coin_cnt) }}</td>
						<td
							class="py-1.5 px-2 text-right tabular-nums"
							:class="row.delta === null ? 'text-gray-400' : (row.delta >= 0 ? 'text-green-700' : 'text-red-700')"
						>{{ coinFloatDelta(row.delta) }}</td>
						<td class="py-1.5 pl-2">{{ row.coin_stat == 3 ? $t('Active') : (row.coin_stat == 1 ? $t('Inactive') : 'NA') }}</td>
					</tr>
				</tbody>
			</table>
		</div>

		<div class="flex items-center justify-between border-t px-5 py-3">
			<span class="text-xs text-gray-500">{{ $t(':count change(s) in window', { count: coinFloatLogs.length }) }}</span>
			<div class="flex gap-2">
				<button
					class="px-3 py-1.5 text-xs rounded border border-gray-300 text-gray-700 hover:bg-gray-50"
					@click="onCoinFloatModalClose"
				>{{ $t('Close') }}</button>
				<button
					class="px-3 py-1.5 text-xs rounded bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
					:disabled="!coinFloatLogs.length"
					@click="exportCoinFloatCsv"
				>{{ $t('Export CSV (14 days)') }}</button>
			</div>
		</div>
	</div>
</div>
</BreezeAuthenticatedLayout>
</template>

<style setup>
/* PERF (scroll): when "All" is selected the table can hold thousands of very
   heavy rows (each row inlines a per-channel <li> grid). content-visibility
   lets the browser skip layout/paint for rows that are off-screen, so
   scrolling stays smooth instead of repainting the whole tree.
   - contain-intrinsic-size reserves an estimated row height so the scrollbar
     and row positions stay stable; the `auto` keyword makes the browser
     remember each row's real height once it has been rendered.
   - Only <tbody> rows get this; <thead> stays fully rendered so its
     fixed-width header cells keep the column widths anchored (no jitter). */
.cv-row {
	content-visibility: auto;
	contain-intrinsic-size: auto 480px;
}
/* The header: tight gaps and small info icons, so a machine's row starts near the top of the box. */
.ops-head th {
	padding: 4px 3px !important;
	line-height: 1.15;
}
.ops-head .space-y-2 > * + * {
	margin-top: 3px !important;
}
.ops-head hr {
	margin-top: 2px !important;
	margin-bottom: 2px !important;
}
.ops-head svg.text-sky-500 {
	width: 14px;
	height: 14px;
	min-width: 14px;
	padding-left: 2px;
}
/* PERF (scroll): the shared TableHead applies `backdrop-blur-3xl` + a
   translucent bg to the sticky header. A backdrop-filter re-samples and
   re-blurs everything behind it on EVERY scroll frame as rows pass under
   the header — across a full-width header that is the dominant scroll cost.
   Scoped to this page's table only (via .cv-scroll), so the shared
   component and every other table that uses it are untouched. We drop the
   blur and make the header opaque (visually near-identical, just not
   see-through). */
.cv-scroll thead th {
	-webkit-backdrop-filter: none !important;
	backdrop-filter: none !important;
}
.cv-scroll thead th.bg-opacity-75 {
	--tw-bg-opacity: 1 !important;
	background-color: rgb(249 250 251) !important; /* solid gray-50 */
}
.quick-look
{
-webkit-border-horizontal-spacing: 0px;
-webkit-border-image: none;
-webkit-border-vertical-spacing: 0px;
border-bottom-color: white;
border-bottom-left-radius: 3px;
border-bottom-right-radius: 3px;
border-bottom-style: none;
border-width: 0px;
border-collapse: separate;
border-left-color: white;
border-left-style: none;
border-right-color: white;
border-right-style: none;
border-top-color: white;
border-top-left-radius: 3px;
border-top-right-radius: 3px;
border-top-style: none;
line-height: 14px;
max-width: none;
text-align: left;
vertical-align: baseline;
white-space: nowrap;
padding:5px;
margin:3px;
display:block;
float:left;
/* width:170px; */
font-size:13px;
}
</style>

<script setup>
	import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
	import Button from '@/Components/Button.vue';
	import DatePicker from '@/Components/DatePicker.vue';
	import Paginator from '@/Components/Paginator.vue';
	import ImagePreviewModal from '@/Components/ImagePreviewModal.vue';
	import T05StatusPill from '@/Components/T05StatusPill.vue';
	import T05HistoryModal from '@/Components/T05HistoryModal.vue';
	// import ProductAvailability from '@/Pages/Vend/ProductAvailability.vue';
	import SearchInput from '@/Components/SearchInput.vue';
	import MultiSelect from '@/Components/MultiSelect.vue';
import OperatorFilter from '@/Components/OperatorFilter.vue';
	import MentionTextarea from '@/Components/MentionTextarea.vue';
	import { ArrowDownTrayIcon, ArrowUpIcon, ArrowDownIcon, ChevronDoubleDownIcon, ChevronDoubleUpIcon, EllipsisHorizontalCircleIcon, ExclamationCircleIcon, ExclamationTriangleIcon, MagnifyingGlassIcon, BackspaceIcon, PlayCircleIcon, ClipboardDocumentCheckIcon, MapPinIcon, CheckCircleIcon, XCircleIcon } from '@heroicons/vue/20/solid';
	import TableHead from '@/Components/TableHead.vue';
	import TableData from '@/Components/TableData.vue';
	import SmartChillerRowCells from '@/Components/SmartChillerRowCells.vue';
	import CriticalAttentionPanel from '@/Components/OpsDashboard/CriticalAttentionPanel.vue';
	import TrendSparkline from '@/Components/OpsDashboard/TrendSparkline.vue';
	import { ratePoints, hasRate, happyHourQtyPoints } from '@/composables/opsTrendPoints';
	import TableHeadSort from '@/Components/TableHeadSort.vue';
	import SingleSortItem from '@/Components/SingleSortItem.vue';
	import { ref, computed, onMounted, defineAsyncComponent, watch, nextTick } from 'vue';
	import { router, Link, Head, usePage } from '@inertiajs/vue3';
	import { useStorage } from '@vueuse/core';
	import { hiplDefaultOperators } from '@/constants/defaultOperators';
	import { Dropdown, Tooltip, Menu, vTooltip } from 'floating-vue';
	import moment from 'moment';
	import axios from 'axios';
	import { COIN_FLOAT_LOW_THRESHOLD } from '@/constants/vendThresholds';
	import { internetLinkTitle, signalBars, signalBadgeClass } from '@/constants/internetLink';
	import { telcoBadgeStyle } from '@/constants/telcoColors';
	import { freezerHealthBadges } from '@/support/freezerHealth';
	import { vendCodeLabel } from '@/utils/vendCode';
	import { t, tc, tk } from '@/i18n';

	const AssignJob = defineAsyncComponent(() => import('@/Pages/Vend/AssignJob.vue'));
	const ChannelOverview = defineAsyncComponent(() => import('@/Pages/Vend/ChannelOverview.vue'));
	const SmartFreezerChannelOverview = defineAsyncComponent(() => import('@/Pages/Vend/SmartFreezerChannelOverview.vue'));
	const SmartChillerChannelOverview = defineAsyncComponent(() => import('@/Pages/Vend/SmartChillerChannelOverview.vue'));
	const Create = defineAsyncComponent(() => import('@/Pages/Vend/Create.vue'));
	const Form = defineAsyncComponent(() => import('@/Pages/Vend/Form.vue'));
	const MapMarker = defineAsyncComponent(() => import('@/Components/MapMarker.vue'));
	const PickList = defineAsyncComponent(() => import('@/Pages/Vend/PickList.vue'));

	const props = defineProps({
			autoLoad: Boolean,
			cardTerminalOptions: [Array, Object],
			// 5-value Site Status options ([{id, name}, ...]) — only used
			// on the customers view. Server passes STATUSES_MAPPING + an "All"
			// sentinel.
			customerStatuses: Array,
			cmsEndpoint: String,
			constTempError: Number,
			dayOptions: [Array, Object],
			deliveryPlatformOptions: [Array, Object],
			deviceTypes: [Array, Object],
			driverOptions: Object,
			frequencyPerWeekOptions: [Array, Object],
			indexType: String,
			// "LCD Monitor" filter options — Vend::LCD_MONITOR_SHORT_MAPPINGS
			// ({id: shortLabel}), the same strings the LCD Monitor badge shows.
			lcdMonitorOptions: [Array, Object],
			// "Modem" filter options — modem_types, labelled by alias to match
			// the Modem badge.
			modemTypeOptions: Object,
			// Pre-Search aggregate cards — backend-computed over ALL rows
			// matching the filters (not capped by itemPerPage). Only set on
			// the initial non-autoload load; null after a Search, at which
			// point the cards fall back to the page-scoped totals/currentStats.
			// Shape: { vmCount, totals: {...}, current: {...} }.
			initialStats: Object,
			machineAlerts: Object,
			locationTypeOptions: Object,
			// Same-operator users for the Site Note @-mention dropdown — same
			// prop and shape as Customer/Summary.vue.
			mentionableUsers: { type: Array, default: () => [] },
			mapApiKey: String,
			nextDeliveryDriverOptions: [Array, Object],
			operatorOptions: Object,
			productMappingOptions: Object,
			// Active mappings (+ any still bound as an upcoming) for the
			// "Upcoming Mapping" filter. See VendController::indexCustomer.
			upcomingProductMappingOptions: Object,
			productOptions: Object,
			sellingPriceTypeOptions: [Array, Object],
			// "SimCard Package" filter options (the telcos table, renamed in
			// the UI). Shape: { data: [{id, name}] }.
			telcoOptions: Object,
			totals: [Array, Object],
			vends: Object,
			vendChannelErrors: Object,
			vendConfigOptions: Object,
			vendContractOptions: Object,
			vendModelOptions: Object,
			vendPrefixOptions: Object,
			zoneOptions: Object,
	})

	// Number of machines (VMs) backing the "Avg/VM" figure on the L30d
	// aggregate cards. The totals are summed over the rows on the current
	// page, so the per-machine average divides by the row count. Guard against
	// 0 so the cards never render NaN/Infinity before a search returns rows.
	// ── MQTT link health (vend_daily_stats via RecordVendLinkHealth) ─────────
	// null = the machine sent no link health that day (build older than big 306 /
	// small v14). Shown as "–", never as 0 — a machine that cannot measure its
	// link must not look healthy.
	function mqttOfflineMinutes(seconds) {
		return seconds === null || seconds === undefined ? '–' : Math.round(seconds / 60);
	}

	function mqttOfflineClass(vend, seconds) {
		if (!(vend.is_active || vend.is_testing) || seconds === null || seconds === undefined) {
			return 'text-gray-400';
		}
		if (seconds >= 3600) return 'text-red-700 font-semibold';
		if (seconds >= 600) return 'text-amber-600';
		return 'text-green-700';
	}

	function mqttLinkTooltip(vend) {
		if (vend.mqtt_offline_1d_s === null || vend.mqtt_offline_1d_s === undefined) {
			return t('No link health reported today (build older than big 306 / small v14, or no heartbeat yet).');
		}
		return t('Today: :drops drops · :recycles client recycles · :fails failed connects', { drops: vend.mqtt_drops_1d ?? 0, recycles: vend.mqtt_recycles_1d ?? 0, fails: vend.mqtt_conn_fails_1d ?? 0 });
	}

	// ── Unsent sales (vend_daily_stats via RecordVendTradeQueue) ────────────
	// null = no reading today (build older than big 307 / small v15): "–", never 0.
	function tradeQueueAge(seconds) {
		if (!seconds) return '';
		if (seconds < 3600) return `${Math.max(1, Math.round(seconds / 60))}m`;
		if (seconds < 86400) return `${Math.round(seconds / 3600)}h`;
		return `${Math.round(seconds / 86400)}d`;
	}

	function tradeQueueLabel(vend) {
		if (vend.trade_queue === null || vend.trade_queue === undefined) return '–';
		if (vend.trade_queue === 0) return '0';
		return `${vend.trade_queue} · ${tradeQueueAge(vend.trade_queue_age_s)}`;
	}

	function tradeQueueClass(vend) {
		if (!(vend.is_active || vend.is_testing) || vend.trade_queue === null || vend.trade_queue === undefined) {
			return 'text-gray-400';
		}
		if (vend.trade_queue === 0) return 'text-green-700';
		if ((vend.trade_queue_age_s ?? 0) >= 1800) return 'text-red-700 font-semibold';
		return 'text-amber-600';
	}

	function tradeQueueTooltip(vend) {
		if (vend.trade_queue === null || vend.trade_queue === undefined) {
			return t('No unsent-sales reading today (build older than big 307 / small v15, or no heartbeat yet).');
		}
		const at = vend.trade_queue_at ? ' ' + t('Reported :time.', { time: vend.trade_queue_at }) : '';
		if (vend.trade_queue === 0) return t('No unsent sales.') + at;
		return t(':count sale(s) saved on the machine, not yet received by mark1; oldest waiting :age.', { count: vend.trade_queue, age: tradeQueueAge(vend.trade_queue_age_s) }) + at;
	}

	// ── Deferred aggregates (perf) ──────────────────────────────────────────
	// The heavy $/stock/job columns are loaded in a 2nd background request so
	// the table paints fast on big page sizes ("All"). See VendController
	// @indexCustomer ($deferAggregates) + @customerIndexAggregates.
	//
	// KILL SWITCH: set to false to fully restore the old synchronous load —
	// the page stops sending defer_aggregates and never calls Phase 2.
	const ENABLE_DEFERRED_AGGREGATES = true;
	// Only defer for page sizes big enough to be slow; small pages compute
	// inline as before (no extra round-trip).
	const DEFER_PAGE_SIZES = ['All', 500, 200];
	// Phase-2 card totals once they arrive (overrides props.totals).
	const deferredTotals = ref(null);
	// True while the Phase-2 request is in flight (drives the table banner).
	const aggregatesLoading = ref(false);

	const vmCount = computed(() => {
		// Pre-Search: the backend's all-rows count (full filtered fleet, not
		// capped by itemPerPage). After Search: the page rows, as before.
		if (!hasSearched.value && props.initialStats) {
			const n = props.initialStats.vmCount ?? 0;
			return n > 0 ? n : 1;
		}
		const n = props.vends?.data?.length ?? 0;
		return n > 0 ? n : 1;
	});

	// Source for the "Last 30 days" card: pre-Search the backend-computed
	// all-rows initialStats.totals, after Search the page-scoped `totals`
	// prop (previous behaviour). Same keys/units either way.
	const cardTotals = computed(() => {
		if (!hasSearched.value && props.initialStats) {
			return props.initialStats.totals;
		}
		// After a deferred load, Phase 2 supplies the heavy card totals; until
		// it returns we fall back to props.totals (Sales filled, rest 0).
		return deferredTotals.value ?? props.totals;
	});

	// "Current" snapshot card — averages/counts over EVERY machine in the
	// current filter (props.vends.data, the page rows, default ~50). All five
	// figures are derived from per-row fields already present on each vend, so
	// this is a pure client-side computed (no backend/SQL touched).
	//   - stockQtyBal: avg of balance_percent (qty/capacity %)
	//   - stockSkuBal: avg of (100 − out_of_stock_sku_percent) (in-stock SKU %)
	//   - todayError:  avg of totals_json.one_day_error_rate (%)
	//   - greenCount/greenPct: share of machines whose L30D daily avg is at or
	//     above the fleet-wide "Overall Avg/day" baseline (mean of L30D daily
	//     avg across reporting VMs). This is fleet-RELATIVE and intentionally
	//     does NOT mirror the per-row Avg Sales/Day colour (still per-machine).
	//   - salesUpCount/salesUpPct: share of machines whose L30D sales
	//     (thirty_days_amount) beat last calendar month (last_mth_amount).
	//   - nextDayJobCount: machines whose next scheduled ops job is dated tomorrow.
	//   - refillableOver120..450: count of ALL machines whose Refillable Value
	//     (actual_stock_in_value, currency units) exceeds each fixed threshold.
	//   - nextDayRefillableOver120..450: same thresholds, restricted to
	//     next-day-job machines (the parenthesised figure on the tiles).
	const currentStats = computed(() => {
		// Pre-Search: backend-computed over ALL filtered rows (same shape,
		// same per-metric denominators — see VendController::computeCustomerIndexCardStats).
		if (!hasSearched.value && props.initialStats?.current) {
			return props.initialStats.current;
		}
		const rows = props.vends?.data ?? [];
		const n = rows.length;
		const empty = { total: 0, stockTotal: 0, errTotal: 0, stockQtyBal: 0, stockSkuBal: 0, todayError: 0, greenCount: 0, greenPct: 0, greenTotal: 0, refillableOver120: 0, refillableOver150: 0, refillableOver200: 0, refillableOver250: 0, refillableOver300: 0, refillableOver350: 0, refillableOver400: 0, refillableOver450: 0, salesUpCount: 0, salesUpTotal: 0, salesUpPct: 0, nextDayJobCount: 0, nextDayRefillableOver120: 0, nextDayRefillableOver150: 0, nextDayRefillableOver200: 0, nextDayRefillableOver250: 0, nextDayRefillableOver300: 0, nextDayRefillableOver350: 0, nextDayRefillableOver400: 0, nextDayRefillableOver450: 0 };
		if (!n) return empty;

		// "Overall Avg/day" baseline (fleet-wide): the mean of each VM's L30D
		// average daily sales (virtual_vend_records_thirty_days_amount_average,
		// currency units) over the VMs that report an avg/day figure. The
		// "L30D ≥ Overall Avg/day" card then counts how many VMs sit at or above
		// this single fleet mean. NOTE: this is a deliberately fleet-RELATIVE
		// rule and no longer mirrors the per-row Avg Sales/Day colour (which
		// stays per-machine: L30D ≥ that machine's own avg/day).
		let baselineSum = 0, baselineN = 0;
		for (const v of rows) {
			const json = v.vendTransactionTotalsJson;
			if (json && 'vend_records_amount_average_day' in json) {
				baselineSum += Number(v.virtual_vend_records_thirty_days_amount_average ?? 0);
				baselineN++;
			}
		}
		const overallAvgDaily = baselineN > 0 ? baselineSum / baselineN : 0;

		// "Next day" = tomorrow's date in the app/operator timezone. OpsJobResource
		// already serialises opsJob.date as a plain 'Y-m-d' app-TZ string, so a
		// string compare against moment().add(1,'day') is exact (no UTC shift).
		const tomorrow = moment().add(1, 'day').format('YYYY-MM-DD');

		// Each rate is averaged over the machines for which that metric is
		// actually DEFINED — not blindly over all n rows. Mixing "missing → 0"
		// across metrics is wrong: a machine with no channel data would count
		// as 0% Qty-Bal but 100% SKU-Bal. So Qty/SKU-Bal divide by the count of
		// rows that have vendChannelTotalsJson (stock data), and Today-Error by
		// the count that actually reports one_day_error_rate. Refillable>150 is
		// defined for every machine (no data = 0, simply not >150), so its
		// denominator is the full filtered count n.
		let stockTotal = 0, sumQtyBal = 0, sumSkuBal = 0;
		let errTotal = 0, sumErr = 0;
		let greenTotal = 0, greenCount = 0;
		let refillCount120 = 0, refillCount150 = 0, refillCount200 = 0, refillCount250 = 0;
		let refillCount300 = 0, refillCount350 = 0, refillCount400 = 0, refillCount450 = 0;
		let salesUpTotal = 0, salesUpCount = 0;
		let nextDayJobCount = 0;
		// Next-day-job subset of the Refillable threshold counts (shown in
		// parentheses on the two Refillable tiles).
		let nextRefill120 = 0, nextRefill150 = 0, nextRefill200 = 0, nextRefill250 = 0;
		let nextRefill300 = 0, nextRefill350 = 0, nextRefill400 = 0, nextRefill450 = 0;
		for (const v of rows) {
			if (v.vendChannelTotalsJson) {
				stockTotal++;
				sumQtyBal += Number(v.balance_percent ?? 0);
				sumSkuBal += (100 - Number(v.out_of_stock_sku_percent ?? 0));
			}
			const json = v.vendTransactionTotalsJson;
			if (json && 'one_day_error_rate' in json) {
				errTotal++;
				sumErr += Number(json.one_day_error_rate ?? 0);
			}
			// L30D ≥ Overall Avg/day — share of VMs whose L30D average daily
			// sales are at or above the fleet-wide baseline computed above. Same
			// qualifying set (VMs reporting an avg/day) as before, so the
			// denominator is unchanged; only the comparison baseline differs.
			if (json && 'vend_records_amount_average_day' in json) {
				greenTotal++;
				const l30d = Number(v.virtual_vend_records_thirty_days_amount_average ?? 0);
				if (l30d >= overallAvgDaily) greenCount++;
			}
			// % of VM, Sales L30D > LMonth — rolling 30-day sales beat the last
			// full calendar month. Both are cents in vendTransactionTotalsJson.
			if (json && 'thirty_days_amount' in json && 'last_mth_amount' in json) {
				salesUpTotal++;
				if (Number(json.thirty_days_amount ?? 0) > Number(json.last_mth_amount ?? 0)) salesUpCount++;
			}
			const refillVal = Number(v.actual_stock_in_value ?? 0);
			// # of Job, next day — VMs whose next scheduled ops job is dated tomorrow.
			// The Refillable tiles show each threshold's total count with this
			// next-day subset in parentheses.
			if (v.nextOpsJobItem?.opsJob?.date === tomorrow) {
				nextDayJobCount++;
				if (refillVal > 120) nextRefill120++;
				if (refillVal > 150) nextRefill150++;
				if (refillVal > 200) nextRefill200++;
				if (refillVal > 250) nextRefill250++;
				if (refillVal > 300) nextRefill300++;
				if (refillVal > 350) nextRefill350++;
				if (refillVal > 400) nextRefill400++;
				if (refillVal > 450) nextRefill450++;
			}
			if (refillVal > 120) refillCount120++;
			if (refillVal > 150) refillCount150++;
			if (refillVal > 200) refillCount200++;
			if (refillVal > 250) refillCount250++;
			if (refillVal > 300) refillCount300++;
			if (refillVal > 350) refillCount350++;
			if (refillVal > 400) refillCount400++;
			if (refillVal > 450) refillCount450++;
		}
		return {
			total: n,
			stockTotal,
			errTotal,
			stockQtyBal: stockTotal > 0 ? sumQtyBal / stockTotal : 0,
			stockSkuBal: stockTotal > 0 ? sumSkuBal / stockTotal : 0,
			todayError: errTotal > 0 ? sumErr / errTotal : 0,
			greenCount,
			greenTotal,
			greenPct: greenTotal > 0 ? (greenCount / greenTotal) * 100 : 0,
			refillableOver120: refillCount120,
			refillableOver150: refillCount150,
			refillableOver200: refillCount200,
			refillableOver250: refillCount250,
			refillableOver300: refillCount300,
			refillableOver350: refillCount350,
			refillableOver400: refillCount400,
			refillableOver450: refillCount450,
			salesUpCount,
			salesUpTotal,
			salesUpPct: salesUpTotal > 0 ? (salesUpCount / salesUpTotal) * 100 : 0,
			nextDayJobCount,
			nextDayRefillableOver120: nextRefill120,
			nextDayRefillableOver150: nextRefill150,
			nextDayRefillableOver200: nextRefill200,
			nextDayRefillableOver250: nextRefill250,
			nextDayRefillableOver300: nextRefill300,
			nextDayRefillableOver350: nextRefill350,
			nextDayRefillableOver400: nextRefill400,
			nextDayRefillableOver450: nextRefill450,
		};
	});

	// PERF: single cached source for "which rows are checkbox-selected". The
	// template previously ran vends.data.filter(...) inline in 5 places (two
	// :class bindings, two :disabled bindings, the AssignJob :vends prop) on
	// every re-render. Same output, computed once per change.
	const selectedVends = computed(() => vends.value.data.filter((v) => v.is_selected))

	// Grouped "stick together" cue on the Operation Dashboard. When the Grouped?
	// filter is on, sibling rows that belong to the same cluster
	// (customer_group_id) share a light colour — a soft left bar + faint tint —
	// so a co-located cluster reads as one block at a glance. Ungrouped rows and
	// the non-grouped view are untouched (returns {} → no inline style).
	const GROUP_COLORS = ['#6366f1', '#10b981', '#f59e0b', '#ef4444', '#0ea5e9', '#8b5cf6', '#ec4899', '#14b8a6'];
	function groupRowStyle(vend) {
		if (!filters.value.group_siblings || !vend || !vend.customer_group_id) return {};
		const c = GROUP_COLORS[vend.customer_group_id % GROUP_COLORS.length];
		return { boxShadow: `inset 4px 0 0 0 ${c}`, backgroundColor: `${c}14` };
	}

	const filters = ref({
			account_manager_name: '',
			apk_ver: '',
			cashless_mfg: '',
			codes: '',
			coinLessThan: '',
			channel_codes: '',
			delivery_platform_id: '',
			grab_store_state: '',
			serialNum: '',
			customer: '',
			deviceType: '',
			errors: [],
			firmware_ver: '',
			frequency_per_week_status: [],
			locationType: '',
			// Hidden filters mirroring the Payment Device column's badges:
			// Modem (vends.modem_type_id) and LCD Monitor (vends.lcd_monitor_id).
			// Both carry an 'undefined' option = the badge's "N/A" (nothing bound).
			modem_type_id: '',
			lcd_monitor_id: '',
			is_active: true,
			// Site Status (5-value) — only used on the customers view.
			// Multi-select: stores an array of {id, value}; ids are forwarded as
			// `customer_status` (empty selection sent as ['all'] = every status).
			customer_status: [],
			is_binded_customer: '',
			tempHigherThan: '',
			t2HigherThan: '',
			tempDeltaHigherThan: '',
			vend_channel_error_id: '',
			lastVisitedGreaterThan: '',
			next_planned_date: '',
			next_planned_driver: '',
			operators: [],
			is_mqtt: '',
			is_mqtt_active: '',
			is_online: '',
			is_sensor: '',
			//   is_testing: '',
			is_door_open: '',
			preferredDays: [],
			fan_rpm: '',
			balanceStockLessThan: '',
			remainingSkuLessThan: '',
			// vend_prefix_id: '',
			vendPrefixes: [],
			selling_price_type: '',
			status: '',
			sortKey: '',
			vendModels: [],
			vendRecordsThirtyDaysAmountAverageLessThan: '',
			sortBy: true,
			numberPerPage: '',
			productMappings: [],
			upcomingProductMappings: [],
			telcos: [],
			vendConfigs: [],
			vendContracts: [],
			visited: true,
			zones: [],
			// "Grouped?" — when on, co-located sites (customer_group_id) travel
			// together: any member matching the filters pulls in all its
			// group-mates, ordered adjacent. Plain boolean; spread into router.get.
			// Defaults ON for the Operation Dashboard (customers view); the
			// machines view leaves it off since grouping is site-based.
			group_siblings: props.indexType === 'customers',
			// "Show Alert/Error" (Brian, 2026-10-19): only machines with at least one red badge or
			// Needs attention reason (App\Services\OpsDashboard\MachineAlerts); alert_reason narrows
			// to one reason. Plain values; spread into router.get.
			alerts_only: false,
			alert_reason: '',
			// "Include unbound?" — top-row checkbox (customers view only). When
			// on, machines with no site binding are listed too, standing in for
			// the retired Vend/Index page. Plain boolean; spread into router.get.
			// Permission-gated again server-side (admin-access vend-customers).
			include_unbound_vends: false,
	})

	const showAssignJobModal = ref(false)
	const authOperator = usePage().props.auth.operator
	const baseUrl = ref(props.indexType === 'customers' ? '/vends/customers' : '/vends')
	const booleanOptions = ref([])
	const grabStoreStateOptions = ref([])
	const booleanStrictOptions = ref([])
	const cardTerminalOptions = ref([])
	const customerModel = ref([])
	const deliveryPlatformOptions = ref([])
	const deviceTypeOptions = ref([])
	const dayOptions = ref([])
	const doorOptions = ref([])
	const fanRpmOptions = ref([])
	const enableOptions = ref([])
	const frequencyPerWeekOptions = ref([])
	const isActiveFactoryOptions = ref([])
	const isShowOperationDiv = ref(false)
	// The header fills most of a phone's screen, so a phone opens without it. Per browser, like the sidebar.
	const isTableHeaderHidden = useStorage('mark1-ops-table-header-hidden', window.innerWidth < 768)
	const isSelectedAll = ref(false)
	const loading = ref(false)
	const lcdMonitorOptions = ref([])
	const locationTypeOptions = ref([])
	const modemTypeOptions = ref([])
	const nextDeliveryDriverOptions = ref([])
	const numberPerPageOptions = ref([])
	const operatorOptions = ref([])
	const pickLists = ref([])
	const productMappingOptions = ref([])
	const upcomingProductMappingOptions = ref([])
	const sellingPriceTypeOptions = ref([])
	const showAllFilters = ref(false)
	const showChannelOverviewModal = ref(false)
	// Operator column thumbnail enlarged: { url, title } or null.
	const screenPreview = ref(null)
	// The T05 whose online history is open ({ vend_id, code }), from the Card Terminal badge.
	const t05History = ref(null)
	const showSmartChannelOverviewModal = ref(false)
	const showChillerChannelOverviewModal = ref(false)
	const showCreateModal = ref(false)
	const showEditModal = ref(false)
	const showMapMarkerModal = ref(false)
	const showPickListModal = ref(false)
	const showProductAvailabilityModal = ref(false)
	const showCoinFloatModal = ref(false)
	const coinFloatVend = ref(null)
	const coinFloatLogs = ref([])
	const coinFloatLoading = ref(false)
	const coinFloatError = ref('')
	const statusOptions = ref([])
	// 5-value Site Status options — populated from props.customerStatuses
	// (Potential / New / Active / Pending / Inactive + "All" sentinel). Only
	// used on the customers view; the existing `statusOptions` is for vend
	// machine status and stays untouched.
	const customerStatusOptions = ref([])
	const type = ref('')
	const vend = ref()

	const vends = ref(getVendsField())
	const vendChannelErrorsOptions = ref([])
	const vendConfigOptions = ref([])
	const telcoOptions = ref([])
	const vendContractOptions = ref([])
	const vendModelOptions = ref([])
	const vendPrefixOptions = ref([])
	const zoneOptions = ref([])
	//   const vendOptions = ref([])
	const operatorCountry = usePage().props.auth.operatorCountry
	const operatorRole = usePage().props.auth.operatorRole
	const permissions = usePage().props.auth.permissions
	const roles = usePage().props.auth.roles

	// ------------------------------------------------------------------
	// "Who last changed this, and when" for the SimCard Package and Card
	// Terminal badges (Machine Status / Payment Device columns).
	//
	// Same source as the italic lines on the machine Setting/Edit page:
	// VendController@fieldAudit, derived from the app-wide user_logs audit.
	// Fetched ONE ROW AT A TIME, on hover, and cached — never eagerly for the
	// page and never as a column on the Operation Dashboard query, which must
	// not grow another join or subquery (see the twelve-table SELECT note in
	// VendController::indexCustomer).
	//
	// The endpoint is gated on 'read machine-settings'; without it no tooltip
	// is rendered at all rather than hovering into a 403.
	// ------------------------------------------------------------------
	const canReadFieldAudit = (permissions ?? []).includes('read machine-settings')
	const fieldAuditCache = ref({})

	function loadFieldAudit(vendId) {
		if (!canReadFieldAudit || !vendId) {
			return;
		}
		// Loaded or in flight — nothing to do. A previous FAILURE is the one
		// state worth re-hovering: retry it instead of leaving the row stuck on
		// the error text for the life of the page.
		const cached = fieldAuditCache.value[vendId]
		if (cached && !cached.error) {
			return;
		}
		fieldAuditCache.value[vendId] = { loading: true }
		axios.get('/vends/' + vendId + '/field-audit')
			.then(res => { fieldAuditCache.value[vendId] = { loading: false, data: res.data || {} } })
			.catch(() => { fieldAuditCache.value[vendId] = { loading: false, error: true } })
	}

	// html: true tooltips interpolate raw markup, and the "who" is a user-entered
	// name — escape it.
	const escapeTooltipHtml = (value) => String(value ?? '')
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')

	// `fields` is [{ key, label }] — key being the vends column as
	// VendController@fieldAudit reports it, label optional (a badge that shows
	// one field needs no label). Fields changed in the same save carry the same
	// who/when, so they collapse onto one line instead of repeating it. Fields
	// with no recorded change are dropped; when nothing is left the tooltip says
	// so, because an empty tooltip would read as one still loading.
	function fieldAuditTooltip(vendId, fields) {
		if (!canReadFieldAudit || !vendId) {
			return '';
		}
		const cached = fieldAuditCache.value[vendId]
		if (!cached || cached.loading) {
			return t('Loading last change…');
		}
		if (cached.error) {
			return t('Could not load the last change.');
		}

		const groups = []
		fields.forEach(field => {
			const entry = cached.data ? cached.data[field.key] : null
			if (!entry || !entry.who) {
				return;
			}
			const stamp = entry.who + '|' + (entry.at ?? '')
			const existing = groups.find(group => group.stamp === stamp)
			if (existing) {
				existing.labels.push(field.label)
			} else {
				groups.push({ stamp, labels: [field.label], entry })
			}
		})

		if (!groups.length) {
			return t('No change recorded in the audit log.');
		}

		const lines = groups.map(group => {
			const at = group.entry.at ? moment(group.entry.at).format('YYMMDD hh:mm a') : ''
			const labels = group.labels.filter(label => label)
			const prefix = labels.length === group.labels.length && labels.length
				? escapeTooltipHtml(labels.join(' & ')) + ': '
				: ''
			return prefix + escapeTooltipHtml(group.entry.who) + (at ? ' &middot; ' + at : '');
		})

		return t('Last changed') + '<br>' + lines.join('<br>');
	}

	// Smart Chiller rows render their own cells under the same headers (SmartChillerRowCells).
	const isChiller = (vend) => vend && vend.machine_type === 'smart_chiller'
	// Our own freezer: no vend_channels telemetry and no machine-health rules written for it yet.
	const isFreezer = (vend) => vend && vend.machine_type === 'smart_freezer'
	const initBinded = usePage().props.initBinded
	const hasSearched = ref(props.autoLoad ?? false)

	// "Needs attention" (pre-Search): fetched with the page's own query string, so it counts the
	// same machines as the cards. A machine (or a whole group) opens in the grid through the
	// `codes` deep-link; a lone code gets a trailing comma so it matches exactly, not as a prefix.
	const attentionParams = Object.fromEntries(new URLSearchParams(window.location.search));
	// Before Search, the grid shows the FULL rows of those machines (Brian, 2026-10-18), fetched once
	// the section knows them: one partial reload of `vends` only, for just their codes, all on one
	// page, with the heavy columns inline (a handful of rows). The address bar, the cards and the
	// section are untouched; Search replaces the rows as usual.
	// Capped (performance, Brian 2026-10-18): a row is ~85 KB of JSON (~10 KB on the wire), so a bad day
	// with hundreds of machines offline must not pull them all on open. The rest load on demand when
	// their category is opened.
	const ATTENTION_AUTO_ROWS = 60
	const attention = ref({ rows: null, byVend: {}, title: null, loading: false, total: 0 })
	const attentionTableTop = ref(null)
	const attentionCache = new Map() // vend_id → full grid row

	function urgency(row) {
		return Math.min(...(attention.value.byVend[row.vend_id] || [{ order: 99 }]).map((t) => t.order))
	}

	function sortByUrgency(rows) {
		return [...rows].sort((a, b) => urgency(a) - urgency(b) || String(a.code).localeCompare(String(b.code), undefined, { numeric: true }))
	}

	function displayAttention(rows, title) {
		attention.value.title = title
		attention.value.rows = [...attentionCache.values()]
		vends.value = { ...(vends.value || {}), data: sortByUrgency(rows), meta: { ...((vends.value && vends.value.meta) || {}), from: 1 } }
	}

	// One partial reload of `vends` for just these codes, all on one page, heavy columns inline.
	function loadAttentionRows(codes, then) {
		attention.value.loading = true
		router.reload({
			only: ['vends'],
			// include_unbound_vends: the "Server Price, but no Site bound" group's machines have no Site (Brian, 2026-11-24);
			// the codes limit the rows anyway, and the server grants the toggle only to who may list unbound machines.
			data: { autoload: true, codes: codes.join(',') + (codes.length === 1 ? ',' : ''), numberPerPage: 'All', defer_aggregates: 0, include_unbound_vends: true },
			preserveUrl: true,
			preserveState: true,
			preserveScroll: true,
			onSuccess: () => {
				if (hasSearched.value) return
				getVendsField().data.forEach((row) => attentionCache.set(row.vend_id, row))
				then()
			},
			onFinish: () => { attention.value.loading = false },
		})
	}

	function onAttentionLoaded(data) {
		if (hasSearched.value) return
		const byVend = {}
		const urgent = [] // [vend_id, code] most urgent first, each machine once
		data.groups.forEach((group, order) => {
			group.machines.forEach((m) => {
				if (!byVend[m.vend_id]) {
					byVend[m.vend_id] = []
					urgent.push([m.vend_id, m.code_label])
				}
				byVend[m.vend_id].push({ key: group.key, short: group.short, label: group.label, detail: m.detail, severity: group.severity, order })
			})
		})
		attentionCache.clear()
		attention.value = { rows: null, byVend, title: null, loading: false, total: urgent.length }
		if (!urgent.length) return
		const first = urgent.slice(0, ATTENTION_AUTO_ROWS)
		loadAttentionRows(first.map(([, code]) => code), () => displayAttention([...attentionCache.values()], null))
	}

	function showAttentionMachines(selection) {
		if (!attention.value.rows) {
			// Rows not here (yet): open them as an ordinary search.
			const codes = selection.codes
			router.get('/vends/customers', { codes: codes.join(',') + (codes.length === 1 ? ',' : '') })
			return
		}
		const show = () => {
			displayAttention(selection.vendIds.map((id) => attentionCache.get(id)).filter(Boolean), selection.title)
			nextTick(() => attentionTableTop.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
		}
		const missing = selection.vendIds.map((id, i) => [id, selection.codes[i]]).filter(([id]) => !attentionCache.has(id))
		missing.length ? loadAttentionRows(missing.map(([, code]) => code), show) : show()
	}

	function showAllAttentionRows() {
		displayAttention([...attentionCache.values()], null)
	}
	const now = ref((props.autoLoad ? moment().format('HH:mm:ss') : '--:--'))

onMounted(() => {
	// console.log(props.vends)
filters.value.visited = true
vendChannelErrorsOptions.value = [
		// {'id': '', 'desc': 'All'},
		{'id': 'errors_only', 'desc': t('Errors Only')},
		...props.vendChannelErrors.data
]
numberPerPageOptions.value = [
		{ id: 50, value: 50 },
		{ id: 100, value: 100 },
		{ id: 200, value: 200 },
		{ id: 500, value: 500 },
		{ id: 'All', value: t('All') },
]
filters.value.vend_channel_error_id = vendChannelErrorsOptions.value[0]
filters.value.numberPerPage = numberPerPageOptions.value[0]

deliveryPlatformOptions.value = [
	{id: 'all', value: t('All')},
	...props.deliveryPlatformOptions.data.map((data) => {return {id: data.id, value: data.name}})
]
deviceTypeOptions.value =
[
		{id: 'all', value: t('All')},
		...Object.entries(props.deviceTypes).map(([id, name]) => ({id: id, value: name}))
]
// Card terminal types (Nayax / Nets / Nets-Auresys / PAX / MLS) sourced from
// Vend::CARD_TERMINALS via the controller. Posts back the name (e.g.
// "Nayax") as the `cashless_mfg` query param; resolved against
// card_terminals.name via the subquery in HasFilter::filterVendsDB.
cardTerminalOptions.value = [
		{id: 'all', value: t('All')},
		// "N/A" = vends.card_terminal_id IS NULL, the value the Card Terminal
		// badge shows when nothing is bound. Sent as cashless_mfg=undefined.
		{id: 'undefined', value: 'N/A'},
		...(props.cardTerminalOptions ?? []).map((name) => ({id: name, value: name}))
]
// Modem — labelled by modem_types.alias (the badge's value); posts back the
// modem_type_id. 'undefined' = no modem type bound = the badge's "N/A".
modemTypeOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'undefined', value: 'N/A'},
		...(props.modemTypeOptions?.data ?? []).map((modemType) => ({
			id: modemType.id,
			value: modemType.alias ? modemType.alias : modemType.name,
		}))
]
// LCD Monitor — short labels (7", 10.1" …), matching the badge. The badge reads
// N/A for BOTH an unset lcd_monitor_id and mapping 99 (labelled 'N/A' itself),
// so one 'na' option covers both and 99 is dropped from the list rather than
// offered as a second, narrower "N/A".
lcdMonitorOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'na', value: 'N/A'},
		...Object.entries(props.lcdMonitorOptions ?? {})
			.filter(([id]) => String(id) !== '99')
			.map(([id, name]) => ({id: id, value: name}))
]
grabStoreStateOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'problem', value: t('Not selling (red)')},
		{id: 'selling', value: t('Selling (green)')},
		{id: 'none', value: t('No Grab store')},
]
booleanOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'true', value: t('Yes')},
		{id: 'false', value: t('No')},
]
booleanStrictOptions.value = [
		{id: 'true', value: t('Yes')},
		{id: 'false', value: t('No')},
]
dayOptions.value = [
		{id: 'all', value: t('All')},
		...Object.entries(props.dayOptions).map(([id, name]) => ({id: id, value: name}))
]
enableOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'true', value: t('Enabled')},
		{id: 'false', value: t('Disabled')},
]
doorOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'open', value: t('Open')},
		{id: 'close', value: t('Close')},
]
fanRpmOptions.value = [
		{id: 'all', value: t('All')},
		{id: '0', value: '0'},
		{id: '>0', value: '>0'},
		{id: 'N/A', value: 'N/A'},
		{id: '--', value: '--'},
]
frequencyPerWeekOptions.value = [
	...Object.entries(props.frequencyPerWeekOptions).map(([id, value]) => {
		return {
			id: id,
			value: value,
		};
	})
]
isActiveFactoryOptions.value = [
		{id: 'all', value: t('All')},
		{id: '1', value: t('Factory (JB)')},
		{id: '2', value: t('Active')},
		{id: '3', value: t('Not Active')},
		{id: '4', value: t('Disposed')},
		{id: '5', value: t('Sold')},
]
locationTypeOptions.value = [
		{id: 'all', value: t('All')},
		...props.locationTypeOptions.data.map((data) => {return {id: data.id, value: data.name}})
]
nextDeliveryDriverOptions.value = [
		{id: 'all', value: t('All')},
		...props.nextDeliveryDriverOptions.data.map((data) => {return {id: data.id, value: data.name}})
]
operatorOptions.value = [
		{id: 'all', full_name: t('All')},
		...props.operatorOptions.data.map((data) => {return {id: data.id, code: data.code, full_name: data.full_name}})
]
sellingPriceTypeOptions.value = Object.entries(props.sellingPriceTypeOptions).map(([id, name]) => ({id: id, value: name}))
statusOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'factory', value: t('Factory (JB)')},
		{id: 'active', value: t('Active')},
		{id: 'inactive', value: t('Not Active')},
		{id: 'disposed', value: t('Disposed')},
		{id: 'sold', value: t('Sold')},
]
// 5-value Site Status — controller passes {id, name}; remap to {id, value}
// to match the MultiSelect `label` prop used by every other dropdown here.
customerStatusOptions.value = (props.customerStatuses ?? []).map((s) => ({id: s.id, value: s.name}))
vendConfigOptions.value = [
		{id: 'all', value: t('All')},
		...props.vendConfigOptions.data.map((data) => {return {id: data.id, value: data.name}})
	]
vendContractOptions.value = [
		{id: 'all', value: t('All')},
		...props.vendContractOptions.data.map((data) => {return {id: data.id, value: data.name}})
	]
telcoOptions.value = [
		{id: 'all', value: t('All')},
		...(props.telcoOptions?.data ?? []).map((data) => {return {id: data.id, value: data.name}})
	]
vendModelOptions.value = [
		{id: 'all', value: t('All')},
		...props.vendModelOptions.data.map((data) => {return {id: data.id, value: data.name}})
]

vendPrefixOptions.value = [
		{id: 'single-ud', value: t('Single UD')},
		...props.vendPrefixOptions.data.map((data) => {return {id: data.id, value: data.name}})
]

zoneOptions.value = [
		{id: 'all', value: t('All')},
		...props.zoneOptions.data.map((data) => {return {id: data.id, value: data.name}})
]

productMappingOptions.value = [
		{id: 'all', value: t('All')},
		...props.productMappingOptions.data.map((data) => {return {id: data.id, value: data.name}})
]

// "— None —" is a sentinel, not a mapping: the backend reads id 'none' as "this
// machine has no effective upcoming mapping". Kept next to 'all' so both
// sentinels sit at the top of the list, ahead of the alphabetical mappings.
upcomingProductMappingOptions.value = [
		{id: 'all', value: t('All')},
		{id: 'none', value: t('— None —')},
		...props.upcomingProductMappingOptions.data.map((data) => {return {id: data.id, value: data.name}})
]

filters.value.cashless_mfg = cardTerminalOptions.value[0]
filters.value.modem_type_id = modemTypeOptions.value[0]
filters.value.lcd_monitor_id = lcdMonitorOptions.value[0]
filters.value.delivery_platform_id = deliveryPlatformOptions.value[0]
filters.value.grab_store_state = grabStoreStateOptions.value[0]
filters.value.is_active = booleanOptions.value[1]
// Site Status — multi-select default = Active (id=2) + Removed (id=3), matching
// Customer/Index.vue. Clearing the selection sends ['all'] (every status).
filters.value.customer_status = customerStatusOptions.value.filter((s) => s.id === 2 || s.id === 3)
filters.value.deviceType = deviceTypeOptions.value[0]
// filters.value.frequency_per_week_status = frequencyPerWeekOptions.value[0]
filters.value.is_door_open = doorOptions.value[0]
filters.value.fan_rpm = fanRpmOptions.value[0]
filters.value.is_mqtt = booleanOptions.value[0]
filters.value.is_mqtt_active = booleanOptions.value[0]
// SimCard Package — multi-select, defaults to the "All" chip (no narrowing).
filters.value.telcos = [telcoOptions.value[0]]
filters.value.is_online = booleanOptions.value[0]
filters.value.is_sensor = enableOptions.value[0]
filters.value.is_testing = booleanOptions.value[2]
// console.log(initBinded, roles[0])
// 2026-08-13: + sup_driver, so the Ops Dashboard opens with the same default
// this page has always shown drivers. NB roles[0] — a user's FIRST role only.
filters.value.is_binded_customer = initBinded && (roles[0] == 'superadmin' || roles[0] == 'admin' ||  roles[0] == 'supervisor' || roles[0] == 'driver' || roles[0] == 'sup_driver') ? booleanOptions.value[1] : booleanOptions.value[0]
filters.value.locationType = locationTypeOptions.value[0]
	filters.value.next_planned_driver = nextDeliveryDriverOptions.value[0]
//   filters.value.operator = operatorOptions.value[0]
filters.value.operators = authOperator ? [
	operatorOptions.value.find(operator => operator.id === authOperator.id),
	...hiplDefaultOperators(authOperator, operatorOptions.value),
].filter(operator => operator !== undefined) : [operatorOptions.value[0]]
filters.value.status = statusOptions.value[2]
	// filters.value.vend_prefix_id = vendPrefixOptions.value[0]
// vendOptions.value = props.vendOptions.data.map((vend) => {return {id: vend.id, code: vend.code}})

const urlParams = new URLSearchParams(window.location.search);
if(urlParams.has('codes')) {
    filters.value.codes = urlParams.get('codes');
    filters.value.is_active = booleanOptions.value[0];
    filters.value.status = statusOptions.value[0];
    filters.value.operators = [operatorOptions.value[0]];
}
if(urlParams.has('channel_codes')) {
    filters.value.channel_codes = urlParams.get('channel_codes');
    filters.value.is_active = booleanOptions.value[0];
    filters.value.status = statusOptions.value[0];
    filters.value.operators = [operatorOptions.value[0]];
}

	// Hydrate filters from URL
	for(const [key, value] of urlParams.entries()) {
		let cleanKey = key.replace(/\[\d*\]$/, '');

		// string fields
		if([
			'account_manager_name', 'apk_ver', 'codes', 'coinLessThan', 'channel_codes',
			'serialNum', 'customer', 'firmware_ver', 'tempHigherThan', 't2HigherThan',
			'tempDeltaHigherThan', 'lastVisitedGreaterThan',
			'balanceStockLessThan', 'remainingSkuLessThan', 'vendRecordsThirtyDaysAmountAverageLessThan',
			'sortKey', 'next_planned_date'
		].includes(cleanKey)) {
				filters.value[cleanKey] = value;
		}

		if(key === 'sortBy') filters.value.sortBy = (value === 'true');
		if(cleanKey === 'group_siblings') filters.value.group_siblings = (value === 'true' || value === '1');
		if(cleanKey === 'alerts_only') filters.value.alerts_only = (value === 'true' || value === '1');
		if(cleanKey === 'alert_reason') filters.value.alert_reason = value;
		if(cleanKey === 'include_unbound_vends') filters.value.include_unbound_vends = (value === 'true' || value === '1');

		if(cleanKey === 'cashless_mfg') filters.value.cashless_mfg = cardTerminalOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.cashless_mfg;
		if(cleanKey === 'modem_type_id') filters.value.modem_type_id = modemTypeOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.modem_type_id;
		if(cleanKey === 'lcd_monitor_id') filters.value.lcd_monitor_id = lcdMonitorOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.lcd_monitor_id;
		if(cleanKey === 'grab_store_state') filters.value.grab_store_state = grabStoreStateOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.grab_store_state;
		if(cleanKey === 'delivery_platform_id') filters.value.delivery_platform_id = deliveryPlatformOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.delivery_platform_id;
		if(cleanKey === 'deviceType') filters.value.deviceType = deviceTypeOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.deviceType;
		if(cleanKey === 'location_type_id') filters.value.locationType = locationTypeOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.locationType;
		if(cleanKey === 'next_planned_driver') filters.value.next_planned_driver = nextDeliveryDriverOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.next_planned_driver;
		if(cleanKey === 'is_active') filters.value.is_active = booleanOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_active;
		if(cleanKey === 'is_binded_customer') filters.value.is_binded_customer = booleanOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_binded_customer;
		if(cleanKey === 'is_door_open') filters.value.is_door_open = doorOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_door_open;
		if(cleanKey === 'fan_rpm') filters.value.fan_rpm = fanRpmOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.fan_rpm;
		if(cleanKey === 'is_mqtt') filters.value.is_mqtt = booleanOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_mqtt;
		if(cleanKey === 'is_mqtt_active') filters.value.is_mqtt_active = booleanOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_mqtt_active;
		if(cleanKey === 'is_online') filters.value.is_online = booleanOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_online;
		if(cleanKey === 'is_sensor') filters.value.is_sensor = enableOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.is_sensor;
		if(cleanKey === 'status') filters.value.status = statusOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.status;
		if(cleanKey === 'numberPerPage') filters.value.numberPerPage = numberPerPageOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.numberPerPage;
		if(cleanKey === 'selling_price_type') filters.value.selling_price_type = sellingPriceTypeOptions.value.find(opt => String(opt.id) === String(value)) || filters.value.selling_price_type;
	}

	const hydrateMulti = (paramKey, options, filterKey) => {
		let values = [];
		for (const [pKey, pValue] of urlParams.entries()) {
				if (pKey === paramKey || pKey.startsWith(paramKey + '[') ) {
					values.push(pValue);
				}
		}
		if (values.length > 0) {
				filters.value[filterKey] = options.filter(opt => values.includes(String(opt.id)));
		}
	}

	hydrateMulti('errors', vendChannelErrorsOptions.value, 'errors');
	hydrateMulti('frequency_per_week_status', frequencyPerWeekOptions.value, 'frequency_per_week_status');
	hydrateMulti('customer_status', customerStatusOptions.value, 'customer_status');
	hydrateMulti('operators', operatorOptions.value, 'operators');
	hydrateMulti('preferredDays', dayOptions.value, 'preferredDays');
	hydrateMulti('productMappings', productMappingOptions.value, 'productMappings');
	hydrateMulti('upcomingProductMappings', upcomingProductMappingOptions.value, 'upcomingProductMappings');
	hydrateMulti('telcos', telcoOptions.value, 'telcos');
	hydrateMulti('vendConfigs', vendConfigOptions.value, 'vendConfigs');
	hydrateMulti('vendContracts', vendContractOptions.value, 'vendContracts');
	hydrateMulti('vendModels', vendModelOptions.value, 'vendModels');
	hydrateMulti('vendPrefixes', vendPrefixOptions.value, 'vendPrefixes');
	hydrateMulti('zones', zoneOptions.value, 'zones');

	// Only auto-search if codes/channel_codes are non-empty AND the server hasn't already
	// loaded data (autoload=true means the server already ran the query — no need to re-fetch)
	if((urlParams.get('codes') || urlParams.get('channel_codes')) && !urlParams.get('autoload')) {
		onSearchFilterUpdated();
	} else if (props.autoLoad) {
		// Initial server-rendered page: if it came back deferred, pull the
		// heavy columns in now. No-op for normal (non-deferred) renders.
		maybeFetchDeferredAggregates();
	}
})

const activeMachineHealthAlerts = ref({});

// Ids the current alert map was fetched for. Narrowing the rows to a subset of them (the Needs
// attention section's categories) needs no new request — the map already covers every row shown.
let activeAlertsFetchedFor = new Set();
const fetchActiveAlerts = (data) => {
	if (!data || data.length === 0) {
		activeMachineHealthAlerts.value = {};
		activeAlertsFetchedFor = new Set();
		return;
	}
	let vendIds = [];
	data.forEach(v => {
		if (v.vend_id) vendIds.push(v.vend_id);
		if (v.id) vendIds.push(v.id);
	});
	vendIds = [...new Set(vendIds.filter(id => id))];
	if (vendIds.length > 0 && vendIds.every(id => activeAlertsFetchedFor.has(id))) {
		return;
	}

	if (vendIds.length > 0) {
		axios.post('/reports/machine-health/active-alerts', { vend_ids: vendIds })
			.then(res => {
				activeMachineHealthAlerts.value = res.data;
				activeAlertsFetchedFor = new Set(vendIds);
			})
			.catch(err => {
				activeMachineHealthAlerts.value = {};
			});
	}
};

// PERF: no `deep` here on purpose. The row set only ever changes when
// `vends.value` is reassigned wholesale (onSearchFilterUpdated's onFinish),
// which already swaps the `data` array reference and re-fires this watcher.
// With deep:true, EVERY row mutation — each keystroke in the Ops/Site Note
// textareas (v-model), every is_selected checkbox toggle — forced Vue to
// re-traverse all ~50-880 nested row objects AND re-POSTed
// /reports/machine-health/active-alerts each time (same ids, same response).
watch(() => vends.value.data, (newData) => {
	fetchActiveAlerts(newData);
}, { immediate: true });

const getMachineAlerts = (vend, group) => {
	const id = vend.vend_id || vend.id;
	const alerts = activeMachineHealthAlerts.value[id] || [];
	return alerts.filter(a => a.group === group);
};

// Shorten the backend "x seconds/minutes/... ago" string (VendResource uses
// diffForHumans()) into a compact unit on this page only — e.g.
// "39 seconds ago" -> "39s ago", "5 minutes ago" -> "5m ago". Done in the
// frontend so we don't touch the shared VendResource (used by many pages).
const shortTimeAgo = (str) => {
	if (!str) return str;
	return str
		.replace(/\bseconds?\b/, 's')
		.replace(/\bminutes?\b/, 'm')
		.replace(/\bhours?\b/, 'h')
		.replace(/\bdays?\b/, 'd')
		.replace(/\bweeks?\b/, 'w')
		.replace(/\bmonths?\b/, 'mo')
		.replace(/\byears?\b/, 'y')
		.replace(/(\d)\s+([smhdwy])/, '$1$2');
};

// PERF: pre-bucket the alerts per vend id once per alerts payload instead of
// re-running getAlertLabel + filter for every row on every re-render (each
// badge block calls getMachineAlertsGroup twice — once in v-if, once in
// v-for). Buckets are keyed by the joined `numbers` arg; only '1,2,3' and
// '4' are used in the template today, the function below falls back to the
// original filter for any other grouping. Output is identical.
const machineAlertsBuckets = computed(() => {
	const buckets = {};
	const map = activeMachineHealthAlerts.value || {};
	for (const id in map) {
		const alerts = map[id] || [];
		const g123 = [];
		const g4 = [];
		for (const a of alerts) {
			const label = getAlertLabel(a);
			if (!label) continue;
			if (label.startsWith('1') || label.startsWith('2') || label.startsWith('3')) g123.push(a);
			if (label.startsWith('4')) g4.push(a);
		}
		buckets[id] = { '1,2,3': g123, '4': g4 };
	}
	return buckets;
});

const EMPTY_ALERTS = [];

const getMachineAlertsGroup = (vend, numbers) => {
	const id = vend.vend_id || vend.id;
	const bucket = machineAlertsBuckets.value[id];
	if (!bucket) return EMPTY_ALERTS;
	const cached = bucket[numbers.join(',')];
	if (cached) return cached;
	// Fallback — same logic as before for groupings not pre-bucketed above.
	const alerts = activeMachineHealthAlerts.value[id] || [];
	return alerts.filter(a => {
		const label = getAlertLabel(a);
		if (!label) return false;
		// Check if the label (e.g., '1', '2B', '5') starts with any of the requested numbers
		return numbers.some(n => label.startsWith(n.toString()));
	});
};

const getAllMachineHealthAlerts = (vend) => {
	const id = vend.vend_id || vend.id;
	const alerts = activeMachineHealthAlerts.value[id] || [];
	// Only return 1-5 (connectivity, temperature, no_transactions, error_code)
	return alerts.filter(a => ['connectivity', 'temperature', 'no_transactions', 'error_code'].includes(a.group));
};

const getAlertClass = (alert) => {
	const code = getAlertLabel(alert);
	if (alert.group === 'connectivity' || (code && code.startsWith('1'))) {
		return 'bg-red-500 text-white border-red-600'; // High visibility for (1)
	}
	if (alert.group === 'error_code' || code === '5') {
		return 'bg-red-600 text-white border-red-700'; // Critical red for (5)
	}
	if (alert.group === 'no_transactions' || code === '4') {
		return 'bg-purple-500 text-white border-purple-600'; // Purple for (4)
	}
	if (alert.group === 'temperature') {
		if (code && code.startsWith('2')) return 'bg-orange-500 text-white border-orange-600'; // Orange for (2)
		if (code && code.startsWith('3')) return 'bg-yellow-400 text-gray-900 border-yellow-500'; // Yellow for (3)
	}
	return 'bg-red-100 text-red-800 border-red-200';
};

const getAlertLabel = (alert) => {
	const map = {
		'connectivity': '1',
		'comp_fan_off': '2A',
		'temps_above_0': '2B',
		'temps_above_minus_8': '2C',
		'not_reach_minus_18': '2D',
		'temps_above_minus_17_upward': '2E',
		'lowest_24h_above': '3A',
		'lowest_72h_above': '3B',
		'rising_t1_trend': '3C',
		'rising_t2_trend': '3C',
		'rising_lowest_t1_smart': '3C',
		'rising_lowest_t2_smart': '3C',
		't2_frozen': '3D',
		't2_frozen_smart': '3D',
		't1_higher_than_t2_smart': '3F',
	};

	if (alert.group === 'no_transactions') return '4';
	if (alert.group === 'error_code') return '5';

	return map[alert.type] || map[alert.group] || null;
};

const getAlertTooltip = (alert) => {
	let header = '';

	if (alert.group === 'no_transactions') {
		header = t('(4) Alert on Lost of Transaction/Sales');
	} else if (alert.group === 'connectivity') {
		header = t('(1) Alert on Lost of Connectivity or Electricity');
	} else if (alert.group === 'error_code') {
		header = t('(5) Channel Errors');
	} else if (alert.group === 'stockout') {
		header = t('(6) Stockout Alert');
	} else if (alert.group === 'temperature') {
		const code = getAlertLabel(alert);
		if (code && code.startsWith('1')) {
			header = t('(1) Alert on Lost of Connectivity or Electricity');
		} else if (code && code.startsWith('2')) {
			header = t('(2) Operation Error / Critical Parts Failure');
		} else if (code && code.startsWith('3')) {
			header = t('(3) Preventive maintenance / Temp raise alert');
		}
	}

	const parts = [];
	if (header) parts.push(`<b>${header}</b>`);

	// Add subtitle (label)
	if (alert.label) {
		parts.push(alert.label);
	}

	// Add duration if available
	const duration = (alert.duration && String(alert.duration).toLowerCase() !== 'null' && String(alert.duration).toLowerCase() !== 'null hours') ? alert.duration : null;
	if (duration) {
		parts.push(t('Duration: :duration', { duration }));
	}

	// Add occurred at if available
	if (alert.occurred_at) {
		parts.push(t('Since: :time', { time: moment(alert.occurred_at).format('DD MMM YY, HH:mm') }));
	}

	return {
		content: parts.join('<br>'),
		html: true
	};
};


// Breaks down the "Remaining Channel#" figure. Operators read it as "channels
// with stock left" and report a bug when a machine with no empty channel still
// shows less than the full count — the missing ones are error-locked, not empty.
// The figure is count − outOfStockSku, where outOfStockSku is the number of
// channels that are empty OR error-locked; see App\Jobs\Vend\SaveVendChannelsJson.
// errorLockedInStockSku is the error-locked-but-not-empty subset, so
// count − outOfStock − errorLockedInStockSku always reproduces the figure
// without double-counting a channel that is both. Counts come from
// vendChannelTotalsJson so they can never disagree with the number on screen;
// the channel codes are best-effort detail from vendChannelsJson, whose error
// logs are filtered to those tied to a transaction, so fewer codes than errors
// can be listed. Rows written before the double-count fix lack the new keys —
// fall back to the raw log count so old blobs still render something sane.
function remainingChannelTooltip(vend) {
	const totals = vend?.vendChannelTotalsJson;
	if (!totals) return { content: '', html: true };

	const count = Number(totals['count']) || 0;
	const outOfStock = Number(totals['outOfStock']) || 0;
	const activeErrors = Number(totals['errorLockedInStockSku'] ?? totals['activeErrorLogs']) || 0;
	const remaining = count - (Number(totals['outOfStockSku']) || 0);

	const channels = vend.vendChannelsJson ?? [];
	const activeErrorLogs = channel => (channel.vendChannelErrorLogs ?? [])
		.filter(errorLog => !errorLog.is_error_cleared && ![4, 5, 7].includes(Number(errorLog.code)));

	const emptyCodes = channels
		.filter(channel => Number(channel.qty) === 0)
		.map(channel => `#${channel.code}${activeErrorLogs(channel).length ? ' ' + t('(also error-locked)') : ''}`);

	// Only the in-stock ones — an empty channel that also errors is already
	// listed above, and counting it here too is the bug this replaced.
	const errorLockedChannels = channels
		.filter(channel => Number(channel.qty) > 0 && activeErrorLogs(channel).length);
	const errorCodes = errorLockedChannels
		.flatMap(channel => activeErrorLogs(channel)
			.map(errorLog => t('#:channel (:code) since :time', { channel: channel.code, code: errorLog.code, time: errorLog.created_at })));

	const parts = [
		'<b>' + t('Remaining Channel#') + '</b>',
		t('Channels still sellable = not empty <i>and</i> not error-locked.'),
		t(':count total &minus; :empty empty &minus; :locked error-locked = <b>:remaining</b>', { count, empty: outOfStock, locked: activeErrors, remaining }),
	];

	if (emptyCodes.length) {
		parts.push('<b>' + t('Empty:') + '</b> ' + emptyCodes.join(', '));
	}
	if (errorCodes.length) {
		parts.push('<b>' + t('Error-locked:') + '</b><br>' + errorCodes.join('<br>'));
	}
	if (activeErrors > errorLockedChannels.length) {
		const hidden = activeErrors - errorLockedChannels.length;
		parts.push('<i>' + tc('+ :count more error-locked channel whose error is not tied to a transaction|+ :count more error-locked channels whose error is not tied to a transaction', hidden) + '</i>');
	}
	if (!emptyCodes.length && !errorCodes.length) {
		parts.push(t('All channels sellable.'));
	}

	return {
		content: parts.join('<br>'),
		html: true
	};
}

// Drives the yellow warning icon beside the Remaining Channel# figure. Same
// source as the tooltip's error-locked count (errorLockedInStockSku, with the
// pre-fix fallback), so the icon can never show without the breakdown
// listing an error-locked channel, and vice versa.
function hasErrorLockedChannels(vend) {
	const totals = vend?.vendChannelTotalsJson;
	if (!totals) return false;

	return (Number(totals['errorLockedInStockSku'] ?? totals['activeErrorLogs']) || 0) > 0;
}

function compareRefPrice(vend, channel) {
// let type = vend && vend.customer ? vend.customer.selling_price_type : vend.selling_price_type
// A machine on server price sells at it, not at the board price: the board price differing is no fault (2026-11-11).
if(channel && channel.server_amount != null && channel.server_amount > 0) {
	return 'text-gray-900'
}
if(channel && channel.amount && channel.amount != channel.ref_price) {
	return 'text-red-500'
}

return 'text-gray-900'
}

// Hover text for the "★ HH" badge in the Machine ID column (VendResource.happy_hour_campaigns).
function happyHourTooltip(hh) {
	let text = t('Happy Hour campaign ":name": −:pct% on :days, :window.', { name: hh.name, pct: hh.discount_pct, days: hh.days, window: hh.window })
	if (hh.starts_on) text += ' ' + t('Starts :date.', { date: hh.starts_on })
	if (hh.ends_on) text += ' ' + t('Last day :date.', { date: hh.ends_on })
	if (hh.ineligible) text += ' ' + t('Not running on this machine: :reason.', { reason: hh.ineligible })
	else if (hh.ignored_by) text += ' ' + t('Ignored on this machine: it runs UI Setting ":setting". Unbind the UI Setting to run Happy Hour here.', { setting: hh.ignored_by })
	return text
}

// Maps contract type code to human-readable label. Mirrors Customer/Summary.vue.
function contractTypeLabel(type) {
	switch (type) {
		case 'F':     return t('Free Placement')
		case 'S':     return t('Subsidized Plan')
		case 'R':     return t('Fix Rental')
		case 'U':     return t('Utility only')
		case 'R+U':   return 'R + U'
		case 'PS':    return 'PS'
		case 'PS+U':  return 'PS + U'
		case 'PSORU': return t('PS OR U')
		default:      return type ?? ''
	}
}

// Money formatter for cent amounts — mirrors the inline toLocaleString
// pattern used elsewhere on this page, honouring the operator country's
// currency symbol / exponent. Negative values get a leading '-'.
function fmtCents(cents) {
	if (cents == null) return ''
	const exp = operatorCountry.currency_exponent
	const sym = operatorCountry.currency_symbol
	const sign = Number(cents) < 0 ? '-' : ''
	const value = Math.abs(Number(cents)) / Math.pow(10, exp)
	return sign + sym + value.toLocaleString(undefined, {
		minimumFractionDigits: operatorCountry.is_currency_exponent_hidden ? 0 : exp,
		maximumFractionDigits: operatorCountry.is_currency_exponent_hidden ? 0 : exp,
	})
}

// External Subsidize for a row, in cents. Pulled live from the customer's
// current contract (Customer/Edit.vue): external_subsidize_amount is stored
// in dollars and only counts when the is_external_subsidize toggle is on.
// Returns 0 when disabled/unset.
function extSubCents(vend) {
	if (!vend || !vend.is_external_subsidize || vend.external_subsidize_amount == null) return 0
	return Math.round(Number(vend.external_subsidize_amount) * Math.pow(10, operatorCountry.currency_exponent))
}

// Net Loc Fee = Location Fees − External Subsidize (both in cents).
function netLocFeeCents(vend) {
	return Number(vend.location_fees_cents || 0) - extSubCents(vend)
}

// Returns the RESOLVED upcoming new product mapping object ({id, name, ...}) for
// a machine, or null when there isn't one. An upcoming mapping can live directly
// on the vend (vend.upcomingProductMapping) or on its current mapping
// (productMapping.upcomingProductMapping). 'N/A' is treated as "no upcoming
// mapping". Drives the "New" badge in the machine column.
//
// Precedence: the vend's OWN upcoming wins first, falling back to the current
// mapping's preset upcoming. Since the Setting/Edit form now lets ops manually
// set upcoming_product_mapping_id per machine, that per-machine value is the
// source of truth — matching the promotion logic (OpsJobController) and
// OpsJob/Edit.vue. Only fall back to the mapping's preset when the vend has no
// own upcoming (legacy rows never saved through the new form).
//
// Returns the whole object (not just the name) so the "New" badge can link
// straight to /product-mappings/{id}/edit. Both relations are eager-loaded as
// `:id,name` in VendController::customerIndex, so `id` is always present in
// practice — but the badge still falls back to plain text if it ever isn't,
// rather than rendering a link to /product-mappings/undefined/edit.
function getUpcomingMapping(vendData) {
	if (!vendData) return null
	const fromVend = vendData.upcomingProductMapping
		&& vendData.upcomingProductMapping.name !== 'N/A'
			? vendData.upcomingProductMapping
			: null
	// `&& fromVend.name` keeps EXACT parity with the pre-2026-08 version, which
	// held the name string here and so fell through to the mapping's preset when
	// the name was empty. Returning the object made that check vacuously true.
	// No mapping on live has a blank name (product_mappings.name is NOT NULL and
	// the controller validates it), so this is parity insurance, not a live fix.
	if (fromVend && fromVend.name) return fromVend
	const fromMapping = vendData.productMapping
		&& vendData.productMapping.upcomingProductMapping
		&& vendData.productMapping.upcomingProductMapping.name !== 'N/A'
			? vendData.productMapping.upcomingProductMapping
			: null
	return fromMapping
}

// Setting Chart line ("E014-BEC h") — the chart name with the machine's OWN
// Setting Chart version appended.
//
// Two distinct fields are in play and they are easy to confuse:
//   vend_vend_config_version  = "Current Version" on Setting/Edit — the version
//                               actually flashed onto THIS machine.
//   vend_config_version       = vend_configs.version, i.e. the chart's "Latest
//                               Version" — a property of the chart, not the
//                               machine.
// Only the current version is appended here. When the machine is NOT on the
// chart's Latest Version we deliberately do NOT concatenate the latest a second
// time; the whole line turns red instead, and the tooltip spells out both
// values. Current == latest (the normal case) stays grey.
//
// Both columns store "-" for "not set" (see vend_configs on live), so "-" and
// blank are normalised to absent rather than rendered. A chart with no Latest
// Version set can never be "out of date", so it never reds.
function settingChartVersion(value) {
	if (value === null || value === undefined) return ''
	const trimmed = String(value).trim()
	return (trimmed === '' || trimmed === '-') ? '' : trimmed
}

function settingChartLabel(vend) {
	const current = settingChartVersion(vend.vend_vend_config_version)
	return current ? vend.vend_config_name + ' ' + current : vend.vend_config_name
}

function settingChartIsOutdated(vend) {
	const latest = settingChartVersion(vend.vend_config_version)
	if (!latest) return false
	// Case-insensitive so a stray "H" vs "h" doesn't red the whole fleet; the
	// versions are single letters entered by hand on Setting/Edit.
	return settingChartVersion(vend.vend_vend_config_version).toLowerCase() !== latest.toLowerCase()
}

// How many versions the machine trails the chart by, walking the alphabetical
// sequence (VendConfig::VERSION is a..z): current a / latest c = 2. Null when
// either side is unset or not a single letter — an unknown gap, not a gap of 0.
function settingChartVersionsBehind(vend) {
	const current = settingChartVersion(vend.vend_vend_config_version).toLowerCase()
	const latest = settingChartVersion(vend.vend_config_version).toLowerCase()
	if (!/^[a-z]$/.test(current) || !/^[a-z]$/.test(latest)) return null
	return latest.charCodeAt(0) - current.charCodeAt(0)
}

// Red text says "not on latest"; the red border on top of it says "skipped at
// least one version" (a -> c with b never applied), so machines that have gone
// unupgraded through more than one release stand out from those one step behind.
function settingChartSkippedVersion(vend) {
	const behind = settingChartVersionsBehind(vend)
	return behind !== null && behind >= 2
}

function settingChartVersionTooltip(vend) {
	if (!settingChartIsOutdated(vend)) return ''
	const current = settingChartVersion(vend.vend_vend_config_version)
	const behind = settingChartVersionsBehind(vend)
	return t('Current Version: :current | Latest Version: :latest', { current: current || '-', latest: settingChartVersion(vend.vend_config_version) })
		+ (behind !== null && behind >= 2 ? ' | ' + t(':count versions behind', { count: behind }) : '')
}

// Name-only wrapper — kept because the Last 2 Job / Upcoming Job columns render
// the name inline. Delegates so there is ONE resolution path: changing the
// precedence above can never leave the badge and those columns disagreeing.
function getUpcomingMappingName(vendData) {
	const mapping = getUpcomingMapping(vendData)
	return mapping ? mapping.name : null
}

// Last Job mapping (the "Last Job" column) — frozen-aware. Once the last-job
// item is frozen, use the snapshot mapping names so the column reflects what the
// mapping was at that job; otherwise derive live from the vend mapping relations.
function lastJobMappingHas(oji) {
	if (!oji) return false
	if (oji.frozen_at) return !!(oji.frozen_mapping_current_name || lastJobMappingUpcoming(oji))
	return !!(oji.vend && (oji.vend.upcomingProductMapping || (oji.vend.productMapping && oji.vend.productMapping.upcomingProductMapping)))
}
function lastJobMappingCurrent(oji) {
	if (!oji) return ''
	if (oji.frozen_at) return oji.frozen_mapping_current_name || ''
	return oji.vend && oji.vend.productMapping ? oji.vend.productMapping.name : ''
}
function lastJobMappingUpcoming(oji) {
	if (!oji) return ''
	if (oji.frozen_at) {
		const via = oji.frozen_mapping_upcoming_via_current
		const direct = oji.frozen_mapping_upcoming_direct
		if (via && via !== 'N/A') return via
		if (direct && direct !== 'N/A') return direct
		return ''
	}
	if (!oji.vend) return ''
	// Prefer the vend's OWN manually-set upcoming, then fall back to the current
	// mapping's preset upcoming (matches getUpcomingMappingName + the promotion
	// logic). Frozen rows above keep their snapshot precedence untouched.
	if (oji.vend.upcomingProductMapping && oji.vend.upcomingProductMapping.name !== 'N/A') {
		return oji.vend.upcomingProductMapping.name
	}
	if (oji.vend.productMapping && oji.vend.productMapping.upcomingProductMapping && oji.vend.productMapping.upcomingProductMapping.name !== 'N/A') {
		return oji.vend.productMapping.upcomingProductMapping.name
	}
	return ''
}

// Mapping implementation date for a machine. binded_at is stamped (server-side,
// in the operator's timezone) whenever a vend's product mapping is changed or an
// upcoming mapping is promoted to current. Lets Ops see how long the current
// mapping has run so they can plan the next implementation. Returns null when
// binded_at is unset (e.g. mappings bound before the field existed).
// PERF: memoized per vend object (WeakMap) — the template calls this up to
// 3× per row per render, and each cold call builds several moment instances.
// The cache entry is keyed on binded_at AND today's date, so the result is
// byte-identical to recomputing (including the day-age rolling over at
// midnight or after a data reload swaps in new row objects).
const mappingDateInfoCache = new WeakMap()
function getMappingDateInfo(vendData) {
	if (!vendData || !vendData.binded_at) return null
	const today = moment().format('YYYY-MM-DD')
	const hit = mappingDateInfoCache.get(vendData)
	if (hit && hit.bindedAt === vendData.binded_at && hit.today === today) return hit.info
	const binded = moment(vendData.binded_at)
	if (!binded.isValid()) return null
	const days = moment().startOf('day').diff(binded.clone().startOf('day'), 'days')
	const ageLabel = days <= 0 ? t('today') : tc(':count day|:count days', days)
	const info = {
		date: binded.format('YYMMDD'),
		ageLabel,
		title: t('Current mapping implemented on :time (:age ago)', { time: binded.format('YYMMDD HH:mm'), age: ageLabel }),
	}
	mappingDateInfoCache.set(vendData, { bindedAt: vendData.binded_at, today, info })
	return info
}

function getVendsField() {
	return {
			...props.vends,
			data: props.vends.data.map((data) => {return {
					...data,
					// vendChannelsJson: props.indexType === 'customers' ? data.vend?.vendChannelsJson : data.vendChannelsJson,
			}})
	}
}

function getVendRecordsAmountAverageDayClass(amount) {
		if(amount >= 3000) {
				return 'text-green-700'
		} else if(amount >= 2000 && amount < 3000) {
				return 'text-blue-700'
		} else if(amount >= 1500 && amount < 2000) {
				return 'text-gray-700'
		} else if(amount >= 1000 && amount < 1500) {
				return 'text-red-700'
		}else {
				return 'text-gray-700 bg-red-300 px-1 rounded-sm'
		}
}

// VM Binding History cell — renders one entry as
// "<vend code> (<vend prefix>) <yymmdd>". Built as a single string (rather
// than adjacent template nodes) because Vue's whitespace condensing eats the
// separating spaces between interpolations. Every part is optional: the bind
// log only starts partway through the fleet's life, so an entry can carry a
// machine with no date, and older machines may have no prefix on record.
function vmBindingLabel(entry) {
		if (!entry) {
				return ''
		}
		const parts = []
		if (entry.vend_code !== null && entry.vend_code !== undefined && entry.vend_code !== '') {
				parts.push(String(entry.vend_code))
		}
		if (entry.vend_prefix_name) {
				parts.push('(' + entry.vend_prefix_name + ')')
		}
		if (entry.bound_at_short) {
				parts.push(entry.bound_at_short)
		}
		return parts.join(' ')
}

// Avg Mthly Sales $ — true average monthly sales over the machine's operating
// lifetime, NOT a 30-day projection. Numerator is lifetime sales
// (vend_records_amount_latest, raw minor units). Denominator is the COUNT of
// calendar months the machine has operated in, inclusive of both the begin
// month and the current month — e.g. a machine that started 2026-03-10 and is
// viewed in May 2026 has operated in Mar/Apr/May = 3 months, regardless of the
// day of month it started. The begin month is floored at 2023-01 (earliest
// reliable transaction data) so an abnormally old/garbage begin_date can't
// inflate the month count and crush the average. Floor of 1 month guards
// against bad data.
function avgMthlySales(vend) {
		const totals = vend.vendTransactionTotalsJson
		if (!totals || !('vend_records_amount_latest' in totals)) {
				return 0
		}
		const exponent = operatorCountry.currency_exponent ?? 2
		const lifetime = (totals['vend_records_amount_latest'] || 0) / Math.pow(10, exponent)

		// Single source of truth — shared from config/reporting.php so each
		// per-country deployment's floor matches the backend lifetime numerator.
		const floorStr = (usePage().props.reportingFloorDate || '2023-01-01')
		const FLOOR = new Date(floorStr + 'T00:00:00')
		let begin = vend.begin_date ? new Date(vend.begin_date + 'T00:00:00') : null
		if (!begin || isNaN(begin.getTime()) || begin < FLOOR) {
				begin = FLOOR
		}

		const now = new Date()
		// Inclusive calendar-month count between begin month and current month.
		const months = Math.max(
				1,
				(now.getFullYear() - begin.getFullYear()) * 12 + (now.getMonth() - begin.getMonth()) + 1
		)

		return lifetime / months
}

// Drill-down from the two "today" figures on this row - Sales(qty) Today and
// the 1d error rate - into /vends/transactions, pre-filtered to this machine
// and today. Both figures are the same window: totals_json.today_* and
// one_day_* are both built from daysVendTransactions(0, 0) in
// SyncVendTransactionTotalsJson, i.e. today's calendar day.
//
// `codes` is the Transaction page's own "Machine ID" filter (LIKE match, same
// as typing the code into that box); date_from/date_to are its date range.
// Transaction.vue hydrates all three from the query string on mount, so the
// filter panel there shows what the link actually applied.
// Payment rails fitted to a machine but silent for 48 h (App\Support\PaymentRailIdle, Brian
// 2026-10-17): the Card Terminal, LCD Monitor (QR / Omise) and Coin Float badges get a red frame;
// hovering says why, clicking opens the machine's last 7 days of Sales Transactions in a new tab.
const RAIL_IDLE_FRAME = 'relative ring-2 ring-red-500 ring-offset-1 shadow-[0_0_0_4px_rgba(239,68,68,0.15)]'
// Grab badge hover: merchant ID, Grab's store name, then why it is red.
function grabStoreTooltip(store) {
	const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]))
	const lines = [
		'<div class="font-semibold">' + esc(store.state === 'problem' ? t('Grab store not selling') : t('Grab store selling')) + '</div>',
		'<div>' + esc(store.merchant_id) + '</div>',
	]
	if (store.store_name) lines.push('<div>' + esc(store.store_name) + '</div>')
	for (const reason of (store.reasons || [])) lines.push('<div class="mt-1">• ' + esc(reason) + '</div>')
	lines.push('<div class="mt-1 opacity-80">' + esc(t('Click to open it on Grab Stores')) + '</div>')
	return lines.join('')
}

const RAIL_NAMES = { card: tk('card'), qr: 'QR (Omise)', cash: tk('cash') }

function railIdle(vend, rail) {
		return vend.payment_idle?.[rail] || null
}

function railIdleShort(vend, rail) {
		const idle = railIdle(vend, rail)
		if (!idle) return ''
		if (idle.hours_since === null) return { card: t('No card ever'), qr: t('No QR ever'), cash: t('No cash ever') }[rail]
		const time = idle.hours_since >= 72 ? Math.floor(idle.hours_since / 24) + 'd' : Math.floor(idle.hours_since) + 'h'
		return { card: t('No card :time', { time }), qr: t('No QR :time', { time }), cash: t('No cash :time', { time }) }[rail]
}

function railIdleTooltip(vend, rail) {
		const idle = railIdle(vend, rail)
		if (!idle) return ''
		const name = t(RAIL_NAMES[rail])
		const last = idle.last_at
				? t('Last :rail sale: :ago (:time).', { rail: name, ago: moment(idle.last_at).fromNow(), time: moment(idle.last_at).format('D MMM HH:mm') })
				: t('No :rail sale on record for this machine.', { rail: name })
		const lines = [
				'<strong>' + t('No :rail sale in the last 48 h', { rail: name }) + '</strong>',
				last,
				idle.machine_idle
						? t('The machine took no sale of any kind in 48 h either — check it is up before the payment device.')
						: t('Other payments are still coming in, so this payment device is the likely fault.'),
				'<span class="opacity-80">' + t('Click to open its Sales Transactions in a new tab.') + '</span>',
		]
		return '<div class="max-w-xs space-y-1 text-left">' + lines.map((l) => `<div>${l}</div>`).join('') + '</div>'
}

// From the rail's last sale (so that sale is on screen), at least the last 7 days, at most 31.
function railTransactionsUrl(vend, rail) {
		const lastAt = railIdle(vend, rail)?.last_at
		let from = moment().subtract(6, 'days').startOf('day')
		if (lastAt && moment(lastAt).isBefore(from)) from = moment(lastAt).startOf('day')
		const floor = moment().subtract(30, 'days').startOf('day')
		if (from.isBefore(floor)) from = floor

		return '/vends/transactions?' + new URLSearchParams({
				codes: vend.code ?? '',
				date_from: from.format('YYYY-MM-DD'),
				date_to: moment().format('YYYY-MM-DD'),
		}).toString()
}

function openRailTransactions(vend, rail) {
		if (railIdle(vend, rail)) {
				window.open(railTransactionsUrl(vend, rail), '_blank', 'noopener')
		}
}

function todayTransactionsUrl(vend) {
		const today = moment().format('YYYY-MM-DD')

		return '/vends/transactions?' + new URLSearchParams({
				codes: vend.code ?? '',
				date_from: today,
				date_to: today,
		}).toString()
}

function onChannelOverviewClicked(vendData) {
		vend.value = vendData
		// Smart freezers report no channel telemetry, so the vending overview
		// would render blank. Route them to the planogram-driven 2D basket view.
		// Smart chillers get their own layer view (CityBox planogram + live stock),
		// the same one Dashboard Lite uses.
		if (isChiller(vendData)) {
			showChillerChannelOverviewModal.value = true
		} else if (isFreezer(vendData) || vendData.product_mapping_is_smart) {
			showSmartChannelOverviewModal.value = true
		} else {
			showChannelOverviewModal.value = true
		}
}

function onChillerChannelOverviewClosed() {
		showChillerChannelOverviewModal.value = false
}

function onChannelOverviewClosed() {
		showChannelOverviewModal.value = false
}

function onSmartChannelOverviewClosed() {
		showSmartChannelOverviewModal.value = false
}

function onCreateClicked() {
		type.value = 'create'
		vend.value = null
		showCreateModal.value = true
}

function onCreateModalClose() {
		showCreateModal.value = false
}

function onEditClicked(vendData) {
		type.value = 'edit'
		vend.value = vendData
		showEditModal.value = true
}

function onGeneratePickListClicked() {
	if(vends.value.data.some(vend => vend.is_selected == true)) {
			axios({
					method: 'POST',
					url: '/vends/pick-lists',
					data: vends.value.data.filter((vend) => { return vend.is_selected == true }),
			}).then(response => {
					pickLists.value = response.data
			}).catch(error => {
			}).finally(() => {
					showPickListModal.value = true
			})
	}
}

function onAssignJobClicked() {
	showAssignJobModal.value = true
}

function onAssignJobModalClose() {
	showAssignJobModal.value = false
}

function onMapMarkerClicked(customer) {
customerModel.value = [{
	sequence: props.vends.data.findIndex((data) => data.customer_id == customer.id) + 1,
	...customer
}];
showMapMarkerModal.value = true;
}

function onMapAllMarkerClicked() {
	// Extract all the opsJobItems' customer information and send the request
	customerModel.value = props.vends.data.map((customer, index) => ({
		sequence: index + 1,
		...customer
	}));
	showMapMarkerModal.value = true;
}

function onMapMarkerModalClose() {
	showMapMarkerModal.value = false
}

// ── Coin Float history pop-up ────────────────────────────────────────────
const coinFloatExponent = () => operatorCountry.currency_exponent ?? 2

function coinFloatDisplay(raw) {
	if (raw === null || raw === undefined) return '—'
	return (raw / Math.pow(10, coinFloatExponent())).toFixed(2)
}

function coinFloatDelta(delta) {
	if (delta === null || delta === undefined) return '—'
	const v = delta / Math.pow(10, coinFloatExponent())
	return (v >= 0 ? '+' : '') + v.toFixed(2)
}

function formatCoinFloatTime(ts) {
	if (!ts) return '—'
	const d = new Date(ts)
	if (isNaN(d.getTime())) return ts
	const pad = (n) => String(n).padStart(2, '0')
	return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

function onCoinFloatClicked(vendData) {
	coinFloatVend.value = vendData
	coinFloatLogs.value = []
	coinFloatError.value = ''
	coinFloatLoading.value = true
	showCoinFloatModal.value = true

	axios.get(`/vends/${vendData.id}/coin-float-history`, { params: { days: 14 } })
		.then((response) => {
			coinFloatLogs.value = response.data?.data ?? []
		})
		.catch((error) => {
			coinFloatLogs.value = []
			coinFloatError.value = (error?.response?.status
				? t('Could not load coin float history (HTTP :status). The endpoint may be unreachable or the table not yet migrated.', { status: error.response.status })
				: t('Could not load coin float history. The endpoint may be unreachable or the table not yet migrated.'))
		})
		.finally(() => {
			coinFloatLoading.value = false
		})
}

function onCoinFloatModalClose() {
	showCoinFloatModal.value = false
}

function exportCoinFloatCsv() {
	if (!coinFloatLogs.value.length) return

	const header = ['Machine ID', 'Date/Time', 'Coin Float', 'Change', 'Coin Acceptor']
	const rows = coinFloatLogs.value.map((row) => {
		const acceptor = row.coin_stat == 3 ? 'Active' : (row.coin_stat == 1 ? 'Inactive' : 'NA')
		return [
			vendCodeLabel(coinFloatVend.value),
			formatCoinFloatTime(row.created_at),
			coinFloatDisplay(row.coin_cnt),
			row.delta === null || row.delta === undefined ? '' : coinFloatDelta(row.delta),
			acceptor,
		]
	})

	const escape = (val) => {
		const s = String(val ?? '')
		return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s
	}
	const csv = [header, ...rows].map((r) => r.map(escape).join(',')).join('\n')

	const blob = new Blob(["﻿" + csv], { type: 'text/csv;charset=utf-8;' })
	const url = URL.createObjectURL(blob)
	const link = document.createElement('a')
	link.href = url
	link.download = `coin-float-${vendCodeLabel(coinFloatVend.value) || 'machine'}-14d.csv`
	document.body.appendChild(link)
	link.click()
	document.body.removeChild(link)
	URL.revokeObjectURL(url)
}

function onJobAssigned() {
	onAssignJobModalClose()

}

function onModalClose() {
		showEditModal.value = false
}

function onPickListModalClose() {
		showPickListModal.value = false
}

// function onProductAvailableModalClicked() {
// 	showProductAvailabilityModal.value = true
// }

// function onProductAvailabilityModalClose() {
// 	showProductAvailabilityModal.value = false
// }

function onShowAllFiltersClicked() {
		showAllFilters.value = !showAllFilters.value
}

// The stored totals the trend graphs read (SyncVendTransactionTotalsJson) — {} when the row has none.
const totalsOf = (vend) => vend.vendTransactionTotalsJson || {}
const happyHourTrend = (vend) => totalsOf(vend).happy_hour || null
const nonHhTooltip = (hh) => '<div class="mb-1 font-semibold">' + t('Non-HH % (last 7 days)') + '</div>'
	+ '<div class="mb-1 opacity-80">' + t('Related sales that were not Happy Hour units — every HH sale and every basket holding one, counted whole — the campaign page\'s formula, in $') + '</div>'
	+ '<div>' + t('Related sales <b>:related</b>, of which Happy Hour <b>:hh</b>', { related: money(hh.related_revenue_7d), hh: money(hh.hh_revenue_7d) }) + '</div>'
// Integer cents → the operator's currency, at display only.
// A currency shown without decimals (rupiah) prints none: IDN read "Rp20000.00" (audit 2026-11-07 UI2-07).
const money = (cents) => `${operatorCountry?.currency_symbol ?? '$'}${(Number(cents || 0) / Math.pow(10, operatorCountry?.currency_exponent ?? 2)).toFixed(operatorCountry?.is_currency_exponent_hidden ? 0 : 2)}`

// "Show Alert/Error" (Brian, 2026-10-19): a search with the page's other filters kept.
const alertsOnly = computed(() => !!props.machineAlerts)
// Its red count, like an unread badge: the listed total while the list is open, otherwise fetched
// after paint for the page's current filters (POST /vends/customers/alert-count, ~0.3 s server time).
const fetchedAlertCount = ref(null)
const alertCount = computed(() => props.machineAlerts ? props.machineAlerts.total : fetchedAlertCount.value)
let alertCountFor = null
function loadAlertCount() {
	if (props.indexType !== 'customers' || props.machineAlerts) return
	const params = Object.fromEntries(new URLSearchParams(window.location.search))
	delete params.alerts_only
	delete params.alert_reason
	const key = JSON.stringify(params)
	if (key === alertCountFor) return
	alertCountFor = key
	axios.post('/vends/customers/alert-count', params)
		.then(res => { if (alertCountFor === key) fetchedAlertCount.value = res.data.total })
		.catch(() => { if (alertCountFor === key) { fetchedAlertCount.value = null; alertCountFor = null } })
}
onMounted(loadAlertCount)
// A Search with other filters changes what the button would list; re-count for them.
watch(() => usePage().url, () => nextTick(loadAlertCount))
function toggleAlertsOnly() {
	filters.value.alerts_only = !alertsOnly.value
	filters.value.alert_reason = ''
	onSearchFilterUpdated()
}
function filterAlertReason(key) {
	filters.value.alerts_only = true
	filters.value.alert_reason = key
	onSearchFilterUpdated()
}

function onSearchFilterUpdated() {
	router.get(baseUrl.value, {
			autoload: true,
			// Defer the heavy columns for big page sizes so the table paints
			// fast; the backend ignores this when sorting by a heavy column.
			defer_aggregates: (ENABLE_DEFERRED_AGGREGATES && DEFER_PAGE_SIZES.includes(filters.value.numberPerPage?.id)) ? 1 : 0,
			...filters.value,
			cashless_mfg: filters.value.cashless_mfg?.id ?? '',
			modem_type_id: filters.value.modem_type_id?.id ?? '',
			lcd_monitor_id: filters.value.lcd_monitor_id?.id ?? '',
			delivery_platform_id: filters.value.delivery_platform_id.id,
			grab_store_state: filters.value.grab_store_state?.id ?? '',
			deviceType: filters.value.deviceType.id,
			errors: filters.value.errors.map((error) => { return error.id }),
			fan_rpm: filters.value.fan_rpm.id,
			frequency_per_week_status: filters.value.frequency_per_week_status.map((frequency) => { return frequency.id }),
			location_type_id: filters.value.locationType.id,
			next_planned_date: filters.value.next_planned_date,
			next_planned_driver: filters.value.next_planned_driver.id,
			operators: filters.value.operators.filter(operator => operator).map((operator) => { return operator.id }),
			is_active: filters.value.is_active.id,
			customer_status: (filters.value.customer_status?.length ? filters.value.customer_status.map((s) => s.id) : ['all']),
			is_binded_customer: filters.value.is_binded_customer.id,
			is_door_open: filters.value.is_door_open.id,
			is_mqtt: filters.value.is_mqtt.id,
			is_mqtt_active: filters.value.is_mqtt_active.id,
			is_online: filters.value.is_online.id,
			is_sensor: filters.value.is_sensor.id,
			preferredDays: filters.value.preferredDays.map((preferredDay) => { return preferredDay.id }),
			// is_testing: filters.value.is_testing.id,
			status: filters.value.status.id,
			// vend_prefix_id: filters.value.vend_prefix_id.id,
			productMappings: filters.value.productMappings.map((pm) => { return pm.id }),
			// Overrides the object array spread by ...filters.value above — the
			// backend expects bare ids (numeric, or the 'none' sentinel).
			upcomingProductMappings: filters.value.upcomingProductMappings.map((pm) => { return pm.id }),
			telcos: filters.value.telcos.map(telco => telco.id),
			vendConfigs: filters.value.vendConfigs.map(vc => vc.id),
			vendContracts: filters.value.vendContracts.map(vc => vc.id),
			vendModels: filters.value.vendModels.map((vendModel) => { return vendModel.id }),
			vendPrefixes: filters.value.vendPrefixes.map((vendPrefix) => { return vendPrefix.id }),
			zones: filters.value.zones.map((zone) => { return zone.id }),
			numberPerPage: filters.value.numberPerPage.id,
	}, {
			preserveState: true,
			preserveScroll: true, // Ensure this is set
			// replace: true,
			onFinish: visit => {
					vends.value = getVendsField()
					now.value = moment().format('HH:mm:ss')
					hasSearched.value = true
					// Clear any prior deferred state so a non-deferred load (e.g.
					// switching All → 50) doesn't keep stale Phase-2 totals/banner.
					deferredTotals.value = null
					aggregatesLoading.value = false
					// If the server returned a deferred page, fetch the heavy
					// columns now and merge them in.
					maybeFetchDeferredAggregates()
			},
	})
}

// Phase 2 of the deferred load: when the server returned a deferred page
// (totals.deferred === true), POST the on-screen rows and merge the heavy
// $/stock/job columns + recomputed card totals back in. No-op when deferral
// is off or the page wasn't deferred. Fully revertible via the kill switch.
function maybeFetchDeferredAggregates() {
	if (!ENABLE_DEFERRED_AGGREGATES) return;
	if (!props.totals || props.totals.deferred !== true) return;

	const list = vends.value?.data ?? [];
	const rows = list
			.filter(r => r && r.customer_id != null)
			.map(r => ({ vend_id: r.vend_id ?? null, customer_id: r.customer_id }));
	if (!rows.length) { deferredTotals.value = null; return; }

	aggregatesLoading.value = true;
	deferredTotals.value = null;
	axios.post('/vends/customers/aggregates', {
			rows,
			operators: filters.value.operators.filter(o => o).map(o => o.id),
	})
	.then(({ data: resp }) => {
			const map = (resp && resp.rows) ? resp.rows : {};
			const target = vends.value?.data ?? [];
			for (const row of target) {
					const key = row.vend_id != null ? String(row.vend_id) : ('cust-' + row.customer_id);
					const agg = map[key];
					if (agg) Object.assign(row, agg);
			}
			// New array reference so the table + cards re-render with merged values.
			vends.value = { ...vends.value, data: [...target] };
			if (resp && resp.totals) deferredTotals.value = resp.totals;
			aggregatesLoading.value = false;
	})
	.catch(() => {
			// Phase 2 failed — recover by loading the heavy columns the normal
			// (synchronous) way so the user never sees permanent placeholder 0s.
			router.reload({
					data: { defer_aggregates: 0 },
					only: ['vends', 'totals'],
					preserveScroll: true,
					onFinish: () => {
							vends.value = getVendsField();
							deferredTotals.value = null;
							aggregatesLoading.value = false;
					},
			});
	});
}

function onVendTempClicked(vendId, type) {

		const url = '/vends/' + vendId + '/temp/' + type

		window.open(url, '_blank')
		// router.get('/vends/' + vendId + '/temp/' + type)
}

function onIsShowOperationDivButtonClicked() {
			isShowOperationDiv.value = !isShowOperationDiv.value
}

function refreshProductOptions(data) {

	router.reload({
		only: ['productOptions'],
		data: {
			productFilters: data
		}
	});
}

function resetFilters() {
		router.get(baseUrl.value)
}

function sortTable(sortKey, inverse = false) {
filters.value.sortBy = !filters.value.sortBy
if(inverse && filters.value.sortKey != sortKey) {
		filters.value.sortBy = !filters.value.sortBy
}
filters.value.sortKey = sortKey
onSearchFilterUpdated()
}

// Persist the inline-edited customer-level Note. Same endpoint and refresh
// pattern as Customer/Summary.vue — POST to /customers/{id}/update-notes
// and then router.reload only the `vends` prop so filters, scroll, etc. are
// preserved. We key off vend.customer_id because in the customers-index
// path each row's customer_id is the canonical customer being edited.
function onNotesChanged(vend) {
	const customerId = vend?.customer_id ?? vend?.id;
	if (!customerId) return;
	axios.post('/customers/' + customerId + '/update-notes', {
		notes: vend.notes,
	})
		.then(() => {
			router.reload({ only: ['vends'], preserveScroll: true });
		})
		.catch((error) => {
			console.error('Error updating customer notes:', error);
		});
}

// Auto-grow the inline-edit textareas (Ops Note + Site Note) so the
// full content is visible without scrolling inside the cell. Bound via
// :ref-callback (initial mount + after vends partial-reload swaps row
// instances) and via @input for live typing. nextTick guarantees the
// new value is in the DOM before we measure scrollHeight.
// PERF: skip re-measuring when the content hasn't changed since the last
// grow. The inline :ref="(el) => autoGrowTextarea(el)" callbacks are
// re-created on every re-render of this (very large) page, so Vue re-invokes
// them for every textarea on every render — and each scrollHeight read forces
// a full layout pass (2 textareas × every row × every render). The height
// only depends on the value (the wrapper width is fixed at w-[82px]), so
// re-measuring the same value is pure waste. @input still passes here with a
// changed value, so live typing keeps auto-growing as before. The last-grown
// value is tracked in a WeakMap (not a data- attribute) so the rendered DOM
// stays byte-identical; entries are GC'd with their elements.
const autoGrowLastValue = new WeakMap();
function autoGrowTextarea(el) {
	if (!el) return;
	if (autoGrowLastValue.get(el) === el.value) return;
	autoGrowLastValue.set(el, el.value);
	nextTick(() => {
		el.style.height = 'auto';
		el.style.height = el.scrollHeight + 'px';
	});
}

// Same shape as onNotesChanged — separate endpoint so the two free-text
// fields (Site Note for finance/admin, Ops Note for refilling/operations)
// have independent audit trails. Hits /customers/{id}/update-ops-note and
// partial-reloads `vends` so the audit line refreshes without losing state.
function onOpsNoteChanged(vend) {
	const customerId = vend?.customer_id ?? vend?.id;
	if (!customerId) return;
	axios.post('/customers/' + customerId + '/update-ops-note', {
		ops_note: vend.ops_note,
	})
		.then(() => {
			router.reload({ only: ['vends'], preserveScroll: true });
		})
		.catch((error) => {
			console.error('Error updating customer ops note:', error);
		});
}

function toggleSelectAll() {
	if(isSelectedAll.value) {
			vends.value.data.forEach((vend) => {
					// Unbound machines (Include unbound? on) have no site, so
					// nothing to assign a job to — leave them unselected.
					vend.is_selected = !!vend.customer_id
			})
	} else {
			vends.value.data.forEach((vend) => {
					vend.is_selected = false
			})
	}
}

function onExportChannelExcelClicked() {
loading.value = true
axios({
		method: 'get',
		url: '/vends/channels/excel',
		params: {
				...filters.value,
				cashless_mfg: filters.value.cashless_mfg?.id ?? '',
				modem_type_id: filters.value.modem_type_id?.id ?? '',
				lcd_monitor_id: filters.value.lcd_monitor_id?.id ?? '',
				delivery_platform_id: filters.value.delivery_platform_id.id,
				grab_store_state: filters.value.grab_store_state?.id ?? '',
				deviceType: filters.value.deviceType.id,
				errors: filters.value.errors.map((error) => { return error.id }),
				frequency_per_week_status: filters.value.frequency_per_week_status.map((frequency) => { return frequency.id }),
				location_type_id: filters.value.locationType.id,
				operators: filters.value.operators.map((operator) => { return operator.id }),
				preferredDays: filters.value.preferredDays.map((preferredDay) => { return preferredDay.id }),
				is_active: filters.value.is_active.id,
				customer_status: (filters.value.customer_status?.length ? filters.value.customer_status.map((s) => s.id) : ['all']),
				is_binded_customer: filters.value.is_binded_customer.id,
				is_door_open: filters.value.is_door_open.id,
				is_mqtt: filters.value.is_mqtt.id,
				is_mqtt_active: filters.value.is_mqtt_active.id,
				is_online: filters.value.is_online.id,
				is_sensor: filters.value.is_sensor.id,
				is_testing: filters.value.is_testing.id,
				status: filters.value.status.id,
				// vend_prefix_id: filters.value.vend_prefix_id.id,
				telcos: filters.value.telcos.map(telco => telco.id),
				vendConfigs: filters.value.vendConfigs.map(vc => vc.id),
				vendContracts: filters.value.vendContracts.map(vc => vc.id),
				vendModels: filters.value.vendModels.map((vendModel) => { return vendModel.id }),
				vendPrefixes: filters.value.vendPrefixes.map((vendPrefix) => { return vendPrefix.id }),
				zones: filters.value.zones.map((zone) => { return zone.id }),
		},
		responseType: 'blob',
}).then(response => {
		fileDownload(response.data, 'Vending_Channels_' + moment().format('YYMMDDhhmmss') +'.xlsx')
}).catch(error => {
		console.log(error)
}).finally(() => {
		loading.value = false
})
}
</script>
