<template>
  <!--
    Smart-freezer planogram editor.

    Renders the mapping as a basket grid (instead of the classic channel-row
    table used for vending machines). Each basket has a configurable number of
    divisions (1-6); channel codes are all-numeric `${basket}${division}`
    ("11", "12", "23", "41") — division is 1-indexed within the basket, matching
    the physical slot addressing on the freezer VMC.

    Binding lives on the SAME backend endpoints the vending UI uses:
      POST  /product-mappings/{id}/items/create
      DELETE /product-mappings/items/{id}
    so storage stays identical (product_mapping_items rows with alphanumeric
    channel_code) and any future ProductMappingItem consumer (sync to
    vend_channels by channel_label, AI reconciliation, ops jobs) reads one shape.

    The basket's partition makes three physical slots. One slot may hold two SKUs, up-down or left-right (Brian + Daniel,
    2026-12-03): it is drawn as one frame around its two divisions, with the arrangement on the frame. Adding, removing,
    moving and sharing divisions all go to one endpoint and are saved at once (codes run on, so later ones renumber):
      POST /product-mappings/{id}/baskets/arrange  (App\Services\Freezer\BasketArranger)
    `layout-changed` bubbles the latest shape to the parent's Save, `items-changed` makes it reload the items.
  -->
  <div class="space-y-4">
    <!-- Summary header -->
    <div class="flex flex-col gap-3 rounded-xl bg-white px-4 py-3 ring-1 ring-slate-200 sm:flex-row sm:items-center sm:justify-between">
      <div class="flex min-w-0 items-center gap-3">
        <span class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 ring-1 ring-inset ring-indigo-200">
          {{ $t('Smart Freezer Planogram') }}
        </span>
        <span class="text-sm text-slate-600">
          <span class="font-semibold text-slate-900">{{ boundCount }}</span>
          {{ $t('/ :total bound', { total: totalSlots }) }}
        </span>
        <div class="hidden h-1.5 w-28 overflow-hidden rounded-full bg-slate-100 sm:block">
          <div class="h-full rounded-full bg-indigo-500 transition-all" :style="{ width: boundPercent + '%' }"></div>
        </div>
        <!-- Total qty (Brian, 2026-12-08): pieces the whole freezer holds = each division's Real Capacity, else its Default. -->
        <span
          class="whitespace-nowrap rounded-lg bg-slate-50 px-2.5 py-1 text-sm text-slate-600 ring-1 ring-inset ring-slate-200"
          :title="$t('Pieces the freezer holds when full: each division\'s Real Capacity, else its Default Capacity.')"
        >
          {{ $t('Total qty') }}
          <span class="font-semibold tabular-nums text-slate-900">{{ capacityTotal.pcs }}</span>
          <span v-if="capacityTotal.uncounted" class="text-xs text-amber-700">
            · {{ $t(':count not counted', { count: capacityTotal.uncounted }) }}
          </span>
        </span>
      </div>
      <div class="text-xs text-slate-500">
        {{ $t('Code = basket + division, e.g.') }}
        <code class="rounded bg-slate-100 px-1 font-mono text-slate-700">11</code>
        <code class="rounded bg-slate-100 px-1 font-mono text-slate-700">23</code>
        <code class="rounded bg-slate-100 px-1 font-mono text-slate-700">41</code>
        · {{ $t('drag a product to reorder within its basket') }}
        <div class="mt-1 flex flex-wrap items-center gap-1.5 sm:justify-end">
          <SlotArrangementBadge split="up_down" /><SlotArrangementBadge split="left_right" />
          <span>{{ $t('= two SKUs in one division') }}</span>
        </div>
      </div>
    </div>

    <!-- Too wide (Brian, 2026-12-08): Product → Edit says No for this basket's number of divisions. A warning, never a block. -->
    <div
      v-if="tooWideItems.length"
      class="flex items-start gap-2 rounded-xl bg-red-50 px-4 py-2.5 text-sm text-red-800 ring-1 ring-red-200"
    >
      <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 flex-none" />
      <span>
        <span class="font-semibold">{{ $t('No') }}:</span>
        {{ $t(':list do not fit a division of their basket (Product → Edit says No). Move them to a basket with fewer divisions.', { list: tooWideItems.map(i => (i.product.code ? i.product.code + ' ' : '') + i.product.name + ' (' + i.channel_code + ')').join(', ') }) }}
      </span>
    </div>

    <!-- Look-alike packs placed close (LookalikeGroups, Brian 2026-11-29): the freezer AI names a product by where the
         hand went, so two look-alikes in one basket read as either. A warning, never a block. -->
    <div
      v-for="(c, ci) in conflicts"
      :key="'lookalike-' + ci"
      class="flex items-start gap-2 rounded-xl px-4 py-2.5 text-sm ring-1"
      :class="c.level === 'same_basket' ? 'bg-red-50 text-red-800 ring-red-200' : 'bg-amber-50 text-amber-900 ring-amber-200'"
    >
      <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 flex-none" />
      <span>
        <span class="font-semibold">{{ c.level === 'same_basket' ? $t('Same basket') : $t('Next basket') }}:</span>
        {{ $t(':a (:codeA) and :b (:codeB) are in look-alike group ":group".', { a: productLabel(c.a.product_id), codeA: c.a.code, b: productLabel(c.b.product_id), codeB: c.b.code, group: c.groupName }) }}
        {{ c.level === 'same_basket'
          ? $t('The AI cannot tell them apart in one basket. Move one to a basket that is not next to this one.')
          : $t('A reach across the edge can be read as the other one. A basket further away is safer.') }}
      </span>
    </div>

    <!--
      Baskets — laid out to mirror the freezer's physical face on desktop:
      LEFT column = baskets 1 / 2 / 3 (top → bottom), RIGHT column = 4 / 5 / 6.
      Implemented as a 2-column grid with `grid-rows-3` + `grid-flow-col` so the
      browser does column-major fill — that lets us keep the source array in
      natural 1..6 order (no reshuffling of localLayout) and still get the
      pairing the user sees on the unit: 1↔4, 2↔5, 3↔6 sharing each row.

      Mobile stays single-column stacked (`grid-cols-1`, default row-flow):
      thumb-scrolling a stack reads more naturally on a narrow viewport than
      a side-by-side pair that would force horizontal scroll or cramp inputs.
    -->
    <!-- The freezer schematic: one outer cabinet holding six baskets in two
         columns (1-3 left, 4-6 right), each basket a card with its divisions
         as tiles in a row — mirrors the APK's on-door FreezerGrid. -->
    <div class="rounded-2xl bg-slate-100 p-2.5 ring-1 ring-slate-200 md:p-3">
    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 md:[grid-template-rows:repeat(3,auto)] md:grid-flow-col md:gap-3">
      <!--
        NOTE: no `overflow-hidden` on this card, deliberately. The product picker
        in an empty cell is a @vueform/multiselect whose dropdown is an
        absolutely-positioned child of the cell — any clipping ancestor cuts the
        option list off at the basket's border, which is what "the dropdown is
        blocked" looked like. Edit.vue's wrappers are already explicitly
        `overflow-visible` for the same reason (Edit.vue:41-44); this card was the
        one remaining clipper. Nothing here needs clipping: the rounded corners
        are on the article itself and no child paints a background into them.
      -->
      <article
        v-for="basket in localLayout"
        :key="basket.basket"
        class="flex h-full flex-col rounded-xl bg-white shadow-sm ring-1 ring-slate-200"
      >
      <header class="flex items-center justify-between gap-3 px-3 pb-2 pt-2.5">
        <div class="flex items-center gap-2">
          <span class="inline-flex h-6 min-w-6 items-center justify-center rounded-md bg-slate-800 px-1.5 text-xs font-semibold text-white">
            {{ basket.basket }}
          </span>
          <span class="text-sm font-semibold text-slate-800">{{ $t('Basket :no', { no: basket.basket }) }}</span>
          <span class="text-xs text-slate-400">
            {{ $t(':bound/:total bound', { bound: boundIn(basket), total: cellsFor(basket).length }) }}
            <template v-if="boundIn(basket)"> · {{ $t(':count pcs', { count: capacityIn(basket) }) }}</template>
          </span>
        </div>
        <div class="flex items-center gap-2" :title="$t('Divisions in this basket')">
          <span class="hidden text-xs text-slate-400 lg:inline">{{ $t('Divisions') }}</span>
          <div class="inline-flex items-center rounded-md ring-1 ring-inset ring-slate-200">
            <button
              type="button"
              class="grid h-7 w-7 place-items-center rounded-l-md text-slate-500 hover:bg-slate-50 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-30"
              @click.prevent="decDivisions(basket)"
              :disabled="arranging || slotsFor(basket).length <= MIN_DIVISIONS"
              :title="$t('Fewer divisions in basket :no', { no: basket.basket })"
            >
              <MinusIcon class="h-3.5 w-3.5" />
            </button>
            <span class="w-6 text-center text-sm font-semibold tabular-nums text-slate-800">
              {{ slotsFor(basket).length }}
            </span>
            <button
              type="button"
              class="grid h-7 w-7 place-items-center rounded-r-md text-slate-500 hover:bg-slate-50 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-30"
              @click.prevent="incDivisions(basket)"
              :disabled="arranging || !slotRoom(basket).addSlot"
              :title="slotRoom(basket).addSlot ? $t('More divisions in basket :no', { no: basket.basket }) : slotRuleText()"
            >
              <PlusIcon class="h-3.5 w-3.5" />
            </button>
          </div>
        </div>
      </header>

      <div v-if="slotRoom(basket).broken" class="mx-2.5 mb-2 rounded-lg bg-red-50 px-2 py-1 text-[11px] font-medium text-red-800 ring-1 ring-inset ring-red-200">
        {{ slotRuleText() }}
      </div>
      <div class="flex-1 px-2.5 pb-2.5">
        <!-- One column per physical slot, always on one row, as in the basket. -->
        <div class="grid h-full gap-2" :class="arranging === basket.basket ? 'pointer-events-none opacity-60' : ''" :style="{ gridTemplateColumns: slotColumns(slotsFor(basket)) }">
        <div
          v-for="(slot, slotIndex) in slotsFor(basket)"
          :key="slot.cells[0].code"
          class="flex min-w-0 flex-col gap-1.5"
          :class="slot.split ? 'rounded-2xl border-2 border-fuchsia-300 bg-fuchsia-50/60 p-1.5' : ''"
        >
          <SlotArrangementBar v-if="slot.split" :split="slot.split" :disabled="!!arranging" :can-split="slotRoom(basket).split"
            @change="split => setSplit(basket, slotIndex, split)" @ungroup="ungroup(basket, slotIndex)" />
          <div class="min-h-0 flex-1 gap-1.5" :class="slot.split === 'left_right' ? 'grid grid-cols-2' : 'flex flex-col'">
          <div
            v-for="cell in slot.cells"
            :key="cell.code"
            class="relative flex min-w-0 flex-1 flex-col gap-2 rounded-xl p-2 transition"
            :class="[cellWrapperClasses(cell), cell.item ? 'cursor-grab active:cursor-grabbing' : '', isDragOver(basket, cell.index) ? 'ring-2 ring-indigo-400' : '']"
            :draggable="!!cell.item"
            @dragstart="onCellDragStart(basket, cell.index, cell, $event)"
            @dragend="onCellDragEnd"
            @dragover="onCellDragOver(basket, cell.index, $event)"
            @drop.prevent="onCellDrop(basket, cell.index)"
          >
            <!-- Bound state -->
            <template v-if="cell.item">
              <!--
                type="button" + @click.prevent is load-bearing here: this cell
                renders inside Edit.vue's outer <form>, and a button without an
                explicit type submits it (posting /update with the stale
                productMappingItems ref, no preserveScroll → "nothing happens,
                scrolls to top"). Mirrors the vending Bind button.
              -->
              <button
                type="button"
                class="absolute right-1 top-1 grid h-6 w-6 place-items-center rounded-md text-slate-300 hover:bg-red-50 hover:text-red-600"
                @click.prevent="onUnbind(cell)"
                @mousedown.stop
                :title="$t('Unbind :code', { code: cell.code })"
              >
                <XMarkIcon class="h-4 w-4" />
              </button>

              <div :class="isNarrow(basket, slot) ? 'flex flex-col gap-1.5' : 'flex items-start gap-2.5'">
                <!-- Thumbnail with the slot code pinned to its corner. -->
                <div class="relative flex-none">
                  <div class="h-14 w-14 overflow-hidden rounded-xl bg-slate-100 ring-1 ring-black/5">
                    <img
                      v-if="cell.item.product && cell.item.product.thumbnail"
                      :src="cell.item.product.thumbnail.full_url"
                      class="pointer-events-none h-full w-full object-cover"
                      draggable="false"
                      alt=""
                    />
                    <div v-else class="grid h-full w-full place-items-center">
                      <PhotoIcon class="h-5 w-5 text-slate-300" />
                    </div>
                  </div>
                  <span class="absolute -left-1.5 -top-1.5 rounded-md bg-indigo-600 px-1.5 py-px font-mono text-[10px] font-semibold leading-4 text-white shadow-sm ring-2 ring-white">
                    {{ cell.code }}
                  </span>
                </div>
                <div class="min-w-0 flex-1 pr-4 pt-0.5">
                  <div
                    v-if="cell.item.product && cell.item.product.code"
                    class="truncate text-[11px] font-medium leading-4 text-slate-400"
                  >
                    {{ cell.item.product.code }}
                  </div>
                  <div
                    class="line-clamp-2 text-[13px] font-medium leading-[1.125rem] text-slate-800"
                    :title="cell.item.product && cell.item.product.name"
                  >
                    {{ cell.item.product && cell.item.product.name }}
                  </div>
                  <!-- No selling price for the Site's RP = the freezer drops the /menu row: "Unavailable", cannot be bought. -->
                  <a
                    v-if="cell.item.product && missingPriceFor(cell.item.product.id)"
                    :href="'/products/' + cell.item.product.id + '/edit'"
                    target="_blank"
                    class="mt-0.5 inline-flex rounded border border-red-300 bg-red-50 px-1 py-px text-[10px] font-semibold leading-4 text-red-700 hover:underline"
                    :title="$t('The freezer shows this product as “Unavailable” until it has a selling price. Click to set it on Product → Edit.')"
                    @click.stop
                    @mousedown.stop
                  >
                    {{ missingPriceFor(cell.item.product.id).missing.length
                      ? $t('No :types price', { types: missingPriceFor(cell.item.product.id).missing.join(', ') })
                      : $t('No price') }}
                  </a>
                  <!-- Not trained for the freezer AI (FreezerAiTrainingStatus): no photos sent, waiting for approval, or a
                       barcode their library lacks. The AI cannot name it, so it cannot check what was taken. -->
                  <a
                    v-if="cell.item.product && trainingInfo(cell.item.product.id)"
                    :href="aiTrainingUrl(cell.item.product.id)"
                    target="_blank"
                    class="mt-0.5 inline-flex rounded border px-1 py-px text-[10px] font-semibold leading-4 hover:underline"
                    :class="aiTrainingChipClass(trainingState(cell.item.product.id))"
                    :title="$t(trainingInfo(cell.item.product.id).hint)"
                    @click.stop
                    @mousedown.stop
                  >
                    {{ $t(trainingInfo(cell.item.product.id).label) }}
                  </a>
                  <span
                    v-for="w in cellWarnings(cell.code)"
                    :key="w.code"
                    class="mt-0.5 inline-flex rounded border px-1 py-px text-[10px] font-semibold leading-4"
                    :class="w.level === 'same_basket' ? 'border-red-300 bg-red-50 text-red-700' : 'border-amber-300 bg-amber-50 text-amber-800'"
                    :title="$t('Look-alike group: :group', { group: w.groupName })"
                  >
                    {{ $t('Looks like :code', { code: w.code }) }}
                  </span>
                  <!-- Product → Edit says No for this basket width (Brian, 2026-12-08): the pack is too wide. -->
                  <a
                    v-if="isTooWide(cell.item)"
                    :href="'/products/' + cell.item.product.id + '/edit'"
                    target="_blank"
                    class="mt-0.5 inline-flex rounded border border-red-300 bg-red-50 px-1 py-px text-[10px] font-semibold leading-4 text-red-700 hover:underline"
                    :title="$t('Product → Edit says this product does not fit a basket of :count divisions.', { count: slotCountFor(localLayout, cell.item.channel_code) })"
                    @click.stop
                    @mousedown.stop
                  >
                    {{ $t('No') }}
                  </a>
                </div>
              </div>

              <!-- Capacity per SKU (Brian, 2026-09-23): Default Capacity = the product's
                   freezer_slot_qty (Product → Edit → Smart Freezer); Real Capacity = this
                   mapping's override (capacity_override, formerly labelled "Reality"),
                   saved on its own as soon as it is typed. Pieces a slot holds — never
                   on-hand stock, which is per machine (Setting/Edit → Stock Qty). -->
              <div class="mt-auto divide-y divide-slate-200 overflow-hidden rounded-lg text-[11px] ring-1 ring-inset ring-slate-200">
                <div class="flex h-6 items-center justify-between gap-1 bg-slate-50 px-2" :title="$t('From Product → Edit → Smart Freezer, the figure for a basket of :count divisions (read-only here)', { count: Math.min(5, Math.max(3, slotCountFor(localLayout, cell.item.channel_code))) })">
                  <span class="truncate text-slate-500">{{ $t('Default Capacity') }}</span>
                  <span class="font-semibold tabular-nums text-slate-600">
                    <span v-if="isTooWide(cell.item)" class="text-red-600">{{ $t('No') }}</span><template v-else>{{ listedCapacityOf(cell.item) || '–' }}</template><span v-if="capacityShare(cell.item) > 1 && defaultCapacityOf(cell.item) > 0" :title="capacityShareTitle(cell.item)"> · {{ capacityShare(cell.item) === 4 ? '¼' : '½' }}</span>
                  </span>
                </div>
                <!-- Real Capacity: proper − / + buttons instead of the browser's tiny
                     number spinner (hidden), and the box still takes a typed value. -->
                <div
                  class="flex h-9 items-center justify-between gap-1 pl-2 pr-1"
                  :class="isCapacityOverridden(cell.item) ? 'bg-amber-50' : 'bg-white'"
                  :title="$t('Real Capacity: pieces this division really holds, for this mapping only. Blank uses the Default Capacity.')"
                >
                  <span class="truncate" :class="isCapacityOverridden(cell.item) ? 'font-medium text-amber-700' : 'text-slate-500'">{{ $t('Real Capacity') }}</span>
                  <div class="flex flex-none items-center overflow-hidden rounded-md bg-white ring-1 ring-inset ring-slate-200 focus-within:ring-2 focus-within:ring-indigo-400">
                    <button
                      type="button"
                      class="grid h-7 w-7 place-items-center text-slate-500 hover:bg-slate-100 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-30"
                      :disabled="!canStepCapacity(cell.item, -1)"
                      @click.prevent="stepCapacity(cell.item, -1)"
                      @mousedown.stop
                      :title="$t('One less for :code', { code: cell.code })"
                    >
                      <MinusIcon class="h-3.5 w-3.5" />
                    </button>
                    <input
                      type="number" min="0" max="999" step="1"
                      :value="realityShown(cell.item)"
                      @input="onCapacityInput(cell.item, $event.target.value)"
                      @blur="onCapacityBlur(cell.item)"
                      @mousedown.stop
                      @dragstart.stop.prevent
                      draggable="false"
                      placeholder="–"
                      :aria-label="$t('Real Capacity for :code', { code: cell.code })"
                      class="h-7 w-8 min-w-0 border-0 bg-transparent p-0 text-center text-sm font-semibold tabular-nums text-slate-800 placeholder:text-slate-300 focus:ring-0 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                    />
                    <button
                      type="button"
                      class="grid h-7 w-7 place-items-center text-slate-500 hover:bg-slate-100 hover:text-slate-800 disabled:cursor-not-allowed disabled:opacity-30"
                      :disabled="!canStepCapacity(cell.item, 1)"
                      @click.prevent="stepCapacity(cell.item, 1)"
                      @mousedown.stop
                      :title="$t('One more for :code', { code: cell.code })"
                    >
                      <PlusIcon class="h-3.5 w-3.5" />
                    </button>
                  </div>
                </div>
              </div>
            </template>

            <!-- Empty / picker state -->
            <div v-else class="flex flex-1 flex-col gap-2">
              <div class="flex items-center gap-1.5">
                <span class="rounded-md bg-slate-200 px-1.5 py-px font-mono text-[10px] font-semibold leading-4 text-slate-600">
                  {{ cell.code }}
                </span>
                <span class="text-[11px] text-slate-400">{{ $t('Empty') }}</span>
                <button v-if="basket.divisions > MIN_DIVISIONS" type="button" :disabled="!!arranging"
                  class="ml-auto grid h-6 w-6 place-items-center rounded-md text-slate-300 hover:bg-red-50 hover:text-red-600"
                  :title="$t('Remove division :code', { code: cell.code })" :aria-label="$t('Remove division :code', { code: cell.code })"
                  @click.prevent="removeDivision(basket, cell)" @mousedown.stop>
                  <XMarkIcon class="h-4 w-4" />
                </button>
              </div>
              <MultiSelect
                v-model="selections[cell.code]"
                :options="productOptions"
                trackBy="id"
                valueProp="id"
                label="full_name"
                :placeholder="$t('Select product')"
                open-direction="bottom"
                class="freezer-product-select"
              />

              <!--
                Live preview of the picked product (before Bind). The shared
                MultiSelect doesn't expose a per-option slot, so we can't show
                thumbnails inside the dropdown without forking it; surfacing
                the thumbnail here gives the user the same visual confirmation
                without touching shared infra.
              -->
              <div
                v-if="selectedProduct(cell.code)"
                class="flex items-center gap-2 rounded-lg bg-white p-1.5 ring-1 ring-slate-200"
              >
                <div class="h-10 w-10 flex-none overflow-hidden rounded-lg bg-slate-100 ring-1 ring-black/5">
                  <img
                    v-if="selectedProduct(cell.code).thumbnail && selectedProduct(cell.code).thumbnail.full_url"
                    :src="selectedProduct(cell.code).thumbnail.full_url"
                    class="h-full w-full object-cover"
                    alt=""
                  />
                  <div v-else class="grid h-full w-full place-items-center">
                    <PhotoIcon class="h-4 w-4 text-slate-300" />
                  </div>
                </div>
                <div class="flex min-w-0 flex-col">
                  <span
                    v-if="selectedProduct(cell.code).code"
                    class="truncate text-[11px] font-medium text-slate-400"
                  >
                    {{ selectedProduct(cell.code).code }}
                  </span>
                  <span class="truncate text-xs font-medium text-slate-800" :title="selectedProduct(cell.code).name">
                    {{ selectedProduct(cell.code).name }}
                  </span>
                </div>
              </div>

              <!-- The picked product is not trained for the freezer AI yet: said before Bind, asked again at Bind. -->
              <a
                v-if="selectedProduct(cell.code) && trainingInfo(selectedProduct(cell.code).id)"
                :href="aiTrainingUrl(selectedProduct(cell.code).id)"
                target="_blank"
                class="block rounded-lg border px-2 py-1 text-[11px] font-medium leading-4 hover:underline"
                :class="aiTrainingChipClass(trainingState(selectedProduct(cell.code).id))"
                @mousedown.stop
              >
                <span class="font-semibold">{{ $t(trainingInfo(selectedProduct(cell.code).id).label) }}:</span>
                {{ $t(trainingInfo(selectedProduct(cell.code).id).hint) }}
              </a>

              <div
                v-for="w in pickWarnings(cell.code)"
                :key="'pick-' + w.code"
                class="rounded-lg px-2 py-1 text-[11px] font-medium leading-4"
                :class="w.level === 'same_basket' ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'"
              >
                {{ w.level === 'same_basket'
                  ? $t('Looks like :product in :code, same basket', { product: productLabel(w.product_id), code: w.code })
                  : $t('Looks like :product in :code, next basket', { product: productLabel(w.product_id), code: w.code }) }}
              </div>

              <!--
                See the unbind button above for why type="button" + .prevent is
                required: a default button inside Edit.vue's <form> would submit
                the entire mapping instead of firing /items/create.
              -->
              <button
                type="button"
                class="mt-auto inline-flex w-full items-center justify-center gap-1 rounded-lg bg-green-600 px-2 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-green-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400 disabled:shadow-none"
                :disabled="!selections[cell.code]"
                @click.prevent="onBind(cell)"
              >
                <PlusCircleIcon class="h-3.5 w-3.5" />
                {{ $t('Bind') }}
              </button>
            </div>
          </div>
          </div>
          <SlotShareMenu v-if="!slot.split" :code="slot.cells[0].code" :next-code="nextSingleCode(basket, slotIndex)"
            :can-add="slotRoom(basket).share" :blocked="!slotRoom(basket).share" :disabled="!!arranging"
            @add="split => addToSlot(basket, slotIndex, split)" @join="split => joinNext(basket, slotIndex, split)" />
        </div>
        </div>
      </div>
      </article>
    </div>
    </div>
  </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { useToast } from 'vue-toastification'
import { t } from '@/i18n'
import { aiTrainingChipClass, aiTrainingInfo, aiTrainingUrl } from '@/utils/freezerAiTraining'
import MultiSelect from '@/Components/MultiSelect.vue'
import SlotArrangementBadge from '@/Components/SmartFreezer/SlotArrangementBadge.vue'
import SlotArrangementBar from '@/Components/SmartFreezer/SlotArrangementBar.vue'
import SlotShareMenu from '@/Components/SmartFreezer/SlotShareMenu.vue'
import { MAX_DIVISIONS, MAX_SLOTS, MAX_SLOTS_WHEN_SHARED, PHYSICAL_SLOTS, freezerSlotQtyFor, groupsOf, layoutFromSlots, sharedBy, slotColumns, slotCountFor, slotRoom, slotsOf, tooWideFor } from '@/utils/freezerSlots'
import { ExclamationTriangleIcon, MinusIcon, PhotoIcon, PlusCircleIcon, PlusIcon, XMarkIcon } from '@heroicons/vue/20/solid'

const props = defineProps({
  productMappingId: { type: [Number, String], required: true },
  // Flat list of product options (same shape vending uses on Edit.vue).
  products: { type: Array, default: () => [] },
  // Currently-bound items (product_mapping_items rows, with product+thumbnail eager-loaded).
  productMappingItems: { type: Array, default: () => [] },
  // Persisted per-basket division shape; see migration 2026_06_14.
  basketLayout: { type: Array, default: () => [] },
  // Look-alike groups [{id, name, products: [{id, code, name}]}] (LookalikeGroups::options).
  lookalikeGroups: { type: Array, default: () => [] },
  // Mapped products with no selling price for the bound Sites' RP (MissingSellingPrices items).
  missingPrices: { type: Array, default: () => [] },
  // Product id => AI training state for every product that is NOT trained (FreezerAiTrainingStatus); absent = trained.
  aiTrainingStates: { type: Object, default: () => ({}) },
})

const missingPriceByProduct = computed(() => new Map((props.missingPrices || []).map(m => [Number(m.product_id), m])))
function missingPriceFor(productId) {
  return missingPriceByProduct.value.get(Number(productId)) || null
}

const emit = defineEmits(['layout-changed', 'items-changed'])

const MIN_DIVISIONS = 1
// A new mapping's divisions per basket; same as FreezerBasketLayout::DEFAULT_DIVISIONS (four since 2026-12-04).
const DEFAULT_DIVISIONS = 4
const BASKET_COUNT = 6

const toast = useToast()

// A product the freezer AI cannot recognise yet carries its state in the dropdown text ("… · Not trained"), since the
// shared MultiSelect has no per-option slot.
const productOptions = computed(() => (props.products || []).map(p => {
  const info = p && trainingInfo(p.id)
  return info ? { ...p, full_name: (p.full_name || p.name || '') + ' · ' + t(info.label) } : p
}))
function trainingState(productId) {
  return (props.aiTrainingStates || {})[productId] || null
}
function trainingInfo(productId) {
  return aiTrainingInfo(trainingState(productId))
}

// Local mutable copy of the layout — we never mutate the prop directly.
// Falls back to a sensible default if the mapping was created before the
// basket_layout_json column was populated (defensive against null/empty).
const localLayout = ref(deriveInitialLayout(props.basketLayout))

// channel_code -> MultiSelect-bound value for the currently empty cell.
const selections = reactive({})

const itemsByCode = computed(() => {
  const map = {}
  for (const item of props.productMappingItems) {
    if (item && item.channel_code) map[item.channel_code] = item
  }
  return map
})

const boundCount = computed(() => Object.keys(itemsByCode.value).length)

// --- Look-alike groups -------------------------------------------------------
// Same rule as App\Services\SmartFreezer\LookalikeGroups::conflicts(): two members of one group in the same basket
// (red) or in baskets sharing an edge (amber). Baskets: 1-2-3 left, 4-5-6 right, so 1↔4, 2↔5, 3↔6 share a row.
const BASKET_NEIGHBOURS = { 1: [2, 4], 2: [1, 3, 5], 3: [2, 6], 4: [1, 5], 5: [2, 4, 6], 6: [3, 5] }

const groupOfProduct = computed(() => {
  const map = {}
  for (const g of props.lookalikeGroups || []) {
    for (const p of g.products || []) map[p.id] = g
  }
  return map
})

function productLabel(productId) {
  const g = groupOfProduct.value[productId]
  const p = g && g.products.find(x => x.id === productId)
  return p ? `${p.code} ${p.name}` : String(productId)
}

function lookalikeLevel(codeA, codeB) {
  const a = Number(String(codeA)[0])
  const b = Number(String(codeB)[0])
  if (a === b) return 'same_basket'
  return (BASKET_NEIGHBOURS[a] || []).includes(b) ? 'next_basket' : null
}

function itemProductId(item) {
  return item ? (item.product?.id ?? item.product_id ?? null) : null
}

// Look-alikes near a product placed at `code` ([{code, product_id, level, groupName}], red first).
function warningsFor(code, productId) {
  const g = productId ? groupOfProduct.value[productId] : null
  if (!g || !/^[1-6]\d$/.test(String(code))) return []
  const out = []
  for (const item of props.productMappingItems || []) {
    const other = itemProductId(item)
    if (!other || other === productId || item.channel_code === code) continue
    if (groupOfProduct.value[other]?.id !== g.id || !/^[1-6]\d$/.test(String(item.channel_code))) continue
    const level = lookalikeLevel(code, item.channel_code)
    if (level) out.push({ code: item.channel_code, product_id: other, level, groupName: g.name })
  }
  return out.sort((x, y) => (x.level === 'same_basket' ? 0 : 1) - (y.level === 'same_basket' ? 0 : 1) || String(x.code).localeCompare(String(y.code)))
}

function cellWarnings(code) {
  return warningsFor(code, itemProductId(itemsByCode.value[code]))
}

function pickWarnings(code) {
  const p = selectedProduct(code)
  return p ? warningsFor(code, p.id) : []
}

// Each pair once, for the banner.
const conflicts = computed(() => {
  const out = []
  const items = (props.productMappingItems || []).filter(i => /^[1-6]\d$/.test(String(i.channel_code)))
  for (let i = 0; i < items.length; i++) {
    for (let j = i + 1; j < items.length; j++) {
      const a = itemProductId(items[i])
      const b = itemProductId(items[j])
      const g = groupOfProduct.value[a]
      if (!a || !b || a === b || !g || groupOfProduct.value[b]?.id !== g.id) continue
      const level = lookalikeLevel(items[i].channel_code, items[j].channel_code)
      if (!level) continue
      const [x, y] = String(items[i].channel_code) <= String(items[j].channel_code) ? [items[i], items[j]] : [items[j], items[i]]
      out.push({ level, groupName: g.name, a: { code: x.channel_code, product_id: itemProductId(x) }, b: { code: y.channel_code, product_id: itemProductId(y) } })
    }
  }
  return out.sort((x, y) => (x.level === 'same_basket' ? 0 : 1) - (y.level === 'same_basket' ? 0 : 1) || String(x.a.code).localeCompare(String(y.a.code)))
})

const totalSlots = computed(() =>
  localLayout.value.reduce((sum, b) => sum + b.divisions, 0)
)

const boundPercent = computed(() =>
  totalSlots.value ? Math.min(100, Math.round((boundCount.value / totalSlots.value) * 100)) : 0
)

// Pieces one bound division holds: its Real Capacity, else the Default (0 = not counted yet).
function capacityOfItem(item) {
  if (!item) return 0
  if (isCapacityOverridden(item)) return Number(item.capacity_override) || 0
  return defaultCapacityOf(item) || 0
}
function capacityIn(basket) {
  return cellsFor(basket).reduce((sum, c) => sum + capacityOfItem(c.item), 0)
}
const capacityTotal = computed(() => {
  const items = Object.values(itemsByCode.value).filter(i => /^[1-6]\d$/.test(String(i.channel_code)))
  return {
    pcs: items.reduce((sum, i) => sum + capacityOfItem(i), 0),
    uncounted: items.filter(i => capacityOfItem(i) === 0 && !isTooWide(i)).length,
  }
})

function boundIn(basket) {
  return cellsFor(basket).filter(c => c.item).length
}

// Highest division actually occupied in a basket, read from the bound items'
// numeric "<basket><division>" codes. Lets the grid always open wide enough to
// SHOW every bound product, even if the stored basket_layout_json says fewer
// divisions (e.g. layout=2 but a product sits on "13") — otherwise slot 13 would
// be hidden until the user manually bumps the stepper.
function maxDivisionInBasket(basketNum) {
  let max = 0
  for (const item of props.productMappingItems || []) {
    const code = String(item?.channel_code ?? '')
    if (/^\d{2}$/.test(code) && Number(code[0]) === basketNum) {
      max = Math.max(max, Number(code[1]))
    }
  }
  return max
}

function deriveInitialLayout(layout) {
  const base = (Array.isArray(layout) && layout.length)
    ? layout.map(b => ({ basket: Number(b.basket), divisions: Number(b.divisions ?? MIN_DIVISIONS), groups: groupsOf(b) }))
    // Match the server-side seed (ProductMappingController::store, FreezerBasketLayout::DEFAULT_DIVISIONS): 6 baskets × 4.
    : Array.from({ length: BASKET_COUNT }, (_, i) => ({ basket: i + 1, divisions: DEFAULT_DIVISIONS, groups: [] }))

  return base.map(b => {
    // Clamp to 1..6, and never below the highest occupied division so no bound
    // product is hidden on load.
    const divisions = Math.min(
      MAX_DIVISIONS,
      Math.max(MIN_DIVISIONS, b.divisions, maxDivisionInBasket(b.basket)),
    )
    return { basket: b.basket, divisions, groups: b.groups.filter(g => g.to <= divisions) }
  })
}

// Resolve the currently-selected product for a cell into its full record so
// we can show a live thumbnail + code/name preview between the MultiSelect
// and the Bind button. The shared MultiSelect wrapper (Components/MultiSelect.vue)
// uses `:object="true"` so a selection is normally the full product object,
// but we tolerate the bare-id case too in case the wrapper is ever changed.
function selectedProduct(code) {
  const sel = selections[code]
  if (!sel) return null
  if (typeof sel === 'object') return sel
  return productOptions.value.find(p => p && p.id === sel) || null
}

// Channel code rule: all-numeric "${basket}${division}", division 1-indexed.
// e.g. basket 1 → "11","12"; basket 4 (single) → "41"; basket 6 → "61".."64".
// Matches the freezer VMC's physical slot addressing.
function channelCodeFor(basket, divisionIndex) {
  return `${basket.basket}${divisionIndex + 1}`
}

function cellsFor(basket) {
  const count = basket.divisions
  const cells = []
  for (let i = 0; i < count; i++) {
    const code = channelCodeFor(basket, i)
    cells.push({ code, index: i, item: itemsByCode.value[code] || null })
  }
  return cells
}

// The basket's physical slots with their cells: [{ split, divisions, cells }].
function slotsFor(basket) {
  const cells = cellsFor(basket)
  return slotsOf(basket).map(slot => ({ ...slot, cells: slot.divisions.map(d => cells[d - 1]) }))
}

// Too little width beside the picture: the name drops under it.
function isNarrow(basket, slot) {
  return slot.split === 'left_right' || slotsFor(basket).length >= PHYSICAL_SLOTS
}

// The code of the single slot on the right, when this one could join it.
function nextSingleCode(basket, slotIndex) {
  const next = slotsFor(basket)[slotIndex + 1]
  return next && !next.split ? next.cells[0].code : null
}

function cellWrapperClasses(cell) {
  // Division tiles: bound = white card with a hairline edge, empty = dashed
  // drop zone. h-full so a basket's divisions read as equal-width columns.
  return cell.item
    ? 'bg-white ring-1 ring-slate-200 hover:ring-indigo-300 hover:shadow-sm'
    : 'bg-slate-50/70 border border-dashed border-slate-300'
}

// --- Drag-and-drop reorder (within a single basket only) --------------------
// Channel codes are positional and never move — left = smallest ("11"), right =
// largest. Dragging moves a SKU, with its Real Capacity, to another position; the
// frames of shared slots stay where they are. Constrained
// to the same basket: dragover only allows a drop when the target basket matches
// the drag source, so a product can never jump baskets (51 swaps with 52 only).
const dragSrc = ref(null) // { basket, index }
const dragOver = ref(null) // { basket, index } — drop-target highlight

function onCellDragStart(basket, index, cell, e) {
  if (!cell.item) {
    if (e) e.preventDefault()
    dragSrc.value = null
    return
  }
  dragSrc.value = { basket: basket.basket, index }
  // Required or the browser never starts the drag (Chrome & Firefox both need
  // dataTransfer populated in dragstart). The payload itself is unused; we read
  // dragSrc for the reorder.
  if (e && e.dataTransfer) {
    e.dataTransfer.effectAllowed = 'move'
    try { e.dataTransfer.setData('text/plain', String(cell.code)) } catch (_) { /* IE guard */ }
  }
}

function onCellDragEnd() {
  dragSrc.value = null
  dragOver.value = null
}

function onCellDragOver(basket, index, e) {
  if (dragSrc.value && dragSrc.value.basket === basket.basket) {
    e.preventDefault() // permit the drop (same basket only)
    dragOver.value = { basket: basket.basket, index }
  }
}

function isDragOver(basket, index) {
  return dragOver.value && dragOver.value.basket === basket.basket && dragOver.value.index === index
}

function onCellDrop(basket, index) {
  const src = dragSrc.value
  dragSrc.value = null
  dragOver.value = null
  if (!src || src.basket !== basket.basket || src.index === index) return

  // Items in this basket, left→right; move src → target position, rest shift.
  const slots = slotsFor(basket)
  const ids = cellsFor(basket).map(c => c.item?.id ?? null)
  const [moved] = ids.splice(src.index, 1)
  ids.splice(index, 0, moved)
  arrange(basket, slots.map(s => ({ split: s.split, items: s.divisions.map(d => ids[d - 1]) })))
}

// ── Every change to a basket's shape is one request, saved at once ─────────
// `slots` = the physical slots left to right: [{ split, items: [item id | null, …] }].
const arranging = ref(null) // the basket being saved

function slotRows(basket) {
  return slotsFor(basket).map(s => ({ split: s.split, items: s.cells.map(c => c.item?.id ?? null) }))
}

function arrange(basket, slots) {
  if (arranging.value) return
  arranging.value = basket.basket
  router.post(`/product-mappings/${props.productMappingId}/baskets/arrange`, { basket: basket.basket, slots }, {
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      Object.assign(basket, layoutFromSlots(slots.map(s => ({ split: s.split, divisions: s.items }))))
      // Codes may have moved: a half-made pick belongs to the old one.
      for (const code of Object.keys(selections)) {
        if (Number(code[0]) === basket.basket) selections[code] = null
      }
      emit('layout-changed', cloneLayout())
      emit('items-changed')
      toast.success(t('Basket :no saved', { no: basket.basket }), { timeout: 2000 })
    },
    onError: (errors) => {
      toast.error((errors && errors.basket) || t('Failed to rearrange basket :no', { no: basket.basket }), { timeout: 5000 })
      emit('items-changed')
    },
    onFinish: () => { arranging.value = null },
  })
}

