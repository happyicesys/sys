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
      <!-- Settings -->
      <div class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border my-3 px-3 py-3">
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
            <MultiSelect v-model="selectedExcludedVends" :options="machines" mode="tags" trackBy="id" valueProp="id" label="name"
              :placeholder="$t('Machines to leave out')" open-direction="bottom" class="mt-1" :disabled="!canEdit" />
            <p class="text-xs text-gray-500 mt-1">
              {{ $t(':ready of :total machines can run it now; the rest join when they reach app :version.', { ready: readyCount, total: machines.length, version: minVendingApkVersion }) }}
              {{ $t('A machine left out here still accepts Cash Back codes.') }}
            </p>
          </div>

          <div class="md:col-span-6 rounded-md bg-indigo-50 border border-indigo-200 px-3 py-2 text-sm text-indigo-900">
            <span class="font-semibold">{{ $t('Example') }}:</span>
            {{ example }}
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
      <div class="-mx-3 sm:-mx-6 lg:-mx-8 mt-4 bg-white rounded-md border px-3 py-3">
        <div class="flex flex-wrap items-end gap-3">
          <div class="text-base font-semibold mr-2">{{ $t('Results') }}</div>
          <div>
            <label class="block text-xs text-gray-500">{{ $t('Codes given from') }}</label>
            <input type="date" v-model="range.from" :class="inputClass" />
          </div>
          <div>
            <label class="block text-xs text-gray-500">{{ $t('to') }}</label>
            <input type="date" v-model="range.to" :class="inputClass" />
          </div>
          <div>
            <label class="block text-xs text-gray-500">{{ $t('Machine') }}</label>
            <select v-model="range.vend_id" :class="inputClass">
              <option value="">{{ $t('All') }}</option>
              <option v-for="m in machines" :key="m.id" :value="String(m.id)">{{ m.name }}</option>
            </select>
          </div>
          <Button class="bg-blue-500 hover:bg-blue-600 text-white" @click="applyRange()">{{ $t('Show') }}</Button>
          <span class="text-xs text-gray-500">{{ $t('Codes given in these dates, followed to today. Voided codes are left out.') }}</span>
        </div>

        <div class="mt-3 text-sm font-semibold text-gray-700">{{ $t('1. From the sale that gave the code to the sale that used it') }}</div>
        <div class="mt-1 grid grid-cols-2 md:grid-cols-4 gap-3">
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
        <div class="mt-2 flex flex-wrap gap-2 text-xs">
          <span class="rounded border bg-emerald-50 border-emerald-200 text-emerald-800 px-2 py-0.5">{{ $t('Used within 24 h') }}: {{ rt.used_day1 }}</span>
          <span class="rounded border bg-gray-50 px-2 py-0.5">{{ $t('Used later in level 1') }}: {{ rt.used_level1 }}</span>
          <span class="rounded border bg-gray-50 px-2 py-0.5">{{ $t('Used in level 2') }}: {{ rt.used_level2 }}</span>
          <span class="rounded border bg-gray-50 px-2 py-0.5">{{ $t('Expired unused') }}: {{ rt.expired_count }}</span>
          <span class="rounded border bg-gray-50 px-2 py-0.5">{{ $t('Used on the same machine') }}: {{ rt.used_same_machine }} / {{ rt.used_count }}</span>
        </div>

        <div class="mt-3 grid grid-cols-1 md:grid-cols-2 gap-3">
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

        <div v-if="results.machines.length" class="mt-3 overflow-scroll">
          <div class="text-sm font-semibold text-gray-700 mb-1">{{ $t('By machine') }}</div>
          <table class="min-w-full border-separate text-sm" style="border-spacing: 0">
            <thead class="bg-gray-100">
              <tr class="divide-x divide-gray-200">
                <TableHead>{{ $t('Machine') }}</TableHead>
                <TableHead>{{ $t('Given') }}</TableHead>
                <TableHead>{{ $t('Used') }}</TableHead>
                <TableHead>{{ $t('Take-up') }}</TableHead>
                <TableHead>{{ $t('Avg time') }}</TableHead>
                <TableHead>{{ $t('Discount used') }}</TableHead>
                <TableHead>{{ $t('Not used yet') }}</TableHead>
                <TableHead>{{ $t('Return spend') }}</TableHead>
              </tr>
            </thead>
            <tbody>
              <tr v-for="m in results.machines" :key="m.vend_id" class="divide-x odd:bg-white even:bg-gray-50">
                <td class="px-2 py-1"><button type="button" class="text-blue-600 hover:underline" @click="range.vend_id = String(m.vend_id); applyRange()">{{ m.code }}</button></td>
                <td class="px-2 py-1 text-right">{{ m.given_count }}</td>
                <td class="px-2 py-1 text-right">{{ m.used_count }}</td>
                <td class="px-2 py-1 text-right">{{ m.take_up_pct === null ? '–' : m.take_up_pct + '%' }}</td>
                <td class="px-2 py-1 text-right">{{ duration(m.avg_seconds) }}</td>
                <td class="px-2 py-1 text-right">{{ money(m.used_cents) }}</td>
                <td class="px-2 py-1 text-right">{{ money(m.open_cents) }}</td>
                <td class="px-2 py-1 text-right">{{ money(m.return_spend_cents) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Codes -->
      <div class="-mx-3 sm:-mx-6 lg:-mx-8 mt-4 bg-white rounded-md border px-3 py-3">
        <div class="flex flex-wrap items-end gap-3">
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Code') }}</label>
            <input type="text" v-model="search.code" :class="inputClass" :placeholder="$t('e.g. KKKR5Q')" @keyup.enter="applySearch()" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Status') }}</label>
            <select v-model="search.status" :class="inputClass">
              <option value="">{{ $t('All') }}</option>
              <option v-for="(label, key) in filterLabels" :key="key" :value="key">{{ label }}</option>
            </select>
          </div>
          <Button class="bg-blue-500 hover:bg-blue-600 text-white flex space-x-1" @click="applySearch()">
            <MagnifyingGlassIcon class="w-4 h-4" />
            <span>{{ $t('Search') }}</span>
          </Button>
        </div>

        <div class="mt-3 overflow-scroll">
          <table class="min-w-full border-separate" style="border-spacing: 0">
            <thead class="bg-gray-100">
              <tr class="divide-x divide-gray-200">
                <TableHead>#</TableHead>
                <TableHead>{{ $t('Earned') }}</TableHead>
                <TableHead>{{ $t('Code') }}</TableHead>
                <TableHead>{{ $t('Cash Back') }}</TableHead>
                <TableHead>{{ $t('Valid until') }}</TableHead>
                <TableHead>{{ $t('Status') }}</TableHead>
                <TableHead>{{ $t('Used') }}</TableHead>
                <TableHead v-if="canEdit">{{ $t('Action') }}</TableHead>
              </tr>
            </thead>
            <tbody class="bg-white">
              <tr v-for="c in codes.data" :key="c.id" class="align-top divide-x odd:bg-white even:bg-gray-50 text-sm">
                <td class="px-2 py-1 text-center">{{ c.id }}</td>
                <td class="px-2 py-1 whitespace-nowrap">
                  <div>{{ c.earned_at }}</div>
                  <div class="text-xs text-gray-500">
                    <MachineIdLink v-if="c.vend" :code="c.vend" /> · {{ c.pay_rail === 'card' ? $t('Card') : $t('QR') }} · {{ $t('paid :amount', { amount: money(c.paid_cents) }) }}
                  </div>
                  <div v-if="c.order_id" class="text-xs text-gray-500">
                    {{ $t('Order ID') }} <a :href="saleUrl(c.order_id, c.order_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.order_id }}</a>
                  </div>
                </td>
                <td class="px-2 py-1 whitespace-nowrap font-mono">{{ groupedCode(c.code) }}</td>
                <td class="px-2 py-1 whitespace-nowrap text-right">
                  <!-- The amount in force now is bold; the other level is grey. -->
                  <div><span :class="c.level_now === 2 ? 'text-gray-400' : 'font-semibold'">{{ money(c.amount_cents) }}</span><span v-if="c.amount2_cents !== null" class="text-gray-400"> → </span><span v-if="c.amount2_cents !== null" :class="c.level_now === 2 ? 'font-semibold' : 'text-gray-500'">{{ money(c.amount2_cents) }}</span></div>
                  <div v-if="c.balance_cents !== c.amount_cents && c.status !== 'redeemed'" class="text-xs text-gray-500">{{ $t(':amount left', { amount: money(c.balance_cents) }) }}</div>
                </td>
                <td class="px-2 py-1 whitespace-nowrap">
                  <div v-if="c.tier1_until" class="text-xs text-gray-500">{{ $t('Level 1 until :time', { time: c.tier1_until }) }}</div>
                  <div>{{ c.expires_at }}</div>
                  <div class="text-xs text-gray-500">{{ $t('from :time', { time: c.usable_from }) }}</div>
                </td>
                <td class="px-2 py-1 text-center">
                  <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border" :class="statusClass(c.status)">{{ statusLabels[c.status] ?? c.status }}</span>
                  <div v-if="c.restored_at" class="text-xs text-amber-700 mt-1">{{ $t('Given back :at (did not dispense)', { at: c.restored_at }) }}</div>
                  <div v-if="c.last_failed_order_id" class="text-xs text-gray-500">
                    {{ $t('Order ID') }} <a :href="saleUrl(c.last_failed_order_id, c.restored_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.last_failed_order_id }}</a>
                  </div>
                  <div v-if="c.void_reason" class="text-xs text-gray-500 mt-1">{{ c.void_reason }}</div>
                </td>
                <td class="px-2 py-1 text-xs">
                  <template v-if="c.redeemed_at">
                    <div>{{ c.redeemed_at }} · <MachineIdLink v-if="c.redeemed_vend" :code="c.redeemed_vend" /></div>
                    <div v-if="c.redeemed_order_id">
                      {{ $t('Order ID') }} <a :href="saleUrl(c.redeemed_order_id, c.redeemed_date)" target="_blank" class="font-mono text-blue-600 hover:underline">{{ c.redeemed_order_id }}</a>
                    </div>
                    <div>
                      {{ $t('Took :amount off', { amount: money(c.used_cents) }) }}
                      <span v-if="c.forfeited_cents"> · {{ $t('lost :amount', { amount: money(c.forfeited_cents) }) }}</span>
                    </div>
                    <div v-if="c.used_after_seconds !== null" class="text-emerald-700">{{ $t('used :time after the sale', { time: duration(c.used_after_seconds) }) }}</div>
                  </template>
                </td>
                <td v-if="canEdit" class="px-2 py-1 whitespace-nowrap">
                  <template v-if="['active', 'reserved', 'expired'].includes(c.status)">
                    <button type="button" class="text-blue-700 hover:underline text-xs mr-2" @click="extend(c)">{{ $t('Extend') }}</button>
                    <button v-if="c.status !== 'expired'" type="button" class="text-red-700 hover:underline text-xs" @click="voidCode(c)">{{ $t('Void') }}</button>
                  </template>
                </td>
              </tr>
              <tr v-if="!codes.data.length">
                <td :colspan="canEdit ? 8 : 7" class="px-2 py-4 text-center text-sm text-gray-500">{{ $t('No Cash Back codes') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <Paginator v-if="codes.data.length" :links="codes.links" :meta="codes.meta" />
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import MultiSelect from '@/Components/MultiSelect.vue';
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
  fixed_cents_2: c?.fixed_cents_2 ?? null,
  expiry_days_2: c?.expiry_days_2 ?? 0,
  wait_minutes: c?.wait_minutes ?? 10,
  excluded_vend_ids: c?.excluded_vend_ids ?? [],
})
// Amounts are typed in dollars (or rupiah) and stored in cents.
const toMajor = (cents) => (cents === null || cents === undefined ? '' : cents / 100)
const toCents = (major) => (major === '' || major === null || major === undefined ? null : Math.round(Number(major) * 100))
const money_ = reactive({
  fixed: toMajor(form.fixed_cents),
  fixed2: toMajor(form.fixed_cents_2),
  max: toMajor(form.max_cents),
  minSpend: toMajor(form.min_spend_cents),
})
const selectedExcludedVends = ref(props.machines.filter(m => (c?.excluded_vend_ids ?? []).includes(m.id)))
const readyCount = computed(() => props.machines.filter(m => m.ready).length)

// The same rule as CashBackCampaign::rewardFor, for the live example line.
function rewardFor(paid) {
  const min = toCents(money_.minSpend)
  if (paid <= 0 || (min !== null && paid < min)) return 0
  if (form.reward_type === 'fixed') return Math.min(paid, Math.max(0, toCents(money_.fixed) ?? 0))
  let r = Math.floor((paid * (Number(form.percent) || 0) + 50) / 100)
  const cap = toCents(money_.max)
  if (cap !== null) r = Math.min(r, cap)
  return Math.min(paid, Math.max(0, r))
}
// Level 2 is typed as the days AFTER level 1 (Brian 2026-12-11: "3 days" then "4 days", not "7"); the campaign
// stores the end counted from the sale (expiry_days_2 = expiry_days + these), which the board and lookup read.
const level2Days = ref((Number(c?.expiry_days_2) || 0) > (Number(c?.expiry_days) || 0)
  ? Number(c.expiry_days_2) - Number(c.expiry_days) : 0)
// The same rule as CashBackCampaign::reward2For: level 2, capped the same way, never above level 1.
function reward2For(paid) {
  const one = rewardFor(paid)
  if (one <= 0 || !((Number(level2Days.value) || 0) > 0)) return 0
  let r = form.reward_type === 'fixed'
    ? Math.max(0, toCents(money_.fixed2) ?? 0)
    : Math.floor((paid * (Number(form.percent_2) || 0) + 50) / 100)
  const cap = form.reward_type === 'fixed' ? null : toCents(money_.max)
  if (cap !== null) r = Math.min(r, cap)
  return Math.min(one, Math.max(0, r))
}
const example = computed(() => {
  const paid = props.currency.hidden ? 2000000 : 2000
  const earned = rewardFor(paid)
  const earned2 = reward2For(paid)
  if (earned <= 0) return t('A :paid purchase earns nothing (under the minimum).', { paid: money(paid) })
  return earned2 > 0
    ? t('A :paid purchase earns :earned if used within :days days, or :earned2 in the :days2 days after.', {
      paid: money(paid), earned: money(earned), days: form.expiry_days, earned2: money(earned2), days2: level2Days.value,
    })
    : t('A :paid purchase earns :earned.', { paid: money(paid), earned: money(earned) })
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

function save() {
  form.fixed_cents = toCents(money_.fixed) ?? 0
  form.fixed_cents_2 = toCents(money_.fixed2)
  form.percent_2 = form.percent_2 === '' ? null : form.percent_2
  form.max_cents = toCents(money_.max)
  form.min_spend_cents = toCents(money_.minSpend)
  form.excluded_vend_ids = selectedExcludedVends.value.map(m => m.id ?? m)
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

const range = ref({ from: props.results.from ?? '', to: props.results.to ?? '', vend_id: props.results.vend_id ? String(props.results.vend_id) : '' })
const rt = computed(() => props.results.total ?? {})

// "13 min", "5.2 h", "2.3 days": how long after the sale a code was used.
function duration(seconds) {
  if (seconds === null || seconds === undefined) return '–'
  if (seconds < 3600) return t(':n min', { n: Math.max(1, Math.round(seconds / 60)) })
  if (seconds < 86400) return t(':n h', { n: (seconds / 3600).toFixed(1) })
  return t(':n days', { n: (seconds / 86400).toFixed(1) })
}

function query(extra = {}) {
  return {
    code: search.value.code || undefined,
    status: search.value.status || undefined,
    from: range.value.from || undefined,
    to: range.value.to || undefined,
    vend_id: range.value.vend_id || undefined,
    ...extra,
  }
}

function applyRange() {
  router.get('/cash-backs', query(), { preserveState: true, preserveScroll: true, only: ['results', 'filters'] })
}

function applySearch() {
  router.get('/cash-backs', query(), { preserveState: true, preserveScroll: true })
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
