<template>
  <!--
    Product Mapping → Edit: a mock-up of the machine's menu screen, drawn from the SAVED mapping (Brian, 2026-12-11: "virtually
    generate the menu screen view, so that we can confirm how it looks … RP2 as reference … auto update after every save").
    No machine is involved, so every tile is priced at the RP picked here (RP2 until someone picks another) and redrawn
    whenever the page's mapping props reload, i.e. after every save.

    Vending = the big board's touch menu (portrait, 3 × 3 tiles a page, sequence order then channel, the APK's
    reorderBySeqOrId). Smart Freezer = the freezer's shop page (landscape, baskets 1-2-3 left, 4-5-6 right, each basket's
    divisions left to right, shared divisions up/down or left/right, freezerSlots.js). The words drawn INSIDE the mock
    screen are the machine's own English words, so they are not translated; everything around it is.
  -->
  <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
      <div v-if="isJob" class="min-w-0">
        <!-- Ops job item (Brian, 2026-12-16): the planogram the driver arranges the goods by. -->
        <h3 class="text-sm font-semibold text-gray-900">
          {{ $t('Planogram') }}
          <span v-if="machine && machine.which === 'upcoming'" class="ml-1 rounded-full bg-purple-100 px-2 py-0.5 text-xs font-medium text-purple-800">{{ $t('New mapping') }}</span>
          <span v-else class="ml-1 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">{{ $t('Current mapping') }}</span>
        </h3>
        <p class="mt-0.5 text-xs text-gray-500">
          <template v-if="machine && machine.which === 'upcoming'">{{ $t('The freezer moves to :mapping at Stock In. Arrange the goods as drawn here.', { mapping: machine.mapping_name }) }}</template>
          <template v-else>{{ $t('Arrange the goods as the freezer\'s shop page shows them (:mapping).', { mapping: machine ? machine.mapping_name : '' }) }}</template>
        </p>
      </div>
      <div v-else class="min-w-0">
        <h3 class="text-sm font-semibold text-gray-900">
          {{ $t('Menu screen preview (mock-up)') }}
          <span class="ml-1 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">
            {{ isSmart ? $t('Smart Freezer shop page') : $t('Vending touch screen') }}
          </span>
        </h3>
        <p class="mt-0.5 text-xs text-gray-500">
          <template v-if="machine">{{ $t('Drawn from this machine\'s saved mapping (:mapping) at the prices it charges. It updates after every save.', { mapping: machine.mapping_name }) }}</template>
          <template v-else>{{ $t('Drawn from the saved mapping, as a machine on this mapping would show it. It updates after every save.') }}</template>
        </p>
      </div>
      <span class="flex items-center gap-3">
        <button v-if="isJob && open && fitScale < 1" type="button" class="text-xs font-semibold text-sky-700 hover:text-sky-900" @click="fullSize = !fullSize">
          {{ fullSize ? $t('Fit to screen') : $t('Full size') }}
        </button>
        <button type="button" class="text-xs font-semibold text-sky-700 hover:text-sky-900" @click="toggleOpen">
          {{ open ? $t('Hide') : $t('Show') }}
        </button>
      </span>
    </header>

    <div v-if="open" class="space-y-3 p-4 text-sm">
      <!-- Price type: RP2 by default; the RPs the bound machines' Sites really use are one click away. One machine
           (Setting/Edit) has no choice: its own prices, and a line saying where they come from. -->
      <div v-if="!isJob" class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span v-if="machine" class="text-xs text-gray-600">{{ machinePriceLine }}</span>
        <div v-if="!machine" class="flex items-center gap-2">
          <span class="text-xs font-medium text-gray-600">{{ $t('Prices from') }}</span>
          <div class="inline-flex overflow-hidden rounded-md border border-gray-300">
            <button
              v-for="opt in typeOptions"
              :key="opt.type"
              type="button"
              class="px-2.5 py-1 text-xs font-semibold"
              :class="opt.type === priceType ? 'bg-sky-700 text-white' : 'bg-white text-gray-700 hover:bg-gray-50'"
              @click="priceType = opt.type"
            >{{ opt.label }}</button>
          </div>
        </div>
        <div v-if="!machine && siteTypes.length" class="flex flex-wrap items-center gap-1.5 text-xs text-gray-600">
          <span>{{ $t('Machines on this mapping sell at') }}</span>
          <button
            v-for="s in siteTypes"
            :key="s.type"
            type="button"
            class="rounded-full border px-2 py-0.5 font-semibold"
            :class="s.type === priceType ? 'border-sky-600 bg-sky-50 text-sky-800' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'"
            @click="priceType = s.type"
          >{{ s.label }} · {{ tc(':count machine|:count machines', s.machines) }}</button>
        </div>
        <span v-else-if="!machine" class="text-xs text-gray-500">{{ $t('No machine on Server Price is bound to this mapping yet.') }}</span>
        <div v-if="!isSmart" class="flex items-center gap-2">
          <span class="text-xs font-medium text-gray-600">{{ $t('Order') }}</span>
          <div class="inline-flex overflow-hidden rounded-md border border-gray-300">
            <button
              type="button"
              class="px-2.5 py-1 text-xs font-semibold"
              :class="vendingOrder === 'sequence' ? 'bg-sky-700 text-white' : 'bg-white text-gray-700 hover:bg-gray-50'"
              @click="vendingOrder = 'sequence'"
            >{{ $t('Display Sequence') }}</button>
            <button
              type="button"
              class="px-2.5 py-1 text-xs font-semibold"
              :class="vendingOrder === 'number' ? 'bg-sky-700 text-white' : 'bg-white text-gray-700 hover:bg-gray-50'"
              @click="vendingOrder = 'number'"
            >{{ $t('Product No') }}</button>
          </div>
        </div>
      </div>

      <p v-if="!tiles.length" class="rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-600 ring-1 ring-inset ring-gray-200">
        {{ $t('Nothing is mapped yet, so the menu would be empty.') }}
      </p>

      <!-- ───────── Vending: the big board's touch menu, every page side by side ───────── -->
      <div v-else-if="!isSmart" class="overflow-x-auto pb-2">
        <div class="flex gap-4">
          <div v-for="(page, p) in vendingPages" :key="p" class="flex-none">
            <div class="vm-screen">
              <div class="vm-status">
                <span class="text-amber-300">MachineID: {{ machine ? machine.machine_label : '----' }}</span>
                <span class="text-gray-300">Powered By HappyIce</span>
              </div>
              <div class="vm-grid">
                <div v-for="(tile, i) in page" :key="tile ? tile.key : 'blank' + i" class="vm-cell">
                  <div v-if="tile" class="vm-tile" :class="tile.price === null || tile.fallback ? 'ring-2 ring-amber-400' : ''">
                    <span class="vm-chip">{{ tile.code }}</span>
                    <div class="vm-photo">
                      <img v-if="tile.photo" :src="tile.photo" alt="" loading="lazy" class="h-full w-full object-contain" />
                      <span v-else class="text-[9px] text-gray-400">{{ $t('No photo') }}</span>
                    </div>
                    <div class="vm-name" :title="tile.name">{{ tile.name }}</div>
                    <div class="flex items-center justify-between">
                      <span v-if="tile.price !== null" class="vm-price">{{ money(tile.price) }}</span>
                      <span v-else-if="machine" class="vm-noprice">{{ $t('No price') }}</span>
                      <span v-else class="vm-noprice">{{ $t('No :rp price, sells at the VMC price', { rp: typeLabel }) }}</span>
                      <span class="vm-plus">+</span>
                    </div>
                  </div>
                </div>
              </div>
              <div class="vm-tools">
                <span class="vm-pill">▦ Keypad</span>
                <span class="flex gap-1">
                  <span v-for="d in vendingPages.length" :key="d" class="h-1.5 w-1.5 rounded-full" :class="d - 1 === p ? 'bg-gray-700' : 'bg-gray-300'"></span>
                </span>
                <span class="vm-sort">{{ vendingOrder === 'number' ? 'SORT BY SEQUENCE' : 'SORT BY PRODUCT NO' }}</span>
              </div>
              <div class="vm-footer">
                <span class="vm-home">⌂</span>
                <span class="flex-1 px-2 text-[11px] font-semibold text-gray-800">Total: <span class="float-right">{{ money(0) }}</span></span>
                <span class="vm-voucher">Voucher</span>
                <span class="vm-buy">BUY</span>
              </div>
            </div>
            <div class="mt-1 text-center text-xs text-gray-500">{{ $t('Page :page of :pages', { page: p + 1, pages: vendingPages.length }) }}</div>
          </div>
        </div>
      </div>

      <!-- ───────── Smart Freezer: the shop page, six baskets ───────── -->
      <div v-else ref="fitBox" :class="isJob && !fullSize ? 'overflow-hidden' : 'overflow-x-auto pb-2'">
        <!-- On the job page the 1152 px screen is scaled down to the card's width (a driver's phone), unless Full size. -->
        <div
          :style="fitted ? { height: (SF_HEIGHT * fitScale) + 'px' } : null"
          :class="fitted ? 'cursor-zoom-in' : ''"
          :title="fitted ? $t('Full size') : null"
          @click="fitted && (fullSize = true)"
        >
        <div class="sf-screen" :style="fitted ? { transform: 'scale(' + fitScale + ')', transformOrigin: 'top left' } : null">
          <div class="sf-status">
            <span class="sf-id">SF ID <b>{{ machine ? machine.machine_label : '-----' }}</b></span>
            <span class="flex items-center gap-1.5">
              <span class="sf-badge bg-white text-gray-800">{{ todayLabel }}</span>
              <span class="sf-badge bg-teal-800 text-white">-24.0°C</span>
              <span class="sf-badge bg-teal-800 text-white">5/5 4G</span>
            </span>
          </div>
          <div class="sf-head">
            <span class="text-[18px] font-bold text-slate-800">Choose your items</span>
            <span class="flex items-center gap-4">
              <span class="text-[13px] font-semibold text-slate-600">✕ Cancel</span>
              <span class="sf-cart">🛒 Choose an item</span>
            </span>
          </div>
          <div class="sf-body">
            <div v-for="col in [[1, 2, 3], [4, 5, 6]]" :key="col[0]" class="sf-column">
              <div v-for="b in col" :key="b" class="sf-basket" :style="{ gridTemplateColumns: basketColumns(b) }">
                <div v-for="(slot, s) in freezerSlots(b)" :key="s" class="sf-slot" :class="slot.split ? (slot.split === 'up_down' ? 'sf-pair sf-pair-ud' : 'sf-pair') : ''">
                  <template v-for="code in slot.codes" :key="code">
                    <!-- One SKU in the division: photo on top, name, price (the freezer's tile). -->
                    <div v-if="!slot.split" class="sf-tile" :class="tileClass(freezerTile(code))">
                      <span class="sf-chip">{{ code }}</span>
                      <template v-if="freezerTile(code)">
                        <div class="sf-photo">
                          <img v-if="freezerTile(code).photo" :src="freezerTile(code).photo" alt="" loading="lazy" class="h-full w-full object-contain" />
                          <span v-else class="text-[9px] text-gray-400">{{ $t('No photo') }}</span>
                        </div>
                        <div class="sf-name" :title="freezerTile(code).name">{{ freezerTile(code).name }}</div>
                        <div v-if="freezerTile(code).price !== null" class="sf-price">{{ money(freezerTile(code).price) }}</div>
                        <div v-else class="sf-unavailable">Unavailable</div>
                      </template>
                      <div v-else class="sf-empty">{{ $t('Empty') }}</div>
                    </div>
                    <!-- Two SKUs share the division: each half is a small tile (up/down: text left, photo right; left/right: photo on top). -->
                    <div v-else class="sf-tile sf-half" :class="[tileClass(freezerTile(code)), slot.split === 'up_down' ? 'sf-half-ud' : 'sf-half-lr']">
                      <span class="sf-chip">{{ code }}</span>
                      <template v-if="freezerTile(code)">
                        <div class="sf-half-text">
                          <div class="sf-name" :title="freezerTile(code).name">{{ freezerTile(code).name }}</div>
                          <div v-if="freezerTile(code).price !== null" class="sf-price">{{ money(freezerTile(code).price) }}</div>
                          <div v-else class="sf-unavailable">Unavailable</div>
                        </div>
                        <div class="sf-photo">
                          <img v-if="freezerTile(code).photo" :src="freezerTile(code).photo" alt="" loading="lazy" class="h-full w-full object-contain" />
                        </div>
                      </template>
                      <div v-else class="sf-empty">{{ $t('Empty') }}</div>
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </div>
        </div>
        </div>
        <p v-if="!isJob" class="mt-1 text-xs text-gray-500">{{ $t('The real shop page also shows Happy Hour, NEW and Sold out marks, which depend on the machine and the time.') }}</p>
      </div>

      <!-- What to fix before the mapping goes on a machine. -->
      <div v-if="tiles.length && !isJob" class="rounded-md px-3 py-2 text-xs ring-1 ring-inset" :class="problems.length ? 'bg-amber-50 text-amber-900 ring-amber-200' : 'bg-green-50 text-green-800 ring-green-200'">
        <div v-if="!problems.length" class="font-semibold">
          <template v-if="machine">{{ $t('All :count items have a price and a photo.', { count: tiles.length }) }}</template>
          <template v-else>{{ $t('All :count items have a :rp price and a photo.', { count: tiles.length, rp: typeLabel }) }}</template>
        </div>
        <template v-else>
          <div class="font-semibold">{{ tc(':count thing to check|:count things to check', problems.length) }}</div>
          <ul class="mt-1 space-y-0.5">
            <li v-for="pr in problems" :key="pr.key" class="flex flex-wrap items-center gap-x-2">
              <span class="inline-flex rounded bg-white px-1.5 py-px font-semibold ring-1 ring-amber-200">{{ pr.codes.join(', ') }}</span>
              <span>{{ pr.text }}</span>
              <a v-if="pr.productId" :href="'/products/' + pr.productId + '/edit'" target="_blank" class="font-semibold text-indigo-700 underline hover:text-indigo-900">{{ $t('Open product') }}</a>
            </li>
          </ul>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { t, tc } from '@/i18n'
import { slotsOf } from '@/utils/freezerSlots'

const props = defineProps({
  // The SAVED mapping items (props.productMapping.data.productMappingItems), so the mock shows what machines get.
  items: { type: Array, default: () => [] },
  isSmart: { type: Boolean, default: false },
  basketLayout: { type: Array, default: () => [] },
  // MenuPreviewPrices: { default_type, prices: {product_id: {type: cents}}, site_types: [{type, label, machines}] }
  preview: { type: Object, default: () => ({ default_type: 2, prices: {}, site_types: [] }) },
  priceTypeOptions: { type: Object, default: () => ({}) },
  // One machine (Setting/Edit, MachineMenuPreview): { machine_label, mapping_name, price_source server|machine|no_site,
  // price_label, channel_prices: { code: { cents, from rp|board|null } } }. Its prices replace the RP picker.
  machine: { type: Object, default: null },
  // 'job' = Ops job item (Brian, 2026-12-16): a planogram for the driver. Driver heading (current or new mapping, from
  // machine.which), no price line or list of checks, and the freezer screen fitted to the card's width.
  variant: { type: String, default: 'preview' },
})
const isJob = computed(() => props.variant === 'job')

const OPEN_KEY = isJob.value ? 'job-planogram-open' : (props.machine ? 'machine-menu-preview-open' : 'mapping-menu-preview-open')
const open = ref(localStorage.getItem(OPEN_KEY) !== '0')
function toggleOpen() {
  open.value = !open.value
  localStorage.setItem(OPEN_KEY, open.value ? '1' : '0')
}

// Fit the freezer screen (.sf-screen, 1152 × 648 incl. its border) to the card's width on the job page.
const SF_WIDTH = 1152
const SF_HEIGHT = 648
const fitBox = ref(null)
const fitScale = ref(1)
const fullSize = ref(false)
const fitted = computed(() => isJob.value && !fullSize.value && fitScale.value < 1)
let observer = null
function measure() {
  const w = fitBox.value?.clientWidth || 0
  fitScale.value = w > 0 ? Math.min(1, w / SF_WIDTH) : 1
}
watch(fitBox, (el) => {
  observer?.disconnect()
  observer = null
  if (!el || !isJob.value) return
  measure()
  if (typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(measure)
    observer.observe(el)
  }
}, { flush: 'post' })
watch(fullSize, () => nextTick(measure))
onBeforeUnmount(() => observer?.disconnect())

const priceType = ref(Number(props.preview?.default_type) || 2)
watch(() => props.preview?.default_type, (v) => { if (v && !priceType.value) priceType.value = Number(v) })

const typeOptions = computed(() => Object.entries(props.priceTypeOptions || {}).map(([type, label]) => ({ type: Number(type), label })))
const typeLabel = computed(() => props.machine
  ? (props.machine.price_label || t('the Site\'s RP'))
  : ((props.priceTypeOptions || {})[priceType.value] || ('RP' + priceType.value)))
const machinePriceLine = computed(() => {
  const m = props.machine
  if (!m) return ''
  if (m.price_source === 'server') return t('Prices: the Site\'s :rp (Server Price).', { rp: m.price_label })
  if (m.price_source === 'no_site') return t('Prices: Server Price is on, but no Site is bound.')
  return t('Prices: this machine\'s own board prices (Machine Price).')
})
const siteTypes = computed(() => props.preview?.site_types || [])
const vendingOrder = ref('sequence')

// Money: integer cents in, the operator country's symbol and decimals out.
const country = usePage().props.auth?.operatorCountry
function money(cents) {
  const exponent = country?.currency_exponent ?? 2
  const hidden = !!country?.is_currency_exponent_hidden
  const amount = (Number(cents) / Math.pow(10, exponent)).toLocaleString(undefined, {
    minimumFractionDigits: hidden ? 0 : exponent,
    maximumFractionDigits: hidden ? 0 : exponent,
  })
  return `${country?.currency_symbol ?? '$'}${amount}`
}

const todayLabel = (() => {
  const d = new Date()
  const p = (n) => String(n).padStart(2, '0')
  return `${String(d.getFullYear()).slice(2)}${p(d.getMonth() + 1)}${p(d.getDate())} ${p(d.getHours() % 12 || 12)}:${p(d.getMinutes())} ${d.getHours() < 12 ? 'AM' : 'PM'}`
})()

// Channel codes in App\Support\ChannelCode's order: number, then the one-letter suffix (101 < 101A < 102).
function parseCode(raw) {
  const m = /^\s*(\d+)\s*([A-Za-z])?\s*$/.exec(String(raw ?? ''))
  return m ? { n: Number(m[1]), s: m[2] ? m[2].toUpperCase() : '' } : null
}
function compareCode(a, b) {
  const pa = parseCode(a), pb = parseCode(b)
  if (pa && pb) return pa.n - pb.n || pa.s.localeCompare(pb.s)
  if (pa || pb) return pa ? -1 : 1
  return String(a).localeCompare(String(b))
}

// One tile per mapped channel, priced as /thumbnails and /menu price it: the product's row of the chosen RP, else none.
const tiles = computed(() => (props.items || [])
  .filter(i => i && i.channel_code !== null && i.channel_code !== undefined && String(i.channel_code) !== '')
  .map(i => {
    const product = i.product || null
    const productId = product?.id ?? i.product_id ?? null
    const own = props.machine ? (props.machine.channel_prices || {})[String(i.channel_code)] : null
    const price = props.machine ? own?.cents : (productId ? props.preview?.prices?.[productId]?.[priceType.value] : undefined)
    return {
      key: (i.id ?? '') + ':' + i.channel_code,
      code: String(i.channel_code),
      sequence: i.sequence === null || i.sequence === undefined || i.sequence === '' ? null : Number(i.sequence),
      productId,
      name: product?.name || product?.code || t('No product'),
      photo: product?.thumbnail?.full_url || null,
      price: price === undefined || price === null ? null : Number(price),
      // A Server Price board with no RP price sells at its own channel price (machine card only).
      fallback: !!props.machine && props.machine.price_source === 'server' && own?.from === 'board',
      inactive: product ? product.is_active === false : false,
    }
  }))

// Vending: sequence first (none = after), then channel — or channel only ("Sort by Product No"); 9 a page, row by row.
const vendingPages = computed(() => {
  const list = [...tiles.value].sort((a, b) => {
    if (vendingOrder.value === 'sequence') {
      if (a.sequence !== null && b.sequence === null) return -1
      if (a.sequence === null && b.sequence !== null) return 1
      if (a.sequence !== null && a.sequence !== b.sequence) return a.sequence - b.sequence
    }
    return compareCode(a.code, b.code)
  })
  const pages = []
  for (let i = 0; i < list.length; i += 9) {
    const page = list.slice(i, i + 9)
    while (page.length < 9) page.push(null)
    pages.push(page)
  }
  return pages
})

// Smart Freezer: the saved basket shape, widened to show every bound code (the editor's own rule).
const tileByCode = computed(() => Object.fromEntries(tiles.value.map(tl => [tl.code, tl])))
function freezerTile(code) {
  return tileByCode.value[code] || null
}
function basketOf(b) {
  const saved = (props.basketLayout || []).find(x => Number(x.basket) === b)
  let highest = 0
  for (const tl of tiles.value) {
    if (/^[1-6]\d$/.test(tl.code) && Number(tl.code[0]) === b) highest = Math.max(highest, Number(tl.code.slice(1)))
  }
  return { basket: b, divisions: Math.max(Number(saved?.divisions) || 1, highest), groups: saved?.groups || [] }
}
function freezerSlots(b) {
  return slotsOf(basketOf(b)).map(slot => ({ split: slot.split, codes: slot.divisions.map(d => `${b}${d}`) }))
}
function basketColumns(b) {
  return freezerSlots(b).map(() => 'minmax(0, 1fr)').join(' ')
}
function tileClass(tile) {
  if (!tile) return 'sf-tile-empty'
  return tile.price === null ? 'sf-tile-off' : ''
}

// What a person should look at: no price on this RP, no photo, an inactive product, an empty freezer division.
const problems = computed(() => {
  const out = []
  const byProduct = (list) => {
    const map = new Map()
    for (const tl of list) {
      const k = tl.productId ?? tl.code
      if (!map.has(k)) map.set(k, { tile: tl, codes: [] })
      map.get(k).codes.push(tl.code)
    }
    return [...map.values()]
  }
  for (const g of byProduct(tiles.value.filter(tl => tl.price === null))) {
    let text
    if (props.isSmart) {
      text = t(':name has no :rp price: the freezer shows it as “Unavailable” and it cannot be bought.', { name: g.tile.name, rp: typeLabel.value })
    } else if (props.machine) {
      text = t(':name has no price on this machine\'s board.', { name: g.tile.name })
    } else {
      text = t(':name has no :rp price: a machine on Server Price sells it at its VMC price.', { name: g.tile.name, rp: typeLabel.value })
    }
    out.push({ key: 'price' + g.tile.key, codes: g.codes, productId: g.tile.productId, text })
  }
  for (const g of byProduct(tiles.value.filter(tl => tl.fallback))) {
    out.push({
      key: 'fallback' + g.tile.key, codes: g.codes, productId: g.tile.productId,
      text: t(':name has no :rp price: a machine on Server Price sells it at its VMC price.', { name: g.tile.name, rp: typeLabel.value }),
    })
  }
  for (const g of byProduct(tiles.value.filter(tl => tl.productId && !tl.photo))) {
    out.push({ key: 'photo' + g.tile.key, codes: g.codes, productId: g.tile.productId, text: t(':name has no photo.', { name: g.tile.name }) })
  }
  for (const g of byProduct(tiles.value.filter(tl => tl.inactive))) {
    out.push({ key: 'inactive' + g.tile.key, codes: g.codes, productId: g.tile.productId, text: t(':name is not active.', { name: g.tile.name }) })
  }
  if (props.isSmart) {
    const empty = []
    for (const b of [1, 2, 3, 4, 5, 6]) {
      for (const slot of freezerSlots(b)) for (const code of slot.codes) if (!freezerTile(code)) empty.push(code)
    }
    if (empty.length) out.push({ key: 'empty', codes: empty, productId: null, text: t('Empty divisions: nothing is mapped there.') })
  }
  return out
})
</script>

<style scoped>
/* Big board touch menu: portrait 9:16, 3 × 3 tiles (fragment_carousel_withrecyclerview). */
.vm-screen { width: 300px; height: 534px; display: flex; flex-direction: column; background: #f3f4f6; border: 6px solid #111827; border-radius: 14px; overflow: hidden; }
.vm-status { flex: none; display: flex; justify-content: space-between; background: #000; padding: 2px 6px; font-size: 8px; }
.vm-grid { flex: 1; min-height: 0; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); grid-template-rows: repeat(3, minmax(0, 1fr)); gap: 4px; padding: 5px; }
.vm-cell { min-height: 0; }
.vm-tile { position: relative; height: 100%; overflow: hidden; display: flex; flex-direction: column; background: #fff; border-radius: 7px; padding: 2px 2px 3px; box-shadow: 0 1px 2px rgba(0, 0, 0, .12); }
.vm-chip { position: absolute; top: 3px; left: 3px; z-index: 1; background: rgba(31, 41, 55, .8); color: #fff; font-size: 7px; font-weight: 700; line-height: 1; padding: 1px 3px; border-radius: 3px; }
.vm-photo { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; border-radius: 5px; overflow: hidden; }
.vm-name { flex: none; margin-top: 1px; padding: 0 1px; font-size: 7px; line-height: 1.2; color: #111827; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.vm-noprice { min-width: 0; font-size: 7px; font-weight: 600; line-height: 1.15; color: #b45309; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.vm-price { font-size: 10px; font-weight: 800; color: #dc2626; line-height: 1.2; }
.vm-plus { flex: none; width: 13px; height: 13px; border-radius: 9999px; background: #16a34a; color: #fff; font-size: 10px; line-height: 13px; text-align: center; font-weight: 700; }
.vm-tools { flex: none; display: flex; align-items: center; justify-content: space-between; padding: 2px 8px 6px; }
.vm-pill { background: #fff; border-radius: 9999px; padding: 2px 8px; font-size: 9px; font-weight: 600; color: #374151; box-shadow: 0 1px 2px rgba(0, 0, 0, .12); }
.vm-sort { background: #f59e0b; color: #fff; font-size: 7px; font-weight: 700; padding: 3px 5px; border-radius: 3px; }
.vm-footer { flex: none; display: flex; align-items: center; gap: 4px; background: #fff; padding: 6px; }
.vm-home { background: #ea580c; color: #fff; border-radius: 6px; width: 30px; height: 26px; text-align: center; line-height: 26px; font-size: 14px; }
.vm-voucher { background: #fef3c7; color: #b45309; border-radius: 6px; padding: 0 6px; font-size: 9px; font-weight: 600; line-height: 26px; }
.vm-buy { background: #15803d; color: #fff; border-radius: 6px; padding: 0 12px; font-size: 13px; font-weight: 800; line-height: 26px; }

/* Smart Freezer shop page: landscape 16:9, baskets 1-2-3 left and 4-5-6 right (BrowseScreen). */
.sf-screen { width: 1152px; height: 648px; display: flex; flex-direction: column; background: #f4f7f5; border: 6px solid #111827; border-radius: 14px; overflow: hidden; }
.sf-status { flex: none; display: flex; align-items: center; justify-content: space-between; padding: 3px 10px; }
.sf-id { background: #fff; border-radius: 9999px; padding: 2px 10px; font-size: 11px; color: #334155; box-shadow: 0 0 0 1px #e2e8f0; }
.sf-badge { border-radius: 9999px; padding: 2px 8px; font-size: 10px; font-weight: 700; box-shadow: 0 0 0 1px #e2e8f0; }
.sf-head { flex: none; display: flex; align-items: center; justify-content: space-between; background: #fff; padding: 3px 14px; }
.sf-cart { background: #e2e8f0; color: #475569; border-radius: 9999px; padding: 4px 12px; font-size: 12px; font-weight: 700; }
.sf-body { flex: 1; min-height: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 6px; margin: 4px 6px 6px; padding: 4px; border: 1px solid #cbd5e1; border-radius: 12px; background: #eef4f1; }
.sf-column { display: grid; grid-template-rows: repeat(3, minmax(0, 1fr)); gap: 4px; min-height: 0; }
.sf-basket { display: grid; gap: 3px; min-height: 0; padding: 3px; border: 2px solid #115e59; border-radius: 10px; background: #f8fafc; }
.sf-slot { min-width: 0; min-height: 0; }
.sf-tile { position: relative; height: 100%; min-width: 0; min-height: 0; overflow: hidden; display: flex; flex-direction: column; align-items: stretch; background: #fff; border-radius: 7px; padding: 2px; box-shadow: 0 0 0 1px #e2e8f0; }
.sf-pair { display: flex; gap: 3px; height: 100%; }
.sf-pair-ud { flex-direction: column; }
.sf-half { flex: 1 1 0; min-width: 0; min-height: 0; }
.sf-half-ud { flex-direction: row; align-items: center; gap: 2px; }
.sf-half-ud .sf-half-text { flex: 1; min-width: 0; padding: 8px 0 0 2px; }
.sf-half-ud .sf-half-text .sf-name, .sf-half-ud .sf-half-text .sf-price, .sf-half-ud .sf-half-text .sf-unavailable { text-align: left; }
.sf-half-ud .sf-photo { flex: none; width: 60%; height: 100%; }
.sf-half-lr .sf-photo { order: -1; }
.sf-chip { position: absolute; top: 2px; left: 2px; z-index: 1; background: rgba(51, 65, 85, .8); color: #fff; font-size: 7px; font-weight: 700; line-height: 1; padding: 1px 3px; border-radius: 9999px; }
.sf-photo { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: center; border-radius: 6px; overflow: hidden; }
.sf-name { flex: none; margin-top: 1px; text-align: center; font-size: 7px; line-height: 1.2; color: #1e293b; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sf-price { flex: none; text-align: center; font-size: 10px; font-weight: 800; color: #14532d; line-height: 1.15; }
.sf-unavailable { flex: none; text-align: center; font-size: 7px; color: #64748b; line-height: 1.3; }
.sf-tile-off { opacity: .55; box-shadow: 0 0 0 2px #f59e0b; }
.sf-tile-empty { background: transparent; box-shadow: none; border: 1.5px dashed #94a3b8; }
.sf-empty { margin: auto; font-size: 9px; color: #64748b; }
</style>