// The Divisions stepper counts physical slots (Brian's "divisions", 2026-12-04): up to 5 (2026-12-07), or 3 once one is shared.
function slotRuleText() {
  return t('Up to :max divisions, or up to :shared when any division holds two SKUs.', { max: MAX_SLOTS, shared: MAX_SLOTS_WHEN_SHARED })
}

function incDivisions(basket) {
  if (!slotRoom(basket).addSlot) return
  arrange(basket, [...slotRows(basket), { split: null, items: [null] }])
}

async function decDivisions(basket) {
  const slots = slotsFor(basket)
  if (slots.length <= MIN_DIVISIONS) return
  // The last slot goes, both SKUs of a shared one; each bound SKU is confirmed and unbound first.
  for (const cell of slots[slots.length - 1].cells.filter(c => c.item)) {
    const name = (cell.item.product && cell.item.product.name) || t('a product')
    const ok = window.confirm(
      t('Division :code is currently bound to ":name". Remove the binding and shrink this basket?', { code: cell.code, name })
    )
    if (!ok || !(await deleteItem(cell.item))) return
  }
  arrange(basket, slotRows(basket).slice(0, -1).map(s => ({ ...s })))
}

// Takes one division out; a slot that had two SKUs keeps the other one, and the codes after it move up.
function removeDivision(basket, cell) {
  const slots = slotsFor(basket).map(s => {
    const kept = s.cells.filter(c => c.index !== cell.index)
    return { split: kept.length === 2 ? s.split : null, items: kept.map(c => c.item?.id ?? null) }
  }).filter(s => s.items.length)
  arrange(basket, slots)
}

