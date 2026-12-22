<template>

  <Head :title="$t('Cash Back')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Cash Back') }}
        <span class="ml-1 align-middle inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border bg-violet-100 text-violet-800 border-violet-300">
          {{ $t('Vending :version+', { version: minVendingApkVersion }) }}
        </span>
      </h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <!-- Tabs (Brian, 2026-12-13): Results, Codes, Settings; the tab is kept in the address (?tab=). -->
      <div class="-mx-3 sm:-mx-6 lg:-mx-8 flex border-b border-gray-200 bg-white rounded-t-md overflow-x-auto">
        <button v-for="tb in tabs" :key="tb.key" type="button" @click="setTab(tb.key)"
          class="px-4 py-2.5 text-sm font-semibold whitespace-nowrap border-b-2 -mb-px"
          :class="tab === tb.key ? 'border-blue-500 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700'">
          {{ tb.label }}<span v-if="tb.badge !== undefined" class="ml-1 rounded-full bg-gray-100 px-1.5 text-[11px] font-normal text-gray-600">{{ tb.badge }}</span>
        </button>
      </div>

      <!-- One filter bar for Results and Codes -->
      <div v-if="tab !== 'settings'" class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white border border-t-0 rounded-b-md px-3 py-2">
        <!-- Touch screen and keypad codes are never counted together (Brian, 2026-12-15). -->
        <div class="mb-2 flex flex-wrap items-center gap-2">
          <div class="inline-flex rounded-md border border-gray-300 overflow-hidden text-sm" role="group">
            <button v-for="s in sources" :key="s.key" type="button" @click="setSource(s.key)"
              class="px-3 py-1.5 font-semibold min-h-[36px]"
              :class="source === s.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-50'">
              {{ s.label }}
            </button>
          </div>
          <span class="text-[11px] text-gray-500">{{ source === 'keypad' ? $t('Codes the screen showed after a keypad or cash sale.') : (source === 'freezer' ? $t('Codes earned on a smart freezer.') : $t('Codes earned by paying on the touch screen.')) }}</span>
        </div>
        <div class="grid grid-cols-2 sm:flex sm:flex-wrap sm:items-end gap-2">
          <!-- The app's shared DatePicker (yyyy-MM-dd), as on Sales Transactions (Brian, 2026-12-14): a native date box shows mm/dd/yyyy on a US-locale phone. -->
          <div class="col-span-2 sm:col-span-1">
            <DatePicker v-model="range.from" :maxDate="range.to || undefined" :clearable="false">{{ $t('Codes given from') }}</DatePicker>
          </div>
          <div class="col-span-2 sm:col-span-1">
            <DatePicker v-model="range.to" :minDate="range.from || undefined" :clearable="false">{{ $t('To') }}</DatePicker>
          </div>
          <!-- Operator (Brian, 2026-12-16): opens on the usual default, as every Operator filter does. -->
          <div class="col-span-2 sm:w-80">
            <OperatorFilter v-model="pickedOperators" />
          </div>
          <div class="col-span-2 sm:w-72">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Machine') }}</label>
            <MultiSelect v-model="pickedMachine" :options="machines" mode="single" valueProp="id" label="label" :canClear="true"
              :placeholder="$t('All')" open-direction="bottom" class="mt-1" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Paid by') }}</label>
            <select v-model="range.rail" :class="inputClass">
              <option value="">{{ $t('All') }}</option>
              <option value="qr">{{ $t('QR') }}</option>
              <option value="card">{{ $t('Card') }}</option>
              <option v-if="source === 'keypad'" value="cash">{{ $t('Cash') }}</option>
            </select>
          </div>
          <template v-if="tab === 'codes'">
            <div>
              <label class="block text-sm font-medium text-gray-700">{{ $t('Status') }}</label>
              <select v-model="search.status" :class="inputClass">
                <option value="">{{ $t('All') }}</option>
                <option v-for="(label, key) in filterLabels" :key="key" :value="key">{{ label }}</option>
              </select>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700">{{ $t('Code') }}</label>
              <input type="text" v-model="search.code" :class="inputClass" :placeholder="$t('e.g. KKKR5Q')" @keyup.enter="apply()" />
            </div>
          </template>
          <div class="col-span-2 flex items-end gap-2">
            <Button class="bg-blue-500 hover:bg-blue-600 text-white flex space-x-1" @click="apply()">
              <MagnifyingGlassIcon class="w-4 h-4" />
              <span>{{ $t('Search') }}</span>
            </Button>
            <button type="button" class="text-xs text-gray-600 hover:underline pb-2" @click="resetFilters()">{{ $t('Reset') }}</button>
          </div>
        </div>
        <p class="mt-1 text-[11px] text-gray-500">{{ $t('Codes given in these dates, followed to today. Voided codes are left out.') }}</p>
      </div>
      <!-- Settings -->
      <div v-show="tab === 'settings'" class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border border-t-0 rounded-t-none px-3 py-3">
        <p class="text-xs text-gray-500">
          {{ $t('After a customer pays by QR or card on the screen, the machine shows a Cash Back code worth the amount below. They key it in on a later visit (any machine of the group) and it comes off that order. A code works once; what a cheaper order leaves unused is lost. If the order it paid for fails to dispense, the code comes back as if it was never used. The customer only ever sees the amount, never the percent.') }}
        </p>

        <div class="mt-3 grid grid-cols-1 md:grid-cols-6 gap-3">
          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Name') }}</label>
            <input type="text" v-model="form.name" :class="inputClass" :disabled="!canEdit" />
            <p v-if="form.errors.name" class="text-red-600 text-xs mt-1">{{ form.errors.name }}</p>
          </div>

          <div class="md:col-span-2">
            <span class="block text-sm font-medium text-gray-700">{{ $t('Reward') }}</span>
            <div class="mt-2 flex items-center gap-5">
              <label class="inline-flex items-center gap-1.5 text-sm text-gray-700">
                <input type="radio" value="percent" v-model="form.reward_type" :disabled="!canEdit" />
                <span>{{ $t('Percent of what was paid') }}</span>
              </label>
              <label class="inline-flex items-center gap-1.5 text-sm text-gray-700">
                <input type="radio" value="fixed" v-model="form.reward_type" :disabled="!canEdit" />
                <span>{{ $t('Fixed amount') }}</span>
              </label>
            </div>
          </div>

          <div v-if="form.reward_type === 'percent'">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 1 percent') }}</label>
            <input type="number" min="1" max="50" v-model.number="form.percent" :class="inputClass" :disabled="!canEdit" />
            <p v-if="form.errors.percent" class="text-red-600 text-xs mt-1">{{ form.errors.percent }}</p>
          </div>
          <div v-else>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 1 amount') }}</label>
            <input type="number" min="0" step="0.01" v-model.number="money_.fixed" :class="inputClass" :disabled="!canEdit" />
            <p v-if="form.errors.fixed_cents" class="text-red-600 text-xs mt-1">{{ form.errors.fixed_cents }}</p>
          </div>
          <div v-if="form.reward_type === 'percent'">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Most per order') }}</label>
            <input type="number" min="0" step="0.01" v-model="money_.max" :class="inputClass" :placeholder="$t('No limit')" :disabled="!canEdit" />
          </div>
          <div v-else></div>

          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Minimum paid to earn') }}</label>
            <input type="number" min="0" step="0.01" v-model="money_.minSpend" :class="inputClass" :placeholder="$t('Any amount')" :disabled="!canEdit" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 1 valid for (days)') }}</label>
            <input type="number" min="1" :max="60" v-model.number="form.expiry_days" :class="inputClass" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">{{ expiryHint }}</p>
            <p v-if="form.errors.expiry_days" class="text-red-600 text-xs mt-1">{{ form.errors.expiry_days }}</p>
          </div>
          <div v-if="form.reward_type === 'percent'">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 2 percent') }}</label>
            <input type="number" min="1" max="50" v-model.number="form.percent_2" :class="inputClass" :placeholder="$t('None')" :disabled="!canEdit" />
            <p v-if="form.errors.percent_2" class="text-red-600 text-xs mt-1">{{ form.errors.percent_2 }}</p>
          </div>
          <div v-else>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 2 amount') }}</label>
            <input type="number" min="0" step="0.01" v-model="money_.fixed2" :class="inputClass" :placeholder="$t('None')" :disabled="!canEdit" />
            <p v-if="form.errors.fixed_cents_2" class="text-red-600 text-xs mt-1">{{ form.errors.fixed_cents_2 }}</p>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Level 2 days after level 1') }}</label>
            <input type="number" min="0" :max="Math.max(0, 60 - (Number(form.expiry_days) || 0))" v-model.number="level2Days" :class="inputClass" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">{{ $t('Counted from the day level 1 ends. 0 = one level only. Used early gets more.') }}</p>
            <p v-if="form.errors.expiry_days_2" class="text-red-600 text-xs mt-1">{{ form.errors.expiry_days_2 }}</p>
          </div>
          <div v-if="form.reward_type === 'percent'">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Happy Hour items percent') }}</label>
            <input type="number" min="0" max="50" v-model.number="form.happy_hour_percent" :class="inputClass" :placeholder="$t('None')" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">{{ $t('The same at level 1 and level 2. Blank or 0 = Happy Hour items earn nothing. Needs app 335 (vending machine) or 72 (freezer).') }}</p>
            <p v-if="form.errors.happy_hour_percent" class="text-red-600 text-xs mt-1">{{ form.errors.happy_hour_percent }}</p>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Usable after (minutes)') }}</label>
            <input type="number" min="0" max="1440" v-model.number="form.wait_minutes" :class="inputClass" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">{{ $t('Stops buying twice in a row to stack Cash Back.') }}</p>
          </div>
          <div v-if="operatorSwitches.length" class="md:col-span-6">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Operators') }}</label>
            <div class="mt-1 flex flex-wrap gap-1.5">
              <a v-for="o in operatorSwitches" :key="o.id" :href="`/operators/${o.id}/edit#cash-back`" target="_blank"
                class="inline-flex items-center rounded px-2 py-0.5 text-xs font-semibold border"
                :class="o.on ? 'bg-green-50 text-green-800 border-green-300' : 'bg-gray-50 text-gray-500 border-gray-200 line-through'">
                {{ o.name }} · {{ o.on ? $t('On') : $t('Off') }}
              </a>
            </div>
            <p class="text-xs text-gray-500 mt-1">{{ $t('Switched on or off per operator on Operator → Edit. An operator switched off neither gives nor accepts Cash Back codes.') }}</p>
          </div>
          <div class="md:col-span-4">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Machines that never give it') }}</label>
            <MultiSelect v-model="selectedExcludedVends" :options="machines" mode="tags" trackBy="id" valueProp="id" label="label"
              :placeholder="$t('Machines to leave out')" open-direction="bottom" class="mt-1" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">
              {{ $t(':ready of :total machines can run it now; the rest join when they reach app :version.', { ready: readyCount, total: machines.length, version: minVendingApkVersion }) }}
              {{ $t('A machine left out here still accepts Cash Back codes.') }}
            </p>
          </div>

          <div class="md:col-span-6 rounded-md bg-indigo-50 border border-indigo-200 px-3 py-2 text-sm text-indigo-900">
            <span class="font-semibold">{{ $t('Example') }}:</span>
            {{ example }}
            <template v-if="happyHourExample">{{ happyHourExample }}</template>
          </div>

          <!-- Keypad Cash Back (Brian, 2026-12-15; named so 2026-12-15 evening): its own switch and reward, counted apart on Results. -->
          <div class="md:col-span-6 rounded-md border border-amber-200 bg-amber-50/50 px-3 py-2">
            <label class="inline-flex items-center gap-2 text-sm font-semibold text-gray-800">
              <input type="checkbox" v-model="form.is_keypad_earn" class="rounded border-gray-300" :disabled="!canEdit" />
              <span>{{ $t('Keypad Cash Back') }}</span>
            </label>
            <p class="text-xs text-gray-600 mt-1">
              {{ $t('After a customer buys with the keypad (cash, card or QR at the machine), the touch screen shows a Cash Back code for 30 seconds, with a Close button. Machines on app :version or later only. These codes are counted apart: pick Keypad Cash Back on Results.', { version: keypadMinVendingApkVersion }) }}
            </p>
            <div v-if="form.is_keypad_earn" class="mt-2 grid grid-cols-1 md:grid-cols-6 gap-3">
              <label class="md:col-span-6 inline-flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" v-model="keypadSame" class="rounded border-gray-300" :disabled="!canEdit" />
                <span>{{ $t('Same reward as the touch screen') }}</span>
              </label>
              <template v-if="!keypadSame">
                <div v-if="form.reward_type === 'percent'">
                  <label class="block text-sm font-medium text-gray-700">{{ $t('Keypad level 1 percent') }}</label>
                  <input type="number" min="1" max="50" v-model.number="form.keypad_percent" :class="inputClass" :placeholder="String(form.percent ?? '')" :disabled="!canEdit" />
                  <p v-if="form.errors.keypad_percent" class="text-red-600 text-xs mt-1">{{ form.errors.keypad_percent }}</p>
                </div>
                <div v-else>
                  <label class="block text-sm font-medium text-gray-700">{{ $t('Keypad level 1 amount') }}</label>
                  <input type="number" min="0" step="0.01" v-model="money_.keypadFixed" :class="inputClass" :placeholder="String(money_.fixed ?? '')" :disabled="!canEdit" />
                  <p v-if="form.errors.keypad_fixed_cents" class="text-red-600 text-xs mt-1">{{ form.errors.keypad_fixed_cents }}</p>
                </div>
                <div v-if="(Number(level2Days) || 0) > 0 && form.reward_type === 'percent'">
                  <label class="block text-sm font-medium text-gray-700">{{ $t('Keypad level 2 percent') }}</label>
                  <input type="number" min="1" max="50" v-model.number="form.keypad_percent_2" :class="inputClass" :placeholder="String(form.percent_2 ?? '')" :disabled="!canEdit" />
                  <p v-if="form.errors.keypad_percent_2" class="text-red-600 text-xs mt-1">{{ form.errors.keypad_percent_2 }}</p>
                </div>
                <div v-else-if="(Number(level2Days) || 0) > 0">
                  <label class="block text-sm font-medium text-gray-700">{{ $t('Keypad level 2 amount') }}</label>
                  <input type="number" min="0" step="0.01" v-model="money_.keypadFixed2" :class="inputClass" :placeholder="String(money_.fixed2 ?? '')" :disabled="!canEdit" />
                  <p v-if="form.errors.keypad_fixed_cents_2" class="text-red-600 text-xs mt-1">{{ form.errors.keypad_fixed_cents_2 }}</p>
                </div>
                <p class="md:col-span-6 text-xs text-gray-500">{{ $t('A blank box takes the touch screen figure. Most per order, minimum, days and wait are the same for both.') }}</p>
              </template>
              <div class="md:col-span-6 text-sm text-amber-900">
                <span class="font-semibold">{{ $t('Example') }}:</span> {{ keypadExample }}
              </div>
            </div>
          </div>

          <div class="md:col-span-6 flex flex-wrap items-center gap-6">
            <label class="inline-flex items-center space-x-2 text-sm text-gray-700">
              <input type="checkbox" v-model="form.is_redeem_enabled" class="rounded border-gray-300" :disabled="!canEdit" />
              <span>{{ $t('Customers can use their Cash Back codes') }}</span>
            </label>
            <span class="inline-flex items-center rounded px-2 py-0.5 text-xs font-bold border"
              :class="form.is_active ? 'bg-green-100 text-green-800 border-green-300' : 'bg-orange-100 text-orange-800 border-orange-300'">
              {{ form.is_active ? $t('Customers earn Cash Back') : $t('Earning off') }}
            </span>
            <span v-if="campaign?.updated_at" class="text-xs text-gray-500">{{ $t('Last saved :at', { at: campaign.updated_at }) }}</span>
            <p v-if="form.errors.is_active" class="text-red-600 text-xs">{{ form.errors.is_active }}</p>
          </div>
        </div>

        <div class="flex justify-end gap-2 mt-3" v-if="canEdit">
          <Button v-if="campaign" class="text-white flex space-x-1"
            :class="form.is_active ? 'bg-orange-500 hover:bg-orange-600' : 'bg-blue-500 hover:bg-blue-600'"
            :disabled="form.processing" @click="toggleEarning()">
            <PauseIcon v-if="form.is_active" class="w-4 h-4" />
            <PlayIcon v-else class="w-4 h-4" />
            <span>{{ form.is_active ? $t('Stop earning') : $t('Start earning') }}</span>
          </Button>
          <Button class="bg-green-500 hover:bg-green-600 text-white flex space-x-1" :disabled="form.processing" @click="save()">
            <CheckIcon class="w-4 h-4" />
            <span>{{ $t('Save') }}</span>
          </Button>
        </div>
      </div>

      <!-- Results (Brian's partner, 2026-12-12): codes given in the dates, followed to today -->
      <div v-if="tab === 'results'" class="-mx-3 sm:-mx-6 lg:-mx-8 mt-3 bg-white rounded-md border px-3 py-3">
        <div class="text-sm font-semibold text-gray-700">{{ $t('1. From the sale that gave the code to the sale that used it') }}</div>
        <div class="mt-1 grid grid-cols-2 md:grid-cols-4 gap-2 sm:gap-3">
          <div class="bg-gray-50 rounded-md border px-3 py-2">
            <div class="text-xs text-gray-500">{{ $t('Codes given') }}</div>
            <div class="text-lg font-semibold">{{ rt.given_count }} · {{ money(rt.given_cents) }}</div>
            <div class="text-[11px] text-gray-500">{{ $t('from sales worth :amount', { amount: money(rt.earning_sales_cents) }) }}</div>
          </div>
          <div class="bg-gray-50 rounded-md border px-3 py-2">
            <div class="text-xs text-gray-500">{{ $t('Take-up rate') }}</div>
            <div class="text-lg font-semibold">{{ rt.take_up_pct === null ? '–' : rt.take_up_pct + '%' }}</div>
            <div class="text-[11px] text-gray-500">{{ $t(':used of :given used · :open still open', { used: rt.used_count, given: rt.given_count, open: rt.open_count }) }}</div>
          </div>
          <div class="bg-gray-50 rounded-md border px-3 py-2">
            <div class="text-xs text-gray-500">{{ $t('Average time to use') }}</div>
            <div class="text-lg font-semibold">{{ duration(rt.avg_seconds) }}</div>
            <div v-if="rt.used_count" class="text-[11px] text-gray-500">{{ $t('fastest :min · slowest :max', { min: duration(rt.min_seconds), max: duration(rt.max_seconds) }) }}</div>
          </div>
          <div class="bg-gray-50 rounded-md border px-3 py-2">
            <div class="text-xs text-gray-500">{{ $t('Spend on the return visit') }}</div>
            <div class="text-lg font-semibold">{{ money(rt.return_spend_cents) }}</div>
            <div class="text-[11px] text-gray-500">{{ $t('paid on the :n orders that used a code', { n: rt.used_count }) }}</div>
          </div>
        </div>
        <!-- Each figure opens its codes and where they led (Brian 2026-12-15). -->
        <div class="mt-2 flex flex-wrap gap-1.5 text-xs">
          <button v-for="p in pills" :key="p.bucket" type="button" :disabled="!p.count"
            class="inline-flex items-center gap-1 rounded border bg-gray-50 px-2 py-0.5 enabled:hover:ring-2 enabled:hover:ring-blue-300 enabled:cursor-pointer disabled:cursor-default"
            :style="p.color ? { borderColor: p.color } : null"
            :title="p.count ? $t('Show these codes and where they led') : ''"
            @click="openBucket(p)">
            <span v-if="p.color" class="inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: p.color }"></span>{{ p.label }}: {{ p.count }}<template v-if="p.of !== undefined"> / {{ p.of }}</template><span v-if="p.count" class="ml-1 text-blue-600">›</span>
          </button>
        </div>

        <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-2 sm:gap-3">
          <div class="rounded-md border px-3 py-2">
            <div class="text-sm font-semibold text-gray-700">{{ $t('2. Cash Back given, not used yet') }}</div>
            <div class="text-lg font-semibold">{{ money(rt.open_cents) }} <span class="text-sm font-normal text-gray-500">{{ $t('on :n codes', { n: rt.open_count }) }}</span></div>
            <div class="text-[11px] text-gray-500">{{ $t('What these codes take off today.') }} {{ $t('All codes today: :amount on :n codes', { amount: money(summary.outstanding_cents), n: summary.outstanding_count }) }}</div>
            <div class="text-xs text-gray-600 mt-1">{{ $t('Expired unused: :amount', { amount: money(rt.expired_cents) }) }}</div>
          </div>
          <div class="rounded-md border px-3 py-2">
            <div class="text-sm font-semibold text-gray-700">{{ $t('3. Cash Back discount used') }}</div>
            <div class="text-lg font-semibold">{{ money(rt.used_cents) }} <span class="text-sm font-normal text-gray-500">{{ $t('on :n orders', { n: rt.used_count }) }}</span></div>
            <div class="text-[11px] text-gray-500">{{ $t('Taken off customers\' orders') }}<template v-if="rt.earning_sales_cents"> · {{ $t(':pct% of the sales that earned', { pct: (100 * rt.used_cents / rt.earning_sales_cents).toFixed(1) }) }}</template></div>
            <div class="text-xs text-gray-600 mt-1">{{ $t('Left on cheaper orders: :amount', { amount: money(rt.forfeited_cents) }) }}</div>
          </div>
        </div>

        <CashBackDailyChart v-if="results.days?.length" class="mt-3" :days="results.days" :money="money" :parts="usedParts" />
        <CashBackUsedDailyChart v-if="results.used_days?.length" class="mt-3" :days="results.used_days" :money="money" :parts="usedParts" />

        <div v-if="results.machines.length" class="mt-3">
          <div class="flex flex-wrap items-baseline justify-between gap-2 mb-1">
            <span class="text-sm font-semibold text-gray-700">{{ $t('By machine') }} <span class="font-normal text-gray-500">({{ results.machines.length }})</span></span>
            <span class="text-[11px] text-gray-500">{{ $t('Tap a heading to sort; tap a machine to see only it.') }}</span>
          </div>
          <div class="overflow-x-auto rounded-md border">
            <table class="min-w-full border-separate text-sm" style="border-spacing: 0">
              <thead class="bg-gray-100">
                <tr class="divide-x divide-gray-200 text-xs text-gray-600">
                  <th v-for="col in machineCols" :key="col.key" scope="col"
                    class="px-2 py-1.5 font-semibold whitespace-nowrap cursor-pointer select-none bg-gray-100"
                    :class="col.key === 'code' ? 'text-left sticky left-0 z-10' : (col.key === 'site' ? 'text-left hidden sm:table-cell' : 'text-right')"
                    @click="sortMachines(col.key)">
                    {{ col.label }}<span class="ml-0.5 text-gray-400">{{ machineSort.key === col.key ? (machineSort.dir === 'asc' ? '▲' : '▼') : '' }}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="m in shownMachines" :key="m.vend_id" class="divide-x odd:bg-white even:bg-gray-50">
                  <td class="px-2 py-1 sticky left-0 z-10 bg-inherit">
                    <button type="button" class="text-blue-600 hover:underline font-medium" @click="pickMachine(m.vend_id)">{{ m.code }}</button>
                    <div v-if="m.site" class="sm:hidden text-[10px] leading-tight text-gray-500 max-w-[7rem] truncate">{{ m.site }}</div>
                  </td>
                  <td class="px-2 py-1 hidden sm:table-cell text-gray-600 max-w-[16rem] truncate">{{ m.site ?? '' }}</td>
                  <td class="px-2 py-1 text-right">{{ m.given_count }}</td>
                  <td class="px-2 py-1 text-right">{{ m.used_count }}</td>
                  <td class="px-2 py-1 text-right" :class="m.take_up_pct > 0 ? 'text-emerald-700 font-semibold' : ''">{{ m.take_up_pct === null ? '–' : m.take_up_pct + '%' }}</td>
                  <td class="px-2 py-1 text-right whitespace-nowrap">{{ duration(m.avg_seconds) }}</td>
                  <td class="px-2 py-1 text-right whitespace-nowrap">{{ money(m.used_cents) }}</td>
                  <td class="px-2 py-1 text-right whitespace-nowrap">{{ money(m.open_cents) }}</td>
                  <td class="px-2 py-1 text-right whitespace-nowrap">{{ money(m.return_spend_cents) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <button v-if="sortedMachines.length > MACHINE_ROWS" type="button" class="mt-1 text-xs text-blue-700 hover:underline" @click="allMachines = !allMachines">
            {{ allMachines ? $t('Show the first :n', { n: MACHINE_ROWS }) : $t('Show all :n machines', { n: sortedMachines.length }) }}
          </button>
        </div>
      </div>

      <!-- Codes -->
      <div v-if="tab === 'codes'" class="-mx-3 sm:-mx-6 lg:-mx-8 mt-3 bg-white rounded-md border px-3 py-3">
        <div class="flex flex-wrap items-baseline justify-between gap-2 mb-1">
          <span class="text-sm font-semibold text-gray-700">{{ $t(':n codes', { n: codes.meta?.total ?? codes.data.length }) }}</span>
          <span v-if="filters.code" class="text-[11px] text-gray-500">{{ $t('A code search looks at every date.') }}</span>
        </div>
        <div class="overflow-x-auto rounded-md border">
          <table class="min-w-full border-separate text-sm" style="border-spacing: 0">
            <thead class="bg-gray-100">
              <tr class="divide-x divide-gray-200 text-xs text-gray-600">
                <th scope="col" class="px-2 py-1.5 text-left font-semibold sticky left-0 z-10 bg-gray-100">{{ $t('Code') }}</th>
                <th scope="col" class="px-2 py-1.5 text-right font-semibold whitespace-nowrap">{{ $t('Cash Back') }}</th>
                <th scope="col" class="px-2 py-1.5 text-left font-semibold whitespace-nowrap">{{ $t('Valid until') }}</th>
                <th scope="col" class="px-2 py-1.5 text-left font-semibold whitespace-nowrap">{{ $t('Earned') }}</th>
                <th scope="col" class="px-2 py-1.5 text-left font-semibold whitespace-nowrap">{{ $t('Used') }}</th>
                <th v-if="canEdit" scope="col" class="px-2 py-1.5 text-left font-semibold">{{ $t('Action') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in codes.data" :key="c.id" class="align-top divide-x odd:bg-white even:bg-gray-50">
                <!-- Code + status stay on screen while the row scrolls sideways on a phone. -->
                <td class="px-2 py-1.5 sticky left-0 z-10 bg-inherit whitespace-nowrap">
                  <div class="font-mono font-semibold tracking-wide">{{ groupedCode(c.code) }}</div>
                  <span class="mt-0.5 inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-bold border" :class="statusClass(c.status)">{{ statusLabels[c.status] ?? c.status }}</span>
                  <div class="text-[10px] text-gray-400">#{{ c.id }}</div>
                </td>
                <td class="px-2 py-1.5 whitespace-nowrap text-right">
                  <!-- The amount in force now is bold; the other level is grey. -->
                  <div><span :class="c.level_now === 2 ? 'text-gray-400' : 'font-semibold'">{{ money(c.amount_cents) }}</span><span v-if="c.amount2_cents !== null" class="text-gray-400"> → </span><span v-if="c.amount2_cents !== null" :class="c.level_now === 2 ? 'font-semibold' : 'text-gray-500'">{{ money(c.amount2_cents) }}</span></div>
                  <div v-if="c.balance_cents !== c.amount_cents && c.status !== 'redeemed'" class="text-xs text-gray-500">{{ $t(':amount left', { amount: money(c.balance_cents) }) }}</div>
                </td>
                <td class="px-2 py-1.5 whitespace-nowrap">
                  <div>{{ c.expires_at }}</div>
                  <div v-if="c.tier1_until" class="text-xs text-gray-500">{{ $t('Level 1 until :time', { time: c.tier1_until }) }}</div>
                  <div class="text-xs text-gray-400">{{ $t('from :time', { time: c.usable_from }) }}</div>
                </td>
                <td class="px-2 py-1.5 whitespace-nowrap">
                  <div>{{ c.earned_at }}</div>
                  <div class="text-xs text-gray-600">
                    <MachineIdLink v-if="c.vend" :code="c.vend" /> · {{ railLabel(c.pay_rail) }}<template v-if="c.source === 'keypad'"> · <span class="font-semibold text-amber-700">{{ $t('Keypad') }}</span></template><template v-else-if="c.source === 'freezer'"> · <span class="font-semibold text-sky-700">{{ $t('Smart Freezer') }}</span></template> · {{ $t('paid :amount', { amount: money(c.paid_cents) }) }}
                  </div>
                  <div v-if="c.vend_site" class="text-xs text-gray-500 max-w-[14rem] truncate">{{ c.vend_site }}</div>
                  <div v-if="c.order_id" class="text-xs text-gray-500">
                    <a :href="saleUrl(c.order_id, c.order_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.order_id }}</a>
                  </div>
                </td>
                <td class="px-2 py-1.5 text-xs whitespace-nowrap">
                  <template v-if="c.redeemed_at">
                    <div class="text-sm">{{ c.redeemed_at }}</div>
                    <div class="text-gray-600"><MachineIdLink v-if="c.redeemed_vend" :code="c.redeemed_vend" /> · {{ $t('Took :amount off', { amount: money(c.used_cents) }) }}<span v-if="c.forfeited_cents"> · {{ $t('lost :amount', { amount: money(c.forfeited_cents) }) }}</span></div>
                    <div v-if="c.redeemed_vend_site" class="text-gray-500 max-w-[14rem] truncate">{{ c.redeemed_vend_site }}</div>
                    <div v-if="c.redeemed_order_id">
                      <a :href="saleUrl(c.redeemed_order_id, c.redeemed_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.redeemed_order_id }}</a>
                    </div>
                    <div v-if="c.used_after_seconds !== null" class="text-emerald-700">{{ $t('used :time after the sale', { time: duration(c.used_after_seconds) }) }}</div>
                  </template>
                  <span v-else class="text-gray-300">–</span>
                  <div v-if="c.restored_at" class="text-amber-700 mt-1">{{ $t('Given back :at (did not dispense)', { at: c.restored_at }) }}</div>
                  <div v-if="c.last_failed_order_id" class="text-gray-500">
                    <a :href="saleUrl(c.last_failed_order_id, c.restored_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.last_failed_order_id }}</a>
                  </div>
                  <div v-if="c.void_reason" class="text-gray-500 mt-1">{{ c.void_reason }}</div>
                </td>
                <td v-if="canEdit" class="px-2 py-1.5 whitespace-nowrap">
                  <template v-if="['active', 'reserved', 'expired'].includes(c.status)">
                    <button type="button" class="text-blue-700 hover:underline text-xs mr-2" @click="extend(c)">{{ $t('Extend') }}</button>
                    <button v-if="c.status !== 'expired'" type="button" class="text-red-700 hover:underline text-xs" @click="voidCode(c)">{{ $t('Void') }}</button>
                  </template>
                </td>
              </tr>
              <tr v-if="!codes.data.length">
                <td :colspan="canEdit ? 6 : 5" class="px-2 py-4 text-center text-sm text-gray-500">{{ $t('No Cash Back codes') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <Paginator v-if="codes.data.length" :links="codes.links" :meta="codes.meta" />
      </div>
    </div>

    <!-- A pill opened: its codes, each from the sale that gave it along the sales that used it (CashBackChains). -->
    <Modal :open="!!detail.bucket" @modalClose="closeBucket">
      <template #header>
        <div class="text-base sm:text-lg">
          {{ detail.label }}
          <span class="text-sm font-normal text-gray-500">· {{ detail.loading ? $t('Loading…') : (detail.machine ? $t(':n of :all codes', { n: detail.total, all: detail.all }) : $t(':n codes', { n: detail.total })) }}</span>
        </div>
      </template>
      <div class="text-sm -mt-3">
        <!-- Sort and filter (Brian, 2026-12-17): asked of the server, so they reach every code of the pill. -->
        <div class="flex flex-wrap items-end gap-2 mb-2">
          <label class="text-xs text-gray-600">
            <span class="block">{{ $t('Sort codes by') }}</span>
            <select v-model="detail.sort" class="mt-0.5 rounded-md border-gray-300 py-1 pl-2 pr-7 text-xs" @change="loadBucket">
              <option v-for="o in sortOptions" :key="o.id" :value="o.id">{{ o.label }}</option>
            </select>
          </label>
          <label class="text-xs text-gray-600 min-w-[14rem] max-w-full">
            <span class="block">{{ $t('Machine (given or used there)') }}</span>
            <select v-model="detail.machine" class="mt-0.5 w-full rounded-md border-gray-300 py-1 pl-2 pr-7 text-xs" @change="loadBucket">
              <option :value="null">{{ $t('All machines') }}<template v-if="detail.machines.length"> ({{ detail.machines.length }})</template></option>
              <option v-for="m in detail.machines" :key="m.id" :value="m.id">{{ m.code }}<template v-if="m.site"> · {{ m.site }}</template> ({{ m.count }})</option>
            </select>
          </label>
          <button v-if="detail.machine || detail.sort !== 'newest'" type="button" class="text-xs text-blue-700 hover:underline pb-1"
            @click="detail.machine = null; detail.sort = 'newest'; loadBucket()">{{ $t('Reset') }}</button>
        </div>
        <div class="text-[11px] text-gray-500 mb-2">
          {{ $t('Each code: the sale that gave it, then the sale that used it and the code that sale gave, and so on.') }}
          <template v-if="detail.total > detail.codes.length"> {{ $t('First :n shown.', { n: detail.codes.length }) }}</template>
        </div>
        <div v-if="detail.error" class="text-red-700 text-sm">{{ detail.error }}</div>
        <div class="space-y-2 max-h-[70vh] overflow-y-auto pr-1">
          <div v-for="c in detail.codes" :key="c.id" class="rounded-md border px-2 py-1.5">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs">
              <a :href="'/cash-backs?tab=codes&code=' + encodeURIComponent(c.code)" target="_blank" class="font-mono font-semibold text-sm text-blue-700 hover:underline">{{ c.code }}</a>
              <span class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-bold border" :class="statusClass(c.status)">{{ statusLabels[c.status] ?? c.status }}</span>
              <span class="text-gray-600">{{ money(c.amount_cents) }}<template v-if="c.amount2_cents !== null"> → {{ money(c.amount2_cents) }}</template> · {{ railLabel(c.pay_rail) }}<template v-if="c.source === 'keypad'"> · <span class="font-semibold text-amber-700">{{ $t('Keypad') }}</span></template><template v-else-if="c.source === 'freezer'"> · <span class="font-semibold text-sky-700">{{ $t('Smart Freezer') }}</span></template></span>
              <span v-if="c.visits.length > 2" class="rounded bg-violet-100 text-violet-800 px-1.5 py-0.5 text-[10px] font-bold">{{ $t(':n visits in a row', { n: c.visits.length }) }}</span>
            </div>
            <ol class="mt-1 flex flex-col sm:flex-row sm:flex-wrap sm:items-stretch gap-1 text-xs">
              <template v-for="(v, i) in c.visits" :key="i">
                <li v-if="i > 0" class="flex sm:flex-col items-center justify-center text-gray-500 px-1 leading-tight">
                  <span class="text-emerald-700 font-semibold whitespace-nowrap">{{ $t(':time later', { time: duration(v.after_seconds) }) }}</span>
                  <span class="sm:hidden mx-1">↓</span><span class="hidden sm:inline text-base">→</span>
                </li>
                <!-- Same order as Sales Transactions (Brian 2026-12-15): time, order, machine + site, paid, Cash Back, products. -->
                <li class="rounded border px-2 py-1 w-full sm:w-64 space-y-0.5" :class="i === 0 ? 'bg-gray-50' : 'bg-emerald-50/60 border-emerald-200'">
                  <div class="font-semibold text-gray-700">{{ i === 0 ? $t('Sale that gave it') : $t('Use :n', { n: i }) }}</div>
                  <div class="text-gray-600 whitespace-nowrap">{{ v.at }}</div>
                  <div v-if="v.order_id"><a :href="saleUrl(v.order_id, v.date)" target="_blank" class="font-mono text-blue-600 hover:underline break-all">{{ v.order_id }}</a></div>
                  <div class="break-words"><MachineIdLink v-if="v.vend" :code="v.vend" /><span v-if="v.site" class="text-gray-600"> · {{ v.site }}</span></div>
                  <div v-if="v.paid_cents !== null" class="text-gray-800">{{ $t('paid :amount', { amount: money(v.paid_cents) }) }}</div>
                  <div v-if="v.used_code" class="text-gray-700">{{ $t('Used :code · :amount off', { code: v.used_code, amount: money(v.used_cents) }) }}</div>
                  <div v-if="v.earned" class="text-emerald-800">{{ $t('Gave :code · :amount', { code: v.earned.code, amount: money(v.earned.cents) }) }}
                    <span v-if="v.earned.status && v.earned.status !== 'redeemed'" class="text-[10px] text-gray-500">({{ statusLabels[v.earned.status] ?? v.earned.status }})</span>
                  </div>
                  <div v-if="v.products && v.products.length" class="flex flex-wrap gap-1.5 pt-1">
                    <div v-for="(p, pi) in v.products" :key="pi" class="flex items-center gap-1 rounded border bg-white pr-1.5" :title="p.name || ''">
                      <img v-if="p.photo" :src="p.photo" :alt="p.name || ''" loading="lazy" class="h-10 w-10 rounded-l object-cover" />
                      <div v-else class="h-10 w-10 rounded-l bg-gray-100"></div>
                      <div class="leading-tight">
                        <div class="text-[10px] text-gray-500 max-w-[7rem] truncate">{{ p.code || p.name || '—' }}</div>
                        <div class="font-semibold">× {{ p.qty }}<span v-if="p.failed" class="ml-1 text-[10px] font-normal text-red-600">{{ $t(':n failed', { n: p.failed }) }}</span></div>
                      </div>
                    </div>
                  </div>
                </li>
              </template>
              <li v-if="c.continues" class="flex items-center text-gray-500 px-1">{{ $t('and on…') }}</li>
            </ol>
          </div>
          <div v-if="!detail.loading && !detail.codes.length && !detail.error" class="text-gray-500 text-sm">{{ $t('No Cash Back codes') }}</div>
        </div>
      </div>
    </Modal>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import CashBackDailyChart from '@/Components/CashBack/CashBackDailyChart.vue';
import CashBackUsedDailyChart from '@/Components/CashBack/CashBackUsedDailyChart.vue';
import { CASH_BACK_COLORS, cashBackDayColor } from '@/utils/cashBackColors';
import Button from '@/Components/Button.vue';
import DatePicker from '@/Components/DatePicker.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import Modal from '@/Components/Modal.vue';
import axios from 'axios';
import MultiSelect from '@/Components/MultiSelect.vue';
import OperatorFilter from '@/Components/OperatorFilter.vue';
import Paginator from '@/Components/Paginator.vue';
import TableHead from '@/Components/TableHead.vue';
import { CheckIcon, MagnifyingGlassIcon, PauseIcon, PlayIcon } from '@heroicons/vue/20/solid';
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({
  campaign: { type: Object, default: null },
  machines: { type: Array, default: () => [] },
  operatorSwitches: { type: Array, default: () => [] },
  minVendingApkVersion: Number,
  keypadMinVendingApkVersion: { type: Number, default: 334 },
  voucherActive: Boolean,
  currency: { type: Object, default: () => ({ symbol: '$', exponent: 2, hidden: false }) },
  summary: { type: Object, default: () => ({}) },
  results: { type: Object, default: () => ({ total: {}, machines: [] }) },
  codes: { type: Object, default: () => ({ data: [] }) },
  filters: { type: Object, default: () => ({}) },
})

const permissions = computed(() => usePage().props.auth?.permissions ?? [])
const canEdit = computed(() => permissions.value.includes('update cash-backs'))
const inputClass = 'mt-1 shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md'

const statusLabels = {
  active: t('Unused'),
  reserved: t('Being used'),
  redeemed: t('Used'),
  expired: t('Expired'),
  voided: t('Voided'),
}
const filterLabels = { ...statusLabels, restored: t('Given back') }
delete filterLabels.reserved

const c = props.campaign
const form = useForm({
  name: c?.name ?? t('Cash Back'),
  is_active: c ? c.is_active : false,
  is_redeem_enabled: c ? c.is_redeem_enabled : true,
  reward_type: c?.reward_type ?? 'percent',
  percent: c?.percent ?? 8,
  fixed_cents: c?.fixed_cents ?? 100,
  max_cents: c?.max_cents ?? null,
  min_spend_cents: c?.min_spend_cents ?? null,
  expiry_days: c?.expiry_days ?? 5,
  percent_2: c?.percent_2 ?? null,
  happy_hour_percent: c?.happy_hour_percent ?? null,
  fixed_cents_2: c?.fixed_cents_2 ?? null,
  expiry_days_2: c?.expiry_days_2 ?? 0,
  wait_minutes: c?.wait_minutes ?? 10,
  excluded_vend_ids: c?.excluded_vend_ids ?? [],
  is_keypad_earn: c?.is_keypad_earn ?? false,
  keypad_percent: c?.keypad_percent ?? null,
  keypad_fixed_cents: c?.keypad_fixed_cents ?? null,
  keypad_percent_2: c?.keypad_percent_2 ?? null,
  keypad_fixed_cents_2: c?.keypad_fixed_cents_2 ?? null,
})
// Amounts are typed in dollars (or rupiah) and stored in cents.
const toMajor = (cents) => (cents === null || cents === undefined ? '' : cents / 100)
const toCents = (major) => (major === '' || major === null || major === undefined ? null : Math.round(Number(major) * 100))
const money_ = reactive({
  fixed: toMajor(form.fixed_cents),
  fixed2: toMajor(form.fixed_cents_2),
  max: toMajor(form.max_cents),
  minSpend: toMajor(form.min_spend_cents),
  keypadFixed: toMajor(form.keypad_fixed_cents),
  keypadFixed2: toMajor(form.keypad_fixed_cents_2),
})
// Keypad reward: none of its own = the touch screen's (Brian 2026-12-15: "same percentage for both, for now").
const keypadSame = ref(![c?.keypad_percent, c?.keypad_fixed_cents, c?.keypad_percent_2, c?.keypad_fixed_cents_2].some(v => v !== null && v !== undefined))
const selectedExcludedVends = ref(props.machines.filter(m => (c?.excluded_vend_ids ?? []).includes(m.id)))
const readyCount = computed(() => props.machines.filter(m => m.ready).length)

// The same rule as CashBackCampaign::rewardFor, for the live example line.
function rewardFor(paid, keypad = false) {
  const min = toCents(money_.minSpend)
  if (paid <= 0 || (min !== null && paid < min)) return 0
  const own = (v) => keypad && !keypadSame.value && v !== '' && v !== null && v !== undefined
  if (form.reward_type === 'fixed') return Math.min(paid, Math.max(0, (own(money_.keypadFixed) ? toCents(money_.keypadFixed) : toCents(money_.fixed)) ?? 0))
  let r = Math.floor((paid * (Number(own(form.keypad_percent) ? form.keypad_percent : form.percent) || 0) + 50) / 100)
  const cap = toCents(money_.max)
  if (cap !== null) r = Math.min(r, cap)
  return Math.min(paid, Math.max(0, r))
}
// Level 2 is typed as the days AFTER level 1 (Brian 2026-12-11: "3 days" then "4 days", not "7"); the campaign
// stores the end counted from the sale (expiry_days_2 = expiry_days + these), which the board and lookup read.
const level2Days = ref((Number(c?.expiry_days_2) || 0) > (Number(c?.expiry_days) || 0)
  ? Number(c.expiry_days_2) - Number(c.expiry_days) : 0)
// The same rule as CashBackCampaign::reward2For: level 2, capped the same way, never above level 1.
function reward2For(paid, keypad = false) {
  const one = rewardFor(paid, keypad)
  if (one <= 0 || !((Number(level2Days.value) || 0) > 0)) return 0
  const own = (v) => keypad && !keypadSame.value && v !== '' && v !== null && v !== undefined
  let r = form.reward_type === 'fixed'
    ? Math.max(0, (own(money_.keypadFixed2) ? toCents(money_.keypadFixed2) : toCents(money_.fixed2)) ?? 0)
    : Math.floor((paid * (Number(own(form.keypad_percent_2) ? form.keypad_percent_2 : form.percent_2) || 0) + 50) / 100)
  const cap = form.reward_type === 'fixed' ? null : toCents(money_.max)
  if (cap !== null) r = Math.min(r, cap)
  return Math.min(one, Math.max(0, r))
}
function exampleFor(keypad) {
  const paid = props.currency.hidden ? 2000000 : 2000
  const earned = rewardFor(paid, keypad)
  const earned2 = reward2For(paid, keypad)
  if (earned <= 0) return t('A :paid purchase earns nothing (under the minimum).', { paid: money(paid) })
  return earned2 > 0
    ? t('A :paid purchase earns :earned if used within :days days, or :earned2 in the :days2 days after.', {
      paid: money(paid), earned: money(earned), days: form.expiry_days, earned2: money(earned2), days2: level2Days.value,
    })
    : t('A :paid purchase earns :earned.', { paid: money(paid), earned: money(earned) })
}
const example = computed(() => exampleFor(false))
const keypadExample = computed(() => exampleFor(true))
// The Happy Hour part of CashBackCampaign::rewardsFor, on a purchase of Happy Hour items only.
const happyHourExample = computed(() => {
  const paid = props.currency.hidden ? 2000000 : 2000
  const min = toCents(money_.minSpend)
  const cap = toCents(money_.max)
  let r = form.reward_type === 'percent' ? Math.floor((paid * (Number(form.happy_hour_percent) || 0) + 50) / 100) : 0
  if (cap !== null) r = Math.min(r, cap)
  return r > 0 && (min === null || paid >= min)
    ? t('A :paid purchase of Happy Hour items earns :earned at both levels.', { paid: money(paid), earned: money(r) })
    : ''
})

const expiryHint = computed(() => {
  const days = Number(form.expiry_days) || 0
  return days === 1
    ? t('Earned today: usable until the end of tomorrow.')
    : t('Earned today: usable until the end of the day :days days from now.', { days })
})

/** "kkk r5q": the six characters in two threes, as the board shows them (Brian 2026-12-11). */
// Capitals, no space, like every voucher code (Brian 2026-12-11); the server already sends it that way.
const groupedCode = (code) => (/^[0-9a-z]{6}$/i.test(code ?? '') ? code.toUpperCase() : code)

const search = ref({ code: props.filters.code ?? '', status: props.filters.status ?? '' })

// Tabs (Brian, 2026-12-13). Switching only redraws: the URL keeps ?tab= so a reload or a page link lands back here.
const TAB_KEYS = ['results', 'codes', 'settings']
const tab = ref(TAB_KEYS.includes(props.filters.tab) ? props.filters.tab : 'results')
const tabs = computed(() => [
  { key: 'results', label: t('Results') },
  { key: 'codes', label: t('Codes'), badge: props.codes.meta?.total },
  { key: 'settings', label: t('Settings') },
])
function setTab(key) {
  tab.value = key
  const url = new URL(window.location.href)
  url.searchParams.set('tab', key)
  url.searchParams.delete('page')
  window.history.replaceState(window.history.state, '', url.toString())
}

function save() {
  form.fixed_cents = toCents(money_.fixed) ?? 0
  form.fixed_cents_2 = toCents(money_.fixed2)
  form.percent_2 = form.percent_2 === '' ? null : form.percent_2
  form.happy_hour_percent = form.happy_hour_percent === '' ? null : form.happy_hour_percent
  form.max_cents = toCents(money_.max)
  form.min_spend_cents = toCents(money_.minSpend)
  form.excluded_vend_ids = selectedExcludedVends.value.map(m => m.id ?? m)
  const blankNull = (v) => (v === '' || v === undefined ? null : v)
  form.keypad_percent = keypadSame.value ? null : blankNull(form.keypad_percent)
  form.keypad_percent_2 = keypadSame.value ? null : blankNull(form.keypad_percent_2)
  form.keypad_fixed_cents = keypadSame.value ? null : toCents(money_.keypadFixed)
  form.keypad_fixed_cents_2 = keypadSame.value ? null : toCents(money_.keypadFixed2)
  const extra = Number(level2Days.value) || 0
  form.expiry_days_2 = extra > 0 ? (Number(form.expiry_days) || 0) + extra : 0
  form.post('/cash-backs/settings', { preserveScroll: true })
}

function toggleEarning() {
  const stopping = form.is_active
  if (!confirm(stopping
    ? t('Stop giving Cash Back? Codes already given can still be used.')
    : t('Start giving Cash Back on every machine?'))) return
  form.is_active = !form.is_active
  save()
}

const range = ref({ from: props.results.from ?? '', to: props.results.to ?? '', rail: props.results.rail ?? '' })
// Touch screen or Keypad Cash Back (Brian, 2026-12-15): one at a time, every figure and graph follows it.
// Smart freezer (Brian, 2026-12-16): a third source, never counted with the vending machines.
const source = ref(['keypad', 'freezer'].includes(props.filters.source) ? props.filters.source : 'touch')
const sources = computed(() => [
  { key: 'touch', label: t('Touch screen') },
  { key: 'keypad', label: t('Keypad Cash Back') },
  { key: 'freezer', label: t('Smart Freezer') },
])
const sourceParam = () => (source.value === 'touch' ? undefined : source.value)
function setSource(key) {
  if (source.value === key) return
  source.value = key
  if (key !== 'keypad' && range.value.rail === 'cash') range.value.rail = ''
  apply()
}
const railLabel = (r) => (r === 'card' ? t('Card') : (r === 'cash' ? t('Cash') : t('QR')))
const pickedMachine = ref(props.machines.find(m => m.id === props.results.vend_id) ?? null)
// The operators in force, as the server applied them (its default when the address names none).
const operatorObjects = (ids) => (ids ?? []).map(id => (usePage().props.operatorFilterOptions ?? []).find(o => o.id === id)).filter(Boolean)
const pickedOperators = ref(operatorObjects(props.filters.operators))
// Nothing picked, or "All" = every operator the viewer may see.
const operatorParam = () => {
  const ids = pickedOperators.value.map(o => o?.id)
  return ids.length === 0 || ids.includes('all') ? 'all' : ids
}
const rt = computed(() => props.results.total ?? {})

// By machine: sorted by a heading (client-side), the first rows only until "Show all".
const MACHINE_ROWS = 15
const machineCols = computed(() => [
  { key: 'code', label: t('Machine') },
  { key: 'site', label: t('Site') },
  { key: 'given_count', label: t('Given') },
  { key: 'used_count', label: t('Used') },
  { key: 'take_up_pct', label: t('Take-up') },
  { key: 'avg_seconds', label: t('Avg time') },
  { key: 'used_cents', label: t('Discount used') },
  { key: 'open_cents', label: t('Not used yet') },
  { key: 'return_spend_cents', label: t('Return spend') },
])
const machineSort = ref({ key: 'given_count', dir: 'desc' })
const allMachines = ref(false)
function sortMachines(key) {
  const same = machineSort.value.key === key
  machineSort.value = { key, dir: same ? (machineSort.value.dir === 'asc' ? 'desc' : 'asc') : (['code', 'site'].includes(key) ? 'asc' : 'desc') }
}
const sortedMachines = computed(() => {
  const { key, dir } = machineSort.value
  const sign = dir === 'asc' ? 1 : -1
  return [...props.results.machines].sort((a, b) => {
    const x = a[key]
    const y = b[key]
    // Empty values (no Site, no time yet) go last either way.
    if (x === null || x === undefined || x === '') return 1
    if (y === null || y === undefined || y === '') return -1
    const cmp = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true })
    return cmp * sign || a.code.localeCompare(b.code, undefined, { numeric: true })
  })
})
const shownMachines = computed(() => (allMachines.value ? sortedMachines.value : sortedMachines.value.slice(0, MACHINE_ROWS)))
function pickMachine(vendId) {
  pickedMachine.value = props.machines.find(m => m.id === vendId) ?? { id: vendId, label: String(vendId) }
  apply()
}

// The used categories with their days (Brian, 2026-12-16): the sale day is day 0, level 1 runs to the settings' last
// level-1 day (3: day 1–3 after day 0), level 2 from the next day to the last day (day 4–7); since 2026-12-17 each day
// after day 0 is its own part. The days come from the
// settings, which is how each code's own end of level 1 and expiry were fixed when it was given.
const usedLabels = computed(() => {
  const l1 = Number(props.campaign?.expiry_days) || 0
  const last = Number(props.campaign?.expiry_days_2) || 0
  return {
    within2h: t('Used within 2 h'),
    sameDay: l1 ? t('Used the same day (:days)', { days: t('day 0') }) : t('Used the same day'),
    sameDayAfter2h: l1 ? t('Used the same day, after 2 h (:days)', { days: t('day 0') }) : t('Used the same day, after 2 h'),
    // Each day after the sale day (Brian, 2026-12-17: "break down to D1 D2 D3 D4"); a level-2 day says so.
    day: (n) => (l1 && last > l1 && n > l1 ? t('Used on day :n (level 2)', { n }) : t('Used on day :n', { n })),
  }
})

// The used parts, in order, shared by the pills and both graphs: day 0 within 2 h, day 0 after 2 h, then day 1, day 2 …
// (results.used_day_count of them, used_d1 …), each in its own colour.
const usedParts = computed(() => [
  { key: 'within2h', field: 'used_2h', bucket: 'used_2h', label: usedLabels.value.within2h, color: CASH_BACK_COLORS.within2h },
  // The rest of the same day, after 2 h: within 2 h has its own pill, so no code is counted twice (Brian 2026-12-16).
  { key: 'sameDayAfter2h', field: 'used_same_day_after_2h', bucket: 'used_same_day_after_2h', label: usedLabels.value.sameDayAfter2h, color: CASH_BACK_COLORS.sameDayAfter2h },
  ...Array.from({ length: Number(props.results.used_day_count) || 0 }, (_, i) => ({
    key: `d${i + 1}`, field: `used_d${i + 1}`, bucket: `used_d${i + 1}`, label: usedLabels.value.day(i + 1), color: cashBackDayColor(i + 1),
  })),
])

// The pills under "1. From the sale that gave the code to the sale that used it"; each opens its codes.
// Each carries its graph colour (CASH_BACK_COLORS), drawn as the same square the legend shows.
const pills = computed(() => [
  ...usedParts.value.map(p => ({ bucket: p.bucket, label: p.label, count: rt.value[p.field] ?? 0, color: p.color })),
  { bucket: 'expired', label: t('Expired unused'), count: rt.value.expired_count, color: CASH_BACK_COLORS.expired },
  { bucket: 'used_same_machine', label: t('Used on the same machine'), count: rt.value.used_same_machine, of: rt.value.used_count },
  { bucket: 'used_other_machine', label: t('Used on a different machine'), count: rt.value.used_other_machine ?? 0, of: rt.value.used_count },
])

const detail = reactive({ bucket: null, label: '', loading: false, total: 0, all: 0, codes: [], error: null, sort: 'newest', machine: null, machines: [] })
// Time to use only means something on a used code; the expired pill offers the rest.
const sortOptions = computed(() => [
  { id: 'newest', label: t('Code given: latest on top') },
  { id: 'oldest', label: t('Code given: oldest on top') },
  ...(detail.bucket === 'expired' ? [] : [
    { id: 'fastest', label: t('Time to use: quickest on top') },
    { id: 'slowest', label: t('Time to use: longest on top') },
  ]),
  { id: 'code_high', label: t('Code value: biggest on top') },
  ...(detail.bucket === 'expired' ? [] : [
    { id: 'discount_high', label: t('Discount used: biggest on top') },
    { id: 'return_high', label: t('Paid on the return visit: most on top') },
  ]),
])
let detailRequest = 0
function openBucket(p) {
  if (!p.count) return
  Object.assign(detail, { bucket: p.bucket, label: p.label, total: p.count, all: p.count, sort: 'newest', machine: null, machines: [] })
  loadBucket()
}
async function loadBucket() {
  if (!detail.bucket) return
  const mine = ++detailRequest
  Object.assign(detail, { loading: true, codes: [], error: null })
  try {
    // The Results tab's own filters (dates, machine, paid by), as they stand on screen, then the pop-up's own.
    const { data } = await axios.get('/cash-backs/results/codes', { params: {
      bucket: detail.bucket,
      sort: detail.sort,
      machine: detail.machine || undefined,
      from: props.results.from || undefined,
      to: props.results.to || undefined,
      vend_id: props.results.vend_id || undefined,
      rail: props.results.rail || undefined,
      source: props.results.source || undefined,
      operators: props.results.operators?.length ? props.results.operators : 'all',
    } })
    if (mine !== detailRequest) return
    Object.assign(detail, { total: data.total, all: data.all, codes: data.codes, machines: data.machines ?? [] })
  } catch (e) {
    if (mine === detailRequest) detail.error = t('Could not load these codes. Try again.')
  } finally {
    if (mine === detailRequest) detail.loading = false
  }
}
function closeBucket() {
  detailRequest++
  detail.bucket = null
}

// "13 min", "5.2 h", "2.3 days": how long after the sale a code was used.
function duration(seconds) {
  if (seconds === null || seconds === undefined) return '–'
  if (seconds < 3600) return t(':n min', { n: Math.max(1, Math.round(seconds / 60)) })
  if (seconds < 86400) return t(':n h', { n: (seconds / 3600).toFixed(1) })
  return t(':n days', { n: (seconds / 86400).toFixed(1) })
}

function query(extra = {}) {
  return {
    tab: tab.value,
    code: search.value.code || undefined,
    status: search.value.status || undefined,
    from: range.value.from || undefined,
    to: range.value.to || undefined,
    vend_id: pickedMachine.value?.id || undefined,
    rail: range.value.rail || undefined,
    source: sourceParam(),
    operators: operatorParam(),
    ...extra,
  }
}

// One filter bar: Results and Codes both follow it.
function apply() {
  router.get('/cash-backs', query(), { preserveState: true, preserveScroll: true, only: ['results', 'codes', 'filters', 'summary'] })
}

function resetFilters() {
  search.value = { code: '', status: '' }
  range.value = { from: '', to: '', rail: '' }
  pickedMachine.value = null
  router.get('/cash-backs', { tab: tab.value, source: sourceParam() }, {
    preserveState: true, preserveScroll: true, only: ['results', 'codes', 'filters', 'summary'],
    onSuccess: () => {
      range.value.from = props.results.from
      range.value.to = props.results.to
      pickedOperators.value = operatorObjects(props.filters.operators)
    },
  })
}

function voidCode(row) {
  const reason = prompt(t('Why is Cash Back #:id being voided? It cannot be used afterwards.', { id: row.id }))
  if (!reason) return
  router.post(`/cash-backs/${row.id}/void`, { reason }, { preserveScroll: true })
}

// The order on Sales Transactions, on its own day (the same link AI Recognition uses).
function saleUrl(orderId, date) {
  const q = new URLSearchParams({ order_id: orderId })
  if (date) {
    q.set('date_from', date)
    q.set('date_to', date)
  }
  return '/vends/transactions?' + q.toString()
}

function extend(row) {
  const days = prompt(t('Extend Cash Back #:id by how many days?', { id: row.id }), '3')
  if (!days) return
  router.post(`/cash-backs/${row.id}/extend`, { days: Number(days) }, { preserveScroll: true })
}

function statusClass(status) {
  return {
    active: 'bg-green-100 text-green-800 border-green-300',
    reserved: 'bg-amber-100 text-amber-800 border-amber-300',
    redeemed: 'bg-gray-100 text-gray-700 border-gray-300',
    expired: 'bg-red-50 text-red-700 border-red-200',
    voided: 'bg-red-100 text-red-800 border-red-300',
  }[status] ?? 'bg-gray-100 text-gray-700 border-gray-300'
}

function money(cents) {
  if (cents === null || cents === undefined) return ''
  if (props.currency.hidden) {
    return `${props.currency.symbol} ${Math.round(cents / 100).toLocaleString('en-US')}`
  }
  return props.currency.symbol + (cents / 100).toFixed(2)
}
</script>
