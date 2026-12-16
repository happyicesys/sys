<template>
  <Head :title="$t('VM Edit')" />
  <BreezeAuthenticatedLayout>
    <template #header >
      <div class="flex flex-col space-y-1 md:flex-row md:justify-between md:items-center text-left">
        <div class="flex flex-col space-y-1 md:flex-row md:space-x-3 md:space-y-0">
          <span class="font-semibold" v-if="opsJobItem.sequence && opsJobItem.status < 3">
            ({{ opsJobItem.sequence }})
          </span>
          <span class="whitespace-nowrap">
            {{ $t('Job ID#') }}
            <span class="text-blue-800">
              {{ opsJobItem.ref_id }}
            </span>
          </span>
          <span v-if="opsJobItem.vend" class="whitespace-nowrap">
            {{ $t('Machine ID#') }}
            <span class="text-blue-800">
              <a :href="'/settings/vend/' + opsJobItem.vend.id + '/update'" target="_blank" class="text-blue-700">
                <span>
                  {{ vendCodeLabel(opsJobItem.vend) }}
                </span>
              </a>
            </span>
          </span>
          <!-- <span v-if="opsJobItem.customer" class="text-gray-700">
            ({{ opsJobItem.customer.id + 20000 }})
            {{ opsJobItem.customer.name }}
          </span> -->
          <div v-if="cityboxUnrecognisable.length" class="mt-2 rounded-md border border-red-300 bg-red-50 p-2 text-sm text-red-900">
            <span class="font-semibold">{{ $tc('Channel :codes|Channels :codes', cityboxUnrecognisable.length, { codes: cityboxUnrecognisable.map(c => c.code).join(', ') }) }}</span>
            {{ $t('hold a product this chiller does not carry in CityBox — their AI cannot recognise it, and Stock In will refuse to push. Ask ops to add it in OPS Pro first.') }}
          </div>
          <!-- Current status + the next one (Brian, 2026-12-02), replacing the single status badge. -->
          <div>
            <ItemStatusSteps :item="opsJobItem" :has-stock-take="hasStockTakeStep" />
          </div>
          <div class="flex space-x-1" v-if="opsJobItem.stock_action_type">
            <div class="flex flex-col">
              <div
                  class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-fit capitalize"
                  :class="opsJobItem.stock_action_type == 'implement_new_mapping' ? 'bg-purple-100 text-purple-700 border-purple-200' : opsJobItem.stock_action_type == 'onsite_adjustment' ? 'bg-teal-100 text-teal-700 border-teal-200' : opsJobItem.stock_action_type == 'melted_stock' ? 'bg-rose-100 text-rose-700 border-rose-200' : 'bg-orange-100 text-orange-700 border-orange-200'"
              >
                  {{ $t(opsJobItem.stock_action_type.replace(/_/g, ' ')) }}
              </div>
              <a
                  v-if="opsJobItem.stock_action_type == 'implement_new_mapping' && upcomingMapping"
                  :href="'/product-mappings/' + upcomingMapping.id + '/edit'"
                  target="_blank"
                  class="text-xs text-purple-700 underline hover:text-purple-900 mt-0.5"
              >
                  {{ upcomingMapping.name }}
              </a>
            </div>
          </div>
        </div>
      </div>
    </template>
    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div class="mt-6 flex flex-col">
       <div class="-my-2 -mx-3 sm:-mx-6 lg:-mx-8">
          <div class="shadow-sm ring-1 ring-black ring-opacity-5 overflow-scroll p-5">
            <!-- In normal flow (was absolute): an absolute button floated over whatever
                 came next — on a chiller, the CityBox banner and its Retry button. -->
            <div v-if="showsTopBar" class="px-2 pb-2 border-b mb-2 border-gray-100 text-left flex justify-end items-center">
              <div class="flex items-center space-x-2">
                <!-- Door-open sits under the before photo (Brian, 2026-12-02: photo first, then the door); here only when
                     the photo boxes are hidden (a Pending freezer item). Smart Chiller (CityBox): design §6b.2. -->
                <CityboxOpenDoorButton
                  v-if="opsJobItem.is_citybox_chiller && !doorInPhotoBox"
                  :item-id="opsJobItem.id"
                  :equipment-id="opsJobItem.vend?.citybox_equipment_id"
                  :citybox-name="opsJobItem.vend?.citybox_status_json?.name"
                  :customer-name="opsJobItem.customer?.name"
                  :offline="opsJobItem.vend ? !opsJobItem.vend.is_online : false"
                  :offline-since="opsJobItem.vend?.citybox_status_json?.heartbeat_last_offline"
                  source="ops_job_item_page"
                  :label="$t('Open Door (Restock)')"
                  :disabled="needsBeforePhoto"
                  :disabled-reason="needsBeforePhoto ? $t('Take the before restock photo first') : ''"
                  @opened="onCityboxDoorOpened"
                />
                <!-- Smart Freezer: the same driver door-open (FREEZERCTL unlock). -->
                <FreezerOpenDoorButton
                  v-if="opsJobItem.is_smart_freezer && !doorInPhotoBox"
                  :item-id="opsJobItem.id"
                  :machine-code="opsJobItem.vend?.code"
                  :customer-name="opsJobItem.customer?.name"
                  :offline="opsJobItem.vend ? !opsJobItem.vend.is_online : false"
                  :disabled="needsBeforePhoto"
                  :disabled-reason="needsBeforePhoto ? $t('Take the before restock photo first') : ''"
                  :label="$t('Open Door (Restock)')"
                  @opened="onFreezerDoorOpened"
                />
                <Menu as="div" class="relative inline-block text-left" v-if="permissions.includes('admin-access operations') && opsJobItem.status == 1">
                  <div>
                    <MenuButton class="inline-flex w-full justify-center gap-x-1.5 rounded-md bg-sky-400 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-sky-500 focus:outline-none ring-1 ring-inset ring-sky-300">
                      {{ $t('Stock Action') }}
                      <ChevronDownIcon class="-mr-1 h-5 w-5 text-sky-100" aria-hidden="true" />
                    </MenuButton>
                  </div>

                  <transition enter-active-class="transition ease-out duration-100" enter-from-class="transform opacity-0 scale-95" enter-to-class="transform opacity-100 scale-100" leave-active-class="transition ease-in duration-75" leave-from-class="transform opacity-100 scale-100" leave-to-class="transform opacity-0 scale-95">
                    <MenuItems class="absolute right-0 z-10 mt-2 w-auto origin-top-right rounded-md bg-white shadow-lg ring-1 ring-black ring-opacity-5 focus:outline-none">
                      <div class="py-1">
                        <!-- Actions the machine kind refuses (opsJobItem.disallowed_stock_actions, from
                             Vend::disallowedStockActions) are hidden; the server refuses them too. A Smart
                             Chiller drops Implement New Mapping (planogram is CityBox's) and Melted Ice Cream. -->
                        <MenuItem v-slot="{ active }" v-if="upcomingMapping && stockActionAllowed('implement_new_mapping')">
                          <button type="button" @click="onUpdateStockAction('implement_new_mapping')" :class="[active ? 'bg-gray-100 text-gray-900' : 'text-gray-700', 'block w-full px-4 py-2 text-left text-sm whitespace-nowrap']">
                            {{ $t('Implement New Mapping') }} <span class="text-gray-600">换新菜单</span>
                          </button>
                        </MenuItem>
                        <MenuItem v-slot="{ active }">
                          <button type="button" @click="onUpdateStockAction('return_stock')" :class="[active ? 'bg-gray-100 text-gray-900' : 'text-gray-700', 'block w-full px-4 py-2 text-left text-sm whitespace-nowrap']">
                            {{ $t('Return All Stock') }} <span class="text-gray-600">撤货</span>
                          </button>
                        </MenuItem>
                        <MenuItem v-slot="{ active }">
                          <button type="button" @click="onUpdateStockAction('onsite_adjustment')" :class="[active ? 'bg-gray-100 text-gray-900' : 'text-gray-700', 'block w-full px-4 py-2 text-left text-sm whitespace-nowrap']">
                            {{ $t('Stock Adjustment') }} <span class="text-gray-600">调整货量</span>
                          </button>
                        </MenuItem>
                        <MenuItem v-slot="{ active }" v-if="stockActionAllowed('melted_stock')">
                          <button type="button" @click="onUpdateStockAction('melted_stock')" :class="[active ? 'bg-gray-100 text-gray-900' : 'text-gray-700', 'block w-full px-4 py-2 text-left text-sm whitespace-nowrap']">
                            {{ $t('Melted Ice Cream') }} <span class="text-gray-600">溶撤丢</span>
                          </button>
                        </MenuItem>
                        <MenuItem v-slot="{ active }" v-if="opsJobItem.stock_action_type">
                          <button type="button" @click="onUpdateStockAction(null)" :class="[active ? 'bg-gray-100 text-gray-900' : 'text-gray-700', 'block w-full px-4 py-2 text-left text-sm']">
                            {{ $t('Clear Action') }}
                          </button>
                        </MenuItem>
                      </div>
                    </MenuItems>
                  </transition>
                </Menu>
              </div>
            </div>

            <!-- Restock photos on a smart machine (2026-10-13): BEFORE unlocks Open Door, AFTER follows
                 Stock In. Kept on the item as the job's record; a chiller's also go to CityBox once
                 it can take them, a freezer's stay in mark1. No `capture` (Brian, 2026-11-10): the phone
                 offers camera OR gallery, so a photo taken earlier can be picked. On a phone the slot shows
                 them as two tiles, Camera and Gallery: Android Chrome's Photos picker has no camera (2026-12-02). -->
            <!-- Smart Freezer: no photo boxes while Pending (spec v8 R1) — the before photo appears once Picked. -->
            <div v-if="hasRestockPhotos && !hidesRestockPhotos" class="mb-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div class="rounded-md border p-2" :class="restockPhotos.before.length ? 'border-green-200 bg-green-50' : 'border-amber-300 bg-amber-50'">
                <div class="text-sm font-semibold text-gray-900">{{ $t('1. Before restock photo') }} <span class="text-xs font-normal text-gray-600">补货前照片</span></div>
                <div class="text-xs text-amber-800 mb-1" v-if="needsBeforePhoto">{{ $t('Take it before opening — Open Door unlocks once it is in.') }}</div>
                <StopAttachmentSlot
                  :files="restockPhotos.before"
                  :uploadUrl="restockPhotoUrl"
                  :extraFields="{ slot: 'before' }"
                  :deleteUrl="file => restockPhotoUrl + '/' + file.id"
                  :editable="opsJobItem.status < 4"
                  accept="image/*"
                  :oneButton="!!opsJobItem.is_smart_freezer"
                  @changed="applyRestockPhotos"
                />
                <!-- Then the door (Brian, 2026-12-02): Open Door sits right under the before photo it waits for. -->
                <div v-if="doorInPhotoBox && (opsJobItem.is_citybox_chiller || opsJobItem.is_smart_freezer)" class="mt-2 border-t border-black/5 pt-2 space-y-2 sm:flex sm:justify-end sm:space-x-2 sm:space-y-0">
                    <CityboxOpenDoorButton
                      v-if="opsJobItem.is_citybox_chiller"
                      :item-id="opsJobItem.id"
                      :equipment-id="opsJobItem.vend?.citybox_equipment_id"
                      :citybox-name="opsJobItem.vend?.citybox_status_json?.name"
                      :customer-name="opsJobItem.customer?.name"
                      :offline="opsJobItem.vend ? !opsJobItem.vend.is_online : false"
                      :offline-since="opsJobItem.vend?.citybox_status_json?.heartbeat_last_offline"
                      source="ops_job_item_page"
                      :label="$t('Open Door (Restock)')"
                      block
                      :disabled="needsBeforePhoto"
                      :disabled-reason="needsBeforePhoto ? $t('Take the before restock photo first') : ''"
                      @opened="onCityboxDoorOpened"
                    />
                    <!-- Smart Freezer: the same driver door-open (FREEZERCTL unlock). -->
                    <FreezerOpenDoorButton
                      v-if="opsJobItem.is_smart_freezer"
                      :item-id="opsJobItem.id"
                      :machine-code="opsJobItem.vend?.code"
                      :customer-name="opsJobItem.customer?.name"
                      :offline="opsJobItem.vend ? !opsJobItem.vend.is_online : false"
                      :disabled="needsBeforePhoto"
                      :disabled-reason="needsBeforePhoto ? $t('Take the before restock photo first') : ''"
                      :label="$t('Open Door (Restock)')"
                      block
                      @opened="onFreezerDoorOpened"
                    />
                </div>
              </div>
              <!-- Driver tasks item, Picked: the after photo comes after Stock In (Daniel's mock-up 4.2 e–f). -->
              <div v-if="afterPhotoWaitsForStockIn" class="rounded-md border border-dashed border-gray-200 bg-gray-50 p-2 text-gray-400">
                <div class="text-sm font-semibold">{{ $t('2. After restock photo') }} <span class="text-xs font-normal">补货后照片</span></div>
                <div class="text-xs">{{ $t('Appears after Stock In') }}</div>
              </div>
              <div v-else-if="!stockTakePending && !(onePage && opsJobItem.status == 2)" class="rounded-md border p-2" :class="restockPhotos.after.length ? 'border-green-200 bg-green-50' : (opsJobItem.status >= 3 ? 'border-red-300 bg-red-50' : 'border-gray-200')">
                <div class="text-sm font-semibold text-gray-900">{{ $t('2. After restock photo') }} <span class="text-xs font-normal text-gray-600">补货后照片</span></div>
                <div class="text-xs mb-1" :class="opsJobItem.status >= 3 ? 'text-red-700' : 'text-gray-500'" v-if="!restockPhotos.after.length">
                  {{ opsJobItem.status >= 3 ? $t('Missing — take it now.') : $t('Take it after the stock is in.') }}
                </div>
                <StopAttachmentSlot
                  :files="restockPhotos.after"
                  :uploadUrl="restockPhotoUrl"
                  :extraFields="{ slot: 'after' }"
                  :deleteUrl="file => restockPhotoUrl + '/' + file.id"
                  :editable="opsJobItem.status < 4"
                  accept="image/*"
                  :oneButton="!!opsJobItem.is_smart_freezer"
                  @changed="applyRestockPhotos"
                />
              </div>
            </div>
            <!-- Smart Freezer, Picked and Stock In (Brian, 2026-12-16): the planogram the driver arranges the goods by, the same
                 drawing as Setting/Edit's menu card. "Implement New Mapping" draws the mapping the freezer moves to. -->
            <div v-if="showsPlanogram" class="mb-3">
              <MenuScreenPreview
                variant="job"
                :items="stockInPlanogram.items || []"
                :isSmart="true"
                :basketLayout="stockInPlanogram.basket_layout || []"
                :machine="stockInPlanogram"
              />
            </div>
            <!-- Smart Freezer Driver tasks (Daniel's spec v8): the office's ticks, then the on-site stock-take. -->
            <!-- Smart Freezer and CityBox chiller (freezerStockTake is only sent for those two). -->
            <template v-if="freezerStockTake">
              <div v-if="freezerStockTake.door_opened && opsJobItem.status >= 2" class="mb-2 mt-1 flex items-center gap-1.5 text-xs text-gray-600">
                <span aria-hidden="true">🔓</span>
                {{ $t('Door opened by :name · :time', { name: freezerStockTake.door_opened.by || '—', time: freezerStockTake.door_opened.at }) }}
              </div>
              <!-- One page (Brian + Daniel, 2026-12-03): how many baskets the office ticked, against a third of them. -->
              <div v-if="showsBasketSummary" class="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">
                <span>{{ $t('Tick the baskets the driver counts. One tick = stock-take and remove expired/defect for the whole basket.') }}</span>
                <span v-if="basketTarget > 0" class="rounded-full px-2 py-0.5 text-xs font-semibold"
                  :class="tickedBaskets.size >= basketTarget ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">
                  {{ tickedBaskets.size >= basketTarget ? '✓ ' : '' }}{{ $t('Stock-take target :done / :target', { done: tickedBaskets.size, target: basketTarget }) }}
                </span>
                <span v-if="basketTarget > 0" class="text-xs text-sky-700">{{ $t('1/3 of :count baskets on this machine', { count: basketList.length }) }}</span>
                <span v-if="dueRow.length" class="w-full text-xs font-semibold" :class="dueRowTicked ? 'text-sky-800' : 'text-amber-800'">
                  {{ dueRowTicked ? $t('Due this visit: :row (ticked)', { row: dueRowName }) : $t('Due this visit: :row. Not all ticked, so it stays due for the next job.', { row: dueRowName }) }}
                </span>
              </div>
              <div v-if="onePageCounting && countLock" class="mb-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                🔒 {{ $tc('The office marked :count basket to count.|The office marked :count baskets to count.', tickedBaskets.size) }}
                <b>{{ countLock }}</b>
                <button v-if="!needsBeforePhoto" type="button" class="ml-1 underline text-amber-800 hover:text-amber-950" @click.prevent="manualStockTakeStart = true">
                  {{ $t('Door already open? Start counting') }}
                </button>
              </div>
              <div v-if="onePageCounting && freezerStockTake.undecided_sales > 0" class="mb-3 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
                {{ $tc('This freezer has :count card sale still waiting for the AI or a person. Deciding it later moves the count again.|This freezer has :count card sales still waiting for the AI or a person. Deciding them later moves the count again.', freezerStockTake.undecided_sales) }}
              </div>
              <div v-if="showsTaskSummary" class="mb-3 rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">
                {{ $t('Driver tasks marked:') }}
                <b>{{ $tc(':count SKU|:count SKUs', taskSummary.skus) }}</b>
                · {{ $t('Stock-take & New in first :count', { count: taskSummary.stockTake }) }}
                · {{ $t('Remove Expired/Defect :count', { count: taskSummary.checkExpired }) }}
                <span class="text-xs text-sky-700">{{ $t('(set by Planner; the driver sees these SKUs first on site)') }}</span>
                <!-- Brian, 2026-12-02: every job stock-takes 1/3 of the machine's SKUs. -->
                <div v-if="opsJobItem.status == 1 && stockTakeTarget > 0" class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                  <span class="rounded-full px-2 py-0.5 font-semibold"
                    :class="taskSummary.stockTake >= stockTakeTarget ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">
                    {{ taskSummary.stockTake >= stockTakeTarget ? '✓ ' : '' }}{{ $t('Stock-take target :done / :target', { done: taskSummary.stockTake, target: stockTakeTarget }) }}
                  </span>
                  <span class="text-sky-700">{{ $t('1/3 of :count SKUs on this machine', { count: stockTakeCandidates.length }) }}</span>
                </div>
              </div>
              <div v-if="stockTakePending && stockTakeLock" class="mb-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                {{ $t('The office marked SKUs to count or check. Take the before photo, then Open Door: the stock-take comes first, then Stock In.') }}
                <button v-if="!needsBeforePhoto" type="button" class="ml-1 underline text-amber-800 hover:text-amber-950" @click.prevent="manualStockTakeStart = true">
                  {{ $t('Door already open? Start the stock-take') }}
                </button>
              </div>
              <!-- No SKU marked by the office: the driver can still count or check one before Stock In. -->
              <div v-if="canStartStockTake" class="mb-3 flex flex-col gap-2 rounded-md border border-dashed border-sky-300 bg-sky-50/60 p-3 text-sm text-sky-900 sm:flex-row sm:items-center sm:justify-between">
                <span>{{ $t('Found expired or defect stock, or need to count a SKU? Add it before Stock In.') }}</span>
                <StockTakeAddSkus :item-id="opsJobItem.id" :lines="stockTakeCandidates" @changed="reloadItem" />
              </div>
              <FreezerStockTakeStep
                v-if="showStockTakeStep"
                :item-id="opsJobItem.id"
                :lines="tickedChannels"
                :undecided-sales="freezerStockTake.undecided_sales || 0"
                :locked="stockTakeLock"
                :is-chiller="!!opsJobItem.is_citybox_chiller"
                :all-lines="stockTakeCandidates"
                @confirmed="onStockTakeConfirmed"
                @reload="reloadItem"
              />
              <!-- Confirmed stock-take, laid out in lines (Brian, 2026-12-02: it read as one squeezed sentence):
                   title, who/when, the total, its two parts, then Undo on its own. -->
              <div v-if="stockTakeConfirmed && !onePage" class="mb-3 overflow-hidden rounded-lg border border-green-200 bg-green-50 text-sm text-green-900">
                <div class="flex items-start gap-2.5 px-3 pt-3">
                  <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-green-600 text-sm font-bold text-white">✓</span>
                  <div class="min-w-0">
                    <div class="font-semibold">{{ $t('Stock-take confirmed') }}</div>
                    <div class="text-xs text-green-800">{{ $t(':time · by :name', { time: opsJobItem.stocktake_confirmed_at, name: opsJobItem.stocktake_confirmed_by_name || '—' }) }}</div>
                  </div>
                </div>
                <dl class="mx-3 mt-3 divide-y divide-green-100 rounded-md bg-white/70 ring-1 ring-green-100">
                  <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                    <dt class="font-semibold">{{ $t('Total adjustment') }}</dt>
                    <dd class="text-lg font-bold tabular-nums" :class="adjClass(stockTakeTotals.total)">{{ signed(stockTakeTotals.total) }}</dd>
                  </div>
                  <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                    <dt>
                      <div>{{ $t('Count diff') }}</div>
                      <ul v-if="stockTakeTotals.countDiffRows.length" class="mt-0.5 space-y-0.5 text-xs text-gray-600">
                        <li v-for="r in stockTakeTotals.countDiffRows" :key="r.key">
                          <b class="font-semibold text-gray-800">{{ r.code }}</b> {{ r.name }}
                          <span class="ml-1 font-semibold tabular-nums" :class="adjClass(r.qty)">{{ signed(r.qty) }}</span>
                        </li>
                      </ul>
                    </dt>
                    <dd class="font-semibold tabular-nums" :class="adjClass(stockTakeTotals.countDiff)">{{ signed(stockTakeTotals.countDiff) }}</dd>
                  </div>
                  <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                    <dt>
                      <div>{{ $t('Removed (expired / defect)') }}</div>
                      <ul v-if="stockTakeTotals.removedRows.length" class="mt-0.5 space-y-0.5 text-xs text-gray-600">
                        <li v-for="r in stockTakeTotals.removedRows" :key="r.key">
                          <b class="font-semibold text-gray-800">{{ r.code }}</b> {{ r.name }}
                          <span class="ml-1 font-semibold tabular-nums" :class="adjClass(r.qty)">{{ signed(r.qty) }}</span>
                        </li>
                      </ul>
                    </dt>
                    <dd class="font-semibold tabular-nums" :class="adjClass(-stockTakeTotals.removed)">{{ signed(-stockTakeTotals.removed) }}</dd>
                  </div>
                </dl>
                <div v-if="opsJobItem.status == 2 && freezerStockTake.can_plan" class="px-3 pb-3 pt-3">
                  <Button type="button" class="w-full justify-center bg-yellow-400 py-2.5 text-sm text-gray-800 hover:bg-yellow-500 sm:w-fit sm:py-2 sm:text-xs" @click.prevent="onUndoStockTakeClicked">
                    {{ $t('Undo stock-take') }}
                  </Button>
                </div>
                <div v-else class="pb-3"></div>
              </div>
            </template>
            <!-- A chiller's photos also go to CityBox after Stock In (deliver_pic_submit). -->
            <div v-if="opsJobItem.is_citybox_chiller && opsJobItem.citybox_photo_push_status" class="-mt-1 mb-3 text-xs"
              :class="{ 'text-green-700': opsJobItem.citybox_photo_push_status === 'ok', 'text-sky-700': opsJobItem.citybox_photo_push_status === 'pending', 'text-amber-700': opsJobItem.citybox_photo_push_status === 'failed' }">
              <template v-if="opsJobItem.citybox_photo_push_status === 'ok'">{{ $t('Photos sent to CityBox at :time.', { time: opsJobItem.citybox_photo_pushed_at }) }}</template>
              <template v-else-if="opsJobItem.citybox_photo_push_status === 'pending'">{{ $t('Sending photos to CityBox…') }}</template>
              <template v-else>{{ $t('Photos not sent to CityBox: :error', { error: opsJobItem.citybox_photo_push_error }) }}</template>
            </div>
            <Teleport to="body">
              <Modal :open="afterPhotoPrompt" @modalClose="afterPhotoPrompt = false">
                <template #header>
                  <span class="font-semibold text-black">{{ $t('Stocked in — now the AFTER photo') }}</span>
                </template>
                <template #default>
                  <p class="text-sm text-gray-700 mb-3">{{ opsJobItem.is_smart_freezer ? $t('Take one photo of the restocked freezer, door open, every basket in view.') : $t('Take one photo of the restocked chiller, door open, every layer in view.') }} 补货后照片</p>
                  <StopAttachmentSlot
                    :files="restockPhotos.after"
                    :uploadUrl="restockPhotoUrl"
                    :extraFields="{ slot: 'after' }"
                    :deleteUrl="file => restockPhotoUrl + '/' + file.id"
                    :editable="true"
                    accept="image/*"
                    :oneButton="!!opsJobItem.is_smart_freezer"
                    @changed="data => { applyRestockPhotos(data); if (data?.after?.length) afterPhotoPrompt = false }"
                  />
                  <div class="mt-4 flex justify-end">
                    <Button type="button" class="bg-gray-200 hover:bg-gray-300 text-gray-800" @click.prevent="afterPhotoPrompt = false">{{ $t('Later') }}</Button>
                  </div>
                </template>
              </Modal>
            </Teleport>

            <!-- Smart Chiller (CityBox) visit status (design §6b.4 / §8b) -->
            <div v-if="opsJobItem.is_citybox_chiller" class="mb-3 space-y-2">
              <div v-if="opsJobItem.citybox_submit_status === 'failed'" class="rounded-md bg-amber-50 border border-amber-300 p-3 text-sm text-amber-900 flex items-start justify-between gap-3">
                <div>
                  <b>{{ $t('CityBox push failed') }}</b> {{ $t('— your count was saved in ConnectVend but not yet in CityBox\'s system.') }}
                  <div class="text-xs mt-1 text-amber-800">{{ opsJobItem.citybox_submit_error }}</div>
                </div>
                <Button type="button" class="bg-amber-600 hover:bg-amber-700 text-white text-xs whitespace-nowrap" @click.prevent="retryCityboxSubmit">{{ $t('Retry push') }}</Button>
              </div>
              <div v-else-if="opsJobItem.citybox_submit_status === 'pending'" class="rounded-md bg-sky-50 border border-sky-200 p-2 text-xs text-sky-800">
                {{ $t('Pushing your count to CityBox…') }}
              </div>
              <div v-else-if="opsJobItem.citybox_submit_status === 'reverting'" class="rounded-md bg-sky-50 border border-sky-200 p-2 text-xs text-sky-800">
                {{ $t('Restoring the previous count in CityBox…') }}
              </div>
              <!-- 'ok' only while still Stocked-In: after an Undo the pushed count is no longer what mark1 says. -->
              <div v-else-if="opsJobItem.citybox_submit_status === 'ok' && opsJobItem.status >= 3" class="rounded-md bg-green-50 border border-green-200 p-2 text-xs text-green-800">
                {{ $t('Count pushed to CityBox at :time.', { time: opsJobItem.citybox_submitted_at }) }}
              </div>
              <div v-else-if="opsJobItem.citybox_submit_status === 'reverted'" class="rounded-md bg-gray-50 border border-gray-200 p-2 text-xs text-gray-700">
                {{ $t('Stock In undone — previous count restored in CityBox at :time. Stock In again to push a fresh count.', { time: opsJobItem.citybox_submitted_at }) }}
              </div>
              <details class="text-xs text-gray-600" @toggle="onDoorOpensToggle">
                <summary class="cursor-pointer select-none">{{ $t('Door opens on this chiller') }}</summary>
                <table class="mt-1 min-w-full text-xs">
                  <tbody>
                    <tr v-for="(d, i) in doorOpens" :key="i" class="border-t" :class="d.this_item ? 'bg-sky-50' : ''">
                      <td class="px-2 py-1 whitespace-nowrap">{{ d.at }}</td>
                      <td class="px-2 py-1">{{ d.by }}</td>
                      <td class="px-2 py-1">{{ d.source }}</td>
                      <td class="px-2 py-1" :class="d.result === 'opened' ? 'text-green-700' : 'text-red-700'">{{ d.result }}<span v-if="d.message" class="text-gray-500"> · {{ d.message }}</span></td>
                    </tr>
                    <tr v-if="doorOpensLoaded && !doorOpens.length"><td class="px-2 py-2 text-gray-400" colspan="4">{{ $t('No door opens yet.') }}</td></tr>
                  </tbody>
                </table>
              </details>
            </div>
            <div class="px-2 border-b mb-2 border-gray-100 text-left" v-show="!stockTakeCounting">
            <dl class="divide-y divide-gray-100">
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.vend && opsJobItem.vend.vendPrefix">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Prefix') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <a
                      :href="'/vend-prefixes?vendPrefixes%5B0%5D=' + opsJobItem.vend.vendPrefix.id"
                      target="_blank"
                      class="text-blue-800 hover:text-blue-600"
                    >
                      {{ opsJobItem.vend.vendPrefix.name }}
                    </a>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.opsJob">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Date') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.opsJob.date_formatted }}
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.customer">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Site') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      ({{ opsJobItem.customer.id + 20000 }})
                      {{ opsJobItem.customer.name }}
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status >= 2  && opsJobItem.pickedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Picked By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.pickedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.picked_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 1  && opsJobItem.undoPickedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Undo Picked By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.undoPickedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.undo_picked_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status >= 3 && opsJobItem.completedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Stock In By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.completedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.completed_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 2 && opsJobItem.undoCompletedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Undo Stock In By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.undoCompletedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.undo_completed_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 4 && opsJobItem.verifiedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Verified By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.verifiedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.verified_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 3 && opsJobItem.undoVerifiedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Undo Verified By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.undoVerifiedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.undo_verified_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 98 && opsJobItem.flaggedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Flagged By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.flaggedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.flagged_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status == 3 && opsJobItem.undoFlaggedBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Undo Flagged By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.undoFlaggedBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.undo_flagged_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.cms_transaction_id && opsJobItem.cmsTransactionBy">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('API Inv By') }}
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex space-x-2">
                    <span>
                      {{ opsJobItem.cmsTransactionBy.name }}
                    </span>
                    <span>
                      ({{ opsJobItem.cms_transaction_at }})
                    </span>
                  </div>
                </dd>
              </div>
              <div class="px-4 py-2 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  {{ $t('Remarks') }}
                </dt>
                <dd class="text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <FormTextarea v-model="form.remarks" class="w-full" rows="3">
                  </FormTextarea>
                  <span v-if="opsJobItem.remarks_updated_at" class="text-gray-500 text-xs">
                    {{ $t('Last :time (:name)', { time: opsJobItem.remarks_updated_at, name: opsJobItem.remarksUpdatedBy.name }) }}
                  </span>
                </dd>
              </div>
            </dl>
          </div>
          <!-- Phone: one full-width button per row (Brian, 2026-12-02); md up: one row as before. -->
          <div class="flex flex-col gap-2 md:flex-row md:justify-between md:gap-0 mb-2 px-4 py-3" v-show="!stockTakeFocus">
            <!--
              Left-aligned button cluster — groups the bulk-edit
              shortcuts (Bypass/Abide Capped Qty + Zero-up To Pick Qty)
              so they sit side-by-side instead of being pushed apart by
              the outer flex justify-between, which still keeps "Save
              Remarks" anchored to the right.
            -->
            <div class="flex flex-col gap-2 md:flex-row md:gap-0">
              <Button
                  type="button"
                  class="px-2 py-2 md:ml-1 min-h-[44px] md:min-h-0 justify-center md:justify-start text-sm md:text-md flex space-x-1 bg-yellow-500 hover:bg-yellow-600 text-black w-full md:w-fit"
                  @click.prevent="onIsIgnoreLimitClicked()"
                  v-if="!opsJobItem.is_ignore_limit"
              >
                <span class="flex space-x-1 items-center">
                  <StopCircleIcon class="w-4 h-4"></StopCircleIcon>
                  <span>
                    {{ $t('Bypass Capped Qty') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 md:ml-1 min-h-[44px] md:min-h-0 justify-center md:justify-start text-sm md:text-md flex space-x-1 bg-yellow-500 hover:bg-yellow-600 text-black w-full md:w-fit"
                  @click.prevent="onIsIgnoreLimitClicked()"
                  v-if="opsJobItem.is_ignore_limit"
              >
                <span class="flex space-x-1 items-center">
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    {{ $t('Abide Capped Qty') }}
                  </span>
                </span>
              </Button>
              <!--
                Zero-up To Pick Qty — clears every editable channel's
                picked qty back to 0 so the user can hand-pick only what
                they want. Mirrors the spirit of "Bypass Capped Qty" as a
                quick bulk-edit shortcut. Particularly useful after
                switching to a Stock Action like "Implement New Mapping"
                where the auto-defaults may not match what the operator
                actually intends to load. Local state only — user still
                needs to hit "Save & Freeze 'To Pick Qty'" to persist.
                Gated on status == 1 because pick qty is only editable
                in the Pending state.
              -->
              <Button
                  type="button"
                  class="px-2 py-2 md:ml-1 min-h-[44px] md:min-h-0 justify-center md:justify-start text-sm md:text-md flex space-x-1 bg-slate-500 hover:bg-slate-600 text-white w-full md:w-fit"
                  @click.prevent="onZeroUpPickQtyClicked()"
                  v-if="opsJobItem.status == 1"
              >
                <span class="flex space-x-1 items-center">
                  <XCircleIcon class="w-4 h-4"></XCircleIcon>
                  <span>
                    {{ $t('Zero-up To Pick Qty') }}
                  </span>
                </span>
              </Button>
            </div>
            <Button
                type="button"
                class="px-2 py-2 md:ml-1 min-h-[44px] md:min-h-0 justify-center md:justify-start text-sm md:text-md flex space-x-1 bg-green-500 hover:bg-green-600 text-white w-full md:w-fit"
                @click.prevent="onSaveRemarksClicked()"
            >
              <span class="flex space-x-1 items-center">
                <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                <span>
                  {{ $t('Save Remarks') }}
                </span>
              </span>
            </Button>
          </div>

          <div ref="stockInSection" class="flex flex-col scroll-mt-4" v-show="!stockTakeFocus">
            <div class="-my-2 -mx-4 overflow-x-auto sm:-mx-3 lg:-mx-5">
              <div class="inline-block min-w-full py-2 align-middle md:px-3 lg:px-6">
                <div class="overflow-scroll max-h-[600px] supports-[height:1lvh]:max-h-[max(600px,90lvh)] md:max-h-[800px] shadow ring-1 ring-black ring-opacity-5 md:rounded-lg">
                  <!-- mobile view. Header on one line and the list as tall as the screen allows (Brian, 2026-12-03): the tiles
                       in each row carry their own labels, the count after the refill included. lvh, not dvh, so the list
                       does not resize while the browser bar slides; never under the old 600px. -->
                  <table class="md:hidden min-w-full divide-y divide-gray-300">
                    <thead class="bg-gray-50">
                      <tr v-if="opsJobItem.status >= 3 && hasVmcData">
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" colspan="2">
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" colspan="4">
                          <div class="flex flex-col space-y-1 items-center">
                            <span>
                              {{ $t('From :machine', { machine: machineLabel }) }}
                            </span>
                            <div
                              class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit"
                              :class="[opsJobItem.vendChannelRecord ? 'bg-green-500' : 'bg-red-500']"
                            >
                              <div class="flex flex-col font-semibold grow-0">
                                <span v-if="opsJobItem.vendChannelRecord">
                                (B) {{ opsJobItem.vendChannelRecord.before_date_created_at_formatted }}
                                </span>
                                <span v-else>
                                {{ $t('Not Detected') }}
                                </span>
                              </div>
                            </div>
                            <div
                              class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit"
                              :class="[opsJobItem.vendChannelRecord ? 'bg-green-500' : 'bg-red-500']"
                              v-if="opsJobItem.vendChannelRecord && opsJobItem.vendChannelRecord.after_data_created_at"
                            >
                              <div class="flex flex-col font-semibold grow-0">
                                (A) {{ opsJobItem.vendChannelRecord.after_data_created_at_formatted }}
                              </div>
                            </div>
                          </div>
                        </th>
                      </tr>
                      <tr>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          <span>{{ $t('Channel') }} · {{ $t('Product') }} · {{ $t('Price') }}<template v-if="referencePriceType"> ({{ referencePriceType }})</template></span>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          <div class="capitalize" :class="opsJobItem.status > 2 && hasVmcData ? '' : 'whitespace-nowrap'">
                            <span>{{ $t('need') }}</span> ·
                            <span v-if="opsJobItem.status < 2" class="text-blue-700">{{ $t('To Pick Qty') }}</span>
                            <template v-else>
                              <span>{{ $t('picked') }}</span> ·
                              <span :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']">{{ $t('Stock In') }}</span>
                            </template>
                          </div>
                          <div
                            class="mt-0.5 inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-fit text-white bg-green-500"
                            v-if="opsJobItem.status >= 2 && opsJobItem.completed_at"
                          >
                            {{ opsJobItem.completed_at }}
                          </div>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          <div class="flex flex-col space-y-0.5">
                            <span>
                              {{ $t('Before Refill') }}
                            </span>
                            <span>
                              {{ $t('Stock In') }}
                            </span>
                            <span>
                              {{ $t('After Refill') }}
                            </span>
                          </div>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-1.5 px-2 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          {{ $t(':machine Inventory Not Tally, Fixed?', { machine: machineLabel }) }}
                        </th>
                      </tr>
                    </thead>
                    <tbody class="bg-white">
                      <template v-for="(channel, channelIndex) in channels" :key="channel.id">
                      <!-- Smart Chiller: a bold divider where the layer changes (hundreds digit of the code),
                           so the driver reads the pick list rack by rack. Vending rows are unchanged. -->
                      <!-- Smart Freezer / CityBox chiller, Pending: the SKUs ticked for stock-take sit last, picked last. -->
                      <tr v-if="pickLastDividerBefore(channelIndex)" class="bg-violet-50">
                        <td colspan="12" class="border-t-4 border-violet-400 px-4 py-2 text-left sm:pl-6">
                          <div class="text-[11px] font-bold uppercase tracking-wider text-violet-800">
                            {{ $t('Pick last · Stock-take') }}
                            <span class="ml-1 font-medium normal-case tracking-normal text-violet-600">{{ $tc(':count SKU|:count SKUs', pickLastIds.size) }}</span>
                          </div>
                          <div class="text-xs text-violet-700">{{ $t('Pick these last, so they sit on top for the stock-take on site.') }}</div>
                        </td>
                      </tr>
                      <!-- Smart Freezer, one page: the basket's box — a gap, its head with the one tick, then its SKUs. -->
                      <template v-if="basketHeadBefore(channelIndex)">
                        <tr v-if="channelIndex > 0" aria-hidden="true"><td colspan="15" class="h-3 bg-white p-0"></td></tr>
                        <tr :class="[basketColoursOf(channel).head, basketColoursOf(channel).border, 'border-x-[3px] border-t-[3px]']">
                          <td colspan="15" class="px-3 py-2">
                            <BasketHead
                              :basket="basketOf(placeOf(channel))"
                              :skus="basketSkuCount(basketOf(placeOf(channel)))"
                              :stage="basketStage"
                              :ticked="tickedBaskets.has(basketOf(placeOf(channel)))"
                              :on-site="onSiteBaskets.has(basketOf(placeOf(channel)))"
                              :by-system="systemBaskets.has(basketOf(placeOf(channel)))"
                              :editable="canToggleBaskets"
                              :busy="basketBusy"
                              :last="basketLastDone(basketOf(placeOf(channel)))"
                              :colours="basketColoursOf(channel)"
                              @toggle="on => onBasketToggled(basketOf(placeOf(channel)), on)"
                            />
                          </td>
                        </tr>
                      </template>
                      <tr v-if="layerDividerBefore(channelIndex)" class="bg-indigo-50">
                        <td colspan="12" class="border-t-4 border-indigo-400 py-1.5 pl-4 sm:pl-6 text-left text-[11px] font-bold uppercase tracking-wider text-indigo-800">
                          {{ $t('Layer :layer', { layer: layerOf(placeOf(channel)) }) }}
                          <span class="ml-2 font-medium normal-case tracking-normal text-indigo-600">{{ $tc(':count SKU|:count SKUs', layerSkuCount(channel)) }}</span>
                        </td>
                      </tr>
                      <tr :class="[basketRowClass(channelIndex), channel.is_replaced ? ('bg-red-50 border-t-2 border-r-2 border-l-2 border-dashed border-gray-400 ' + (channels[channelIndex + 1] && channels[channelIndex + 1].is_upcoming_product && channels[channelIndex + 1].vend_channel_id == channel.vend_channel_id ? '' : 'border-b-2')) : (channel.is_upcoming_product ? ('border-b-2 border-r-2 border-l-2 border-dashed border-gray-400 ' + (channels[channelIndex - 1] && channels[channelIndex - 1].is_replaced && channels[channelIndex - 1].vend_channel_id == channel.vend_channel_id ? '' : 'border-t-2')) : (channel.is_manually_replaced ? 'bg-orange-50 border-2 border-dashed border-orange-300' + (channels[channelIndex + 1] && channels[channelIndex + 1].replaces_channel_id == channel.id ? ' border-b-0' : '') : (channel.replaces_channel_id ? 'border-2 border-dashed border-orange-300 border-t-0' : (channelIndex % 2 === 0 || basketRowClass(channelIndex) ? undefined : 'bg-gray-50')))), isBlindParent(channel) ? '!bg-indigo-50 border-t-2 border-indigo-300' : '']">
                        <td class="whitespace py-5 pl-4 pr-3 text-sm font-semibold sm:pl-6 text-left text-gray-800 text-center">
                          <div class="flex flex-col space-y-1">
                            <div class="flex items-center justify-center space-x-1">
                              <span>#{{ placeOf(channel) }}</span>
                              <span v-if="channel.was_place" class="inline-flex items-center whitespace-nowrap rounded bg-amber-100 px-1 py-0.5 text-[10px] font-bold text-amber-800 ring-1 ring-inset ring-amber-700/20" :title="$t('Moves here from :code in the new mapping', { code: channel.was_place })">{{ $t('was #:code', { code: channel.was_place }) }}</span>
                              <SlotPlaceChip v-if="onePage && (!channel.is_upcoming_product || channel.place_in_new_layout)" :layout="placeLayoutOf(channel)" :code="placeOf(channel)" />
                              <span v-if="channel.is_upcoming_product" class="inline-flex items-center rounded bg-purple-100 px-1 py-0.5 text-[10px] font-bold text-purple-700 ring-1 ring-inset ring-purple-700/10">{{ $t('Upcoming') }}</span>
                              <span v-if="channel.is_replaced" class="inline-flex items-center rounded bg-gray-100 px-1 py-0.5 text-[10px] font-bold text-gray-700 ring-1 ring-inset ring-gray-700/10">{{ $t('Current') }}</span>
                              <span v-if="channel.is_manually_replaced" class="inline-flex items-center rounded bg-orange-100 px-1 py-0.5 text-[10px] font-bold text-orange-700 ring-1 ring-inset ring-orange-700/10">{{ $t('Current') }}</span>
                              <span v-if="channel.replaces_channel_id" class="inline-flex items-center rounded bg-green-100 px-1 py-0.5 text-[10px] font-bold text-green-700 ring-1 ring-inset ring-green-700/10">{{ $t('To Be') }}</span>
                            </div>
                            <div class="flex items-center justify-center" >
                              <img class="h-20 w-20 min-w-20 min-h-20 rounded-lg object-contain bg-white border border-gray-200 p-1 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition" :src="channel.product.thumbnail.full_url" alt="" :title="$t('Click to enlarge')" v-if="channel.product && channel.product.thumbnail" :class="[channel.product && channel.product.is_available ? '' : 'opacity-50']" @click="openImagePreview(channel.product.thumbnail.full_url, productLabel(channel.product))"/>
                            </div>
                            <div :class="[(channel.product && channel.product.is_available) ? 'text-gray-700' : 'text-gray-400']">
                                <p class="break-words text-xs font-bold" :class="[channel.is_upcoming_product ? 'text-purple-700' : '']" v-if="channel.product && channel.product.name">
                                  {{ channel.product.name }}
                                </p>
                                <p class="mt-1.5 text-xs font-semibold text-emerald-700" v-if="channel.ref_price != null">
                                  {{ formatPrice(channel.ref_price) }}
                                </p>
                            </div>
                            <div v-if="showsTaskColumn && !channel.is_upcoming_product" class="mt-1 rounded bg-sky-50 px-2 pt-1.5 text-left">
                              <div class="text-[11px] font-semibold uppercase text-sky-800">{{ $t('Driver tasks') }}</div>
                              <DriverTaskBoxes :channel="channel" :editable="canEditTasks" :last="freezerStockTake?.last_done?.[channel.ops_job_item_channel_id]" @toggle="onTaskToggled" />
                            </div>
                            <div v-if="showsResultColumns && channel.stocktake_total_adjustment != null" class="mt-1 rounded bg-gray-50 p-1.5 text-[11px] text-gray-700 text-left space-y-0.5">
                              <div v-if="channel.task_added_on_site" class="font-semibold text-sky-700">{{ $t('Added on site') }}</div>
                              <div>{{ $t('Count diff') }}: <b :class="adjClass(channel.stocktake_count_diff)">{{ channel.stocktake_count_diff == null ? '—' : signed(channel.stocktake_count_diff) }}</b></div>
                              <div>{{ $t('Removed') }}: <b>{{ channel.stocktake_removed_qty == null ? '—' : channel.stocktake_removed_qty }}</b></div>
                              <div v-if="!onePage">{{ $t('Total adj.') }}: <b :class="adjClass(channel.stocktake_total_adjustment)">{{ signed(channel.stocktake_total_adjustment) }}</b></div>
                            </div>
                          </div>
                        </td>
                        <!-- Phone qty block (Brian, 2026-12-02: "quite confusing"): each figure is a labelled tile —
                             Need / capacity, Picked (or Return), To Pick Qty or Stock In (full-width dropdown), and the
                             machine count after the refill. Same values, colours and controls as before. -->
                        <td class="py-4 pl-2 pr-3 align-top text-sm">
                          <div class="ml-auto w-full max-w-[11rem] space-y-1.5">
                            <div v-if="channel.capacity > 0" class="flex items-center justify-between rounded-lg bg-slate-50 px-2.5 py-1.5 ring-1 ring-slate-200">
                              <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ $t('need') }}</span>
                              <span class="text-base font-bold tabular-nums" :class="[channel.is_replaced ? 'line-through text-gray-400' : (channel.product && channel.product.is_available ? 'text-gray-900' : 'text-gray-400')]">
                                {{ channel.capacity - baseQty(channel) }}<span class="text-xs font-medium text-slate-400"> / {{ channel.capacity }}</span>
                              </span>
                            </div>
                            <div v-else class="flex items-center justify-between rounded-lg bg-green-50 px-2.5 py-1.5 ring-1 ring-green-200">
                              <span class="text-[11px] font-semibold uppercase tracking-wide text-green-700">{{ $t('New') }}</span>
                              <button type="button" @click.prevent="onDeleteChannel(channel)" v-if="opsJobItem.status == 1 && !opsJobItem.stock_action_type" class="text-red-500 hover:text-red-700" :title="$t('Remove Channel')">
                                <TrashIcon class="w-4 h-4" />
                              </button>
                            </div>

                            <!-- Picked (or Return) once the item is past Pending. -->
                            <div v-if="opsJobItem.status > 1" class="rounded-lg px-2.5 py-1.5 ring-1" :class="channel.is_replaced ? 'bg-red-50 ring-red-200' : 'bg-blue-50/60 ring-blue-100'">
                              <div class="flex items-center justify-between">
                                <span class="text-[11px] font-semibold uppercase tracking-wide" :class="channel.is_replaced ? 'text-red-700' : 'text-blue-700'">{{ channel.is_replaced ? $t('return') : $t('picked') }}</span>
                                <span class="text-base font-bold tabular-nums" :class="[opsJobItem.status >= 2 || (channel.product && channel.product.is_available) ? (channel.before_picked != null && channel.picked < (channel.capacity - channel.before_picked) ? 'text-red-500' : (channel.picked > (channel.capacity - channel.before_picked) ? 'text-blue-500' : 'text-gray-900')) : 'text-gray-400']">
                                  {{ channel.picked }}
                                </span>
                              </div>
                              <div class="text-right text-[11px] font-semibold text-red-500" v-if="channel.picked_limit != null && !opsJobItem.is_ignore_limit">
                                {{ $t('capped (:limit)', { limit: channel.picked_limit }) }}
                              </div>
                            </div>

                            <!-- Pending: the pick dropdown. -->
                            <div v-if="opsJobItem.status < 2" class="rounded-lg bg-white px-2.5 py-1.5 ring-1 ring-blue-200">
                              <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-blue-700">{{ $t('To Pick Qty') }}</div>
                              <div v-if="channel.is_replaced" class="py-1 text-xs italic text-gray-500">N/A</div>
                              <select v-else-if="channel.is_manually_replaced" name="channel_picked" id="channel_picked_manually_replaced" class="h-10 w-full rounded-md text-base font-semibold text-orange-600" v-model="channel.picked" @change="onPickQtyChanged(channel)">
                                <option v-for="n in channel.qty + 1" :key="n - 1" :value="n - 1">{{ n - 1 }}</option>
                              </select>
                              <select v-else-if="channel.is_return_stock || channel.is_onsite_adjustment" name="channel_picked" :id="channel.is_onsite_adjustment ? 'channel_picked_onsite' : 'channel_picked_return'" class="h-10 w-full rounded-md text-base font-semibold" :class="channel.is_onsite_adjustment ? 'text-teal-600' : 'text-orange-600'" v-model="channel.picked" @change="onPickQtyChanged(channel)">
                                <option v-for="n in channel.qty + 1" :key="-(n-1)" :value="-(n-1)">{{ -(n-1) }}</option>
                              </select>
                              <select v-else name="channel_picked" id="channel_picked" class="h-10 w-full rounded-md text-base font-semibold" :class="[(channel.saved_picked_qty != null && !channel.is_user_unfreeze) || channel.is_user_modified ? 'text-red-500' : 'text-blue-600', channel.is_upcoming_product ? 'ring-2 ring-purple-500' : '']" v-model="channel.picked" @change="onPickQtyChanged(channel)" v-show="!isBlindParent(channel)">
                                <option v-for="v in getPickOptions(channel)" :key="v" :value="v">{{ v }}</option>
                              </select>
                              <!-- "↺ Live" reset: only meaningful for an already-frozen row
                                   (saved_picked_qty != null) that the user hasn't already
                                   re-touched or queued for unfreeze in this session. -->
                              <div class="mt-1 flex items-center justify-between gap-2">
                                <button
                                  type="button"
                                  v-if="channel.saved_picked_qty != null && !channel.is_user_unfreeze && !channel.is_replaced && !channel.is_manually_replaced && !channel.is_return_stock && !channel.is_onsite_adjustment"
                                  class="text-[11px] text-blue-600 underline hover:text-blue-800"
                                  :title="$t('Reset this SKU back to live Needed Qty')"
                                  @click.prevent="onResetToLiveClicked(channel)"
                                >
                                  {{ $t('↺ Live') }}
                                </button>
                                <span class="ml-auto text-[11px] font-semibold text-red-500" v-if="channel.picked_limit != null && !opsJobItem.is_ignore_limit">
                                  {{ $t('capped (:limit)', { limit: channel.picked_limit }) }}
                                </span>
                              </div>
                            </div>

                            <!-- One page: a ticked basket's count, beside Stock In. -->
                            <BasketCountInputs v-if="countsHere(channel)" compact :line="channel" :count="count" :disabled="!!countLock" />

                            <!-- Picked: the Stock In dropdown; after Stock In: what went in. -->
                            <div v-if="opsJobItem.status >= 2" class="rounded-lg px-2.5 py-1.5 ring-1" :class="opsJobItem.status == 2 ? 'bg-white ring-sky-300' : 'bg-slate-50 ring-slate-200'">
                              <div class="flex items-center justify-between">
                                <span class="text-[11px] font-semibold uppercase tracking-wide text-sky-800">{{ $t('Stock In') }}</span>
                                <span v-if="opsJobItem.status > 2" class="text-base font-bold tabular-nums" :class="[opsJobItem.status >= 2 || (channel.product && channel.product.is_available) ? (channel.refill < channel.picked ? 'text-red-500' : (channel.refill > channel.picked ? 'text-blue-500' : 'text-gray-900')) : 'text-gray-400']">
                                  {{ channel.refill }}
                                </span>
                              </div>
                              <select name="channel_refill" id="channel_refill" v-show="!isBlindParent(channel)" class="mt-1 h-10 w-full rounded-md text-base font-semibold" :class="[channel.refill < channel.picked ? 'text-red-500' : (channel.refill > channel.picked ? 'text-blue-500' : 'text-black')]" v-model="channel.refill" v-if="opsJobItem.status == 2">
                                <option v-for="v in getRefillOptions(channel)" :key="v" :value="v">{{ v }}</option>
                              </select>
                            </div>

                            <!-- The machine's count after this refill (Freezer / Citybox / VMC). -->
                            <div v-if="opsJobItem.status >= 2 && showsInventoryCount" class="flex items-center justify-between px-2.5 pt-0.5">
                              <span class="text-[11px] font-medium text-slate-500">{{ $t('In :machine after', { machine: machineLabel }) }}</span>
                              <span class="text-base font-bold tabular-nums" :class="[channel.product && channel.product.is_available ? ((opsJobItem.status == 2 && channel.refill != 0) ? 'text-blue-600' : 'text-gray-900') : 'text-gray-400']">
                                {{ Number(channel.qty) + Number(channel.refill) }}
                              </span>
                            </div>
                          </div>
                        </td>
                        <td class="whitespace-nowrap py-5 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center bg-gray-100" :class="[channel.product && channel.product.is_available ? 'text-gray-800' : 'text-gray-400']" v-if="opsJobItem.status >= 3 && hasVmcData">
                          <div class="flex flex-col space-y-1" v-if="opsJobItem.vendChannelRecord">
                            <template v-if="!channel.is_replaced">
                              <span>
                                {{ channel.vmc_before_qty }}
                              </span>
                              <span>
                                {{ (channel.vmc_after_qty - channel.vmc_before_qty) ? (channel.vmc_after_qty - channel.vmc_before_qty) : 0 }}
                              </span>
                              <span :class="[channel.virtual_is_error && !channel.is_error_settle ? 'text-red-500' : (channel.virtual_is_error && channel.is_error_settle ? 'text-blue-500' : '')]">
                                {{ channel.vmc_after_qty }}
                              </span>
                            </template>
                            <template v-else>
                              <span class="text-xs text-gray-500 italic py-2">N/A</span>
                            </template>
                          </div>
                        </td>
                        <td class="whitespace-nowrap py-5 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center text-gray-900 bg-gray-100"  v-if="opsJobItem.status >= 3 && hasVmcData">
                          <template v-if="!channel.is_replaced">
                            <button type="button" class="rounded-full bg-red-500 p-1.5 text-white shadow-sm hover:bg-red-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600"
                            @click.prevent="isErrorSettleClicked(channel)"
                            v-if="channel.virtual_is_error && !channel.is_error_settle"
                            >
                              <span class="text-white text-xs shadow-sm">
                                {{ $t('Fix?') }}
                              </span>
                            </button>

                            <div class="flex flex-col space-y-1 items-center">
                              <div
                                class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-fit bg-green-500 text-white"
                                v-if="channel.is_error_settle == 1"
                              >
                                <div class="flex flex-col">
                                    <span class="font-semibold grow-0">
                                      {{ $t('Fixed') }}
                                    </span>
                                </div>
                              </div>
                              <span class="text-xs text-gray-600" v-if="channel.is_error_settle && channel.error_settled_at_formatted">
                                {{ channel.error_settled_at_formatted }}
                              </span>
                            </div>
                          </template>
                          <template v-else>
                            <span class="text-xs text-gray-500 italic py-2">N/A</span>
                          </template>
                        </td>
                      </tr>
                      <tr
                        v-for="child in (channel.blind_children || [])"
                        :key="'bc-' + channel.id + '-' + child.child_product_id"
                        class="bg-indigo-50"
                      >
                        <td colspan="11" class="py-2.5 px-6 border-l-4 border-indigo-300">
                          <div class="flex items-center gap-3 pl-8">
                            <span class="text-indigo-400 font-bold">↳</span>
                            <img
                              v-if="child.thumbnail_url"
                              :src="child.thumbnail_url"
                              class="h-10 w-10 rounded-lg object-contain bg-white p-0.5 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition"
                              :class="[child.is_available ? '' : 'opacity-40']"
                              alt=""
                              :title="$t('Click to enlarge')"
                              @click="openImagePreview(child.thumbnail_url, productLabel(child))"
                            />
                            <div class="flex-1 text-left" :class="[child.is_available ? 'text-gray-700' : 'text-gray-400']">
                              <span class="text-xs font-semibold">{{ child.code }}</span>
                              <span class="text-xs"> — {{ child.name }}</span>
                              <span class="ml-2 inline-flex items-center rounded bg-indigo-100 px-1 py-0.5 text-[10px] font-medium text-indigo-700">{{ child.weight_pct }}%</span>
                              <span v-if="!child.is_available" class="ml-1 text-[10px] font-medium text-red-500">{{ $t('unavailable') }}</span>
                            </div>
                            <div class="flex items-center gap-2 pr-2">
                              <select
                                v-if="opsJobItem.status < 2"
                                class="rounded font-semibold text-indigo-700"
                                v-model.number="child.picked"
                                :disabled="!child.is_available"
                                @change="onChildPickChanged(channel)"
                              >
                                <option v-for="v in getChildPickOptions(channel, child)" :key="v" :value="v">{{ v }}</option>
                              </select>
                              <span v-else class="text-lg font-bold" :class="[child.is_available ? 'text-indigo-700' : 'text-gray-400']">{{ child.picked }}</span>
                            </div>
                          </div>
                        </td>
                      </tr>
                      </template>
                      <tr v-if="channels && channels.length" class="bg-gray-200 shadow-lg rounded">
                        <td class="py-6 text-sm font-bold text-center text-gray-800" colspan="1">
                          <div class="flex justify-center">
                            {{ $t('Total') }}
                          </div>
                        </td>
                        <td class="py-4 pl-3 pr-3 text-sm font-bold text-center text-gray-800">
                          <div class="flex flex-col space-y-1">
                            <span class="flex justify-between space-x-1 items-center">
                              <span class="inline-flex items-center rounded-full bg-blue-50 px-1 py-0.5 text-xs font-medium text-blue-700 ring-1 ring-inset ring-blue-700/10">{{ $t('need') }}</span>
                              {{ getSubtotalNeeded() }}/ {{ getSubtotalCapacity() }}
                            </span>
                            <span class="flex justify-between space-x-1 items-center" :class="[opsJobItem.status < 2 ? 'text-blue-700' : 'text-gray-900']">
                              <span class="inline-flex items-center rounded-full bg-blue-50 px-1 py-0.5 text-xs font-medium text-blue-700 ring-1 ring-inset ring-blue-700/10">{{ $t('picked') }}</span>
                              {{ getSubtotalPicked() }}
                            </span>
                            <span :class="[opsJobItem.status >= 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status >= 2">
                              <div class="flex justify-between space-x-1 items-center text-center">
                                <ArrowRightEndOnRectangleIcon class="w-5 h-5 text-blue-600">
                                </ArrowRightEndOnRectangleIcon>
                                <span>
                                  {{ getSubtotalRefill() }}
                                </span>
                              </div>
                            </span>
                            <span :class="[opsJobItem.status >= 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status >= 2">
                              <div class="flex justify-between space-x-1 items-center text-center">
                                <span class="inline-flex items-center rounded-full bg-blue-50 px-1 py-0.5 text-xs font-medium text-blue-700 ring-1 ring-inset ring-blue-700/10">{{ machineLabel }}</span>
                                <span>
                                  {{ getSubtotalVMCInventoryCount() }}
                                </span>
                              </div>
                            </span>
                          </div>
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800" v-if="opsJobItem.status >= 3 && hasVmcData">
                          <div class="flex flex-col space-y-1" >
                            <span>
                              {{ getSubtotalVMCBeforeQty() }}
                            </span>
                            <span>
                              {{ getSubtotalVMCQty() }}
                            </span>
                            <span>
                              {{ getSubtotalVMCAfterQty() }}
                            </span>
                          </div>
                        </td>
                        <td v-if="opsJobItem.status >= 3 && hasVmcData"></td>
                      </tr>
                      <!-- Add Channel row (mobile) — pending status, no stock action, channels exist in mapping -->
                      <tr v-if="opsJobItem.status == 1 && !opsJobItem.stock_action_type && availableChannels.length > 0">
                        <td colspan="10" class="py-3 px-4 bg-gray-50 border-t border-dashed border-gray-300">
                          <div v-if="!showAddChannel" class="flex justify-start">
                            <button
                              type="button"
                              class="inline-flex items-center space-x-1 rounded-md bg-white px-3 py-1.5 text-sm font-medium text-gray-700 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50"
                              @click="openAddChannel"
                            >
                              <PlusCircleIcon class="w-5 h-5 text-blue-500" />
                              <span>{{ $t('Add New SKU') }}</span>
                            </button>
                          </div>
                          <div v-else ref="addChannelFormRefMobile" class="flex flex-col space-y-3">
                            <div class="flex flex-wrap gap-3 items-center justify-center">
                              <!-- New channel selector -->
                              <select
                                v-model="newChannelCode"
                                class="rounded border-gray-300 text-sm"
                              >
                                <option :value="null">{{ $t('— New SKU —') }}</option>
                                <option v-for="ch in availableChannels" :key="ch.channel_code" :value="ch.channel_code">
                                  #{{ ch.channel_code }}{{ ch.product ? ' — ' + ch.product.name : '' }}
                                </option>
                              </select>
                              <!-- Product preview -->
                              <div v-if="selectedNewChannel && selectedNewChannel.product" class="flex items-center space-x-2">
                                <img
                                  v-if="selectedNewChannel.product.thumbnail"
                                  :src="selectedNewChannel.product.thumbnail.full_url"
                                  class="h-10 w-10 rounded-lg object-contain bg-white p-0.5 ring-1 ring-gray-200 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition"
                                  alt=""
                                  :title="$t('Click to enlarge')"
                                  @click="openImagePreview(selectedNewChannel.product.thumbnail.full_url, productLabel(selectedNewChannel.product))"
                                />
                                <span class="text-xs font-medium text-gray-700">{{ selectedNewChannel.product.name }}</span>
                              </div>
                              <!-- To Pick Qty -->
                              <div class="flex items-center space-x-1">
                                <span class="text-xs text-gray-500">{{ $t('Pick Qty:') }}</span>
                                <select v-model="newChannelPickedQty" class="rounded border-gray-300 text-sm">
                                  <option v-for="n in 31" :key="n - 1" :value="n - 1">{{ n - 1 }}</option>
                                </select>
                              </div>
                            </div>
                            <!-- Channel to be Replaced (optional) -->
                            <div ref="replaceRowRefMobile" class="flex flex-wrap gap-2 items-center justify-center border border-dashed border-orange-300 rounded-md px-3 py-2 bg-orange-50">
                              <span class="text-xs text-orange-700 font-medium whitespace-nowrap">{{ $t('To replace current # (optional):') }}</span>
                              <select v-model="replaceChannelId" class="rounded border-orange-300 text-sm text-orange-700">
                                <option :value="null">{{ $t('— None —') }}</option>
                                <option v-for="ch in channels.filter(c => !c.is_manually_replaced && !c.replaces_channel_id)" :key="ch.id" :value="ch.id">
                                  #{{ ch.code }}{{ ch.product ? ' — ' + ch.product.name : '' }}
                                </option>
                              </select>
                            </div>
                            <div class="flex justify-center space-x-2">
                              <button
                                type="button"
                                class="rounded-md bg-blue-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-blue-600"
                                @click="onAddChannel"
                              >
                                {{ $t('Add') }}
                              </button>
                              <button
                                type="button"
                                class="rounded-md bg-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-300"
                                @click="showAddChannel = false; newChannelCode = null; newChannelPickedQty = 5; replaceChannelId = null"
                              >
                                {{ $t('Cancel') }}
                              </button>
                            </div>
                          </div>
                        </td>
                      </tr>
                    </tbody>
                  </table>

                  <!-- desktop view -->
                  <table class="hidden md:table min-w-full divide-y divide-gray-300">
                    <thead class="bg-gray-50">
                      <tr v-if="opsJobItem.status >= 3 && hasVmcData">
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" colspan="7">
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" colspan="4">
                          <div class="flex flex-col space-y-1 items-center">
                            <span>
                              {{ $t('From :machine', { machine: machineLabel }) }}
                            </span>
                            <div
                              class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit"
                              :class="[opsJobItem.vendChannelRecord ? 'bg-green-500' : 'bg-red-500']"
                            >
                              <div class="flex flex-col font-semibold grow-0">
                                <span v-if="opsJobItem.vendChannelRecord">
                                (B) {{ opsJobItem.vendChannelRecord.before_date_created_at_formatted }}
                                </span>
                                <span v-else>
                                {{ $t('Not Detected') }}
                                </span>
                              </div>
                            </div>
                            <div
                              class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit"
                              :class="[opsJobItem.vendChannelRecord ? 'bg-green-500' : 'bg-red-500']"
                              v-if="opsJobItem.vendChannelRecord && opsJobItem.vendChannelRecord.after_data_created_at"
                            >
                              <div class="flex flex-col font-semibold grow-0">
                                (A) {{ opsJobItem.vendChannelRecord.after_data_created_at_formatted }}
                              </div>
                            </div>
                          </div>
                        </th>
                      </tr>
                      <tr>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          #
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          {{ $t('Image') }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2 bg-sky-50" v-if="showsTaskColumn">
                          {{ $t('Driver tasks') }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          {{ $t('Product / Price') }}<template v-if="referencePriceType"> ({{ referencePriceType }})</template>
                        </th>
                        <template v-if="showsResultColumns">
                          <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">{{ $t('Count diff') }}</th>
                          <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">{{ $t('Removed') }}</th>
                          <th v-if="!onePage" scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">{{ $t('Total adj.') }}</th>
                        </template>
                        <template v-if="onePageCounting">
                          <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-indigo-50 py-3.5 px-2 text-center text-xs font-semibold text-gray-900">{{ $t('Stock-Take Qty') }}</th>
                          <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-red-50 py-3.5 px-2 text-center text-xs font-semibold text-gray-900">
                            <div>{{ $t('Removed') }}</div>
                            <div class="font-normal text-gray-600">{{ $t('Expired / defect') }}</div>
                          </th>
                        </template>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2">
                          {{ $t('Needed Qty/ Capacity') }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status < 2 ? 'text-blue-700' : 'text-gray-900']">
                          {{ $t('To Pick Qty') }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status >= 2">
                          <div class="flex flex-col space-y-1">
                            <span>
                              {{ $t('Stock In') }}
                            </span>
                            <span>
                              <div
                                class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit bg-green-500"
                                v-if="opsJobItem.completed_at"
                              >
                                <div class="flex flex-col font-semibold grow-0">
                                  {{ opsJobItem.completed_at }}
                                </div>
                              </div>
                            </span>
                          </div>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-50 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status >= 2 && showsInventoryCount">
                          {{ $t(':machine Inventory Count', { machine: machineLabel }) }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          <div class="flex flex-col space-y-1">
                            <span>
                              {{ $t('Before Refill') }}
                            </span>
                            <!-- <div
                              class="inline-flex justify-center items-center rounded px-0.5 py-0.5 text-xs font-medium border w-xs bg-green-500 text-white w-fit"
                              v-if="opsJobItem.vendChannelRecord && opsJobItem.vendChannelRecord.before_data_created_at"
                            >
                              <div class="flex flex-col">
                                  <span class="font-semibold grow-0">
                                    {{ opsJobItem.vendChannelRecord.before_date_created_at_formatted }}
                                  </span>
                              </div>
                            </div> -->
                          </div>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          {{ $t('Stock In') }}
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          <div>
                            <span>
                              {{ $t('After Refill') }}
                            </span>
                            <!-- <div
                              class="inline-flex justify-center items-center rounded px-0.5 py-0.5 text-xs font-medium border w-xs bg-green-500 text-white w-fit"
                              v-if="opsJobItem.vendChannelRecord && opsJobItem.vendChannelRecord.after_data_created_at"
                            >
                              <div class="flex flex-col">
                                  <span class="font-semibold grow-0">
                                    {{ opsJobItem.vendChannelRecord.after_data_created_at_formatted }}
                                  </span>
                              </div>
                            </div> -->
                          </div>
                        </th>
                        <th scope="col" class="sticky top-0 z-10 border-b border-gray-300 bg-gray-200 bg-opacity-75 py-3.5 pl-3 pr-3 text-center text-xs font-semibold text-gray-900 backdrop-blur-3xl backdrop-filter sm:pl-2 lg:pl-2" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status > 2 && hasVmcData">
                          {{ $t(':machine Inventory Not Tally, Fixed?', { machine: machineLabel }) }}
                        </th>
                      </tr>
                    </thead>
                    <tbody class="bg-white">
                      <template v-for="(channel, channelIndex) in channels" :key="channel.id">
                      <!-- Smart Chiller: a bold divider where the layer changes (hundreds digit of the code),
                           so the driver reads the pick list rack by rack. Vending rows are unchanged. -->
                      <!-- Smart Freezer / CityBox chiller, Pending: the SKUs ticked for stock-take sit last, picked last. -->
                      <tr v-if="pickLastDividerBefore(channelIndex)" class="bg-violet-50">
                        <td colspan="12" class="border-t-4 border-violet-400 px-4 py-2 text-left sm:pl-6">
                          <div class="text-[11px] font-bold uppercase tracking-wider text-violet-800">
                            {{ $t('Pick last · Stock-take') }}
                            <span class="ml-1 font-medium normal-case tracking-normal text-violet-600">{{ $tc(':count SKU|:count SKUs', pickLastIds.size) }}</span>
                          </div>
                          <div class="text-xs text-violet-700">{{ $t('Pick these last, so they sit on top for the stock-take on site.') }}</div>
                        </td>
                      </tr>
                      <!-- Smart Freezer, one page: the basket's box — a gap, its head with the one tick, then its SKUs. -->
                      <template v-if="basketHeadBefore(channelIndex)">
                        <tr v-if="channelIndex > 0" aria-hidden="true"><td colspan="15" class="h-3 bg-white p-0"></td></tr>
                        <tr :class="[basketColoursOf(channel).head, basketColoursOf(channel).border, 'border-x-[3px] border-t-[3px]']">
                          <td colspan="15" class="px-3 py-2">
                            <BasketHead
                              :basket="basketOf(placeOf(channel))"
                              :skus="basketSkuCount(basketOf(placeOf(channel)))"
                              :stage="basketStage"
                              :ticked="tickedBaskets.has(basketOf(placeOf(channel)))"
                              :on-site="onSiteBaskets.has(basketOf(placeOf(channel)))"
                              :by-system="systemBaskets.has(basketOf(placeOf(channel)))"
                              :editable="canToggleBaskets"
                              :busy="basketBusy"
                              :last="basketLastDone(basketOf(placeOf(channel)))"
                              :colours="basketColoursOf(channel)"
                              @toggle="on => onBasketToggled(basketOf(placeOf(channel)), on)"
                            />
                          </td>
                        </tr>
                      </template>
                      <tr v-if="layerDividerBefore(channelIndex)" class="bg-indigo-50">
                        <td colspan="12" class="border-t-4 border-indigo-400 py-1.5 pl-4 sm:pl-6 text-left text-[11px] font-bold uppercase tracking-wider text-indigo-800">
                          {{ $t('Layer :layer', { layer: layerOf(placeOf(channel)) }) }}
                          <span class="ml-2 font-medium normal-case tracking-normal text-indigo-600">{{ $tc(':count SKU|:count SKUs', layerSkuCount(channel)) }}</span>
                        </td>
                      </tr>
                      <tr :class="[basketRowClass(channelIndex), channel.is_replaced ? ('bg-red-50 border-t-2 border-r-2 border-l-2 border-dashed border-gray-400 ' + (channels[channelIndex + 1] && channels[channelIndex + 1].is_upcoming_product && channels[channelIndex + 1].vend_channel_id == channel.vend_channel_id ? '' : 'border-b-2')) : (channel.is_upcoming_product ? ('border-b-2 border-r-2 border-l-2 border-dashed border-gray-400 ' + (channels[channelIndex - 1] && channels[channelIndex - 1].is_replaced && channels[channelIndex - 1].vend_channel_id == channel.vend_channel_id ? '' : 'border-t-2')) : (channel.is_manually_replaced ? 'bg-orange-50 border-2 border-dashed border-orange-300' + (channels[channelIndex + 1] && channels[channelIndex + 1].replaces_channel_id == channel.id ? ' border-b-0' : '') : (channel.replaces_channel_id ? 'border-2 border-dashed border-orange-300 border-t-0' : (channelIndex % 2 === 0 || basketRowClass(channelIndex) ? undefined : 'bg-gray-50')))), isBlindParent(channel) ? '!bg-indigo-50 border-t-2 border-indigo-300' : '']">
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-semibold sm:pl-6 text-center text-gray-800" :class="[isBlindParent(channel) ? 'border-l-4 border-indigo-400' : '']">
                          <div class="flex flex-col items-center space-y-1">
                            <span>{{ placeOf(channel) }}</span>
                            <span v-if="channel.was_place" class="inline-flex items-center whitespace-nowrap rounded bg-amber-100 px-1 py-0.5 text-[10px] font-bold text-amber-800 ring-1 ring-inset ring-amber-700/20" :title="$t('Moves here from :code in the new mapping', { code: channel.was_place })">{{ $t('was #:code', { code: channel.was_place }) }}</span>
                            <SlotPlaceChip v-if="onePage && (!channel.is_upcoming_product || channel.place_in_new_layout)" :layout="placeLayoutOf(channel)" :code="placeOf(channel)" />
                            <span v-if="channel.is_upcoming_product" class="inline-flex items-center rounded bg-purple-100 px-1 py-0.5 text-[10px] font-bold text-purple-700 ring-1 ring-inset ring-purple-700/10">{{ $t('Upcoming') }}</span>
                            <span v-if="channel.is_replaced" class="inline-flex items-center rounded bg-gray-100 px-1 py-0.5 text-[10px] font-bold text-gray-700 ring-1 ring-inset ring-gray-700/10">{{ $t('Current') }}</span>
                            <span v-if="channel.is_manually_replaced" class="inline-flex items-center rounded bg-orange-100 px-1 py-0.5 text-[10px] font-bold text-orange-700 ring-1 ring-inset ring-orange-700/10">{{ $t('Current') }}</span>
                            <span v-if="channel.replaces_channel_id" class="inline-flex items-center rounded bg-green-100 px-1 py-0.5 text-[10px] font-bold text-green-700 ring-1 ring-inset ring-green-700/10">{{ $t('To Be') }}</span>
                          </div>
                        </td>
                        <td class="whitespace-nowrap text-sm  font-semibold text-gray-800 text-center">
                          <div class="flex justify-center items-center" >
                            <img class="h-20 w-20 min-w-20 min-h-20 rounded-lg object-contain bg-white border border-gray-200 p-1 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition" :src="channel.product.thumbnail.full_url" alt="" :title="$t('Click to enlarge')" v-if="channel.product && channel.product.thumbnail" :class="[channel.product && channel.product.is_available ? '' : 'opacity-50']" @click="openImagePreview(channel.product.thumbnail.full_url, productLabel(channel.product))"/>
                          </div>
                        </td>
                        <td class="py-4 px-3 text-sm text-left bg-sky-50/40" v-if="showsTaskColumn">
                          <DriverTaskBoxes v-if="!channel.is_upcoming_product" :channel="channel" :editable="canEditTasks" :last="freezerStockTake?.last_done?.[channel.ops_job_item_channel_id]" @toggle="onTaskToggled" />
                        </td>
                        <td class="py-4 text-sm font-semibold text-center" :class="[(channel.product && channel.product.is_available) ? 'text-gray-800' : 'text-gray-400']">
                          <span v-if="channel.product">
                            <span v-if="channel.product && channel.product.code">
                              {{ channel.product.code }}
                            </span>
                            <span class="break-normal text-xs" v-if="channel.product && channel.product.name">
                              <br> {{ channel.product.name }}
                            </span>
                            <span class="block mt-1.5 text-xs font-semibold text-emerald-700" v-if="channel.ref_price != null">
                              {{ formatPrice(channel.ref_price) }}
                            </span>
                          </span>
                          <div v-if="isBlindParent(channel)" class="mt-1.5 flex justify-center">
                            <span class="inline-flex items-center gap-1 rounded-full bg-indigo-600 px-2 py-0.5 text-[10px] font-semibold text-white shadow-sm">
                              {{ $t('Blind housing') }}
                            </span>
                          </div>
                        </td>
                        <template v-if="showsResultColumns">
                          <td class="whitespace-nowrap py-4 px-3 text-sm font-bold text-center" :class="adjClass(channel.stocktake_count_diff)">
                            {{ channel.stocktake_count_diff == null ? '—' : signed(channel.stocktake_count_diff) }}
                            <!-- The office sees which SKUs the driver added on site (Brian, 2026-12-02). -->
                            <div v-if="channel.task_added_on_site && channel.stocktake_total_adjustment != null" class="mt-0.5 text-[10px] font-semibold text-sky-700">{{ $t('Added on site') }}</div>
                          </td>
                          <td class="whitespace-nowrap py-4 px-3 text-sm font-bold text-center" :class="channel.stocktake_removed_qty ? 'text-red-600' : 'text-gray-800'">{{ channel.stocktake_removed_qty == null ? '—' : channel.stocktake_removed_qty }}</td>
                          <td v-if="!onePage" class="whitespace-nowrap py-4 px-3 text-sm font-bold text-center" :class="adjClass(channel.stocktake_total_adjustment)">{{ channel.stocktake_total_adjustment == null ? '—' : signed(channel.stocktake_total_adjustment) }}</td>
                        </template>
                        <template v-if="onePageCounting">
                          <BasketCountInputs v-if="countsHere(channel)" :line="channel" :count="count" :disabled="!!countLock" />
                          <template v-else>
                            <td class="px-2 py-4 text-center text-sm text-gray-400">—</td>
                            <td class="px-2 py-4 text-center text-sm text-gray-400">—</td>
                          </template>
                        </template>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center" :class="[channel.is_replaced ? 'line-through text-gray-400' : (channel.product && channel.product.is_available ? 'text-gray-800' : 'text-gray-400')]">
                          <template v-if="channel.capacity > 0">
                            {{ channel.capacity - baseQty(channel) }}/ {{ channel.capacity }}
                          </template>
                          <template v-else>
                            <div class="flex items-center justify-center space-x-1">
                              <span class="inline-flex items-center rounded-full bg-green-50 px-1 py-0.5 text-xs font-medium text-green-700 ring-1 ring-inset ring-green-700/10">{{ $t('New') }}</span>
                              <button type="button" @click.prevent="onDeleteChannel(channel)" v-if="opsJobItem.status == 1 && !opsJobItem.stock_action_type" class="text-red-500 hover:text-red-700" :title="$t('Remove Channel')">
                                <TrashIcon class="w-4 h-4" />
                              </button>
                            </div>
                          </template>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center" v-if="opsJobItem.status > 1" :class="[opsJobItem.status >= 2 || (channel.product && channel.product.is_available) ? ((channel.before_picked != null && channel.picked < (channel.capacity - channel.before_picked)) ? 'text-red-500' : ((channel.picked > (channel.capacity - channel.before_picked)) ? 'text-sky-600' : 'text-gray-900')) : 'text-gray-400']">
                          <div class="flex flex-col space-y-1 items-center">
                            <span>
                              {{ channel.picked }}
                            </span>
                            <span class="text-xs text-red-500" v-if="!channel.is_replaced && channel.picked_limit != null && !opsJobItem.is_ignore_limit">
                              {{ $t('capped (:limit)', { limit: channel.picked_limit }) }}
                            </span>
                          </div>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium sm:pl-6 text-center" :class="[opsJobItem.status < 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status < 2">
                          <div class="flex flex-col items-center justify-center">
                            <div v-if="channel.is_replaced" class="text-xs text-gray-500 italic py-2">
                               N/A
                            </div>
                            <select v-else-if="channel.is_manually_replaced" name="channel_picked" id="channel_picked_manually_replaced" class="rounded w-fit text-orange-600" v-model="channel.picked" @change="onPickQtyChanged(channel)">
                              <option v-for="n in channel.qty + 1" :key="n - 1" :value="n - 1">{{ n - 1 }}</option>
                            </select>
                            <select v-else-if="channel.is_return_stock || channel.is_onsite_adjustment" name="channel_picked" :id="channel.is_onsite_adjustment ? 'channel_picked_onsite' : 'channel_picked_return'" class="rounded w-fit" :class="channel.is_onsite_adjustment ? 'text-teal-600' : 'text-orange-600'" v-model="channel.picked" @change="onPickQtyChanged(channel)">
                              <option v-for="n in channel.qty + 1" :key="-(n-1)" :value="-(n-1)">{{ -(n-1) }}</option>
                            </select>
                            <select v-else name="channel_picked" id="channel_picked" class="rounded w-fit" :class="[(channel.saved_picked_qty != null && !channel.is_user_unfreeze) || channel.is_user_modified ? 'text-red-500 font-semibold' : 'text-blue-600', channel.is_upcoming_product ? 'ring-2 ring-purple-500' : '']" v-model="channel.picked" @change="onPickQtyChanged(channel)" v-show="!isBlindParent(channel)" v-if="opsJobItem.status < 2">
                              <option v-for="v in getPickOptions(channel)" :key="v" :value="v">{{ v }}</option>
                            </select>
                            <!-- "↺ Live" reset: only meaningful for an already-frozen row
                                 (saved_picked_qty != null) that the user hasn't already
                                 re-touched or queued for unfreeze in this session. -->
                            <button
                              type="button"
                              v-if="opsJobItem.status < 2 && channel.saved_picked_qty != null && !channel.is_user_unfreeze && !channel.is_replaced && !channel.is_manually_replaced && !channel.is_return_stock && !channel.is_onsite_adjustment"
                              class="text-[10px] text-blue-600 hover:text-blue-800 underline mt-1"
                              :title="$t('Reset this SKU back to live Needed Qty')"
                              @click.prevent="onResetToLiveClicked(channel)"
                            >
                              {{ $t('↺ Live') }}
                            </button>
                            <span class="text-xs text-red-500" v-if="channel.picked_limit != null && !opsJobItem.is_ignore_limit">
                              {{ $t('capped (:limit)', { limit: channel.picked_limit }) }}
                            </span>
                          </div>
                        </td>

                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-medium sm:pl-6 text-center" :class="[opsJobItem.status == 2 ? 'text-blue-700' : 'text-gray-900']" v-if="opsJobItem.status >= 2">
                          <select v-if="opsJobItem.status >= 2 && opsJobItem.status < 3" name="channel_refill" id="channel_refill" v-show="!isBlindParent(channel)" class="rounded" :class="[channel.refill < channel.picked ? 'text-red-500' : (channel.refill > channel.picked ? 'text-blue-500' : 'text-black')]" v-model="channel.refill">
                            <option v-for="v in getRefillOptions(channel)" :key="v" :value="v">{{ v }}</option>
                          </select>

                          <span v-else-if="opsJobItem.status > 2" :class="[opsJobItem.status >= 2 || (channel.product && channel.product.is_available) ? (channel.refill < channel.picked ? 'text-red-500' : (channel.refill > channel.picked ? 'text-blue-500' : 'text-black')) : 'text-gray-400']">
                            {{ channel.refill }}
                          </span>
                        </td>
                        <td
                          class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center" :class="[opsJobItem.status >= 2 || (channel.product && channel.product.is_available) ? 'text-gray-800' : 'text-gray-400']" v-if="opsJobItem.status >= 2 && showsInventoryCount"
                          >
                          <span :class="[(opsJobItem.status == 2 && channel.refill != 0) ? 'font-bold text-blue-600 transition-colors duration-300' : 'transition-colors duration-300']">
                            {{ Number(channel.qty) + Number(channel.refill) }}
                          </span>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center bg-gray-100" :class="[channel.product && channel.product.is_available ? 'text-gray-800' : 'text-gray-400']" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          <span v-if="!channel.is_replaced">{{ channel.vmc_before_qty }}</span>
                          <span v-else class="text-xs text-gray-500 italic">N/A</span>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center bg-gray-100" :class="[channel.product && channel.product.is_available ? 'text-gray-800' : 'text-gray-400']" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          <span v-if="!channel.is_replaced">{{ (channel.vmc_after_qty - channel.vmc_before_qty) ? (channel.vmc_after_qty - channel.vmc_before_qty) : 0 }}</span>
                          <span v-else class="text-xs text-gray-500 italic">N/A</span>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center bg-gray-100" :class="[channel.product && channel.product.is_available ? 'text-gray-800' : 'text-gray-400']" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          <template v-if="!channel.is_replaced">
                            <span :class="[channel.virtual_is_error && !channel.is_error_settle ? 'text-red-500' : (channel.virtual_is_error && channel.is_error_settle ? 'text-blue-500' : '')]">
                              {{ channel.vmc_after_qty }}
                            </span>
                          </template>
                          <template v-else>
                            <span class="text-xs text-gray-500 italic">N/A</span>
                          </template>
                        </td>
                        <td class="whitespace-nowrap py-4 pl-4 pr-3 text-sm font-bold sm:pl-6 text-center text-gray-900 bg-gray-100"  v-if="opsJobItem.status >= 3 && hasVmcData">
                          <template v-if="!channel.is_replaced">
                            <button type="button" class="rounded-full bg-red-500 p-1.5 text-white shadow-sm hover:bg-red-400 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600"
                            @click.prevent="isErrorSettleClicked(channel)"
                            v-if="channel.virtual_is_error && !channel.is_error_settle"
                            >
                              <span class="text-white text-xs shadow-sm">
                                {{ $t('Fix?') }}
                              </span>
                            </button>

                            <div class="flex flex-col space-y-1 items-center">
                              <div
                                class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-fit bg-green-500 text-white"
                                v-if="channel.is_error_settle == 1"
                              >
                                <div class="flex flex-col">
                                    <span class="font-semibold grow-0">
                                      {{ $t('Fixed') }}
                                    </span>
                                </div>
                              </div>
                              <span class="text-xs text-gray-600" v-if="channel.is_error_settle && channel.error_settled_at_formatted">
                                {{ channel.error_settled_at_formatted }}
                              </span>
                            </div>
                          </template>
                          <template v-else>
                            <span class="text-xs text-gray-500 italic">N/A</span>
                          </template>
                        </td>
                      </tr>
                      <tr
                        v-for="(child, ci) in (channel.blind_children || [])"
                        :key="'bc-' + channel.id + '-' + child.child_product_id"
                        class="bg-indigo-50 hover:bg-indigo-100/70 transition-colors"
                        :class="[ci === (channel.blind_children.length - 1) ? 'border-b-2 border-indigo-200' : '']"
                      >
                        <td :colspan="4 + leadExtraCols" class="py-2 px-6 border-l-4 border-indigo-400">
                          <div class="flex items-center gap-3 pl-8">
                            <span class="text-indigo-300 font-bold text-lg leading-none">&#8627;</span>
                            <img
                              v-if="child.thumbnail_url"
                              :src="child.thumbnail_url"
                              class="h-11 w-11 rounded-xl object-contain bg-white p-0.5 ring-1 ring-indigo-200 shadow-sm cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition"
                              :class="[child.is_available ? '' : 'opacity-40 grayscale']"
                              alt=""
                              :title="$t('Click to enlarge')"
                              @click="openImagePreview(child.thumbnail_url, productLabel(child))"
                            />
                            <div class="text-left leading-tight" :class="[child.is_available ? 'text-gray-700' : 'text-gray-400']">
                              <div class="flex items-center gap-2">
                                <span class="text-sm font-semibold">{{ child.code }}</span>
                                <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">{{ child.weight_pct }}%</span>
                                <span v-if="!child.is_available" class="inline-flex items-center rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold text-red-600 ring-1 ring-inset ring-red-200">{{ $t('unavailable') }}</span>
                                <span v-if="!opsJobItem.is_ignore_limit && child.cap != null" class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-600 ring-1 ring-inset ring-amber-200">{{ $t('capped (:limit)', { limit: child.cap }) }}</span>
                              </div>
                              <div class="text-xs text-gray-500">{{ child.name }}</div>
                            </div>
                          </div>
                        </td>
                        <td class="py-2 pl-3 pr-3 text-center">
                          <select
                            v-if="opsJobItem.status < 2"
                            class="rounded-md border-gray-300 font-semibold text-indigo-700 shadow-sm focus:border-indigo-400 focus:ring-indigo-400"
                            v-model.number="child.picked"
                            :disabled="!child.is_available"
                            @change="onChildPickChanged(channel)"
                          >
                            <option v-for="v in getChildPickOptions(channel, child)" :key="v" :value="v">{{ v }}</option>
                          </select>
                          <span v-else class="text-lg font-bold" :class="[child.is_available ? 'text-indigo-700' : 'text-gray-300']">{{ child.picked }}</span>
                        </td>
                        <td v-if="opsJobItem.status >= 2" class="py-2 pl-3 pr-3 text-center">
                          <select
                            v-if="opsJobItem.status == 2"
                            class="rounded-md border-gray-300 font-semibold text-indigo-700 shadow-sm focus:border-indigo-400 focus:ring-indigo-400"
                            v-model.number="child.refill"
                            :disabled="!child.is_available"
                            @change="onChildRefillChanged(channel)"
                          >
                            <option v-for="v in getChildRefillOptions(channel, child)" :key="v" :value="v">{{ v }}</option>
                          </select>
                          <span v-else class="text-lg font-bold" :class="[child.is_available ? 'text-indigo-700' : 'text-gray-300']">{{ child.refill }}</span>
                        </td>
                        <!-- VMC Inventory Count column: kept at the parent/slot level,
                             so the flavour cell is empty (just carries the group highlight). -->
                        <td v-if="opsJobItem.status >= 2 && showsInventoryCount" class="py-2"></td>
                      </tr>
                      </template>
                      <tr v-if="channels && channels.length" class="bg-gray-200 shadow-lg rounded">
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" :colspan="3 + leadExtraCols">
                          <div class="flex flex-col space-y-2">
                            <span>
                              {{ $t('Total Qty') }}
                            </span>
                            <span>
                              {{ $t('Stock Value') }}
                            </span>
                          </div>
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top">
                          {{ getSubtotalNeeded() }}/ {{ getSubtotalCapacity() }}
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top">
                          <div class="flex flex-col space-y-2">
                            <span>
                              {{ getSubtotalPicked() }}
                            </span>
                            <span>
                              {{ operatorCountry.currency_symbol }}{{ getSubtotalPickedAmount().toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
                            </span>
                          </div>
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" v-if="opsJobItem.status >= 2">
                          <div class="flex flex-col space-y-2">
                            <span>
                              {{ getSubtotalRefill() }}
                            </span>
                            <span>
                              {{ operatorCountry.currency_symbol }}{{ getSubtotalRefillAmount().toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
                            </span>
                          </div>
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" v-if="opsJobItem.status >= 2 && showsInventoryCount">
                          {{ getSubtotalVMCInventoryCount() }}
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          {{ getSubtotalVMCBeforeQty() }}
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          {{ getSubtotalVMCQty() }}
                        </td>
                        <td class="py-4 text-sm font-bold text-center text-gray-800 align-top" v-if="opsJobItem.status >= 3 && opsJobItem.vendChannelRecord && hasVmcData">
                          {{ getSubtotalVMCAfterQty() }}
                        </td>
                        <td v-if="opsJobItem.status >= 3 && hasVmcData"></td>
                      </tr>
                      <!-- Add Channel row (desktop) — pending status, no stock action, unmapped channels available -->
                      <tr v-if="opsJobItem.status == 1 && !opsJobItem.stock_action_type && availableChannels.length > 0">
                        <td colspan="15" class="py-3 px-4 bg-gray-50 border-t border-dashed border-gray-300">
                          <div v-if="!showAddChannel" class="flex justify-start">
                            <button
                              type="button"
                              class="inline-flex items-center space-x-1 rounded-md bg-white px-3 py-1.5 text-sm font-medium text-gray-700 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50"
                              @click="openAddChannel"
                            >
                              <PlusCircleIcon class="w-5 h-5 text-blue-500" />
                              <span>{{ $t('Add New SKU') }}</span>
                            </button>
                          </div>
                          <div v-else ref="addChannelFormRefDesktop" class="flex flex-col gap-3">
                            <!-- Row 1: new channel selector + product preview + pick qty + actions -->
                            <div class="flex flex-wrap gap-4 items-center">
                              <select
                                v-model="newChannelCode"
                                class="rounded border-gray-300 text-sm"
                              >
                                <option :value="null">{{ $t('— New SKU —') }}</option>
                                <option v-for="ch in availableChannels" :key="ch.channel_code" :value="ch.channel_code">
                                  #{{ ch.channel_code }}{{ ch.product ? ' — ' + ch.product.name : '' }}
                                </option>
                              </select>
                              <!-- Product preview -->
                              <div v-if="selectedNewChannel && selectedNewChannel.product" class="flex items-center space-x-2">
                                <img
                                  v-if="selectedNewChannel.product.thumbnail"
                                  :src="selectedNewChannel.product.thumbnail.full_url"
                                  class="h-12 w-12 rounded-lg object-contain bg-white p-0.5 ring-1 ring-gray-200 cursor-zoom-in hover:ring-2 hover:ring-indigo-400 transition"
                                  alt=""
                                  :title="$t('Click to enlarge')"
                                  @click="openImagePreview(selectedNewChannel.product.thumbnail.full_url, productLabel(selectedNewChannel.product))"
                                />
                                <span class="text-sm font-medium text-gray-700">{{ selectedNewChannel.product.name }}</span>
                              </div>
                              <!-- To Pick Qty -->
                              <div class="flex items-center space-x-2">
                                <span class="text-sm text-gray-500">{{ $t('Pick Qty:') }}</span>
                                <select v-model="newChannelPickedQty" class="rounded border-gray-300 text-sm">
                                  <option v-for="n in 31" :key="n - 1" :value="n - 1">{{ n - 1 }}</option>
                                </select>
                              </div>
                              <button
                                type="button"
                                class="rounded-md bg-blue-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-blue-600"
                                @click="onAddChannel"
                              >
                                {{ $t('Add') }}
                              </button>
                              <button
                                type="button"
                                class="rounded-md bg-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-300"
                                @click="showAddChannel = false; newChannelCode = null; newChannelPickedQty = 5; replaceChannelId = null"
                              >
                                {{ $t('Cancel') }}
                              </button>
                            </div>
                            <!-- Row 2: Channel to be Replaced (optional) -->
                            <div ref="replaceRowRefDesktop" class="flex flex-wrap gap-2 items-center border border-dashed border-orange-300 rounded-md px-3 py-2 bg-orange-50 w-fit">
                              <span class="text-sm text-orange-700 font-medium">{{ $t('To replace current #') }} <span class="font-normal text-orange-500">{{ $t('(optional)') }}</span>:</span>
                              <select v-model="replaceChannelId" class="rounded border-orange-300 text-sm text-orange-700">
                                <option :value="null">{{ $t('— None —') }}</option>
                                <option v-for="ch in channels.filter(c => !c.is_manually_replaced && !c.replaces_channel_id)" :key="ch.id" :value="ch.id">
                                  #{{ ch.code }}{{ ch.product ? ' — ' + ch.product.name : '' }}
                                </option>
                              </select>
                              <span v-if="replaceChannelId" class="text-xs text-orange-600 italic">{{ $t('Pick qty for that channel will default to 0') }}</span>
                            </div>
                          </div>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>

          <!-- Cash rows: hidden for CityBox chillers and Smart Freezers — both cashless (QR / card). The chiller is settled through
               their gateway; the JV holds the books (design §6c.4). One flag, no per-field v-if sprawl.
               Stock Out (sales since the last refill) shows on every machine kind (Brian, 2026-12-04: drivers' commission). -->
          <div class="px-2 pt-3 border-b mb-2 border-gray-100 text-left" v-if="showsCash || opsJobItem.status > 2">
            <dl class="divide-y divide-gray-100">
              <div class="flex justify-between" v-if="showsCash">
                <div class="flex flex-col md:flex-row md:items-center px-4 py-3 sm:grid sm:grid-cols-3 sm:gap-4 sm:px-0" v-if="opsJobItem.status >= 2">
                  <dt class="text-sm font-medium leading-6 text-gray-900">
                    {{ $t('Cash Collected (Machine)') }}
                    <span class="text-red-500">*</span>
                  </dt>
                  <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                    <div class="flex space-x-2">
                      <FormInput inputType="text" v-model="form.cash_amount" class="text-center" :disabled="opsJobItem.status > 3 || opsJobItem.is_cash_collected">
                      </FormInput>
                    </div>
                  </dd>
                  <dt class="text-sm font-medium leading-6 text-gray-900">
                    {{ $t('CashAmt$ (VMC)') }}
                    <span class="text-red-500">*</span>
                  </dt>
                  <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                    <div class="flex space-x-2">
                      <FormInput inputType="text" v-model="form.temp_cash_amount_from_vmc" class="text-center" :disabled="opsJobItem.status > 3 || opsJobItem.is_cash_collected">
                      </FormInput>
                    </div>
                  </dd>
                  <dt class="text-sm font-medium leading-6 text-gray-900">
                    {{ $t('Cash Adjustment') }}
                  </dt>
                  <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                    <div class="flex space-x-2">
                      <span class="py-2 px-1" :class="[(form.cash_amount - form.temp_cash_amount_from_vmc) == 0 ? 'text-green-600' : ((form.cash_amount - form.temp_cash_amount_from_vmc) < 0 ? 'text-red-600' : 'text-blue-600')]">
                        {{ (form.cash_amount - form.temp_cash_amount_from_vmc).toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)}) }}
                      </span>
                    </div>
                  </dd>
                </div>
                <div class="flex items-center">
                  <Button
                      type="button"
                      class=" px-2 py-2 mt-2 ml-1 text-md flex space-x-1 bg-green-500 hover:bg-green-600 text-white"
                      @click="onCashCollectedClicked()"
                      v-if="opsJobItem.status > 1 && opsJobItem.status <= 3 && !opsJobItem.is_cash_collected"
                  >
                    <span class="flex space-x-1 items-center">
                      <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                      <span>
                        {{ $t('Update Cash') }}
                      </span>
                    </span>
                  </Button>
                  <Button
                      type="button"
                      class=" px-2 py-2 mt-2 ml-1 text-md flex space-x-1 bg-yellow-500 hover:bg-yellow-600 text-gray-800"
                      @click="onUndoCashCollectedClicked()"
                      v-if="opsJobItem.status > 1 && opsJobItem.status <= 3 && opsJobItem.is_cash_collected && permissions.includes('admin-access operations')"
                  >
                    <span class="flex space-x-1 items-center">
                      <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                      <span>
                        {{ $t('Undo Cash Collection') }}
                      </span>
                    </span>
                  </Button>
                </div>
              </div>
              <div class="flex flex-col md:flex-row md:items-center px-4 py-3 sm:grid sm:grid-cols-3 sm:gap-2 sm:px-0" v-if="opsJobItem.status > 2">
                <dt class="text-sm font-medium leading-6 text-gray-900">
                  <div class="flex flex-col space-y-1 items-center">
                    <div>
                      {{ $t('Stock Out (Transactions)') }}
                    </div>
                    <div
                      class="inline-flex justify-center items-center rounded px-1 py-0.5 text-xs font-medium border w-xs text-white w-fit"
                      :class="[opsJobItem.previous_ops_job_item_id && opsJobItem.previousOpsJobItem ? 'bg-green-500' : 'bg-red-500']"
                    >
                      <div class="flex flex-col font-semibold grow-0">
                        <span v-if="!opsJobItem.previous_ops_job_item_id || !opsJobItem.previousOpsJobItem">
                          {{ $t('Not Detected') }}
                        </span>
                        <span v-if="opsJobItem.previous_ops_job_item_id && opsJobItem.previousOpsJobItem">
                          #{{ opsJobItem.previousOpsJobItem.ref_id }}
                        </span>
                        <span class="flex space-x-2 justify-between" v-if="opsJobItem.previous_ops_job_item_id && opsJobItem.previousOpsJobItem">
                          <span>
                            {{ $t('from') }}
                          </span>
                          <span>
                            {{ opsJobItem.previousOpsJobItem.completed_at }}
                          </span>
                        </span>
                        <span class="flex space-x-2 justify-between" v-if="opsJobItem.previous_ops_job_item_id && opsJobItem.previousOpsJobItem">
                          <span>
                            {{ $t('to') }}
                          </span>
                          <span>
                            {{ opsJobItem.completed_at ? opsJobItem.completed_at : '' }}
                          </span>
                        </span>
                      </div>
                    </div>
                  </div>
                </dt>
                <dd class="mt-1 text-sm leading-6 text-gray-700 sm:col-span-2 sm:mt-0">
                  <div class="flex items-center space-x-2 justify-between">
                    <label for="acc_vend_transactions_count" class="font-semibold">
                      {{ $t('Total Qty') }}
                    </label>
                    <span class="py-3 px-2 font-semibold">
                      {{form.acc_vend_transactions_count.toLocaleString(undefined, {minimumFractionDigits: 0, maximumFractionDigits: 0 })}}
                    </span>

                    <!-- <FormInput inputType="number" v-model="form.acc_vend_transactions_count" class="text-center" :disabled="true">
                    </FormInput> -->
                  </div>
                  <div v-if="form.acc_vend_transactions_txn_count != null" class="flex items-center space-x-2 justify-between">
                    <span class="font-semibold">{{ $t('Transactions') }}</span>
                    <span class="py-3 px-2 font-semibold">{{ Number(form.acc_vend_transactions_txn_count).toLocaleString() }}</span>
                  </div>
                  <div class="flex items-center space-x-2 justify-between">
                    <label for="acc_vend_transactions_amount" class="font-semibold">
                      {{ $t('Total Amount') }}
                    </label>
                    <span class="py-3 px-2 font-semibold">
                      {{ operatorCountry.currency_symbol }}{{form.acc_vend_transactions_amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                    </span>
                    <!-- <FormInput inputType="number" v-model="form.acc_vend_transactions_amount" class="text-center" :disabled="true">
                    </FormInput> -->
                  </div>
                  <div class="flex items-center space-x-2 justify-between">
                    <label for="acc_vend_transactions_cash_amount" class="font-semibold">
                      {{ $t('Cash Amount') }}
                    </label>
                    <span class="py-3 px-2 font-semibold">
                      {{ operatorCountry.currency_symbol }}{{form.acc_vend_transactions_cash_amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                    </span>
                    <!-- <FormInput inputType="number" v-model="form.acc_vend_transactions_cash_amount" class="text-center" :disabled="true">
                    </FormInput> -->
                  </div>
                  <div class="flex items-center space-x-2 justify-between">
                    <label for="acc_vend_transactions_cashless_amount" class="font-semibold">
                      {{ $t('Cashless Amount') }}
                    </label>
                    <span class="py-3 px-2 font-semibold">
                      {{ operatorCountry.currency_symbol }}{{form.acc_vend_transactions_cashless_amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                    </span>
                    <!-- <FormInput inputType="number" v-model="form.acc_vend_transactions_cashless_amount" class="text-center" :disabled="true">
                    </FormInput> -->
                  </div>
                  <div class="flex items-center space-x-2 justify-between">
                    <label for="acc_vend_transactions_promo_amount" class="font-semibold">
                      {{ $t('Discount Amount') }}
                    </label>
                    <span class="py-3 px-2 font-semibold">
                      {{ operatorCountry.currency_symbol }}{{form.acc_vend_transactions_promo_amount.toLocaleString(undefined, {minimumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent), maximumFractionDigits: (operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent)})}}
                    </span>
                    <!-- <FormInput inputType="number" v-model="form.acc_vend_transactions_promo_amount" :step="[operatorCountry.currency_exponent == 2 && !operatorCountry.is_currency_exponent_hidden ? .01 : '' ]" class="text-center" :disabled="true">
                    </FormInput> -->
                  </div>
                </dd>
              </div>
            </dl>
          </div>

          <!-- Space above the divider on a phone too (Brian, 2026-12-02: it sat on the table's bottom edge). -->
          <div class="sm:col-span-6 pt-8 pb-2 md:pt-10 md:pb-3" v-show="!stockTakeFocus">
            <div class="relative">
              <div class="absolute inset-0 flex items-center" aria-hidden="true">
                <div class="w-full border-t border-gray-300"></div>
              </div>
              <div class="relative flex justify-center ">
                <span class="px-3 bg-white text-lg font-medium text-gray-900 rounded-md"> {{ $t('Attachment(s)') }} </span>
              </div>
            </div>
          </div>
          <div class="sm:col-span-6" v-show="!stockTakeFocus">
            <AttachmentList :items="opsJobItem.attachments" :isEditEnabled="opsJobItem.status >= 3 && opsJobItem.is_cash_collected ? false : true"></AttachmentList>
          </div>
          <div class="sm:col-span-6" v-show="!stockTakeFocus">
            <UploadFileInput :endpoint="'/ops-jobs/items/' + props.opsJobItem.data.id + '/upload-attachments'"></UploadFileInput>
          </div>
          <div class="sm:col-span-6" v-show="!stockTakeFocus">
            <DropzoneFileInput :endpoint="'/ops-jobs/items/' + props.opsJobItem.data.id + '/upload-attachments'"></DropzoneFileInput>
          </div>

          <!-- Three fixed columns (was justify-between, which only evens out the gaps): the
               action group stays on the true centre, however long the mapping remarks are. -->
          <div class="flex flex-col space-y-3 md:space-y-0 sm:col-span-6 md:grid md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] md:gap-x-3">
            <span>
              <Link :href="'/ops-jobs/' + opsJobItem.ops_job_id + '/edit'">
                <Button
                  type="button" class="px-2 py-2 mt-2 bg-gray-300 hover:bg-gray-400 text-gray-700 flex space-x-1 w-full md:w-fit"
                >
                  <ArrowUturnLeftIcon class="w-4 h-4"></ArrowUturnLeftIcon>
                  <span>
                    {{ $t('Back') }}
                  </span>
                </Button>
              </Link>
              <Button
                  type="button"
                  class=" px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-red-500 hover:bg-red-700 text-white w-full md:w-fit"
                  @click="onStatusClicked(99)"
                  v-if="(opsJobItem.status < 2 && opsJobItem.status != 99) && permissions.includes('delete operations')"
              >
                <span class="flex space-x-1 items-center">
                  <XCircleIcon class="w-4 h-4"></XCircleIcon>
                  <span>
                    {{ $t('Cancel') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class=" px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-red-500 hover:bg-red-700 text-white w-full md:w-fit"
                  @click="onStatusClicked(-1)"
                  v-if="opsJobItem.status == 99 && permissions.includes('delete operations')"
              >
                <span class="flex space-x-1 items-center">
                  <TrashIcon class="w-4 h-4"></TrashIcon>
                  <span>
                    {{ $t('Delete') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-yellow-400 hover:bg-yellow-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onUndoStatusClicked(opsJobItem.id)"
                  :disabled="statusSubmitting"
                  v-if="opsJobItem.status == 3 && permissions.includes('admin-access operations')"
              >
                <span class="flex space-x-1 items-center">
                  <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                  <span>
                    {{ $t('Undo Stock In') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-yellow-400 hover:bg-yellow-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onUndoStatusClicked(opsJobItem.id)"
                  :disabled="statusSubmitting || stockTakeConfirmed"
                  :title="stockTakeConfirmed ? $t('Undo the stock-take first, then Undo Picked.') : ''"
                  v-if="opsJobItem.status == 2 && permissions.includes('admin-access operations') && !AUTO_PICK_STOCK_ACTIONS.includes(opsJobItem.stock_action_type)"
              >
                <span class="flex space-x-1 items-center">
                  <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                  <span>
                    {{ $t('Undo Picked') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md flex space-x-1 bg-orange-400 hover:bg-orange-500 text-white w-full md:w-fit"
                  @click="onUndoStockActionClicked()"
                  v-if="opsJobItem.status == 2 && permissions.includes('admin-access operations') && AUTO_PICK_STOCK_ACTIONS.includes(opsJobItem.stock_action_type)"
              >
                <span class="flex space-x-1 items-center">
                  <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                  <span>
                    {{ $t('Undo Stock Action & Picked') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md flex space-x-1 bg-red-500 hover:bg-red-700 text-white w-full md:w-fit"
                  @click="onDeleteClicked()"
                  v-if="opsJobItem.status == 2 && permissions.includes('admin-access operations') && AUTO_PICK_STOCK_ACTIONS.includes(opsJobItem.stock_action_type)"
              >
                <span class="flex space-x-1 items-center">
                  <TrashIcon class="w-4 h-4"></TrashIcon>
                  <span>
                    {{ $t('Delete') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-yellow-400 hover:bg-yellow-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onUndoStatusClicked(opsJobItem.id)"
                  :disabled="statusSubmitting"
                  v-if="opsJobItem.status == 4 && permissions.includes('admin-access operations')"
              >
                <span class="flex space-x-1 items-center">
                  <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                  <span>
                    {{ $t('Undo Verified') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 md:ml-1 text-md  flex space-x-1 bg-yellow-400 hover:bg-yellow-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onUndoStatusClicked(opsJobItem.id)"
                  :disabled="statusSubmitting"
                  v-if="opsJobItem.status == 98 && permissions.includes('admin-access operations')"
              >
                <span class="flex space-x-1 items-center">
                  <ArrowPathRoundedSquareIcon class="w-4 h-4"></ArrowPathRoundedSquareIcon>
                  <span>
                    {{ $t('Undo Flagged') }}
                  </span>
                </span>
              </Button>
            </span>
            <span v-show="!stockTakeFocus">
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 ml-1 text-md  flex space-x-1 bg-gray-300 hover:bg-gray-400 text-gray-800 w-full md:w-fit"
                  @click="onSaveClicked()"
                  v-if="opsJobItem.status == 1 && !AUTO_PICK_STOCK_ACTIONS.includes(opsJobItem.stock_action_type)"
                  :title="$t('Freezes only the SKUs you manually changed (RED). Untouched SKUs (BLUE) keep updating with live Needed Qty.')"
              >
                <span class="flex space-x-1 items-center">
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    {{ $t('Save & Freeze \'To Pick Qty\'') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class="px-2 py-2 mt-2 ml-1 text-md  flex space-x-1 bg-yellow-400 hover:bg-yellow-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onConfirmClicked()"
                  :disabled="statusSubmitting"
                  v-if="opsJobItem.status == 1"
              >
                <span class="flex space-x-1 items-center">
                  <ClipboardDocumentCheckIcon class="w-4 h-4"></ClipboardDocumentCheckIcon>
                  <span>
                    {{ $t('Picked') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class=" px-2 py-2 mt-2 ml-1 text-md  flex space-x-1 bg-green-400 hover:bg-green-500 text-gray-800 w-full md:w-fit disabled:opacity-50 disabled:cursor-wait"
                  @click="onePage ? openStockInCard() : onConfirmClicked()"
                  :disabled="statusSubmitting || (onePage && !!stockInBlocker)"
                  :title="(onePage && stockInBlocker) || ''"
                  v-if="opsJobItem.status == 2 && !stockTakePending"
              >
              <span class="flex space-x-1 items-center">
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    {{ $t('Stock In') }}
                  </span>
                </span>
              </Button>

              <div v-if="onePage && opsJobItem.status == 2 && stockInBlocker" class="mt-1 text-sm font-semibold text-red-600">{{ stockInBlocker }}</div>

              <Button
                  type="button"
                  class=" px-2 py-2 mt-2 ml-1 text-md  flex space-x-1 bg-green-500 hover:bg-green-600 text-white w-full md:w-fit"
                  @click="onVerifyClicked(1)"
                  v-if="opsJobItem.status >= 3 && opsJobItem.status != 4 && permissions.includes('admin-access operations')"
              >
                <span class="flex space-x-1 items-center">
                  <CheckCircleIcon class="w-4 h-4"></CheckCircleIcon>
                  <span>
                    {{ $t('Verified') }}
                  </span>
                </span>
              </Button>
              <Button
                  type="button"
                  class=" px-2 py-2 mt-2 ml-1 text-md  flex space-x-1 bg-red-500 hover:bg-red-700 text-white w-full md:w-fit"
                  @click="onVerifyClicked(0)"
                  v-if="opsJobItem.status >= 3 && opsJobItem.status != 98 && permissions.includes('admin-access operations')"
              >
                <span class="flex space-x-1 items-center">
                  <FlagIcon class="w-4 h-4"></FlagIcon>
                  <span>
                    {{ $t('Flagged') }}
                  </span>
                </span>
              </Button>
            </span>
            <span v-if="vend.productMapping" v-show="!stockTakeFocus" class="min-w-0 break-words md:justify-self-end">
              <a :href="'/product-mappings/' + vend.productMapping.id + '/edit'" target="_blank" class="hover:cursor-pointer flex flex-col text-blue-800 text-sm p-3">
                <span class="" v-if="vend.productMapping">
                {{ vend.productMapping.name }}
                </span>
                <span v-if="vend.productMapping.remarks">
                  {{ vend.productMapping.remarks }}
                </span>
              </a>
            </span>
          </div>
          <!-- Phone, counting: keeps Back and Undo Picked clear of the fixed Confirm bar (FreezerStockTakeStep). -->
          <div v-if="stockTakeCounting" class="h-28 sm:hidden" aria-hidden="true"></div>

        </div>
      </div>
    </div>
  </div>

    <Teleport to="body">
      <StockInConfirmCard
        :open="stockInCard"
        :rows="stockInRows"
        :photos="restockPhotos.after"
        :submitting="statusSubmitting"
        @close="stockInCard = false"
        @confirm="submitStatus({ stock_take_entries: onePageCounting ? count.entries(countedLines) : [] })"
      >
        <template #photo>
          <StopAttachmentSlot
            :files="restockPhotos.after"
            :uploadUrl="restockPhotoUrl"
            :extraFields="{ slot: 'after' }"
            :deleteUrl="file => restockPhotoUrl + '/' + file.id"
            :editable="!statusSubmitting"
            accept="image/*"
            oneButton
            @changed="applyRestockPhotos"
          />
        </template>
      </StockInConfirmCard>
    </Teleport>
    <ImagePreviewModal
      :open="imagePreview.open"
      :url="imagePreview.url"
      :title="imagePreview.title"
      @close="imagePreview.open = false"
    />

  </BreezeAuthenticatedLayout>
</template>

<script setup>
import { t, tc, tk } from '@/i18n';
import { vendCodeLabel } from '@/utils/vendCode'
import AttachmentList from '@/Components/AttachmentList.vue';
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import DropzoneFileInput from '@/Components/DropzoneFileInput.vue';
import FormInput from '@/Components/FormInput.vue';
import FormTextarea from '@/Components/FormTextarea.vue';
import SingleSortItem from '@/Components/SingleSortItem.vue';
import UploadFileInput from '@/Components/UploadFileInput.vue';
import CityboxOpenDoorButton from '@/Components/CityboxOpenDoorButton.vue';
import FreezerOpenDoorButton from '@/Components/FreezerOpenDoorButton.vue';
import FreezerStockTakeStep from '@/Components/OpsJob/FreezerStockTakeStep.vue';
import StockTakeAddSkus from '@/Components/OpsJob/StockTakeAddSkus.vue';
import SlotPlaceChip from '@/Components/SmartFreezer/SlotPlaceChip.vue';
import BasketHead from '@/Components/OpsJob/BasketHead.vue';
import BasketCountInputs from '@/Components/OpsJob/BasketCountInputs.vue';
import StockInConfirmCard from '@/Components/OpsJob/StockInConfirmCard.vue';
import { useStockTakeCount } from '@/composables/useStockTakeCount';
import { basketOf, basketColours } from '@/utils/freezerBaskets';
import { newPlaceByProduct, swapPlaceOf, compareByPlace } from '@/utils/skuSwapPlaces';
import ImagePreviewModal from '@/Components/ImagePreviewModal.vue';
import Modal from '@/Components/Modal.vue';
import StopAttachmentSlot from '@/Pages/OpsJob/Stops/StopAttachmentSlot.vue';
import ItemStatusSteps from '@/Components/OpsJob/ItemStatusSteps.vue';
import MenuScreenPreview from '@/Components/ProductMapping/MenuScreenPreview.vue';
import axios from 'axios';
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue';
import {ArrowUturnLeftIcon, ArrowRightEndOnRectangleIcon, CheckCircleIcon, ClipboardDocumentCheckIcon, ChevronDownIcon, ComputerDesktopIcon, FlagIcon, PlusCircleIcon, StopCircleIcon, TrashIcon, XCircleIcon } from '@heroicons/vue/20/solid';
import { ref, computed, onMounted, nextTick, defineComponent, h } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useToast } from "vue-toastification";
import { ArrowPathRoundedSquareIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
  opsJobItem: Object,
  // Site's Reference Price Type label (RP1..RP5) and { product_id: cents }
  // for that type - see OpsJobController::editItem.
  referencePriceType: { type: String, default: null },
  referencePrices: { type: Object, default: () => ({}) },
  // Implement New Mapping on a freezer / chiller: { product_id: capacity } in the mapping the
  // machine moves to (OpsJobController::upcomingSkuCapacities). A SKU that stays is picked to it.
  upcomingSkuCapacities: { type: Object, default: () => ({}) },
  // Chiller channels whose SKU is not loaded on the machine in CityBox: the driver
  // can fill them, but their AI will not recognise them (Brian, 2026-09-21).
  cityboxUnrecognisable: { type: Array, default: () => [] },
  // Smart Freezer Driver tasks (OpsJobController::freezerStockTakeProp): { can_plan, applies, door_opened, undecided_sales, last_done }; null otherwise.
  freezerStockTake: { type: Object, default: null },
  // Smart Freezer: MachineMenuPreview of the current mapping, or of the upcoming one on an Implement New Mapping item
  // (`which`: current | upcoming; OpsJobController::stockInPlanogram). Null otherwise.
  stockInPlanogram: { type: Object, default: null },
})
const channels = ref([])
// Rows in the Pending "Pick last · Stock-take" section (loadingData).
const pickLastIds = ref(new Set())

// Thumbnails on this page are small and object-contain, and a driver picking
// stock often has to tell two near-identical packs apart — click one to see it
// full size. Shared popup: Components/ImagePreviewModal.vue.
const imagePreview = ref({ open: false, url: '', title: '' })
function productLabel(product) {
  if (!product) return ''
  return [product.code, product.name].filter(Boolean).join(' - ')
}
function openImagePreview(url, title) {
  if (!url) return
  imagePreview.value = { open: true, url, title: title || '' }
}
// Stock actions that need no warehouse picking (auto-Picked, undoable in that
// state). Keep in sync with OpsJobItem::AUTO_PICK_STOCK_ACTIONS — one
// definition per layer; add the next such action there and here only.
const AUTO_PICK_STOCK_ACTIONS = ['return_stock', 'onsite_adjustment', 'melted_stock']
const operatorCountry = usePage().props.auth.operatorCountry
const opsJobItem = ref([])
// Header wording: a vending board is a VMC; a CityBox chiller is not, so its
// inventory columns are labelled by the supplier instead.
const machineLabel = computed(() => opsJobItem.value?.is_citybox_chiller ? 'Citybox' : (opsJobItem.value?.is_smart_freezer ? t('Freezer') : 'VMC'))
// A Smart Freezer has no VMC board: no REFILL frames, so no before/after-refill counts and nothing to
// tally against. Its "From VMC" columns would only ever read Not Detected.
const hasVmcData = computed(() => !opsJobItem.value?.is_smart_freezer)
const permissions = usePage().props.auth.permissions
const toast = useToast()

// ── Smart Chiller (CityBox) ─────────────────────────────────────────────
const doorOpens = ref([])
const doorOpensLoaded = ref(false)
async function reloadDoorOpens() {
  if (!props.opsJobItem?.data?.is_citybox_chiller && !props.opsJobItem?.is_citybox_chiller) return
  try {
    const id = props.opsJobItem?.data?.id ?? props.opsJobItem?.id
    const { data } = await axios.get(`/ops-jobs/items/${id}/citybox-door-opens`)
    doorOpens.value = data; doorOpensLoaded.value = true
  } catch (e) { /* history is a nicety */ }
}
const showsCash = computed(() => !(opsJobItem.value && (opsJobItem.value.is_citybox_chiller || opsJobItem.value.is_smart_freezer)))
function onDoorOpensToggle(ev) { if (ev.target.open && !doorOpensLoaded.value) reloadDoorOpens() }
function retryCityboxSubmit() {
  const id = props.opsJobItem?.data?.id ?? props.opsJobItem?.id
  router.post(`/ops-jobs/items/${id}/citybox-retry-submit`, {}, {
    preserveScroll: true, preserveState: false,
    onSuccess: () => toast.success(t('Re-pushing your count to CityBox…'), { timeout: 4000 }),
    onError: (e) => toast.error(e.citybox || t('Retry failed'), { timeout: 6000 }),
  })
}
const vend = ref([])

// Add-channel state (only visible when status==1 & no stock_action_type)
const showAddChannel = ref(false)
const newChannelCode = ref(null)
// Default "To Pick Qty" for an upcoming product replacing the current one.
// Mirrored in OpsJobController::UPCOMING_DEFAULT_PICKED_QTY (frozen-on-create path).
const UPCOMING_DEFAULT_PICKED_QTY = 10
const newChannelPickedQty = ref(5)
const replaceChannelId = ref(null)
const addChannelFormRefMobile = ref(null)
const addChannelFormRefDesktop = ref(null)
const replaceRowRefMobile = ref(null)
const replaceRowRefDesktop = ref(null)

// The upcoming mapping that "implement new mapping" will switch the machine to.
// Prefer the vend's OWN manually-set upcoming, falling back to the current
// mapping's preset upcoming — matching the promotion logic in OpsJobController
// (which keys off vend.upcoming_product_mapping_id first) so the badge/preview
// reflects a manual per-machine upcoming change.
const upcomingMapping = computed(() => {
  const v = opsJobItem.value?.vend
  if (!v) return null
  return v.upcomingProductMapping || v.productMapping?.upcomingProductMapping || null
})

// Channels in product mapping that are NOT already in the job (capacity=0, driver activated them)
const availableChannels = computed(() => {
  if (!vend.value?.productMapping?.productMappingItems) return []
  const existingCodes = new Set(channels.value.map(c => String(c.code)))
  const result = vend.value.productMapping.productMappingItems.filter(
    item => !existingCodes.has(String(item.channel_code))
  )
  return result
})

const selectedNewChannel = computed(() => {
  if (!newChannelCode.value) return null
  return availableChannels.value.find(c => String(c.channel_code) === String(newChannelCode.value)) || null
})

const form = ref(
  useForm(getDefaultForm())
)

onMounted(() => {
  loadingData()
})

// Restock photos (CityBox chiller, Smart Freezer): before gates Open Door until Stock In; after is asked for at Stock In.
const restockPhotos = ref({ before: [], after: [] })
const afterPhotoPrompt = ref(false)
// Picked / Stock In / Undo in flight: a second tap on a slow link would post the same status change again.
const statusSubmitting = ref(false)
const restockPhotoUrl = computed(() => '/ops-jobs/items/' + opsJobItem.value.id + '/restock-photos')
// After picking, while the goods go in (Picked, Stock In): the freezer's planogram.
const showsPlanogram = computed(() => !!props.stockInPlanogram && !!opsJobItem.value?.is_smart_freezer
  && [2, 3].includes(Number(opsJobItem.value?.status)))
const hasRestockPhotos = computed(() => !!(opsJobItem.value.is_citybox_chiller || opsJobItem.value.is_smart_freezer))
const needsBeforePhoto = computed(() => hasRestockPhotos.value && opsJobItem.value.status < 3 && !restockPhotos.value.before.length)

// ── Smart Freezer Driver tasks (Daniel's spec v8) ───────────────────────
// Pending: the office ticks Stock-take & New in first / Remove Expired/Defect per SKU. Picked: after Open Door the driver
// counts the ticked SKUs (FreezerStockTakeStep) and confirms before Stock In. Rules: FreezerStockTake.
// Smart Freezer and CityBox chiller items with no Stock Action (FreezerStockTake::applies, Brian 2026-12-02).
const driverTasksApply = computed(() => !!props.freezerStockTake?.applies)
const tickedChannels = computed(() => channels.value.filter(c => !c.is_upcoming_product && (c.task_stock_take || c.task_check_expired)))
// Every SKU line the driver may add to the stock-take on site (Brian, 2026-12-02); the office's ticks stay locked.
const stockTakeCandidates = computed(() => channels.value.filter(c => !c.is_upcoming_product && c.product))
// Picked, nothing marked by the office, no stock-take yet: the driver may still start one by adding a SKU.
const canStartStockTake = computed(() => driverTasksApply.value && !onePage.value && opsJobItem.value.status == 2 && !tickedChannels.value.length && !stockTakeConfirmed.value)
// The header's status pills: Stock Take is its own status for a Smart Freezer item with driver tasks.
const hasStockTakeStep = computed(() => driverTasksApply.value && !onePage.value && tickedChannels.value.length > 0)
const stockTakeConfirmed = computed(() => !!opsJobItem.value?.stocktake_confirmed_at)
// Ticked SKUs on a Picked item and no stock-take yet: Stock In waits (the server refuses it too).
const stockTakePending = computed(() => driverTasksApply.value && !onePage.value && opsJobItem.value.status == 2 && tickedChannels.value.length > 0 && !stockTakeConfirmed.value)
const manualStockTakeStart = ref(false)
// Brian, 2026-12-01: with ticks, the stock-take list replaces the Stock In table from the moment the item is
// Picked (it used to appear only after Open Door, the Stock In table showing until then). Its boxes stay shut
// until the before photo is in and the restock door opened (or the driver says it is open: an offline freezer
// opened by hand). With no tick the page is unchanged.
const showStockTakeStep = computed(() => stockTakePending.value)
const stockTakeLock = computed(() => {
  if (!stockTakePending.value) return null
  if (needsBeforePhoto.value) return t('Take the before photo, then Open Door')
  if (!props.freezerStockTake?.door_opened && !manualStockTakeStart.value) return t('Open Door first')
  return null
})
// The driver is counting: step c is the only thing on screen (Brian, 2026-11-29).
const stockTakeCounting = computed(() => showStockTakeStep.value && !stockTakeLock.value)
// Stock In parts (table, capped-qty buttons, attachments) wait until the stock-take is confirmed.
const stockTakeFocus = computed(() => stockTakePending.value)
// R1: a Pending freezer item shows no photo boxes.
const hidesRestockPhotos = computed(() => !!opsJobItem.value?.is_smart_freezer && opsJobItem.value.status == 1)
// Open Door goes under the before photo whenever the photo boxes show; otherwise it stays in the top bar.
const doorInPhotoBox = computed(() => hasRestockPhotos.value && !hidesRestockPhotos.value)
// The bar above the photos holds Stock Action (Pending) and, only without photo boxes, Open Door: hide it when empty.
const showsTopBar = computed(() => (permissions.includes('admin-access operations') && opsJobItem.value.status == 1)
  || ((opsJobItem.value.is_citybox_chiller || opsJobItem.value.is_smart_freezer) && !doorInPhotoBox.value))
const showsTaskColumn = computed(() => driverTasksApply.value && !onePage.value && opsJobItem.value.status == 1)
const canEditTasks = computed(() => showsTaskColumn.value && !!props.freezerStockTake?.can_plan)
// Pending: always (it carries the 1/3 stock-take target, Brian 2026-12-02). Picked: only with ticks.
const showsTaskSummary = computed(() => driverTasksApply.value && !onePage.value && !showStockTakeStep.value
  && (opsJobItem.value.status == 1 || (stockTakePending.value && tickedChannels.value.length > 0)))
// Every job aims to stock-take a third of the machine's SKUs (Brian, 2026-12-02), rounded up.
const stockTakeTarget = computed(() => Math.ceil(stockTakeCandidates.value.length / 3))
// After a confirmed stock-take the after-photo box waits, greyed, until Stock In (no-tick items unchanged).
const afterPhotoWaitsForStockIn = computed(() => driverTasksApply.value && !onePage.value && opsJobItem.value.status == 2 && stockTakeConfirmed.value)
const showsResultColumns = computed(() => !!props.freezerStockTake && stockTakeConfirmed.value && !onePageCounting.value)
// Columns added before Needed Qty, for the colspans of the totals and blind-flavour rows.
const leadExtraCols = computed(() => (showsTaskColumn.value ? 1 : 0) + (showsResultColumns.value ? (onePage.value ? 2 : 3) : 0) + (onePageCounting.value ? 2 : 0))
const taskSummary = computed(() => ({
  skus: tickedChannels.value.length,
  stockTake: tickedChannels.value.filter(c => c.task_stock_take).length,
  checkExpired: tickedChannels.value.filter(c => c.task_check_expired).length,
}))

// ── Smart Freezer, one page (Brian + Daniel, 2026-12-03) ────────────────
// Items created since then: the office ticks whole baskets, the driver counts them beside Stock In, and Stock In opens
// a card (Freezer Inventory Count, after photo, final confirm) that saves the count and the refill together. Rules:
// App\Services\Freezer\OnePageStockIn. CityBox items and older freezer items keep the steps above.
const onePage = computed(() => !!opsJobItem.value?.one_page_stock_in && !!opsJobItem.value?.is_smart_freezer)
const count = useStockTakeCount()
// Which SKUs share a physical slot, for the person filling it.
const basketLayout = computed(() => vend.value?.productMapping?.basket_layout_json || [])
// While a SKU swap is staged, a line staying or arriving is shown at its place in the NEW mapping, with that mapping's
// shared slots (utils/skuSwapPlaces.js); a leaving line, and every line of any other item, at its own code.
const newBasketLayout = ref([])
function placeOf(channel) { return channel?.place ?? channel?.code }
function placeLayoutOf(channel) { return channel?.place_in_new_layout ? newBasketLayout.value : basketLayout.value }
// The basket head's SKU count: the lines that sit in it — while a swap is staged, by place and without the leaving ones.
function basketSkuCount(basket) {
  if (!channels.value.some(c => c.place_in_new_layout)) return basketLines(basket).length
  return channels.value.filter(c => !c.is_replaced && basketOf(placeOf(c)) === basket).length
}
const basketBusy = ref(false)
const basketStage = computed(() => {
  if (!driverTasksApply.value) return 'plain'
  return opsJobItem.value.status == 1 ? 'pending' : (opsJobItem.value.status == 2 ? 'picked' : 'done')
})
function basketLines(basket) { return channels.value.filter(c => !c.is_upcoming_product && basketOf(c.code) === basket) }
const basketList = computed(() => onePage.value ? [...new Set(stockTakeCandidates.value.map(c => basketOf(c.code)))].filter(Boolean).sort() : [])
const tickedBaskets = computed(() => new Set(onePage.value ? tickedChannels.value.map(c => basketOf(c.code)) : []))
// Every tick of the basket was added by the driver.
const onSiteBaskets = computed(() => new Set([...tickedBaskets.value].filter(b => basketLines(b).filter(c => c.task_stock_take).every(c => c.task_added_on_site))))
// Ticked by the system when the job was made (the due row); gone once the office ticks it itself.
const systemBaskets = computed(() => new Set([...tickedBaskets.value].filter(b => basketLines(b).some(c => c.task_by_system))))
// A third of the machine's baskets a visit (Brian, 2026-12-02: 1/3 of the SKUs), rounded up.
const basketTarget = computed(() => Math.ceil(basketList.value.length / 3))
const showsBasketSummary = computed(() => onePage.value && driverTasksApply.value && opsJobItem.value.status == 1)
const canToggleBaskets = computed(() => driverTasksApply.value
  && (opsJobItem.value.status == 1 ? !!props.freezerStockTake?.can_plan : opsJobItem.value.status == 2))
// The driver is on the page that counts: Picked, at least one basket ticked.
const onePageCounting = computed(() => onePage.value && driverTasksApply.value && opsJobItem.value.status == 2 && tickedBaskets.value.size > 0)
const countedLines = computed(() => onePageCounting.value ? tickedChannels.value : [])
// Why the count boxes are still shut; null once the driver may count.
const countLock = computed(() => {
  if (!onePageCounting.value) return null
  if (needsBeforePhoto.value) return t('Take the before photo, then Open Door')
  if (!props.freezerStockTake?.door_opened && !manualStockTakeStart.value) return t('Open Door first')
  return null
})
const stockInBlocker = computed(() => countLock.value || count.missing(countedLines.value))
// The count after Stock In shows in the confirm card and once stocked in, never while the driver is still working.
const showsInventoryCount = computed(() => !(onePage.value && opsJobItem.value.status == 2))
function countsHere(channel) { return onePageCounting.value && !channel.is_upcoming_product && channel.task_stock_take }
// What the SKU holds before the refill: the driver's count once ticked, else the system qty.
function baseQty(channel) { return countsHere(channel) ? count.qtyAfterCount(channel) : Number(channel.qty) }
function basketColoursOf(channel) {
  const basket = basketOf(placeOf(channel))
  return basketColours(tickedBaskets.value.has(basket))
}
function basketHeadBefore(i) {
  if (!onePage.value) return false
  const basket = basketOf(placeOf(channels.value[i]))
  return !!basket && basketOf(placeOf(channels.value[i - 1])) !== basket
}
// The box's sides, and its bottom edge on the basket's last row.
function basketRowClass(i) {
  const channel = channels.value[i]
  if (!onePage.value || !basketOf(placeOf(channel))) return ''
  const colours = basketColoursOf(channel)
  const last = basketOf(placeOf(channels.value[i + 1])) !== basketOf(placeOf(channel))
  return ['border-x-[3px]', colours.border, channel.is_replaced ? '' : colours.row, last ? 'border-b-[3px]' : ''].join(' ')
}
// When the whole basket was last counted, on any job still in the system (FreezerRowRotation); null = never.
function basketLastDone(basket) {
  const last = props.freezerStockTake?.basket_last?.[basket]
  if (!last) return null
  return { text: last.at + ' (' + lastDoneAgo(last.days) + ')', class: lastDoneClass('stock_take', last.days) }
}
// The row whose turn it is: ticked when the job was made; amber once the office took any of it off.
const dueRow = computed(() => props.freezerStockTake?.due_row || [])
const dueRowName = computed(() => dueRow.value.map(b => t(':series series', { series: b * 10 })).join(' + '))
const dueRowTicked = computed(() => dueRow.value.every(b => tickedBaskets.value.has(b)))
async function onBasketToggled(basket, on) {
  if (basketBusy.value) return
  basketBusy.value = true
  try {
    await axios.post('/ops-jobs/items/' + opsJobItem.value.id + '/driver-tasks/basket', { basket, on })
    basketLines(basket).forEach(c => {
      if (on && c.task_stock_take && c.task_check_expired) return
      c.task_stock_take = on
      c.task_check_expired = on
      c.task_added_on_site = on && opsJobItem.value.status == 2
      c.task_by_system = false
    })
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not save the driver task'), { timeout: 6000 })
    reloadItem()
  } finally {
    basketBusy.value = false
  }
}
const stockInCard = ref(false)
function openStockInCard() {
  if (stockInBlocker.value) {
    toast.error(stockInBlocker.value, { timeout: 5000 })
    return
  }
  stockInCard.value = true
}
const stockInRows = computed(() => channels.value.map(c => ({
  id: c.id,
  code: placeOf(c),
  name: c.product?.name || '',
  photo: c.product?.thumbnail?.full_url || null,
  system: Number(c.qty),
  counted: countsHere(c),
  diff: countsHere(c) ? count.countDiff(c) : 0,
  removed: countsHere(c) ? count.removedOf(c) : 0,
  refill: Number(c.refill) || 0,
  // A return never takes the count below 0, as the server's ledger.
  after: Math.max(0, baseQty(c) + (Number(c.refill) || 0)),
  rowClass: countsHere(c) ? basketColoursOf(c).row : '',
})))

function skuLabel(c) { return c.product?.code || c.product?.name || ('#' + c.code) }
const stockTakeTotals = computed(() => {
  const done = channels.value.filter(c => c.stocktake_total_adjustment != null)
  const diffs = done.filter(c => c.stocktake_count_diff)
  const removals = done.filter(c => c.stocktake_removed_qty)
  return {
    total: done.reduce((s, c) => s + Number(c.stocktake_total_adjustment), 0),
    countDiff: diffs.reduce((s, c) => s + Number(c.stocktake_count_diff), 0),
    removed: removals.reduce((s, c) => s + Number(c.stocktake_removed_qty), 0),
    // Per SKU, code + name (Brian, 2026-12-02: the code alone was not enough on the confirmed card).
    countDiffRows: diffs.map(c => ({ key: c.ops_job_item_channel_id, code: c.product?.code, name: c.product?.name, qty: Number(c.stocktake_count_diff) })),
    removedRows: removals.map(c => ({ key: c.ops_job_item_channel_id, code: c.product?.code, name: c.product?.name, qty: -Number(c.stocktake_removed_qty) })),
  }
})
function signed(n) { const v = Number(n) || 0; return v > 0 ? '+' + v : String(v) }
function adjClass(n) { return n == null || Number(n) === 0 ? 'text-gray-800' : (Number(n) < 0 ? 'text-red-600' : 'text-emerald-700') }

// Two checkboxes per SKU, saved at once (not with Save & Freeze); read-only for pickers and drivers.
// `last` = { stock_take_at, stock_take_days, check_expired_at, check_expired_days } from FreezerStockTake::lastDone:
// when each task was last confirmed for this SKU in this basket, shown after the label as "261129 (L2d)" (Brian,
// 2026-12-02: date + days since). Only the stock-take date is coloured — amber at 15–30 days, red over 30 — so the
// column does not shout; nothing when never (first Stock In, or the basket changed SKU since).
function lastDoneAgo(days) {
  if (days === 0) return t('Today')
  if (days === 1) return t('Yesterday')
  return tc(':count day ago|:count days ago', days)
}
function lastDoneClass(key, days) {
  if (key !== 'stock_take' || days == null || days < 15) return 'bg-gray-100 text-gray-500'
  return days > 30 ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800'
}
const DriverTaskBoxes = defineComponent({
  props: { channel: Object, editable: Boolean, last: { type: Object, default: null } },
  emits: ['toggle'],
  setup(p, { emit }) {
    const box = (field, label, key) => {
      const at = p.last?.[key + '_at']
      const days = p.last?.[key + '_days']
      return h('label', { class: 'flex min-h-[2.75rem] flex-wrap items-center gap-x-2 gap-y-0.5 md:min-h-0 md:flex-nowrap md:gap-x-1.5 ' + (p.editable ? 'cursor-pointer' : 'cursor-default') }, [
        h('input', {
          type: 'checkbox',
          class: 'h-5 w-5 rounded border-gray-300 text-sky-600 focus:ring-sky-500 disabled:opacity-60 md:h-4 md:w-4',
          checked: !!p.channel[field],
          disabled: !p.editable,
          onChange: e => emit('toggle', p.channel, field, e.target.checked),
        }),
        h('span', { class: 'whitespace-nowrap text-sm text-gray-800 md:text-xs' }, label),
        at
          ? h('span', {
              class: 'whitespace-nowrap rounded px-1 text-[11px] leading-4 tabular-nums ' + lastDoneClass(key, days),
              title: t('Last confirmed for this SKU in this basket') + (days != null ? ' · ' + lastDoneAgo(days) : ''),
            }, days != null ? at + ' (L' + days + 'd)' : at)
          : null,
      ])
    }
    // Brian, 2026-12-02: the two tasks are named for what the driver does.
    return () => h('div', { class: 'flex flex-col md:gap-1' }, [
      box('task_stock_take', t('Stock-take & New in first'), 'stock_take'),
      box('task_check_expired', t('Remove Expired/Defect'), 'check_expired'),
    ])
  },
})

async function onTaskToggled(channel, field, value) {
  const before = channel[field]
  channel[field] = value
  try {
    await axios.post('/ops-jobs/items/' + opsJobItem.value.id + '/driver-tasks', {
      lines: [{ id: channel.ops_job_item_channel_id, stock_take: channel.task_stock_take, check_expired: channel.task_check_expired }],
    })
  } catch (e) {
    channel[field] = before
    toast.error(e?.response?.data?.message || t('Could not save the driver task'), { timeout: 6000 })
  }
}

function reloadItem() {
  router.reload({
    only: ['opsJobItem', 'freezerStockTake'],
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => loadingData(),
  })
}

// After Confirm the driver's next step is Stock In: reload, then bring the Stock In table into view.
const stockInSection = ref(null)
function onStockTakeConfirmed() {
  router.reload({
    only: ['opsJobItem', 'freezerStockTake'],
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      loadingData()
      nextTick(() => stockInSection.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }))
    },
  })
}

function onFreezerDoorOpened() {
  router.reload({ only: ['freezerStockTake'], preserveState: true, preserveScroll: true })
}

// A CityBox door-open also unlocks the stock-take boxes (FreezerStockTake::doorOpened reads its open log).
function onCityboxDoorOpened() {
  reloadDoorOpens()
  if (props.freezerStockTake) onFreezerDoorOpened()
}

async function onUndoStockTakeClicked() {
  if (!confirm(t('Undo the stock-take? Each SKU goes back to its qty before the count, and its stock loss records are marked reversed.'))) return
  try {
    await axios.post('/ops-jobs/items/' + opsJobItem.value.id + '/stock-take/undo')
    toast.success(t('Stock-take undone'), { timeout: 3000 })
    manualStockTakeStart.value = false
    reloadItem()
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not undo the stock-take'), { timeout: 6000 })
  }
}

function applyRestockPhotos(data) {
  if (data && Array.isArray(data.before) && Array.isArray(data.after)) {
    restockPhotos.value = data
  }
}

function loadingData() {
  opsJobItem.value = props.opsJobItem.data
  vend.value = props.opsJobItem.data.vend
  applyRestockPhotos(props.opsJobItem.data.restock_photos)

  form.value = opsJobItem.value ? useForm({
    ...opsJobItem.value,
  }) : useForm(getDefaultForm())

  const allChannels = props.opsJobItem.data.opsJobItemChannels
  // A staged SKU swap (freezer / chiller): each line's place in the new mapping (utils/skuSwapPlaces.js).
  const swapVend = opsJobItem.value?.vend
  const swapMapping = swapVend && ['smart_freezer', 'smart_chiller'].includes(swapVend.machine_type)
    && opsJobItem.value.stock_action_type === 'implement_new_mapping'
    ? (swapVend.upcomingProductMapping || swapVend.productMapping?.upcomingProductMapping || null)
    : null
  const swapPlaces = swapMapping ? newPlaceByProduct(swapMapping.productMappingItems, swapVend.machine_type) : null
  newBasketLayout.value = swapMapping?.basket_layout_json || []
  channels.value = allChannels.map((opsJobItemChannel) => {
    // Identify if this row is being replaced or removed.
    // We prioritize the DB snapshot (allChannels) to ensure the UI visually matches the loaded rows.
    const is_replaced = (() => {
      if (opsJobItemChannel.is_upcoming_product) return false;
      if (opsJobItem.value.stock_action_type !== 'implement_new_mapping') return false;

      // A SKU-stocked machine (Smart Freezer / Smart Chiller, 2026-09-22) swaps by
      // PRODUCT, not by slot: a SKU the upcoming mapping still carries — on any code —
      // stays, so its row is a plain refill even though its code may change.
      const skuVend = opsJobItem.value.vend;
      if (skuVend && ['smart_freezer', 'smart_chiller'].includes(skuVend.machine_type)) {
        const skuMapping = skuVend.upcomingProductMapping || skuVend.productMapping?.upcomingProductMapping;
        if (!skuMapping) return false;
        const skuItems = skuMapping.productMappingItems || [];
        // product_id is on the item since 2026-11-21; before that only product.id was sent, so
        // every row read as "leaving" (struck out, picked and stocked in at -qty).
        const rowProductId = opsJobItemChannel.product_id ?? opsJobItemChannel.vendChannel?.product?.id;
        return !skuItems.some(i => (i.product_id ?? i.product?.id) == rowProductId);
      }

      // 1. Is there an upcoming row for this slot in the DB snapshot?
      const upcomingRow = allChannels.find(u => u.is_upcoming_product && u.vend_channel_code == opsJobItemChannel.vend_channel_code);

      if (upcomingRow) {
        // If there's an upcoming row but it's the SAME product (a stale generated row), treat as normal refill.
        if (upcomingRow.product_id == opsJobItemChannel.product_id) {
          return false;
        }
        // Different product -> slot is definitively being replaced
        return true;
      }

      // 2. If NO upcoming row in DB, check if the slot is being purely cleared off.
      // We check the LIVE mapping to confirm it's no longer present.
      const v = opsJobItem.value.vend;
      if (!v) return false;

      const cMapping = v.productMapping;
      // Prefer the vend's own manual upcoming, then the mapping's preset —
      // consistent with the promotion logic and the upcomingMapping computed.
      const uMapping = v.upcomingProductMapping || cMapping?.upcomingProductMapping;
      if (!uMapping) return false;

      // Key is 'productMappingItems' in the serialised JSON
      const uItems = uMapping.productMappingItems || [];
      const upcomingLiveItem = uItems.find(i => i.channel_code == opsJobItemChannel.vend_channel_code);

      if (!upcomingLiveItem) {
        // This slot has no entry in live upcoming mapping → being purely cleared off
        return true;
      }

      return false;
    })();

    // Return Stock: all channels are being cleared out (nothing to pick, return all).
    // Melted Stock (溶撤丢) behaves identically on the machine side — clear all,
    // negative stock-in — it only differs at CMS sync (discard, no coldroom credit).
    const is_return_stock = !opsJobItemChannel.is_upcoming_product &&
                            (opsJobItem.value.stock_action_type === 'return_stock' ||
                             opsJobItem.value.stock_action_type === 'melted_stock');

    // Onsite Adjustment: same as return stock but Stock In defaults to 0 (not -currentQty)
    const is_onsite_adjustment = !opsJobItemChannel.is_upcoming_product &&
                                  opsJobItem.value.stock_action_type === 'onsite_adjustment';

    // Manually Replaced: this channel is being replaced by a newly-added channel
    const is_manually_replaced = !opsJobItemChannel.is_upcoming_product &&
                                  !!opsJobItemChannel.is_manually_replaced;

    // Implement New Mapping on a freezer / chiller: a SKU that stays is filled to its capacity in
    // the NEW mapping (Brian, 2026-11-21), and a new SKU's row carries its own capacity (its
    // vend_channels row may be a retired one with an old capacity). Before Stock In only; after it
    // the row's stored capacity is used, as for every row.
    const isSkuSwap = opsJobItem.value.stock_action_type === 'implement_new_mapping'
      && ['smart_freezer', 'smart_chiller'].includes(opsJobItem.value.vend?.machine_type)
      && props.opsJobItem.data.status < 3;
    const swapCapacity = (() => {
      if (!isSkuSwap || is_replaced) return null;
      if (opsJobItemChannel.is_upcoming_product) return Number(opsJobItemChannel.capacity) || 0;
      const cap = props.upcomingSkuCapacities?.[opsJobItemChannel.product_id ?? opsJobItemChannel.vendChannel?.product?.id];
      return cap == null ? null : Number(cap);
    })();

    // picked logic
    const finalProduct = opsJobItemChannel.product || opsJobItemChannel.vendChannel.product;
    let pickedQty = 0;
    if (opsJobItem.value.status >= 2) {
      pickedQty = opsJobItemChannel.picked_qty;
    } else {
      if (is_return_stock || is_onsite_adjustment) {
        // Restore previously saved negative qty if it exists, otherwise default to 0
        pickedQty = (opsJobItemChannel.saved_picked_qty != null && opsJobItemChannel.saved_picked_qty <= 0)
          ? opsJobItemChannel.saved_picked_qty
          : 0;
      } else if (is_manually_replaced) {
        // Manually replaced: pick qty defaults to 0 (driver shouldn't pick from this channel)
        pickedQty = opsJobItemChannel.saved_picked_qty !== null ? opsJobItemChannel.saved_picked_qty : 0;
      } else if (is_replaced) {
        pickedQty = -opsJobItemChannel.qty;
      } else {
        const activeProduct = opsJobItemChannel.product || opsJobItemChannel.vendChannel.product;
        // A SKU that stays may now hold fewer than it has: the pick is then negative (take the
        // extra out), so the machine ends at the new capacity.
        const initialDefault = swapCapacity != null
          ? (opsJobItemChannel.is_upcoming_product ? swapCapacity : swapCapacity - opsJobItemChannel.vendChannel.qty)
          : (opsJobItemChannel.is_upcoming_product ? UPCOMING_DEFAULT_PICKED_QTY : (opsJobItemChannel.vendChannel.capacity - opsJobItemChannel.vendChannel.qty));
        pickedQty = initialDefault;

        if (opsJobItemChannel.saved_picked_qty != null) {
          // Always respect the user's explicitly saved value, including 0.
          // Previously, upcoming products with saved_picked_qty === 0 were forced back to the default,
          // which made "Save & Freeze 'To Pick Qty'" appear to ignore a user setting 0.
          pickedQty = opsJobItemChannel.saved_picked_qty;
        } else if (activeProduct) {
          if (!activeProduct.is_available) {
            // Nothing comes from the warehouse, but units over a smaller new capacity still come out.
            pickedQty = swapCapacity != null ? Math.min(0, initialDefault) : 0;
          } else if (activeProduct.max_ops_job_pick_limit != null && !opsJobItem.value.is_ignore_limit) {
            let maxLimit = activeProduct.max_ops_job_pick_limit;
            let currentQty = opsJobItemChannel.is_upcoming_product ? 0 : opsJobItemChannel.vendChannel.qty;
            let limitBasedQty = Math.max(0, maxLimit - currentQty);

            if (limitBasedQty < pickedQty) {
                pickedQty = limitBasedQty;
            }
          }
        }
      }

    }

    // Default refill (Stock In) logic
    let refill = opsJobItemChannel.actual_qty;
    if (opsJobItem.value.status == 2 && (refill === null || refill === 0)) {
      if (is_return_stock) {
        // Use pickedQty (the user-selected partial return) as the refill default.
        // Fall back to full -currentQty only if pickedQty is still 0 (untouched).
        const currentQty = opsJobItemChannel.vendChannel ? opsJobItemChannel.vendChannel.qty : opsJobItemChannel.qty;
        refill = pickedQty !== 0 ? pickedQty : -currentQty;
      } else if (is_onsite_adjustment) {
        // Onsite Adjustment: Stock In always defaults to 0
        refill = 0;
      } else if (is_manually_replaced) {
        // Manually replaced: use live vendChannel.qty so that any sales since job creation
        // are reflected in the default stock-in value (e.g. qty was 25, one sold → now -24)
        const liveQty = opsJobItemChannel.vendChannel ? opsJobItemChannel.vendChannel.qty : opsJobItemChannel.qty;
        refill = -liveQty;
      } else if (is_replaced) {
        refill = -opsJobItemChannel.qty;
      } else {
        refill = pickedQty;
      }
    }


    // Blind SKU: while the channel is still LIVE (not frozen, not yet picked), the
    // flavour rows initialise from the cap-aware backend split (respects each
    // flavour's "Capped Qty per Channel" + the housing cap) and the parent pick /
    // refill is their sum. Once frozen (saved_picked_qty) or picked (status >= 2),
    // the parent's own value (saved / actual picked / actual stock-in) stays
    // authoritative and is only SPLIT onto the flavour rows for display — the
    // backend to_pick is always live-needed and must not overwrite those.
    const blindRaw = opsJobItemChannel.blind_children || [];
    const blindIsLive = opsJobItem.value.status < 2 && opsJobItemChannel.saved_picked_qty == null;
    let blindKids = [];
    if (blindRaw.length) {
      if (blindIsLive) {
        blindKids = blindRaw.map((c) => ({ ...c, picked: c.to_pick, refill: c.to_pick }));
      } else {
        const pAlloc = jsAllocateByWeight(pickedQty, blindRaw);
        const rAlloc = jsAllocateByWeight(refill, blindRaw);
        blindKids = blindRaw.map((c, i) => ({ ...c, picked: pAlloc[i], refill: rAlloc[i] }));
      }
    }
    const blindTotal = blindKids.reduce((s, c) => s + (Number(c.picked) || 0), 0);

    return {
      ...opsJobItemChannel.vendChannel,
      id: opsJobItemChannel.id,
      // Cents. ops_job_item_channels.amount is the job-creation snapshot of
      // vend_channels.amount (cents); VendChannelResource returns dollars, so
      // the fallback must be re-scaled or the subtotals go 100x off.
      amount: opsJobItemChannel.amount || Math.round((opsJobItemChannel.vendChannel?.amount || 0) * 100),
      // Reference price (dollars) for the product under the site's Reference
      // Price Type (RP1..RP5) - from selling_prices, not vend_channels.amount.
      // Shown under the product name; null when the product has no price row.
      ref_price: (() => {
        const p = opsJobItemChannel.product || opsJobItemChannel.vendChannel?.product
        const cents = p ? props.referencePrices?.[p.id] : undefined
        return cents == null ? null : Number(cents) / Math.pow(10, operatorCountry?.currency_exponent || 0)
      })(),
      is_upcoming_product: opsJobItemChannel.is_upcoming_product,
      is_replaced: is_replaced,
      // Where the line goes in the new mapping while a SKU swap is staged (else its own code): grouping and labels
      // only. `code` stays the machine row's code, which saves and Stock In send.
      ...(() => {
        const at = swapPlaceOf({
          code: opsJobItemChannel.vendChannel?.code,
          stagedCode: opsJobItemChannel.vend_channel_code,
          productId: opsJobItemChannel.product_id ?? opsJobItemChannel.vendChannel?.product?.id,
          upcoming: !!opsJobItemChannel.is_upcoming_product,
          leaving: is_replaced,
        }, swapPlaces)
        return { place: at.place, was_place: at.was, place_in_new_layout: at.newLayout }
      })(),
      is_manually_replaced: is_manually_replaced,
      is_return_stock: is_return_stock,
      is_onsite_adjustment: is_onsite_adjustment,
      replaces_channel_id: opsJobItemChannel.replaces_ops_job_item_channel_id || null,
      vend_channel_id: opsJobItemChannel.vend_channel_id,
      error_settled_at_formatted: opsJobItemChannel.error_settled_at_formatted,
      is_error_settle: opsJobItemChannel.is_error_settle,
      ops_job_item_channel_id: opsJobItemChannel.id,
      picked_limit: (opsJobItemChannel.product || opsJobItemChannel.vendChannel.product) && (opsJobItemChannel.product || opsJobItemChannel.vendChannel.product).max_ops_job_pick_limit != null && !opsJobItem.value.is_ignore_limit ? (opsJobItemChannel.product || opsJobItemChannel.vendChannel.product).max_ops_job_pick_limit : null,
      before_picked: opsJobItemChannel.picked_before_qty,
      picked: (blindKids.length && blindIsLive) ? blindTotal : pickedQty,
      // Per-SKU freeze tracking:
      //   saved_picked_qty != null  -> SKU is "frozen" (RED): qty was
      //     manually fixed by an operator and will NOT follow live Needed
      //     Qty when sales happen. The "Save & Freeze 'To Pick Qty'"
      //     button writes this column.
      //   saved_picked_qty == null  -> SKU is "live" (BLUE): qty defaults
      //     to (capacity - qty) and updates on each page load as sales
      //     come in.
      // is_user_modified / is_user_unfreeze are local-only flags used to
      // decide which rows to POST on save (untouched rows are skipped so
      // their frozen/live state is preserved server-side).
      saved_picked_qty: opsJobItemChannel.saved_picked_qty,
      is_user_modified: false,
      is_user_unfreeze: false,
      before_refill: opsJobItemChannel.actual_before_qty,
      refill: (blindKids.length && blindIsLive) ? blindTotal : refill,
      product: opsJobItemChannel.product ? opsJobItemChannel.product : (opsJobItemChannel.vendChannel.product ? {
        ...opsJobItemChannel.vendChannel.product,
      } : null),
      vmc_before_qty: opsJobItemChannel.vmc_before_qty,
      vmc_after_qty: opsJobItemChannel.vmc_after_qty,
      // Smart Freezer Driver tasks (FreezerStockTake): the office's ticks and the confirmed stock-take.
      task_stock_take: !!opsJobItemChannel.task_stock_take,
      task_check_expired: !!opsJobItemChannel.task_check_expired,
      task_added_on_site: !!opsJobItemChannel.task_added_on_site,
      task_by_system: !!opsJobItemChannel.task_by_system,
      stocktake_system_qty: opsJobItemChannel.stocktake_system_qty,
      stocktake_counted_qty: opsJobItemChannel.stocktake_counted_qty,
      stocktake_removed_qty: opsJobItemChannel.stocktake_removed_qty,
      stocktake_count_diff: opsJobItemChannel.stocktake_count_diff,
      stocktake_total_adjustment: opsJobItemChannel.stocktake_total_adjustment,
      blind_children: blindKids,
      // set static capacity and qty once opsJobItem status is more than 3 (stocked in)
      capacity: swapCapacity != null ? swapCapacity : (props.opsJobItem.data.status >= 3 ? opsJobItemChannel.capacity : opsJobItemChannel.vendChannel.capacity),
      qty: opsJobItemChannel.is_upcoming_product ? 0 : (props.opsJobItem.data.vendChannelRecord ? opsJobItemChannel.vmc_before_qty : (props.opsJobItem.data.status >= 3 ? opsJobItemChannel.qty : opsJobItemChannel.vendChannel.qty)),
      virtual_is_error: opsJobItemChannel.virtual_is_error,
    }
  })

  // Manually-added channels (capacity=0, qty=0) always go to the bottom so they
  // don't disrupt the main channel order (which is sorted by channel code).
  // Exception: channels with a replaces_channel_id go right after the channel they replace.
  channels.value.sort((a, b) => {
    // Channels with a replacement link: keep them after their parent (handled below)
    const aIsNewNoReplace = Number(a.capacity) === 0 && Number(a.qty) === 0 && !a.replaces_channel_id
    const bIsNewNoReplace = Number(b.capacity) === 0 && Number(b.qty) === 0 && !b.replaces_channel_id
    if (aIsNewNoReplace && !bIsNewNoReplace) return 1
    if (!aIsNewNoReplace && bIsNewNoReplace) return -1
    return 0
  })

  // Re-position channels that replace another: insert them immediately after their replaced channel
  const replacementChannels = channels.value.filter(c => c.replaces_channel_id)
  for (const replacement of replacementChannels) {
    const currentIdx = channels.value.indexOf(replacement)
    if (currentIdx === -1) continue
    channels.value.splice(currentIdx, 1)
    const replacedIdx = channels.value.findIndex(c => c.id === replacement.replaces_channel_id)
    if (replacedIdx !== -1) {
      channels.value.splice(replacedIdx + 1, 0, replacement)
    } else {
      channels.value.push(replacement)
    }
  }

  // One page: every basket is one box, so a SKU added at the end moves into its basket (the order inside is kept).
  if (onePage.value) {
    channels.value = channels.value.map((c, i) => ({ c, i, b: basketOf(placeOf(c)) ?? 99 })).sort((x, y) => x.b - y.b || x.i - y.i).map(x => x.c)
  }

  // A staged SKU swap reads in the new mapping's order, basket by basket (each line at its place), as the driver lays it.
  if (swapPlaces) {
    channels.value = channels.value.map((c, i) => ({ c, i })).sort((x, y) => compareByPlace(x.c, y.c) || x.i - y.i).map(x => x.c)
  }

  // CityBox, and older freezer items: SKUs ticked for stock-take are picked LAST, so they sit on top for the count on site (Brian, 2026-12-02,
  // job 61200): while the item is Pending they go to a bottom section, each part keeping its channel order. Read
  // from the saved ticks at load, so a row stays where it is while the office ticks and moves on the next load.
  pickLastIds.value = new Set()
  if (props.freezerStockTake?.applies && !onePage.value && Number(props.opsJobItem.data.status) === 1) {
    const last = channels.value.filter(c => c.task_stock_take && !c.is_upcoming_product)
    if (last.length) {
      channels.value = channels.value.filter(c => !last.includes(c)).concat(last)
      pickLastIds.value = new Set(last.map(c => c.id))
    }
  }
}

function getDefaultForm() {
  return {
    cash_amount: '',
    cashless_amount: '',
    temp_cash_amount_from_vmc: '',
    remarks: '',
  }
}

// Refill options: original is_replaced/is_return_stock logic preserved;
// normal channels get full range from -currentQty to +capacity so user can reduce stock.
// Unavailable products also get the full range (both negative and positive).
// ---- Blind SKU helpers --------------------------------------------------
function isBlindParent(channel) {
  return !!(channel.blind_children && channel.blind_children.length);
}

// Largest-Remainder split of `total` whole units across children by weight,
// excluding unavailable flavours. Mirrors the backend allocator so parent and
// children always reconcile exactly.
function jsAllocateByWeight(total, children) {
  const t = Math.max(0, Number(total) || 0);
  const res = children.map(() => 0);
  const elig = children
    .map((c, i) => ({ i, w: c.is_available ? (Number(c.weight_pct) || 0) : 0 }))
    .filter((c) => c.w > 0);
  const W = elig.reduce((s, c) => s + c.w, 0);
  if (t <= 0 || W <= 0) return res;
  let used = 0;
  const rema = [];
  elig.forEach((c) => {
    const share = Math.floor((t * c.w) / W);
    res[c.i] = share;
    used += share;
    rema.push({ i: c.i, r: t * c.w - share * W, w: c.w });
  });
  rema.sort((a, b) => b.r - a.r || b.w - a.w || a.i - b.i);
  for (let k = 0; k < t - used; k++) res[rema[k].i]++;
  return res;
}

// Per-child To-Pick options: 0 .. (housing room minus what siblings already take),
// further clamped by the housing's cap and this flavour's own "Capped Qty per
// Channel". Bypass Capped Qty (is_ignore_limit) lifts the caps.
function getChildPickOptions(channel, child) {
  const ignore = !!opsJobItem.value.is_ignore_limit;
  let roomTotal = Math.max(0, (Number(channel.capacity) || 0) - (Number(channel.qty) || 0));
  if (!ignore && channel.picked_limit != null) {
    roomTotal = Math.min(roomTotal, Number(channel.picked_limit));
  }
  const others = (channel.blind_children || [])
    .filter((c) => c !== child)
    .reduce((s, c) => s + (Number(c.picked) || 0), 0);
  let max = Math.max(0, roomTotal - others);
  if (!ignore && child.cap != null) {
    max = Math.min(max, Number(child.cap));
  }
  const opts = [];
  for (let i = 0; i <= max; i++) opts.push(i);
  return opts;
}

// A flavour's pick changed -> parent (physical channel) pick = sum of flavours,
// then run the normal pick handler so freeze/cap/save logic stays intact.
function onChildPickChanged(channel) {
  channel.picked = (channel.blind_children || []).reduce((s, c) => s + (Number(c.picked) || 0), 0);
  onPickQtyChanged(channel);
}

// Per-child Stock-In (refill) options: same clamps as To-Pick (housing room +
// housing cap + per-flavour cap), minus what siblings already stock.
function getChildRefillOptions(channel, child) {
  const ignore = !!opsJobItem.value.is_ignore_limit;
  let room = Math.max(0, (Number(channel.capacity) || 0) - (Number(channel.qty) || 0));
  if (!ignore && channel.picked_limit != null) {
    room = Math.min(room, Number(channel.picked_limit));
  }
  const others = (channel.blind_children || [])
    .filter((c) => c !== child)
    .reduce((s, c) => s + (Number(c.refill) || 0), 0);
  let max = Math.max(0, room - others);
  if (!ignore && child.cap != null) {
    max = Math.min(max, Number(child.cap));
  }
  const opts = [];
  for (let i = 0; i <= max; i++) opts.push(i);
  return opts;
}

// A flavour's stock-in changed -> parent (physical channel) refill = sum of flavours.
function onChildRefillChanged(channel) {
  channel.refill = (channel.blind_children || []).reduce((s, c) => s + (Number(c.refill) || 0), 0);
}

function getRefillOptions(channel) {
  if (channel.is_replaced || channel.is_return_stock) {
    // Return stock: 0 to -capacity (negative-only range)
    return Array.from({ length: channel.capacity + 1 }, (_, i) => -(i));
  }
  // Manually-added channels (capacity=0, qty=0): allow 0–30 for stock-in
  if (Number(channel.capacity) === 0 && Number(channel.qty) === 0) {
    return Array.from({ length: 31 }, (_, i) => i); // 0 to 30
  }
  const negCount = Math.max(0, baseQty(channel) || 0);
  const posCount = Number(channel.capacity) || 0;
  const options = [];
  for (let v = -negCount; v <= posCount; v++) {
    options.push(v);
  }
  return options;
}

// Pick options: range from -currentQty to +capacity so user can select
// both negative and positive values even when the product is unavailable.
// For manually-added channels (capacity=0 at vend level), allow 0–30 to let
// the driver pick stock into the freshly-activated slot.
function getPickOptions(channel) {
  if (Number(channel.capacity) === 0 && Number(channel.qty) === 0) {
    return Array.from({ length: 31 }, (_, i) => i); // 0 to 30
  }
  const negCount = Number(channel.qty) || 0;
  const posCount = Number(channel.capacity) || 0;
  const options = [];
  for (let v = -negCount; v <= posCount; v++) {
    options.push(v);
  }
  return options;
}

// subtotals
function getSubtotalNeeded() {
  return channels.value.filter(c => !c.is_replaced).reduce((acc, channel) => {
    return acc + (Number(channel.capacity) - baseQty(channel));
  }, 0);
}

function getSubtotalCapacity() {
  return channels.value.filter(c => !c.is_replaced).reduce((acc, channel) => {
    return acc + (Number(channel.capacity));
  }, 0);
}

function getSubtotalPicked() {
  return channels.value.reduce((acc, channel) => {
    return acc + Number(channel.picked);
  }, 0);
}

// Reference price in dollars (converted from selling_prices cents in the row map).
function formatPrice(price) {
  const digits = operatorCountry.is_currency_exponent_hidden ? 0 : operatorCountry.currency_exponent
  return operatorCountry.currency_symbol + Number(price).toLocaleString(undefined, {minimumFractionDigits: digits, maximumFractionDigits: digits})
}

function getSubtotalPickedAmount() {
  const sum = channels.value.reduce((acc, channel) => {
    return acc + (Number(channel.picked) * Number(channel.amount));
  }, 0);
  return sum / Math.pow(10, operatorCountry?.currency_exponent || 0);
}

function getSubtotalRefill() {
  return channels.value.reduce((acc, channel) => {
    return acc + Number(channel.refill);
  }, 0);
}

function getSubtotalRefillAmount() {
  const sum = channels.value.reduce((acc, channel) => {
    return acc + (Number(channel.refill) * Number(channel.amount));
  }, 0);
  return sum / Math.pow(10, operatorCountry?.currency_exponent || 0);
}

function getSubtotalVMCInventoryCount() {
  return channels.value.reduce((acc, channel) => {
    return acc + Number(channel.qty) + Number(channel.refill);
  }, 0);
}

function getSubtotalVMCBeforeQty() {
  return channels.value.filter(c => !c.is_replaced).reduce((acc, channel) => {
    return acc + Number(channel.vmc_before_qty);
  }, 0);
}

function getSubtotalVMCAfterQty() {
  return channels.value.filter(c => !c.is_replaced).reduce((acc, channel) => {
    return acc + Number(channel.vmc_after_qty);
  }, 0);
}

function getSubtotalVMCQty() {
  return channels.value.filter(c => !c.is_replaced).reduce((acc, channel) => {
    return acc + (Number(channel.vmc_after_qty) - Number(channel.vmc_before_qty));
  }, 0);
}


function isErrorSettleClicked(channel) {
  router.post('/ops-jobs/item-channels/' + channel.id + '/settle-error', {
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Settled'), {
        timeout: 3000
      });
      channels.value = channels.value.map((c) => {
        if (c.id == channel.id) {
          c.is_error_settle = 1
        }
        return c
      })
    }
  })
}

function openAddChannel() {
  showAddChannel.value = true
  nextTick(() => {
    requestAnimationFrame(() => {
      // Scroll the orange "To replace" row into view — it's always below the current
      // viewport so block:'nearest' can only scroll DOWN, never up
      const mobileRow = replaceRowRefMobile.value
      const desktopRow = replaceRowRefDesktop.value
      const el = (mobileRow && mobileRow.getBoundingClientRect().height > 0)
        ? mobileRow
        : desktopRow
      el?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
    })
  })
}

function onAddChannel() {
  if (!newChannelCode.value) {
    toast.error(t('Please select a channel.'), { timeout: 3000 })
    return
  }
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/add-channel', {
    channel_code: newChannelCode.value,
    picked_qty: newChannelPickedQty.value,
    replace_channel_id: replaceChannelId.value || null,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Channel added successfully'), { timeout: 3000 })
      showAddChannel.value = false
      newChannelCode.value = null
      newChannelPickedQty.value = 5
      replaceChannelId.value = null
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: () => loadingData()
      })
    },
    onError: () => {
      toast.error(t('Failed to add channel. Please try again.'), { timeout: 3000 })
    }
  })
}

function onDeleteChannel(channel) {
  const approval = confirm(t('Are you sure you want to remove channel #:code?', { code: channel.code }));
  if (!approval) return;

  router.delete('/ops-jobs/item-channels/' + channel.id, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Channel removed successfully'), { timeout: 3000 })
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: () => loadingData()
      })
    },
    onError: () => {
      toast.error(t('Failed to remove channel. Please try again.'), { timeout: 3000 })
    }
  })
}

function onConfirmClicked() {
  let isConfirm = false;
  let confirmText = '';

  if(form.value.status == 1) {
    const isAutoPickAction = AUTO_PICK_STOCK_ACTIONS.includes(opsJobItem.value.stock_action_type);
    confirmText = isAutoPickAction
      ? t('Are you sure you want to mark as Picked? (No stock picking required for this action) ')
      : t('Are you sure you want to Picked? ');
    isConfirm = true;
  }

  if(form.value.status == 2) {
    confirmText = t('Are you sure you want to Stock In? ');
    isConfirm = true;
  }

  // Cash checks only where cash exists — a CityBox chiller or Smart Freezer has no cash block.
  if(form.value.status == 2 && showsCash.value && form.value.cash_amount == 0) {
    confirmText += t('Cash Collected = 0; ');
    isConfirm = true;
  }

  if(form.value.status == 2 && showsCash.value && form.value.temp_cash_amount_from_vmc == 0) {
    confirmText += t('VMC Cash Amount = 0; ');
    isConfirm = true;
  }

  if(isConfirm) {
    const approval = confirm(confirmText);
    if (!approval) {
        return;
    }
  }

  submitStatus()
}

function submitStatus(extra = {}) {
  if (statusSubmitting.value) {
    return;
  }
  statusSubmitting.value = true
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/confirm', {
    channels: channels.value.map((channel) => {
      return {
        id: channel.ops_job_item_channel_id,
        code: channel.code,
        capacity: channel.capacity,
        picked: channel.picked,
        qty: channel.qty,
        refill: channel.refill,
      }
    }),
    ...form.value,
    ...extra,
  }, {
    preserveScroll: true,
    onFinish: () => { statusSubmitting.value = false },
    onError: (errors) => {
      const message = errors?.stock_take || errors?.after_photo
      if (message) toast.error(message, { timeout: 8000 })
      // A sale since the page loaded, or a basket ticked elsewhere: show the new figures, keep the driver's counts.
      if (errors?.stock_take && onePage.value) {
        stockInCard.value = false
        reloadItem()
      }
    },
    onSuccess: () => {
      stockInCard.value = false
      toast.success(t('Successfully Updated'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem', 'freezerStockTake'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
          // Just stocked in a chiller or freezer: ask for the after photo while the driver is still at it.
          if (hasRestockPhotos.value && opsJobItem.value.status >= 3 && !restockPhotos.value.after.length) {
            afterPhotoPrompt.value = true
          }
        }
      })
    }
  })
}

function onSaveClicked() {
  // Per-SKU freeze: only post channels the operator actually touched in
  // this session (manual qty change OR explicit "↺ Live" reset). Untouched
  // channels are intentionally NOT sent, so the backend leaves their
  // saved_picked_qty alone — frozen rows stay frozen, live rows stay
  // live and keep tracking Needed Qty as sales come in.
  const touchedChannels = channels.value.filter(c => c.is_user_modified || c.is_user_unfreeze);

  if (touchedChannels.length === 0) {
    toast.info(t('No manual changes to save.'), { timeout: 2500 });
    return;
  }

  router.post(`/ops-jobs/items/${opsJobItem.value.id}/save`, {
    channels: touchedChannels.map((channel) => {
      return {
        id: channel.ops_job_item_channel_id,
        code: channel.code,
        capacity: channel.capacity,
        picked: channel.picked,
        qty: channel.qty,
        refill: channel.refill,
        // unfreeze=true tells the backend to clear saved_picked_qty
        // (back to live). Otherwise it freezes at the posted `picked`.
        unfreeze: !!channel.is_user_unfreeze,
      }
    }),
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

// Mark a channel as manually modified by the operator. Hooked to the
// "To Pick Qty" dropdown's @change so any user-initiated value change
// flags the row for inclusion in the next save (and clears any pending
// unfreeze intent, since the operator is now setting an explicit value).
function onPickQtyChanged(channel) {
  channel.is_user_modified = true;
  channel.is_user_unfreeze = false;
}

// "↺ Live" button on a frozen row: snap the displayed To-Pick back to
// the live Needed Qty and flag the row to be unfrozen on save. We do NOT
// set is_user_modified here — that's reserved for explicit dropdown
// changes — but we DO add it to the touched list via is_user_unfreeze.
function onResetToLiveClicked(channel) {
  channel.picked = channel.capacity - channel.qty;
  channel.is_user_unfreeze = true;
  channel.is_user_modified = false;
}

function onCashCollectedClicked() {
  const approval = confirm(t('Are you sure to confirm Cash Collection?'));
  if (!approval) {
      return;
  }

  if(form.value.cash_amount == 0 || form.value.temp_cash_amount_from_vmc == 0) {
    const zeroApproval = confirm(t('Are you sure to confirm Cash Collection with 0 amount?'));
    if (!zeroApproval) {
        return;
    }
  }

  if(form.value.cash_amount == null || form.value.temp_cash_amount_from_vmc == null) {
    const nullApproval = confirm(t('Are you sure to confirm Cash Collection with 0 amount?'));
    if (!nullApproval) {
        return;
    }
  }

  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/cash-collected', {
    ...form.value,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function onIsIgnoreLimitClicked() {
  const approval = confirm(t('Are you sure to toggle Qty Limit Check?'));
  if (!approval) {
      return;
  }
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/toggle/is-ignore-limit', {}, {
    preserveScroll: true,
    onSuccess: () => {
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
    }
  })
}

// Zero-up: bulk-clear every channel's "To Pick Qty" to 0 so the user
// can hand-pick what they want from a clean slate. This is a UI-only
// mutation — the new values aren't persisted until the user hits
// "Save & Freeze 'To Pick Qty'" (which posts the channels array via
// onSaveClicked). We skip channels that aren't user-editable:
//   - is_replaced  : picked is locked at -qty (full return because the
//                    channel is being replaced); zeroing would change
//                    the semantic meaning of the row.
// All other modes — normal pick, manually_replaced, return_stock,
// onsite_adjustment, upcoming products under "Implement New Mapping" —
// support picked = 0 as a valid value, so they're cleared.
function onZeroUpPickQtyClicked() {
  const approval = confirm(t('Set every channel\'s To Pick Qty to 0? You\'ll still need to click "Save & Freeze \'To Pick Qty\'" to persist this.'));
  if (!approval) {
    return;
  }
  let cleared = 0;
  channels.value.forEach((channel) => {
    if (channel.is_replaced) return;
    if (channel.picked !== 0) {
      channel.picked = 0;
      // Bulk-clear counts as a manual change per channel so that on
      // "Save & Freeze 'To Pick Qty'" every zeroed row is sent and
      // its saved_picked_qty is persisted (otherwise the post-save
      // reload would snap them back to live Needed Qty).
      channel.is_user_modified = true;
      channel.is_user_unfreeze = false;
      cleared++;
    }
    // Blind SKU: also zero the per-flavour rows so the display matches the
    // (now-zero) housing total instead of keeping their old split.
    if (channel.blind_children && channel.blind_children.length) {
      channel.blind_children.forEach((child) => { child.picked = 0; });
    }
  });
  toast.success(tc('Zeroed To Pick Qty on :count channel. Click "Save & Freeze \'To Pick Qty\'" to persist.|Zeroed To Pick Qty on :count channels. Click "Save & Freeze \'To Pick Qty\'" to persist.', cleared), {
    timeout: 4000
  });
}

function onUndoCashCollectedClicked() {
  const approval = confirm(t('Are you sure to undo Cash Collection?'));
  if (!approval) {
      return;
  }
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/undo-cash-collected', {
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Updated'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function onSaveFormClicked() {
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/update', form.value, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
    }
  })
}

function onSaveRemarksClicked() {
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/update/remarks', {remarks: form.value.remarks}, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Saved'), {
        timeout: 3000
      });
    }
  })
}

function onStatusClicked(nextStatus) {

  if(nextStatus == 99) {
    const approval = confirm(t('Are you sure to cancel this job?'));
    if (!approval) {
        return;
    }
  }
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/status', {
    ...form.value,
    nextStatus: nextStatus,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Updated'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function onUndoStatusClicked(opsJobItemID) {
  const approval = confirm(stockTakeCounting.value
    ? t('Undo Picked? Any stock-take counts not confirmed yet will be lost.')
    : t('Are you sure to undo this status?'));
  if (!approval) {
      return;
  }
  if (statusSubmitting.value) {
    return;
  }
  statusSubmitting.value = true
  router.post('/ops-jobs/items/' + opsJobItemID + '/undo-status', {
  }, {
    preserveScroll: true,
    onFinish: () => { statusSubmitting.value = false },
    onError: (errors) => { if (errors?.stock_take) toast.error(errors.stock_take, { timeout: 6000 }) },
    onSuccess: () => {
      toast.success(t('Successfully Updated'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function onVerifyClicked(verify) {
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/verify', {
    verify: verify
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Verified'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function formatDatetime(value) {
  return moment(value).format('YYMMDD hh:mm A');
}

// Chiller channel code = <layer><position 2 digits> (101…699; legacy 2-digit = <layer><pos>).
function layerOf(code) {
  const s = String(code ?? '')
  return s.length >= 3 ? Number(s.slice(0, -2)) : Number(s[0])
}
function layerDividerBefore(i) {
  if (!opsJobItem.value?.is_citybox_chiller) return false
  const cur = channels.value[i]
  if (!cur) return false
  const prev = channels.value[i - 1]
  return !prev || layerOf(placeOf(prev)) !== layerOf(placeOf(cur)) || pickLastDividerBefore(i)
}
// Counted within the row's own section, so the pick-last section's layers read their own SKUs.
function layerSkuCount(channel) {
  const layer = layerOf(placeOf(channel))
  const last = pickLastIds.value.has(channel.id)
  return channels.value.filter(c => layerOf(placeOf(c)) === layer && pickLastIds.value.has(c.id) === last).length
}
function pickLastDividerBefore(i) {
  const cur = channels.value[i]
  if (!cur || !pickLastIds.value.has(cur.id)) return false
  const prev = channels.value[i - 1]
  return !prev || !pickLastIds.value.has(prev.id)
}

// Vend::disallowedStockActions, flattened onto the item by OpsJobItemResource.
function stockActionAllowed(type) {
  const list = opsJobItem.value?.disallowed_stock_actions
  return !Array.isArray(list) || !list.includes(type)
}

function onUpdateStockAction(type) {
  let typeName = tk('normal job');
  if (type == 'implement_new_mapping') typeName = tk('Implement New Mapping');
  else if (type == 'return_stock') typeName = tk('Return Stock');
  else if (type == 'melted_stock') typeName = tk('Melted Ice Cream (discard, no coldroom credit)');
  else if (type == null) typeName = tk('Reset to Normal Job');

  const approval = confirm(t('Are you sure to :action?', { action: t(typeName) }));
  if (!approval) {
      return;
  }
  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/update/stock-action', {
    stock_action_type: type,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Successfully Updated'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: page => {
          loadingData()
        }
      })
    }
  })
}

function onUndoStockActionClicked() {
  const approval = confirm(t('Are you sure? This will clear the stock action and revert the item back to Pending status.'));
  if (!approval) return;

  router.post('/ops-jobs/items/' + opsJobItem.value.id + '/undo-stock-action', {}, {
    preserveScroll: true,
    onSuccess: () => {
      toast.success(t('Stock action cleared, item reverted to Pending'), {
        timeout: 3000
      });
      router.reload({
        only: ['opsJobItem'],
        replace: true,
        preserveState: true,
        onSuccess: () => loadingData()
      })
    }
  })
}

function onDeleteClicked() {
  const approval = confirm(t('Are you sure you want to delete this job item? This action cannot be undone.'));
  if (!approval) return;

  router.delete('/ops-jobs/items/' + opsJobItem.value.id, {}, {
    onSuccess: () => {
      toast.success(t('Job item deleted successfully'), {
        timeout: 3000
      });
    }
  })
}

function statusClass(status) {
  let statusClass = ''
  switch(status) {
    case 1:
      statusClass = 'bg-blue-400 text-white'
      break;
    case 2:
      statusClass = 'bg-yellow-400 text-gray-800'
      break;
    case 3:
    case 4:
      statusClass = 'bg-green-400 text-gray-800'
      break;
    case 98:
    case 99:
      statusClass = 'bg-red-500 text-white'
      break;
  }
  return statusClass
}

</script>