function addToSlot(basket, slotIndex, split) {
  arrange(basket, slotRows(basket).map((s, i) => (i === slotIndex ? { split, items: [s.items[0], null] } : s)))
}

function joinNext(basket, slotIndex, split) {
  const rows = slotRows(basket)
  rows.splice(slotIndex, 2, { split, items: [rows[slotIndex].items[0], rows[slotIndex + 1].items[0]] })
  arrange(basket, rows)
}

function setSplit(basket, slotIndex, split) {
  arrange(basket, slotRows(basket).map((s, i) => (i === slotIndex ? { ...s, split } : s)))
}

function ungroup(basket, slotIndex) {
  arrange(basket, slotRows(basket).flatMap((s, i) => (i === slotIndex ? s.items.map(id => ({ split: null, items: [id] })) : [s])))
}

function cloneLayout() {
  return localLayout.value.map(b => ({ basket: b.basket, divisions: b.divisions, groups: b.groups }))
}

function onBind(cell) {
  const sel = selections[cell.code]
  if (!sel) return
  // Tolerate either an id (when valueProp="id" is honoured) or a full option
  // object (the existing Edit.vue accesses .id on the same MultiSelect).
  const productId = (sel && typeof sel === 'object') ? sel.id : sel
  if (!productId) return

  // Look-alike next to it: ask, never refuse (ops may have no other place).
  const near = warningsFor(cell.code, productId)
  if (near.length) {
    const lines = near.map(w => (w.level === 'same_basket'
      ? t('Looks like :product in :code, same basket', { product: productLabel(w.product_id), code: w.code })
      : t('Looks like :product in :code, next basket', { product: productLabel(w.product_id), code: w.code })))
    const ok = window.confirm(
      lines.join('\n') + '\n\n' + t('The AI may not tell these packs apart. Bind :code anyway?', { code: cell.code })
    )
    if (!ok) return
  }

  // Not trained for the freezer AI yet: ask, never refuse (a new SKU may be mapped before it is trained).
  const training = trainingInfo(productId)
  if (training) {
    const ok = window.confirm(
      t(training.label) + ': ' + t(training.hint) + '\n\n'
        + t('The freezer AI cannot recognise this product yet. Bind :code anyway?', { code: cell.code })
    )
    if (!ok) return
  }

  router.post(`/product-mappings/${props.productMappingId}/items/create`, {
    channel_code: cell.code,
    product_id: productId,
    productMappingId: props.productMappingId,
  }, {
    // `replace: true` is the load-bearing bit here — without it, every Bind
    // pushes a fresh history entry and Inertia stops honouring preserveScroll/
    // preserveState properly when chained with the parent's re-derive, which
    // is what was producing the "needs refresh + scrolls to top" symptom on
    // earlier builds. Matches the vending bindProductMappingItem pattern.
    preserveScroll: true,
    preserveState: true,
    replace: true,
    onSuccess: () => {
      toast.success(t('Bound division :code', { code: cell.code }), { timeout: 2500 })
      selections[cell.code] = null
      emit('items-changed')
    },
    onError: (errors) => {
      const msg = (errors && errors.channel_code) || t('Failed to bind division :code', { code: cell.code })
      toast.error(msg, { timeout: 3500 })
    },
  })
}

