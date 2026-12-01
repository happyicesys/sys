<template>
  <div class="text-left text-sm">
    <div v-if="loading" class="py-3 text-gray-500">{{ $t('Loading…') }}</div>
    <template v-else-if="editor">
      <p class="text-sm text-gray-600">
        {{ $t('Order ID') }}: <span class="font-mono font-medium text-gray-900">{{ editor.order_id }}</span>.
        {{ $t('Check the videos, then set how many of each product really left the cabinet.') }}
      </p>
      <p v-if="editor.blocked_reason" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">{{ editor.blocked_reason }}</p>
      <!-- Brian, 2026-11-21: a person's count is the final word, before the AI's result too. -->
      <p v-else-if="editor.ai_pending" class="mt-3 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900">{{ $t('The AI has not answered yet. Your count is final: the AI result that comes later is only shown beside it and changes nothing.') }}</p>
      <p v-if="message" class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{{ message }}</p>

      <div class="mt-4 overflow-x-auto rounded-xl border border-gray-200">
        <table class="min-w-full">
          <thead class="bg-gray-50 text-xs font-semibold text-gray-500">
            <tr>
              <th class="px-3 py-2 text-left">{{ $t('Product') }}</th>
              <th class="px-2 py-2 text-center">{{ $t('Paid') }}</th>
              <th class="px-2 py-2 text-center whitespace-nowrap">{{ $t('AI saw') }}</th>
              <th class="px-2 py-2 text-center">{{ $t('Taken') }}</th>
              <th class="px-2 py-2 text-right">{{ $t('Price') }}</th>
              <th class="px-3 py-2 text-right">{{ $t('Amount') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="line in shown" :key="line.product_id" :class="line.taken !== line.paid ? 'bg-amber-50' : 'bg-white'">
              <td class="px-3 py-2.5">
                <div class="flex min-w-[12rem] items-center gap-3">
                  <img v-if="line.photo" :src="line.photo" :alt="line.name" loading="lazy" class="h-14 w-14 flex-none rounded-lg border border-gray-200 bg-white object-contain p-0.5" />
                  <span v-else class="flex h-14 w-14 flex-none items-center justify-center rounded-lg border border-gray-200 bg-gray-50 text-gray-300"><PhotoIcon class="h-6 w-6" aria-hidden="true" /></span>
                  <span class="min-w-0">
                    <span class="block font-semibold text-gray-900">{{ line.name }}</span>
                    <span v-if="line.code" class="block font-mono text-xs text-gray-500">{{ line.code }}</span>
                  </span>
                </div>
              </td>
              <td class="px-2 text-center text-gray-700">{{ line.paid }}</td>
              <td class="px-2 text-center text-gray-700">{{ line.ai }}</td>
              <td class="px-2">
                <div class="mx-auto flex w-max items-center overflow-hidden rounded-lg border border-gray-300 bg-white shadow-sm">
                  <button type="button" class="h-8 w-8 text-base font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-30" :disabled="frozen || line.taken <= 0" :aria-label="$t('Less')" @click="line.taken--">−</button>
                  <span class="w-9 border-x border-gray-200 text-center font-bold leading-8" :class="line.taken !== line.paid ? 'text-amber-700' : 'text-gray-900'">{{ line.taken }}</span>
                  <button type="button" class="h-8 w-8 text-base font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-30" :disabled="frozen || line.unit_cents === null || line.taken >= editor.max_units" :aria-label="$t('More')" @click="line.taken++">+</button>
                </div>
              </td>
              <td class="px-2 text-right whitespace-nowrap text-gray-700">
                <span v-if="line.unit_cents !== null">{{ money(line.unit_cents) }}</span>
                <span v-else class="text-xs text-red-700">{{ $t('No price') }}</span>
              </td>
              <td class="px-3 text-right whitespace-nowrap font-medium text-gray-900">{{ money((line.unit_cents || 0) * line.taken) }}</td>
            </tr>
          </tbody>
          <tfoot class="border-t border-gray-200 bg-gray-50">
            <tr>
              <td colspan="5" class="px-2 py-2.5 text-right font-semibold text-gray-700">{{ $t('This count comes to') }}</td>
              <td class="px-3 py-2.5 text-right whitespace-nowrap text-base font-bold text-gray-900">{{ money(total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div v-if="others.length && !frozen" class="mt-3">
        <button type="button" class="flex w-full items-center justify-center gap-1 rounded-lg border border-dashed border-gray-300 px-3 py-2 font-medium text-gray-600 hover:border-indigo-400 hover:text-indigo-700" :aria-expanded="picking" @click="picking = !picking">
          <PlusIcon class="h-4 w-4" aria-hidden="true" />{{ $t('Add another product') }}
        </button>
        <div v-if="picking" class="mt-2 grid max-h-64 grid-cols-2 gap-2 overflow-y-auto rounded-lg border border-gray-200 bg-gray-50 p-2 sm:grid-cols-3">
          <button v-for="line in others" :key="line.product_id" type="button" class="flex items-center gap-2 rounded-lg border border-gray-200 bg-white p-1.5 text-left hover:border-indigo-400 hover:shadow-sm" @click="add(line)">
            <img v-if="line.photo" :src="line.photo" :alt="line.name" loading="lazy" class="h-10 w-10 flex-none rounded object-contain" />
            <span v-else class="flex h-10 w-10 flex-none items-center justify-center rounded bg-gray-50 text-gray-300"><PhotoIcon class="h-5 w-5" aria-hidden="true" /></span>
            <span class="min-w-0">
              <span class="block truncate text-xs font-medium text-gray-900" :title="line.name">{{ line.name }}</span>
              <span class="block text-xs text-gray-500">{{ money(line.unit_cents) }}</span>
            </span>
          </button>
        </div>
      </div>


      <!-- Brian, 2026-12-01: the video shows the basket is already empty, so the stock is wrong too. Set it here. -->
      <div class="mt-3 rounded-lg border border-gray-200">
        <button type="button" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left hover:bg-gray-50" :aria-expanded="stockOpen" @click="toggleStock">
          <ArchiveBoxIcon class="h-5 w-5 flex-none text-gray-400" aria-hidden="true" />
          <span class="min-w-0 flex-1">
            <span class="block font-medium text-gray-900">{{ stock?.vend_label ? $t('Machine stock · :machine', { machine: stock.vend_label }) : $t('Machine stock') }}</span>
            <span class="block text-xs text-gray-500">{{ $t('Basket empty or the count wrong? Set what is really in each basket.') }}</span>
          </span>
          <span v-if="stockChanges.length" class="flex-none rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">{{ tc(':count basket to set|:count baskets to set', stockChanges.length) }}</span>
          <ChevronDownIcon class="h-5 w-5 flex-none text-gray-400 transition-transform" :class="stockOpen ? 'rotate-180' : ''" aria-hidden="true" />
        </button>
        <div v-if="stockOpen" class="border-t border-gray-200 px-3 pb-3 pt-2">
          <div v-if="stockLoading && !stock" class="py-2 text-gray-500">{{ $t('Loading…') }}</div>
          <p v-else-if="stock?.refusal" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900">{{ stock.refusal }}</p>
          <template v-else-if="stock">
            <p v-if="stockMessage" class="mb-2 rounded-lg border px-3 py-2" :class="stockMessageOk ? 'border-green-300 bg-green-50 text-green-800' : 'border-red-300 bg-red-50 text-red-800'">{{ stockMessage }}</p>
            <ul class="max-h-80 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
              <li v-for="basket in basketsShown" :key="basket.channel_id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-2 py-2" :class="isChanged(basket) ? 'bg-amber-50' : 'bg-white'">
                <span class="w-10 flex-none text-center font-mono text-xs font-semibold text-gray-600" v-tooltip="$t('Basket')">{{ basket.label }}</span>
                <img v-if="basket.photo" :src="basket.photo" :alt="basket.name" loading="lazy" class="h-10 w-10 flex-none rounded border border-gray-200 bg-white object-contain p-0.5" />
                <span v-else class="flex h-10 w-10 flex-none items-center justify-center rounded border border-gray-200 bg-gray-50 text-gray-300"><PhotoIcon class="h-5 w-5" aria-hidden="true" /></span>
                <span class="min-w-[9rem] flex-1">
                  <span class="block font-medium text-gray-900">{{ basket.name }}</span>
                  <span class="block text-xs text-gray-500">
                    <span v-if="basket.code" class="font-mono">{{ basket.code }}</span>
                    <span v-if="inSale(basket)" class="ml-1 rounded bg-indigo-100 px-1 font-semibold text-indigo-700">{{ $t('In this sale') }}</span>
                    <span v-if="basket.history.length" class="ml-1" v-tooltip="basket.history.map(stockQtyLine).join('\n')">· {{ $t('last set by :name', { name: basket.history[0].who || $t('unknown') }) }}</span>
                  </span>
                </span>
                <span class="flex flex-none items-center gap-2">
                  <span class="text-xs text-gray-500 whitespace-nowrap">{{ $t('In system') }} <b class="text-gray-800">{{ basket.qty }}</b></span>
                  <span class="text-gray-400">→</span>
                  <span class="flex items-center overflow-hidden rounded-lg border border-gray-300 bg-white shadow-sm">
                    <button type="button" class="h-8 w-8 text-base font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-30" :disabled="stockLocked || target(basket) <= 0" :aria-label="$t('Less')" @click="setTarget(basket, target(basket) - 1)">−</button>
                    <span class="w-9 border-x border-gray-200 text-center font-bold leading-8" :class="isChanged(basket) ? 'text-amber-700' : 'text-gray-900'">{{ target(basket) }}</span>
                    <button type="button" class="h-8 w-8 text-base font-semibold text-gray-700 hover:bg-gray-100 disabled:opacity-30" :disabled="stockLocked || target(basket) >= stock.max_qty" :aria-label="$t('More')" @click="setTarget(basket, target(basket) + 1)">+</button>
                  </span>
                  <button type="button" class="rounded-md border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:border-red-300 hover:text-red-700 disabled:opacity-30" :disabled="stockLocked || target(basket) === 0" @click="setTarget(basket, 0)">{{ $t('Empty') }}</button>
                  <button v-if="isChanged(basket)" type="button" class="text-xs text-gray-500 hover:underline" :disabled="stockLocked" @click="setTarget(basket, basket.qty)">{{ $t('Undo') }}</button>
                </span>
              </li>
            </ul>
            <button v-if="basketsHidden" type="button" class="mt-1 text-xs text-indigo-600 hover:underline" @click="allBaskets = true">{{ tc('Show the other basket|Show the other :count baskets', basketsHidden) }}</button>
            <p v-if="!frozen" class="mt-2 text-xs text-gray-600">{{ $t('Saved with the count when you press Confirm, after the count\'s own stock change, so each basket ends at the figure you set.') }}</p>
            <div class="mt-2 flex justify-end">
              <button type="button" class="rounded-lg border px-3 py-1.5 text-sm font-medium disabled:opacity-40"
                :class="frozen ? 'border-indigo-600 bg-indigo-600 text-white hover:bg-indigo-700' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'"
                :disabled="stockLocked || !stockChanges.length" @click="saveStockOnly">{{ stockSending ? $t('Saving…') : (frozen ? $t('Save stock') : $t('Save stock only')) }}</button>
            </div>
          </template>
        </div>
      </div>

      <template v-if="!editor.blocked_reason">
        <p class="mt-3 flex items-start gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm text-indigo-900">
          <InformationCircleIcon class="mt-0.5 h-4 w-4 flex-none text-indigo-500" aria-hidden="true" /><span>{{ outcome }}</span>
        </p>

        <div v-if="!confirming" class="mt-4 flex items-center justify-end gap-2">
          <button v-if="editor.mode === 'hold' && editor.can_key_in" type="button" class="mr-auto text-xs text-blue-600 hover:underline" @click="$emit('key-in')">{{ $t('Key in an amount instead') }}</button>
          <button type="button" class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700" @click="confirming = true">{{ $t('Next') }}</button>
        </div>
        <div v-else class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-3 py-3">
          <p class="font-semibold text-amber-900">{{ confirmText }}</p>
          <ul v-if="stockChanges.length" class="mt-1 list-inside list-disc text-xs text-amber-900">
            <li v-for="change in stockChanges" :key="change.channel_id">{{ $t('Then basket :basket · :name: stock :from → :to', { basket: change.label, name: change.name, from: change.from, to: change.qty }) }}</li>
          </ul>
          <div class="mt-2 flex justify-end gap-2">
            <button type="button" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm hover:bg-gray-50" :disabled="sending" @click="confirming = false">{{ $t('Back') }}</button>
            <button type="button" class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50" :disabled="sending" @click="save">{{ sending ? $t('Sending…') : $t('Confirm') }}</button>
          </div>
        </div>
      </template>
    </template>
    <p v-else-if="message" class="py-2 text-xs text-red-700">{{ message }}</p>
  </div>
</template>

<script setup>
import axios from 'axios';
import { computed, onMounted, ref } from 'vue';
import { ArchiveBoxIcon, ChevronDownIcon, InformationCircleIcon, PhotoIcon, PlusIcon } from '@heroicons/vue/20/solid';
import { t, tc, tk } from '@/i18n';
import { stockQtyLine } from '@/composables/useStockQty';

const props = defineProps({
  recognitionId: { type: Number, required: true },
});
const emit = defineEmits(['saved', 'key-in']);

const editor = ref(null);
const lines = ref([]);
const added = ref([]);
const picking = ref(false);
const loading = ref(true);
const sending = ref(false);
const confirming = ref(false);
const message = ref('');

const url = () => `/ai-recognition/${props.recognitionId}/correction`;
const money = (cents) => '$' + (Number(cents || 0) / 100).toFixed(2);
const frozen = computed(() => !!editor.value?.blocked_reason);

// The machine's other products stay out of the way until a person adds one.
const inPlay = (line) => line.paid > 0 || line.ai > 0 || line.taken > 0 || added.value.includes(line.product_id);
const shown = computed(() => lines.value.filter(inPlay));
const others = computed(() => lines.value.filter((line) => !inPlay(line) && line.unit_cents !== null));
const total = computed(() => lines.value.reduce((sum, line) => sum + (line.unit_cents || 0) * line.taken, 0));
const collected = computed(() => editor.value?.collected_cents ?? 0);

const outcome = computed(() => {
  if (editor.value.mode === 'hold') {
    return total.value === 0
      ? t(tk('Nothing is charged: the hold is released. Sale items and stock follow this count.'))
      : t(tk('Charges :amount to the card on the T05 now. Sale items and stock follow this count.'), { amount: money(total.value) });
  }
  if (editor.value.mode === 'paid') {
    return t(tk('Sale items and stock follow this count. The money is not touched: a refund goes through Refund Request.'));
  }
  if (total.value < collected.value) {
    return t(tk('Sale items and stock follow this count now. :collected was collected, so :difference should go back: Refund opens next, and nothing is sent until you press it.'), { collected: money(collected.value), difference: money(collected.value - total.value) });
  }
  if (total.value > collected.value) {
    return t(tk('Sale items and stock follow this count now. Only :collected was collected, so :difference is recorded as owed: a T05 charge cannot be topped up.'), { collected: money(collected.value), difference: money(total.value - collected.value) });
  }
  return t(tk('Sale items and stock follow this count. No money moves.'));
});

const confirmText = computed(() => {
  if (editor.value.mode !== 'hold') return t(tk('Save this count?'));
  return total.value === 0
    ? t(tk('Release the hold of :amount?'), { amount: money(editor.value.hold_cents) })
    : t(tk('Charge :amount to the customer\'s card?'), { amount: money(total.value) });
});

function load(data) {
  editor.value = data;
  lines.value = data.lines.map((line) => ({ ...line }));
  added.value = [];
}

onMounted(async () => {
  try {
    load((await axios.get(url())).data.editor);
  } catch (e) {
    message.value = e.response?.data?.message || t(tk('Could not load this sale.'));
  } finally {
    loading.value = false;
  }
});

function add(line) {
  added.value.push(line.product_id);
  line.taken = 1;
  picking.value = false;
}

// ── Machine stock (FreezerRecognitionStock) ─────────────────────────────────────────────────────────
const stock = ref(null);
const stockOpen = ref(false);
const stockLoading = ref(false);
const stockSending = ref(false);
const stockMessage = ref('');
const stockMessageOk = ref(true);
const allBaskets = ref(false);
// channel id => the figure the person set (only rows that differ from the system).
const targets = ref({});
// channel id => a figure saved on its own in this pop-up: re-set after a count, whose own stock move would undo it.
const savedHere = ref({});

// Locked while the Confirm box is open: what it lists is what gets saved.
const stockLocked = computed(() => stockSending.value || confirming.value);
const stockUrl = () => `/ai-recognition/${props.recognitionId}/stock`;
const saleProducts = computed(() => new Set(lines.value.filter(inPlay).map((line) => line.product_id)));
const inSale = (basket) => saleProducts.value.has(basket.product_id);
const target = (basket) => targets.value[basket.channel_id] ?? basket.qty;
const isChanged = (basket) => target(basket) !== basket.qty;
// This sale's products first; the rest of the machine on request.
const basketsSorted = computed(() => {
  const all = stock.value?.baskets || [];
  return [...all.filter(inSale), ...all.filter((basket) => !inSale(basket))];
});
const basketsShown = computed(() => (allBaskets.value || !basketsSorted.value.some(inSale))
  ? basketsSorted.value
  : basketsSorted.value.filter((basket) => inSale(basket) || isChanged(basket)));
const basketsHidden = computed(() => basketsSorted.value.length - basketsShown.value.length);
const stockChanges = computed(() => (stock.value?.baskets || []).filter(isChanged).map((basket) => ({
  channel_id: basket.channel_id, label: basket.label, name: basket.name, from: basket.qty, qty: target(basket),
})));

function setTarget(basket, qty) {
  const next = { ...targets.value };
  if (qty === basket.qty) delete next[basket.channel_id];
  else next[basket.channel_id] = Math.max(0, Math.min(stock.value.max_qty, qty));
  targets.value = next;
}

async function loadStock(keepTargets = false) {
  stockLoading.value = true;
  const before = stock.value?.baskets || [];
  try {
    const { data } = await axios.get(stockUrl());
    applyStock(data, keepTargets ? before : null);
  } catch (e) {
    stockMessageOk.value = false;
    stockMessage.value = e.response?.data?.message || t(tk('Could not load stock qty'));
  } finally {
    stockLoading.value = false;
  }
}

// Keep a figure the person set only while its basket still holds what they saw.
function applyStock(data, before) {
  const seen = Object.fromEntries((before || []).map((basket) => [basket.channel_id, basket.qty]));
  stock.value = data;
  const next = {};
  if (before) {
    (data.baskets || []).forEach((basket) => {
      const wanted = targets.value[basket.channel_id];
      if (wanted !== undefined && seen[basket.channel_id] === basket.qty && wanted !== basket.qty) next[basket.channel_id] = wanted;
    });
  }
  targets.value = next;
}

function toggleStock() {
  stockOpen.value = !stockOpen.value;
  if (stockOpen.value && !stock.value) loadStock();
}

function stockPayload() {
  if (!stock.value) return [];
  const byChannel = {};
  Object.entries(savedHere.value).forEach(([id, qty]) => { byChannel[id] = { channel_id: Number(id), qty, expected_qty: qty }; });
  (stock.value.baskets || []).filter(isChanged).forEach((basket) => {
    byChannel[basket.channel_id] = { channel_id: basket.channel_id, qty: target(basket), expected_qty: basket.qty };
  });
  return Object.values(byChannel);
}

async function saveStockOnly() {
  stockSending.value = true;
  stockMessage.value = '';
  let saved = 0;
  try {
    for (const change of stockChanges.value) {
      const { data } = await axios.post(stockUrl(), { channel_id: change.channel_id, qty: change.qty, expected_qty: change.from });
      savedHere.value = { ...savedHere.value, [change.channel_id]: change.qty };
      saved++;
      applyStock(data, stock.value.baskets);
    }
    stockMessageOk.value = true;
    stockMessage.value = tc('Stock saved for :count basket.|Stock saved for :count baskets.', saved);
  } catch (e) {
    stockMessageOk.value = false;
    stockMessage.value = e.response?.data?.message || t(tk('The request did not complete. Reload the page and check this sale before trying again.'));
    if (e.response?.data?.baskets) applyStock(e.response.data, stock.value.baskets);
  } finally {
    stockSending.value = false;
  }
}

async function save() {
  sending.value = true;
  message.value = '';
  const taken = {};
  lines.value.forEach((line) => { taken[line.product_id] = line.taken; });
  try {
    const { data } = await axios.post(url(), { taken, amount_cents: total.value, stock: stockPayload() });
    emit('saved', data);
  } catch (e) {
    if (e.response?.data?.editor) load(e.response.data.editor);
    message.value = e.response?.data?.message || t(tk('The request did not complete. Reload the page and check this sale before trying again.'));
    if (stock.value) loadStock(true);
  } finally {
    sending.value = false;
    confirming.value = false;
  }
}
</script>
