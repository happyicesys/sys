<template>

  <Head :title="$t('Simcard')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Simcard') }}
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
        <!-- Summary (Brian, 2026-11-06): each card counts SIMs and, clicked,
             lists just those (SimcardSummary; follows the package filter). -->
        <div class="mt-2 grid grid-cols-2 sm:grid-cols-5 lg:grid-cols-10 gap-2">
          <button
            v-for="card in summaryCards"
            :key="card.key"
            type="button"
            class="rounded-md border px-2 py-2 text-left transition"
            :class="[card.tone, activeFlag === card.key ? 'ring-2 ring-indigo-500 ring-offset-1' : '', card.key === 'registered' ? 'cursor-default' : 'hover:shadow']"
            :title="card.hint"
            @click="onCardClicked(card.key)"
          >
            <div class="text-xs font-medium leading-tight">{{ card.label }}</div>
            <div class="mt-1 text-xl font-bold leading-none">{{ card.count }}</div>
          </button>
        </div>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
          <span v-if="historySince">{{ $t('Daily history since :date. Usage is read from the telco every 10 minutes.', { date: historySince }) }}</span>
          <span v-else>{{ $t('Daily history starts with the next telco reading. Used yesterday, the graph and Silent fill in from tomorrow.') }}</span>
          <button type="button" class="text-blue-700 hover:underline" @click="showGraph = !showGraph">
            {{ showGraph ? $t('Hide daily graph') : $t('Show daily graph') }}
          </button>
        </div>
        <div v-if="showGraph" class="mt-2 grid grid-cols-1 md:grid-cols-2 gap-3">
          <DailyBarChart
            :title="$t('SIM cards connected per day')"
            :dates="usageGraph.map(d => d.date)"
            :bars="usageGraph.map(d => d.connected)"
            :barLabel="$t('Passed data')"
            :line="usageGraph.map(d => d.on_machine)"
            :lineLabel="$t('In a machine')"
          />
          <DailyBarChart
            :title="$t('Data used per day')"
            :total="$t(':total in 30 days', { total: graphTotalMb })"
            :dates="usageGraph.map(d => d.date)"
            :bars="usageGraph.map(d => d.mb)"
            :barLabel="$t('MB used')"
            :format="formatMb"
          />
        </div>

          <!-- <div class="flex flex-col md:flex-row md:space-x-3 space-y-1 md:space-y-0"> -->
        <div class="grid grid-cols-1 md:grid-cols-6 gap-2 mt-3">
          <SearchInput :placeholderStr="$t('Simcard Number')" v-model="filters.code">
            {{ $t('Simcard Number') }}
          </SearchInput>
          <SearchInput :placeholderStr="$t('Machine ID')" v-model="filters.vend_code">
            {{ $t('Machine ID') }}
          </SearchInput>
          <SearchInput :placeholderStr="$t('Site name / ID')" v-model="filters.customer" @keyup.enter="onSearchFilterUpdated()">
            {{ $t('Site') }}
          </SearchInput>
          <div>
            <label for="text" class="block text-sm font-medium text-gray-700">
              {{ $t('SimCard Package') }}
            </label>
            <MultiSelect
              v-model="filters.telco_id"
              :options="telcoOptions"
              trackBy="id"
              valueProp="id"
              label="name"
              :placeholder="$t('Select')"
              open-direction="bottom"
              class="mt-1"
            >
            </MultiSelect>
          </div>
          <div>
            <label for="text" class="block text-sm font-medium text-gray-700">
              {{ $t('Status') }}
            </label>
            <MultiSelect
              v-model="filters.usage_status"
              :options="usageStatusOptionList"
              trackBy="id"
              valueProp="id"
              label="name"
              :placeholder="$t('Select')"
              open-direction="bottom"
              class="mt-1"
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
              <Button type="button" class="rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-400 hover:bg-gray-100"
                  @click.prevent="onExportExcelClicked()">
                  <div class="flex space-x-1">
                      <div>
                          <ArrowDownTrayIcon v-if="!loading" class="h-4 w-4" aria-hidden="true"/>
                          <svg v-if="loading" aria-hidden="true" class="mr-2 w-4 h-4 text-gray-200 animate-spin fill-red-600" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                              <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="currentColor"/>
                              <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentFill"/>
                          </svg>
                      </div>
                      <span>
                          {{ $t('Excel') }}
                      </span>
                  </div>
              </Button>
            </div>
          </div>
          <div class="flex flex-col space-y-2">
              <p class="text-sm text-gray-700 leading-5 flex space-x-1">
                  <span>{{ $t('Showing') }}</span>
                  <span class="font-medium">{{ simcards.meta.from ?? 0 }}</span>
                  <span>{{ $t('to') }}</span>
                  <span class="font-medium">{{ simcards.meta.to ?? 0 }}</span>
                  <span>{{ $t('of') }}</span>
                  <span class="font-medium">{{ simcards.meta.total }}</span>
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
                    <TableHeadSort modelName="code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('code')">
                      {{ $t('Simcard Number') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="vend_code" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('vend_code')">
                      {{ $t('Machine ID') }}
                    </TableHeadSort>
                    <TableHead>
                      {{ $t('Card Terminal') }}
                    </TableHead>
                    <TableHeadSort modelName="site" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('site')">
                      {{ $t('Site') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="apk_version" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('apk_version')">
                      {{ $t('Machine APK') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="telco_id" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('telco_id')">
                      {{ $t('SimCard Package') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="signal" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('signal')">
                      {{ $t('Signal Strength') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="used_yesterday" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('used_yesterday')">
                      {{ $t('Used Yesterday / Today') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="usage_balance_mb" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('usage_balance_mb')">
                      {{ $t('Data Left') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="usage_last_used_at" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('usage_last_used_at')">
                      {{ $t('Last Used') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="usage_status" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('usage_status')">
                      {{ $t('Status') }}
                    </TableHeadSort>
                    <TableHeadSort modelName="updated_at" :sortKey="filters.sortKey" :sortBy="filters.sortBy" @sort-table="sortTable('updated_at')">
                      {{ $t('Updated By') }}
                    </TableHeadSort>
                    <TableHead>
                    </TableHead>
                  </tr>
                </thead>
                  <tbody class="bg-white">
                    <tr v-for="(simcard, telcoIndex) in simcards.data" :key="simcard.id" class="divide-x divide-y-2 divide-gray-300 odd:bg-white even:bg-gray-100">
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        {{ simcards.meta.from + telcoIndex }}
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-left">
                        <div>{{ simcard.code }}</div>
                        <!-- Where mark1 and the telco disagree (SimcardSummary checks). -->
                        <div v-if="simcard.summary && simcard.summary.checks.length" class="mt-1 flex flex-col items-start space-y-0.5">
                          <span
                            v-for="check in simcard.summary.checks"
                            :key="check"
                            class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border bg-amber-100 text-amber-800 border-amber-300"
                          >
                            {{ checkLabel(check) }}
                          </span>
                        </div>
                      </TableData>
                      <!-- Machine ID — one link per bound machine, in the same
                           order as the Site / Machine APK columns so the three
                           stacks line up. Opens the Operation Dashboard filtered
                           to that machine (codes= + autoload=true, the same link
                           Machine Health uses), in a new tab so the Simcard list
                           and its filters survive the click. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="machineCodes(simcard).length" class="flex flex-col items-center space-y-1">
                          <MachineIdLink
                            v-for="machine in machineCodes(simcard)"
                            :key="machine.id"
                            :code="machine.code"
                          />
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- The card terminal holding this SIM, if a terminal does. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <a v-if="simcard.card_terminal_id" class="text-blue-700 underline font-mono" target="_blank" :href="'/card-terminal-units?terminal_id=' + encodeURIComponent(simcard.card_terminal_id)">
                          {{ simcard.card_terminal_id }}
                        </a>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- The Site each bound machine sits at — displayed Site ID
                           (customers.id + 20000) over the site name, one block per
                           bound machine, in the same order as the Machine ID column.
                           Unbound simcards, and machines sitting at no Site, show '—'. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-left">
                        <div v-if="simcard.sites && simcard.sites.length" class="flex flex-col space-y-1">
                          <template v-for="site in simcard.sites" :key="site.vend_id">
                            <a
                              v-if="site.id"
                              class="text-blue-700 hover:underline"
                              target="_blank"
                              :href="'/customers/' + site.id + '/edit'"
                            >
                              {{ site.ref_id }}<br>
                              {{ site.name }}
                            </a>
                            <span v-else class="text-gray-400">—</span>
                          </template>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- The APK versionCode the bound machine last reported, over
                           either channel (OTA check-in or the PWRON frame) — the JS
                           twin of Vend::reportedApkVersion(). One line per bound
                           machine, in the same order as the Machine ID column. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="apkVersions(simcard).length" class="flex flex-col items-center space-y-1">
                          <span v-for="apk in apkVersions(simcard)" :key="apk.id">{{ apk.version }}</span>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div>{{ simcard.telco.name }}</div>
                        <!-- The package the telco says the SIM is on; amber when
                             its size does not match this package's quota. -->
                        <div
                          v-if="simcard.usage_package_name"
                          class="mt-1 text-xs"
                          :class="hasCheck(simcard, 'package_differs') ? 'font-bold text-amber-700' : 'text-gray-500'"
                          :title="$t('Package at the telco')"
                        >
                          {{ $t('Telco: :name', { name: simcard.usage_package_name }) }}
                        </div>
                      </TableData>
                      <!-- What the bound machine actually reports (vends.internet_*,
                           same data as the Machine List's SIM Card block): the live
                           carrier + signal pill (1-2 red, 3 yellow, 4-5 green).
                           Nothing shows when no bound machine has reported a link. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="onlineStates(simcard).length || reportedLink(simcard)" class="flex flex-col items-center space-y-1">
                          <span
                            v-for="state in onlineStates(simcard)"
                            :key="state.id"
                            class="text-xs font-bold"
                            :class="state.class"
                          >
                            {{ state.label }}
                          </span>
                          <template v-if="reportedLink(simcard)">
                            <span class="text-xs font-bold text-gray-700">{{ internetLinkTitle(reportedLink(simcard)) }}</span>
                            <span
                              v-if="signalBars(reportedLink(simcard)) || reportedLink(simcard).internet_source === 'none'"
                              class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border"
                              :class="signalBadgeClass(reportedLink(simcard))"
                            >
                              {{ signalBars(reportedLink(simcard)) || $t('No Link') }}
                            </span>
                          </template>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- Used yesterday / today, from the daily history. Click
                           for the SIM's last 30 days. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <button
                          v-if="simcard.summary && simcard.summary.has_api"
                          type="button"
                          class="flex flex-col items-center w-full hover:bg-blue-50 rounded px-1"
                          :title="$t('Show the last 30 days')"
                          @click="openUsage(simcard)"
                        >
                          <span class="text-sm" :class="simcard.summary.used_yesterday_mb > 0 ? 'text-gray-900' : 'text-gray-400'">
                            {{ formatMbOrDash(simcard.summary.used_yesterday_mb) }}
                          </span>
                          <span class="text-xs" :class="simcard.summary.used_today_mb > 0 ? 'text-blue-700' : 'text-gray-400'">
                            {{ $t('Today :mb', { mb: formatMbOrDash(simcard.summary.used_today_mb) }) }}
                          </span>
                          <span v-if="simcard.summary.avg_daily_mb !== null" class="text-xs text-gray-400">
                            {{ $t('Avg :mb/day', { mb: formatMb(simcard.summary.avg_daily_mb) }) }}
                          </span>
                        </button>
                        <span v-else class="text-xs text-gray-400">{{ $t('No usage data') }}</span>
                      </TableData>
                      <!-- Data left: the telco's balance (or the package quota
                           less used), as a bar of the package, and when it runs
                           out at the 7-day average. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="typeof simcard.usage_balance_mb === 'number'" class="flex flex-col items-center space-y-1 min-w-[7rem]">
                          <span class="text-sm font-medium" :class="lowPct(simcard) ? 'text-red-700' : 'text-gray-900'">
                            {{ $t(':mb left', { mb: formatMb(simcard.usage_balance_mb) }) }}
                          </span>
                          <div v-if="simcard.summary && simcard.summary.balance_pct !== null" class="h-2 w-full rounded bg-gray-200 overflow-hidden" :title="$t(':pct% left', { pct: simcard.summary.balance_pct })">
                            <div class="h-2" :class="balanceBarClass(simcard)" :style="{ width: Math.max(2, simcard.summary.balance_pct) + '%' }"></div>
                          </div>
                          <span v-if="simcard.summary && simcard.summary.total_mb" class="text-xs text-gray-500">
                            {{ $t(':used of :total', { used: formatMb(simcard.usage_used_mb), total: formatMb(simcard.summary.total_mb) }) }}
                          </span>
                          <span v-if="simcard.summary && simcard.summary.runs_out_on" class="text-xs" :class="runsOutEarly(simcard) ? 'font-bold text-red-700' : 'text-gray-500'" :title="runsOutEarly(simcard) ? $t('Runs out before the package expires') : ''">
                            {{ $t('Runs out ~:date', { date: simcard.summary.runs_out_on }) }}
                          </span>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- Last used: the last telco reading at which used MB went up. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="simcard.usage_last_used_at" class="flex flex-col items-center" :title="simcard.usage_last_used_at">
                          <span class="text-sm" :class="simcard.summary && simcard.summary.flags.silent ? 'font-bold text-red-700' : 'text-gray-900'">
                            {{ shortTimeAgo(simcard.usage_last_used_ago) }}
                          </span>
                        </div>
                        <span v-else-if="simcard.summary && simcard.summary.flags.silent" class="text-xs font-bold text-red-700">{{ $t('No data seen') }}</span>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- Live telco-API snapshot (simcards:sync-usage, every 10 min):
                           the current package's status / active / expire / used data,
                           the same four values the telco's own portal shows. '—' =
                           telco has no usage API mapped, or nothing synced yet. -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="simcard.usage_status" class="flex flex-col items-center space-y-1">
                          <span
                            class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border"
                            :class="usageStatusBadgeClass(simcard)"
                          >
                            {{ simcard.usage_status }}
                          </span>
                          <span
                            v-if="simcard.usage_active_at"
                            class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border bg-gray-100 text-gray-700 border-gray-300"
                          >
                            {{ $t('Act :date', { date: simcard.usage_active_at }) }}
                          </span>
                          <span
                            v-if="simcard.usage_expire_at"
                            class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border"
                            :class="usageExpireBadgeClass(simcard)"
                          >
                            {{ $t('Exp :date', { date: simcard.usage_expire_at }) }}
                            <template v-if="simcard.summary && simcard.summary.expire_days_left !== null && simcard.summary.expire_days_left >= 0">
                              · {{ $t(':days d', { days: simcard.summary.expire_days_left }) }}
                            </template>
                          </span>
                          <span
                            v-if="typeof simcard.usage_used_mb === 'number'"
                            class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border bg-blue-100 text-blue-800 border-blue-300"
                          >
                            {{ simcard.usage_used_mb.toFixed(2) }} MB
                          </span>
                          <span v-if="simcard.usage_synced_at" class="text-xs text-gray-400">{{ shortTimeAgo(simcard.usage_synced_at) }}</span>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <!-- Who last edited this simcard + when (same two-line pattern as
                           OpsJob Index's Created By). '—' = never edited since the column
                           was added (updated_by is only stamped on Edit saves). -->
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div v-if="simcard.updatedBy && simcard.updatedBy.name" class="flex flex-col space-y-1">
                          <span>{{ simcard.updatedBy.name }}</span>
                          <span class="text-xs text-gray-500">{{ simcard.updated_at }}</span>
                        </div>
                        <span v-else class="text-gray-400">—</span>
                      </TableData>
                      <TableData :currentIndex="telcoIndex" :totalLength="simcards.length" inputClass="text-center">
                        <div class="flex justify-center space-x-1">
                          <Button
                            type="button" class="bg-gray-300 hover:bg-gray-400 px-3 py-2 text-xs text-gray-800 flex space-x-1"
                            @click="onEditClicked(simcard)"
                          >
                            <PencilSquareIcon class="w-4 h-4"></PencilSquareIcon>
                            <span>
                                {{ $t('Edit') }}
                            </span>
                          </Button>
                          <Button
                            type="button" class="bg-red-300 hover:bg-red-400 px-3 py-2 text-xs text-red-800 flex space-x-1"
                            @click="onDeleteClicked(simcard)"
                          >
                            <TrashIcon class="w-4 h-4"></TrashIcon>
                            <span>
                                {{ $t('Delete') }}
                            </span>
                          </Button>
                        </div>
                      </TableData>
                      </tr>
                <tr v-if="!simcards.data.length">
                  <td colspan="24" class="relative whitespace-nowrap py-4 pr-4 pl-3 text-sm font-medium sm:pr-6 lg:pr-8 text-center">
                      {{ $t('No Results Found') }}
                  </td>
                </tr>
              </tbody>
            </table>
            <Paginator v-if="simcards.data.length" :links="simcards.links" :meta="simcards.meta"></Paginator>
          </div>
      </div>
    </div>
  </div>
  <Form
      v-if="showModal"
      :simcard="simcard"
      :telcos="telcos"
      :vends="vends"
      :type="type"
      :showModal="showModal"
      @modalClose="onModalClose"
  >
  </Form>
  <Teleport to="body">
    <Modal :open="!!usageSim" @modalClose="usageSim = null">
      <template #header>
        <span>{{ $t('Data used per day') }} · {{ usageSim ? usageSim.code : '' }}</span>
      </template>
      <div v-if="usageLoading" class="text-sm text-gray-500">{{ $t('Loading...') }}</div>
      <div v-else-if="usageDays.length">
        <div v-if="usagePackage" class="mb-2 text-sm text-gray-600">{{ $t('Telco: :name', { name: usagePackage }) }}</div>
        <DailyBarChart
          :title="$t('Last 30 days')"
          :total="$t(':total in 30 days', { total: formatMb(usageDays.reduce((a, d) => a + (d.mb || 0), 0)) })"
          :dates="usageDays.map(d => d.date)"
          :bars="usageDays.map(d => d.mb)"
          :barLabel="$t('MB used')"
          :format="formatMb"
          heightClass="h-64"
        />
        <p class="mt-2 text-xs text-gray-500">{{ $t('A day with no bar has no telco reading.') }}</p>
      </div>
    </Modal>
  </Teleport>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import { vendCodeLabel } from '@/utils/vendCode';
import Button from '@/Components/Button.vue';
import Form from '@/Pages/Simcard/Form.vue';
import DailyBarChart from '@/Components/Simcard/DailyBarChart.vue';
import Modal from '@/Components/Modal.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import Paginator from '@/Components/Paginator.vue';
import SearchInput from '@/Components/SearchInput.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
import { ArrowDownTrayIcon, BackspaceIcon, MagnifyingGlassIcon, PencilSquareIcon, PlusIcon, TrashIcon } from '@heroicons/vue/20/solid';
import TableHead from '@/Components/TableHead.vue';
import TableData from '@/Components/TableData.vue';
import TableHeadSort from '@/Components/TableHeadSort.vue';
import { ref, computed, onMounted } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { t, tk } from '@/i18n';
import moment from 'moment';
import { internetLinkTitle, signalBars, signalBadgeClass } from '@/constants/internetLink';

// The bound machine's live-reported link (vends.internet_*) for the Signal
// Strength column — first bound vend that has ever reported one, else null.
function reportedLink(simcard) {
  const vends = simcard.vends || [];
  return vends.find((v) => v.internet_source) || null;
}

// Bound machines for the Machine ID column — id + code only, in the same order
// as the Site column, so the two stacks line up row for row. A machine with no
// code (never happens in practice) is left out rather than linked to nothing.
function machineCodes(simcard) {
  return (simcard.vends || [])
    .filter((vend) => vend.code)
    .map((vend) => ({ id: vend.id, code: vendCodeLabel(vend) }));
}

// Online/Offline per bound machine, for the top line of the Signal Strength
// column. Straight off vends.is_online — the machine's own HTTP heartbeat
// (SyncOnlineStatus marks it offline after 15 quiet minutes), the same signal
// the Operation Dashboard shows. This is NOT a telco reading: VoicePing's
// sim-info API carries package/usage only and has no network-attach state, so
// the machine heartbeat is the only online evidence mark1 has. A machine that
// has never checked in reads 'N/A' rather than 'Offline'.
function onlineStates(simcard) {
  return (simcard.vends || []).map((vend) => {
    if (!vend.last_updated_at) {
      return { id: vend.id, label: 'N/A', class: 'text-gray-400' };
    }
    return vend.is_online
      ? { id: vend.id, label: t('Online'), class: 'text-green-600' }
      : { id: vend.id, label: t('Offline'), class: 'text-red-600' };
  });
}

// Reported APK versionCode per bound machine, for the Machine APK column.
// Mirrors Vend::reportedApkVersion(): the OTA check-in writes
// vends.apk_version_code, the PWRON frame writes apk_ver_json.apkver, and the
// higher of the two is what the machine is actually running. Machines that
// have never reported either are left out (0 would read as a real version).
function apkVersions(simcard) {
  return (simcard.vends || [])
    .map((vend) => ({
      id: vend.id,
      version: Math.max(
        Number(vend.apk_version_code) || 0,
        Number(vend.apk_ver_json && vend.apk_ver_json.apkver) || 0
      ),
    }))
    .filter((apk) => apk.version > 0);
}

// Shorten the backend "x seconds/minutes/... ago" string (SimcardResource
// sends usage_synced_at as diffForHumans()) into a compact unit — e.g.
// "39 seconds ago" -> "39s ago". Same pattern as CustomerIndex.
function shortTimeAgo(str) {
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
}

// Status column badge colors. Status values come from the telco API
// (VoicePing: package status like "Activated"/"Expired", or card-level
// simStatus like "Normal" when no package) — unknown values fall back to gray
// rather than guessing.
function usageStatusBadgeClass(simcard) {
  const status = (simcard.usage_status || '').toLowerCase()
  if (['activated', 'normal', 'active'].includes(status)) {
    return 'bg-green-100 text-green-800 border-green-300'
  }
  if (['expired', 'deactivated', 'closed', 'suspended', 'terminated'].includes(status)) {
    return 'bg-red-100 text-red-800 border-red-300'
  }
  return 'bg-gray-100 text-gray-700 border-gray-300'
}

// Expire badge urgency — red once past, amber within 3 days (flags computed
// server-side in SimcardResource so no date parsing happens here).
function usageExpireBadgeClass(simcard) {
  if (simcard.usage_expired) {
    return 'bg-red-100 text-red-800 border-red-300'
  }
  if (simcard.usage_expiring_soon) {
    return 'bg-amber-100 text-amber-800 border-amber-300'
  }
  return 'bg-gray-100 text-gray-700 border-gray-300'
}

// SimcardSummary's checks — where mark1 and the telco disagree.
const CHECK_LABELS = {
  activated_no_machine: tk('Activated, on no machine'),
  many_machines: tk('On 2+ machines'),
  not_activated_in_machine: tk('In a machine, not activated'),
  package_differs: tk('Telco package differs'),
}

function checkLabel(check) {
  return CHECK_LABELS[check] ? t(CHECK_LABELS[check]) : check
}

function hasCheck(simcard, check) {
  return !!(simcard.summary && simcard.summary.checks.includes(check))
}

function formatMb(mb) {
  if (mb === null || mb === undefined) return '—'
  const n = Number(mb)
  if (n >= 1024) return (n / 1024).toFixed(2) + ' GB'
  return (n >= 100 ? n.toFixed(0) : n.toFixed(1)) + ' MB'
}

function formatMbOrDash(mb) {
  return mb === null || mb === undefined ? '—' : formatMb(mb)
}

// The bar shows how much is left; an early run-out date is said in red under it.
function lowPct(simcard) {
  return simcard.summary?.balance_pct !== null && simcard.summary?.balance_pct !== undefined
    && simcard.summary.balance_pct < (props.summaryConfig?.low_balance_pct ?? 20)
}

function balanceBarClass(simcard) {
  const pct = simcard.summary?.balance_pct ?? 100
  if (lowPct(simcard)) return 'bg-red-500'
  if (pct < 50) return 'bg-amber-400'
  return 'bg-green-500'
}

// Runs out before the package expires (or is already low).
function runsOutEarly(simcard) {
  return !!(simcard.summary?.flags.low_balance && simcard.summary?.runs_out_on)
}

const props = defineProps({
  simcards: Object,
  telcos: Object,
  // SimcardSummary: card counts, the 30-day graph, when history began.
  summaryCounts: { type: Object, default: () => ({}) },
  usageGraph: { type: Array, default: () => [] },
  historySince: { type: String, default: null },
  summaryConfig: { type: Object, default: () => ({}) },
  // The Status filter's options — the values the telco APIs actually report,
  // handed down by the controller so page and filter can never drift.
  usageStatusOptions: Array,
  vends: Object,
})

// The summary cards, in screen order; each but Registered filters the table.
const summaryCards = computed(() => {
  const c = props.summaryCounts || {}
  const cfg = props.summaryConfig || {}
  return [
    { key: 'registered', label: t('Registered'), count: c.registered ?? 0, tone: 'bg-white border-gray-300 text-gray-800', hint: t('SIM cards in ConnectVend') },
    { key: 'activated', label: t('Activated'), count: c.activated ?? 0, tone: 'bg-white border-gray-300 text-gray-800', hint: t('The telco says Activated: we pay for these') },
    { key: 'on_machine', label: t('In a machine'), count: c.on_machine ?? 0, tone: 'bg-white border-gray-300 text-gray-800', hint: t('Bound to a machine in ConnectVend') },
    { key: 'used_today', label: t('Used today'), count: c.used_today ?? 0, tone: 'bg-blue-50 border-blue-200 text-blue-900', hint: t('Passed data today') },
    { key: 'used_yesterday', label: t('Used yesterday'), count: c.used_yesterday ?? 0, tone: 'bg-blue-50 border-blue-200 text-blue-900', hint: t('Passed data yesterday') },
    { key: 'silent', label: t('Silent :hours h', { hours: cfg.silent_hours ?? 24 }), count: c.silent ?? 0, tone: (c.silent ? 'bg-red-50 border-red-200 text-red-800' : 'bg-white border-gray-300 text-gray-800'), hint: t('Activated and in a machine, but no data for :hours hours', { hours: cfg.silent_hours ?? 24 }) },
    { key: 'low_balance', label: t('Low balance'), count: c.low_balance ?? 0, tone: (c.low_balance ? 'bg-red-50 border-red-200 text-red-800' : 'bg-white border-gray-300 text-gray-800'), hint: t('Under :pct% left, or at this rate it runs out before it expires', { pct: cfg.low_balance_pct ?? 20 }) },
    { key: 'expiring', label: t('Expiring :days d', { days: cfg.expiring_days ?? 30 }), count: c.expiring ?? 0, tone: (c.expiring ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-white border-gray-300 text-gray-800'), hint: t('Package expires within :days days', { days: cfg.expiring_days ?? 30 }) },
    { key: 'check', label: t('Needs checking'), count: c.check ?? 0, tone: (c.check ? 'bg-amber-50 border-amber-200 text-amber-800' : 'bg-white border-gray-300 text-gray-800'), hint: t('Activated on no machine, on 2+ machines, in a machine but not activated, or the telco package differs') },
    { key: 'no_data', label: t('No usage data'), count: c.no_data ?? 0, tone: 'bg-gray-50 border-gray-200 text-gray-600', hint: t('Package has no usage API') },
  ]
})

const graphTotalMb = computed(() => formatMb((props.usageGraph || []).reduce((a, d) => a + (d.mb || 0), 0)))
const showGraph = ref(false)
const activeFlag = ref(new URLSearchParams(window.location.search).get('flag') || '')

function onCardClicked(key) {
  if (key === 'registered') {
    if (!activeFlag.value) return
    activeFlag.value = ''
  } else {
    activeFlag.value = activeFlag.value === key ? '' : key
  }
  onSearchFilterUpdated()
}

// One SIM's last 30 days (simcards/{id}/usage).
const usageSim = ref(null)
const usageDays = ref([])
const usagePackage = ref(null)
const usageLoading = ref(false)

function openUsage(simcard) {
  usageSim.value = simcard
  usageDays.value = []
  usagePackage.value = null
  usageLoading.value = true
  axios.get('/simcards/' + simcard.id + '/usage').then(response => {
    usageDays.value = response.data.days
    usagePackage.value = response.data.package_name
  }).catch(() => {
    toast.error(t('Failed to load usage'), { timeout: 3000 })
  }).finally(() => {
    usageLoading.value = false
  })
}

const filters = ref({
  code: '',
  vend_code: '',
  customer: '',
  telco_id: '',
  usage_status: '',
  sortKey: '',
  sortBy: true,
  numberPerPage: 100,
})
const loading = ref(false)
const showModal = ref(false)
const simcard = ref()
const type = ref('')
const toast = useToast()
const numberPerPageOptions = ref([])
const telcoOptions = ref([])
const usageStatusOptionList = ref([])

onMounted(() => {
  numberPerPageOptions.value = [
    { id: 100, value: 100 },
    { id: 200, value: 200 },
    { id: 500, value: 500 },
    { id: 'All', value: t('All') },
  ]
  filters.value.numberPerPage = numberPerPageOptions.value[0]
  telcoOptions.value = props.telcos.data.map((data) => {return {
    id: data.id,
    name: data.name,
  }})
  usageStatusOptionList.value = (props.usageStatusOptions || []).map((status) => {return {
    id: status,
    name: status,
  }})

  // A link from the Package page or an alert email arrives with its filters
  // in the URL; show them in the boxes so the next search keeps them.
  const query = new URLSearchParams(window.location.search)
  for (const key of ['code', 'vend_code', 'customer']) {
    if (query.get(key)) filters.value[key] = query.get(key)
  }
  if (query.get('telco_id')) {
    filters.value.telco_id = telcoOptions.value.find(o => String(o.id) === query.get('telco_id')) || ''
  }
  if (query.get('usage_status')) {
    filters.value.usage_status = usageStatusOptionList.value.find(o => o.id === query.get('usage_status')) || ''
  }
})

// Everything the page and its Excel export send to the server: the filter box
// values, flattened out of the MultiSelect objects.
function queryParams() {
  return {
    ...filters.value,
    flag: activeFlag.value,
    telco_id: filters.value.telco_id?.id ?? '',
    usage_status: filters.value.usage_status?.id ?? '',
  }
}

// Excel — the grid exactly as filtered and sorted, without the page limit.
function onExportExcelClicked() {
  loading.value = true
  axios({
    method: 'get',
    url: '/simcards/excel',
    params: queryParams(),
    responseType: 'blob',
  }).then(response => {
    fileDownload(response.data, 'Simcards' + moment().format('YYMMDDHHmmss') + '.xlsx')
  }).catch(() => {
    toast.error(t("Failed to export simcards"), { timeout: 3000 })
  }).finally(() => {
    loading.value = false
  })
}

function onCreateClicked() {
  type.value = 'create'
  simcard.value = null
  showModal.value = true
}

function onDeleteClicked(simcard) {
  const approval = confirm(t('Are you sure to delete :name?', { name: simcard.code }));
  if (!approval) {
      return;
  }
  router.delete('/simcards/' + simcard.id, {
    onSuccess: () => {
      toast.success(t("Simcard deleted successfully"), { timeout: 3000 })
    },
    onError: () => {
      toast.error(t("Failed to delete simcard"), { timeout: 3000 })
    }
  })
}

function onEditClicked(telcoValue) {
  type.value = 'update'
  simcard.value = telcoValue
  showModal.value = true
}

function onSearchFilterUpdated() {
  router.get('/simcards', {
      ...queryParams(),
      numberPerPage: filters.value.numberPerPage.id,
  }, {
      preserveState: true,
      replace: true,
  })
}

function resetFilters() {
  router.get('/simcards')
}

function sortTable(sortKey) {
  filters.value.sortKey = sortKey
  filters.value.sortBy = !filters.value.sortBy
  onSearchFilterUpdated()
}

function onModalClose() {
  showModal.value = false
}
</script>