function onUnbind(cell) {
  if (!cell.item) return
  deleteItem(cell.item)
}

// Real Capacity (was "Reality"): the box SHOWS the product's default (Brian, 2026-09-23) and
// only STORES a value that differs from it, so a later change on Product → Edit
// still reaches the machines. A per-cell draft keeps the field from being
// rewritten under the cursor; on blur it settles to the canonical value. One
// item update per cell, debounced so typing "24" is one request, not two — the
// server re-syncs the bound freezers' rows on its own.
const capacityTimers = {}
const realityDraft = reactive({})
// Baskets 1 and 4 hold half the listed number, rounded down (ProductMappingItem::productDefaultCapacity).
function isHalfBasket(item) {
  return [1, 4].includes(Math.floor(parseInt(item && item.channel_code, 10) / 10))
}
// The product's figure for this basket's width: 3 (or fewer), 4 or 5 slots (Daniel, 2026-12-07).
function listedCapacityOf(item) {
  return item && item.product ? freezerSlotQtyFor(item.product, slotCountFor(localLayout.value, item.channel_code)) : null
}
function isTooWide(item) {
  return !!(item && item.product) && tooWideFor(item.product, slotCountFor(localLayout.value, item.channel_code))
}
const tooWideItems = computed(() =>
  (props.productMappingItems || []).filter(i => /^[1-6]\d$/.test(String(i.channel_code)) && isTooWide(i))
    .sort((a, b) => String(a.channel_code).localeCompare(String(b.channel_code))))
function defaultCapacityOf(item) {
  const listed = listedCapacityOf(item)
  if (listed === null) return null
  return listed > 0 ? Math.max(1, Math.floor(listed / capacityShare(item))) : listed
}
// Halved in baskets 1 and 4, and halved again when the SKU shares its slot (ProductMappingItem::productDefaultCapacity).
function capacityShare(item) {
  return (isHalfBasket(item) ? 2 : 1) * (item ? sharedBy(localLayout.value, item.channel_code) : 1)
}
function capacityShareTitle(item) {
  const shared = item && sharedBy(localLayout.value, item.channel_code) > 1
  if (shared && isHalfBasket(item)) return t('Half for baskets 1 and 4, and half again for a shared division.')
  return shared ? t('A shared division holds half of this number.') : t('Baskets 1 and 4 use half of this number.')
}
function isCapacityOverridden(item) {
  return item.capacity_override !== null && item.capacity_override !== undefined && item.capacity_override !== ''
}
function realityShown(item) {
  if (item.id in realityDraft) return realityDraft[item.id]
  if (isCapacityOverridden(item)) return String(item.capacity_override)
  const d = defaultCapacityOf(item)
  return d === null ? '' : String(d)
}
// − / + on Real Capacity: steps from the number shown (the override, else the
// default; blank counts as 0) and saves through the same debounced path as typing.
function currentCapacity(item) {
  const n = parseInt(realityShown(item), 10)
  return Number.isFinite(n) ? n : 0
}
function canStepCapacity(item, delta) {
  const next = currentCapacity(item) + delta
  return next >= 0 && next <= 999 && !(delta < 0 && realityShown(item) === '')
}
function stepCapacity(item, delta) {
  if (!canStepCapacity(item, delta)) return
  onCapacityInput(item, String(currentCapacity(item) + delta))
  // No cursor in the box, so nothing to protect: let it show the canonical value.
  delete realityDraft[item.id]
}
function onCapacityBlur(item) {
  delete realityDraft[item.id]
}
function onCapacityInput(item, value) {
  realityDraft[item.id] = String(value ?? '')
  const raw = String(value ?? '').trim()
  let v = raw === '' ? null : Math.max(0, Math.min(999, parseInt(raw, 10) || 0))
  if (v !== null && v === defaultCapacityOf(item)) v = null
  item.capacity_override = v
  if (capacityTimers[item.id]) clearTimeout(capacityTimers[item.id])
  capacityTimers[item.id] = setTimeout(() => {
    delete capacityTimers[item.id]
    router.post(`/product-mappings/items/${item.id}/update`, { capacity_override: v }, {
      preserveScroll: true,
      preserveState: true,
      replace: true,
      onSuccess: () => {
        toast.success(t('Capacity for :code saved', { code: item.channel_code }), { timeout: 2000 })
        emit('items-changed')
      },
      onError: (errors) => {
        toast.error((errors && errors.capacity_override) || t('Failed to save capacity for :code', { code: item.channel_code }), { timeout: 3500 })
      },
    })
  }, 800)
}

function deleteItem(item) {
  return new Promise((resolve) => {
    router.delete(`/product-mappings/items/${item.id}`, {
      // Same rationale as onBind: replace:true keeps Inertia's history clean
      // so preserveScroll/preserveState are honoured and the parent's
      // re-derive sees the just-refreshed productMapping prop.
      preserveScroll: true,
      preserveState: true,
      replace: true,
      onSuccess: () => {
        toast.success(t('Unbound :code', { code: item.channel_code }), { timeout: 2500 })
        emit('items-changed')
        resolve(true)
      },
      onError: () => {
        toast.error(t('Failed to unbind :code', { code: item.channel_code }), { timeout: 3500 })
        resolve(false)
      },
    })
  })
}

// Re-derive the local layout when the parent's basketLayout reference changes
// (e.g. after a successful Save round-trip).
watch(() => props.basketLayout, (next) => {
  if (Array.isArray(next) && next.length) {
    localLayout.value = deriveInitialLayout(next)
  }
}, { deep: true })
</script>

<style scoped>
/* The tile is narrow: the product picker uses the size of the tile's own small text (Brian, 2026-12-08). */
.freezer-product-select :deep(.multiselect) {
  min-height: 2rem;
  font-size: 11px;
  line-height: 1rem;
}
.freezer-product-select :deep(.multiselect-placeholder),
.freezer-product-select :deep(.multiselect-single-label),
.freezer-product-select :deep(.multiselect-search) {
  font-size: 11px;
  padding-left: 0.5rem;
}
.freezer-product-select :deep(.multiselect-option) {
  font-size: 11px;
  line-height: 0.95rem;
  min-height: 0;
  padding: 0.3rem 0.5rem;
}
</style>
