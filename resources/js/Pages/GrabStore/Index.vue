<template>
  <Head :title="$t('Grab Stores')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Grab Stores') }}
      </h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3">
      <div v-if="flashSuccess" class="mb-3 rounded-md bg-green-50 border border-green-200 px-3 py-2 text-sm text-green-800">
        {{ flashSuccess }}
      </div>

      <div class="-mx-3 sm:-mx-6 lg:-mx-8 bg-white rounded-md border my-3 px-3 py-3">
        <!-- Totals: one click filters the list. -->
        <div class="flex flex-wrap gap-2 mb-4">
          <button
            v-for="chip in statusChips"
            :key="chip.key"
            type="button"
            class="inline-flex items-center gap-1 rounded-full border px-3 py-1 text-sm"
            :class="filters.status === chip.key ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-300 text-gray-700 hover:bg-gray-50'"
            @click="setStatus(chip.key)"
          >
            <span>{{ chip.name }}</span>
            <span class="font-semibold">{{ totals[chip.key] ?? 0 }}</span>
          </button>
          <div class="flex-1"></div>
          <a href="/grab-stores/grab-info/export" :class="actionClass + ' inline-flex items-center py-2'">{{ $t('Grab info CSV') }}</a>
          <button v-if="canUpdate" type="button" :class="actionClass + ' py-2'" @click="openImport()">{{ $t('Import Grab info') }}</button>
          <Button
            v-if="canUpdate"
            class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-4 py-2 text-sm font-medium text-white hover:bg-green-600"
            @click="openAdd()"
          >
            <PlusIcon class="h-4 w-4" aria-hidden="true" />
            <span>{{ $t('Add store') }}</span>
          </Button>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-2">
          <OperatorFilter v-model="filters.operators" />
          <SearchInput :placeholderStr="$t('4 to 5 Digits Number')" v-model="filters.codes" @keyup.enter="search()">
            {{ $t('Machine ID') }}
            <span class="text-[9px]">
              {{ $t('("," for multiple)') }}
            </span>
          </SearchInput>
          <SearchInput :placeholderStr="$t('Grab store')" v-model="filters.search" @keyup.enter="search()">
            {{ $t('Search') }}
          </SearchInput>
        </div>
        <div class="mt-3 flex items-center justify-between">
          <Button
            class="inline-flex space-x-1 items-center rounded-md border border-green bg-green-500 px-5 py-2 text-sm font-medium text-white hover:bg-green-600"
            @click="search()"
          >
            <MagnifyingGlassIcon class="h-4 w-4" aria-hidden="true" />
            <span>{{ $t('Search') }}</span>
          </Button>
          <div class="text-right">
            <p class="text-sm text-gray-700">
              {{ $t('Showing :from to :to of :total results', { from: stores.meta.from ?? 0, to: stores.meta.to ?? 0, total: stores.meta.total }) }}
            </p>
            <p class="text-sm text-gray-700">
              {{ $t('Grab sales of these stores: :week last 7 days · :month last 30 days', { week: money(salesTotals?.sales_7d), month: money(salesTotals?.sales_30d) }) }}
            </p>
          </div>
        </div>
      </div>

      <div class="mt-4 -mx-3 sm:-mx-6 lg:-mx-8 shadow-sm ring-1 ring-black ring-opacity-5 overflow-x-auto bg-white">
        <table class="min-w-full border-separate" style="border-spacing: 0">
          <thead class="bg-gray-100">
            <tr class="divide-x divide-gray-200">
              <TableHead>#</TableHead>
              <TableHead>{{ $t('Grab store') }}</TableHead>
              <TableHead>{{ $t('Machine') }}</TableHead>
              <TableHead>{{ $t('Status') }}</TableHead>
              <TableHead>{{ $t('Grab\'s machine ID') }}</TableHead>
              <TableHead>{{ $t('Orders') }}</TableHead>
              <TableHead v-for="column in salesColumns" :key="column.key">
                <button type="button" class="inline-flex items-center gap-1 hover:text-indigo-700" :title="$t('Sort by this, highest first')" @click="sortBy(column.key)">
                  <span>{{ column.name }}</span>
                  <span :class="filters.sort === column.key ? 'text-indigo-700' : 'text-gray-300'">▼</span>
                </button>
              </TableHead>
              <TableHead></TableHead>
            </tr>
          </thead>
          <tbody class="bg-white">
            <tr v-for="(store, index) in rows" :key="store.id" class="divide-x divide-gray-200 align-top" :class="index % 2 ? 'bg-gray-50' : 'bg-white'">
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-center">
                {{ (stores.meta.from ?? 1) + index }}
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-left">
                <div class="font-mono whitespace-nowrap">{{ store.ref_number }}</div>
                <div class="text-xs text-gray-500">{{ store.operator?.code }}</div>
                <div v-if="store.remarks" class="text-xs text-gray-500 whitespace-pre-wrap">{{ store.remarks }}</div>
                <div v-if="store.grab" class="mt-1 max-w-xs text-xs">
                  <div class="text-gray-800">{{ store.grab.name }}</div>
                  <div class="text-gray-500">{{ [store.grab.address, store.grab.postal_code].filter(Boolean).join(', ') }}</div>
                </div>
                <div class="mt-1 flex flex-wrap gap-1">
                  <span v-if="!store.grab" class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-500">{{ $t('Not read from Grab yet') }}</span>
                  <span v-if="store.grab_address_mismatch" class="rounded bg-red-50 px-1.5 py-0.5 text-xs font-semibold text-red-700" :title="$t('Machine\'s Site: :address', { address: siteText(store.site_address) })">{{ $t('Grab address is not the machine\'s Site') }}</span>
                  <span v-if="store.grab?.hours_closed" class="rounded bg-amber-50 px-1.5 py-0.5 text-xs font-semibold text-amber-800" :title="store.grab.delivery_hours.join('\n')">{{ $t('Closed by Grab hours') }}</span>
                  <span v-if="store.open_change_requests" class="rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-semibold text-indigo-700">{{ $t('Change asked of Grab') }}</span>
                </div>
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-left">
                <template v-if="store.binding">
                  <MachineIdLink :vend="store.binding.vend" :code="store.binding.vend ? null : store.binding.vend_code" />
                  <div class="text-xs text-gray-600">{{ store.binding.site }}</div>
                  <div class="text-xs text-gray-500">{{ $t('Since :time', { time: formatDateTime(store.binding.since) }) }}</div>
                  <div class="text-xs text-gray-400">{{ $t('Menu from :template', { template: store.binding.template }) }}</div>
                </template>
                <span v-else class="text-gray-400">{{ $t('No machine') }}</span>
                <div
                  v-for="other in store.other_open_bindings"
                  :key="other.id"
                  class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-xs text-amber-800"
                >
                  {{ $t('Also still open on machine :code since :since.', { code: other.vend_code, since: formatDateTime(other.since) }) }}
                  <button
                    v-if="canUpdate"
                    type="button"
                    class="ml-1 underline font-medium"
                    @click="closeLeftover(store, other)"
                  >{{ $t('Close that one') }}</button>
                </div>
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-left">
                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold" :class="statusClass[store.status]">
                  {{ statusNames[store.status] }}
                </span>
                <div v-if="store.status === 'paused'" class="text-xs text-gray-600 mt-1">
                  <span v-if="store.binding.pause_reason">{{ store.binding.pause_reason }}</span>
                  <span v-if="store.binding.paused_until"> · {{ $t('until :time', { time: formatDateTime(store.binding.paused_until) }) }}</span>
                </div>
                <div v-if="store.status === 'off' && store.binding" class="text-xs text-gray-500 mt-1">
                  {{ $t('Paused on Grab while off') }}
                </div>
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-center">
                <template v-if="store.grab_machine_code">
                  <span :class="store.grab_machine_code_mismatch ? 'text-red-600 font-semibold' : 'text-gray-700'">
                    {{ store.grab_machine_code }}
                  </span>
                  <div v-if="store.grab_machine_code_mismatch" class="text-xs text-red-600">
                    {{ $t('Not this machine: email Grab') }}
                  </div>
                </template>
                <span v-else class="text-gray-400">—</span>
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-center">
                <div>{{ store.orders_30d }} <span class="text-xs text-gray-500">/ 30d</span></div>
                <div class="text-xs text-gray-500">{{ store.last_order_at ? $t('Last :time', { time: formatDateTime(store.last_order_at) }) : $t('No orders') }}</div>
                <a
                  v-if="store.errors_7d"
                  :href="`/grab-errors?search=${encodeURIComponent(store.ref_number)}`"
                  class="mt-1 inline-block rounded bg-red-50 px-1.5 py-0.5 text-xs font-semibold text-red-700 hover:underline"
                  @click.stop
                >{{ $tc(':count Grab error / 7d|:count Grab errors / 7d', store.errors_7d) }}</a>
                <a
                  v-if="store.promotions_live"
                  :href="`/grab-promotions?search=${encodeURIComponent(store.ref_number)}`"
                  class="mt-1 inline-block rounded bg-indigo-50 px-1.5 py-0.5 text-xs font-semibold text-indigo-700 hover:underline"
                  @click.stop
                >{{ $tc(':count promotion on Grab|:count promotions on Grab', store.promotions_live) }}</a>
              </TableData>
              <TableData
                v-for="column in salesColumns"
                :key="column.key"
                :currentIndex="index"
                :totalLength="rows.length"
                inputClass="text-right whitespace-nowrap"
              >
                <template v-if="store.binding">
                  <div class="font-semibold">{{ money(store[column.key]) }}</div>
                  <div class="text-xs text-gray-500">{{ $tc(':count order|:count orders', store[column.key + '_orders']) }}</div>
                  <div v-if="daysOnMachine(store) < column.days" class="text-xs text-amber-700">
                    {{ $tc('Only :count day on this machine|Only :count days on this machine', daysOnMachine(store)) }}
                  </div>
                </template>
                <span v-else class="text-gray-400">—</span>
              </TableData>
              <TableData :currentIndex="index" :totalLength="rows.length" inputClass="text-left">
                <div class="flex flex-wrap gap-1">
                  <button type="button" :class="actionClass" @click="openHistory(store)">{{ $t('History') }}</button>
                  <button type="button" :class="actionClass" @click="openGrabInfo(store)">{{ $t('Grab info') }}</button>
                  <button v-if="store.binding" type="button" :class="actionClass" @click="openMenu(store)">{{ $t('On Grab now') }}</button>
                  <template v-if="canUpdate">
                    <button type="button" :class="actionClass" @click="openEdit(store)">{{ $t('Edit') }}</button>
                    <button v-if="store.binding" type="button" :class="actionClass" @click="openMove(store)">{{ $t('Move') }}</button>
                    <button v-else type="button" :class="actionClass" @click="openBind(store)">{{ $t('Put on machine') }}</button>
                    <button v-if="store.binding && store.binding.is_active" type="button" :class="actionClass" @click="openPause(store)">{{ $t('Pause') }}</button>
                    <button v-if="store.binding && !store.binding.is_active" type="button" :class="actionClass" @click="resume(store)">{{ $t('Resume') }}</button>
                    <button v-if="store.binding" type="button" :class="actionClass" @click="openUnbind(store)">{{ $t('Remove from machine') }}</button>
                    <button type="button" :class="store.is_off ? actionClass : dangerClass" @click="toggleOff(store)">
                      {{ store.is_off ? $t('Switch on') : $t('Switch off') }}
                    </button>
                  </template>
                </div>
              </TableData>
            </tr>
            <tr v-if="!rows.length">
              <td colspan="7" class="py-6 text-center text-sm text-gray-500">{{ $t('No Grab stores match.') }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Paginator v-if="rows.length" :links="stores.links" :meta="stores.meta" class="mt-3" />
    </div>

    <!-- Add store -->
    <Modal :open="modal === 'add'" @modalClose="closeModal">
      <template #header>{{ $t('Add Grab store') }}</template>
      <div class="space-y-3 text-sm">
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Operator') }}</label>
          <select v-model="addForm.operator_id" :class="inputClass">
            <option v-for="option in operatorOptions" :key="option.id" :value="option.id">{{ option.full_name ?? option.name }}</option>
          </select>
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Grab merchant ID') }}</label>
          <input v-model="addForm.ref_number" type="text" :class="inputClass" placeholder="4-C7..." />
          <p class="text-xs text-gray-500 mt-1">{{ $t('ConnectVend asks Grab about it before saving.') }}</p>
          <InputError :message="addForm.errors.ref_number" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Machine ID (optional)') }}</label>
          <input v-model="addForm.vend_code" type="text" :class="inputClass" />
          <InputError :message="addForm.errors.vend_code" />
        </div>
        <div v-if="addForm.vend_code">
          <label class="block font-medium text-gray-700">{{ $t('Grab template (menu)') }}</label>
          <select v-model="addForm.delivery_product_mapping_id" :class="inputClass">
            <option v-for="template in templatesFor(addForm.operator_id)" :key="template.id" :value="template.id">{{ template.name }}</option>
          </select>
          <InputError :message="addForm.errors.delivery_product_mapping_id" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Remarks') }}</label>
          <textarea v-model="addForm.remarks" rows="2" :class="inputClass"></textarea>
        </div>
        <label class="flex items-center gap-2 text-gray-700">
          <input v-model="addForm.skip_grab_check" type="checkbox" class="rounded border-gray-300" />
          {{ $t('Save without Grab check') }}
          <span class="text-xs text-gray-500">({{ $t('a store Grab has not integrated yet') }})</span>
        </label>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Cancel') }}</button>
          <button type="button" :class="primaryClass" :disabled="addForm.processing" @click="submitAdd">{{ $t('Save') }}</button>
        </div>
      </div>
    </Modal>

    <!-- Put on machine / Move -->
    <Modal :open="modal === 'move' || modal === 'bind'" @modalClose="closeModal">
      <template #header>
        {{ modal === 'move' ? $t('Move :ref to another machine', { ref: current?.ref_number }) : $t('Put :ref on a machine', { ref: current?.ref_number }) }}
      </template>
      <div class="space-y-3 text-sm">
        <p v-if="modal === 'move'" class="text-gray-600">
          {{ $t('Machine :code stops selling this store and the new machine starts at the same moment. The store stays open on Grab.', { code: current?.binding?.vend_code }) }}
        </p>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Machine ID') }}</label>
          <input v-model="moveForm.vend_code" type="text" :class="inputClass" />
          <InputError :message="moveForm.errors.vend_code" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Grab template (menu)') }}</label>
          <select v-model="moveForm.delivery_product_mapping_id" :class="inputClass">
            <option v-for="template in templatesFor(current?.operator_id, current?.binding?.template_id)" :key="template.id" :value="template.id">{{ template.name }}</option>
          </select>
          <InputError :message="moveForm.errors.delivery_product_mapping_id" />
        </div>
        <div v-if="modal === 'move'">
          <label class="block font-medium text-gray-700">{{ $t('Why') }}</label>
          <select v-model="moveForm.reason" :class="inputClass">
            <option v-for="key in moveReasons" :key="key" :value="key">{{ $t(unbindReasons[key]) }}</option>
          </select>
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Remarks') }}</label>
          <input v-model="moveForm.remarks" type="text" :class="inputClass" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Cancel') }}</button>
          <button type="button" :class="primaryClass" :disabled="moveForm.processing" @click="submitMove">{{ modal === 'move' ? $t('Move') : $t('Save') }}</button>
        </div>
      </div>
    </Modal>

    <!-- Pause -->
    <Modal :open="modal === 'pause'" @modalClose="closeModal">
      <template #header>{{ $t('Pause :ref', { ref: current?.ref_number }) }}</template>
      <div class="space-y-3 text-sm">
        <p class="text-gray-600">{{ $t('The store is paused on Grab: customers cannot order from it.') }}</p>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Reason') }}</label>
          <input v-model="pauseForm.reason" type="text" :class="inputClass" :placeholder="$t('e.g. machine under repair')" />
          <InputError :message="pauseForm.errors.reason" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Until (optional)') }}</label>
          <div class="flex flex-wrap gap-1 mt-1">
            <button v-for="preset in pausePresets" :key="preset.hours" type="button" :class="actionClass" @click="setPauseFor(preset.hours)">{{ preset.name }}</button>
          </div>
          <input v-model="pauseForm.until" type="datetime-local" :class="inputClass" />
          <p class="text-xs text-gray-500 mt-1">{{ $t('Empty = paused until someone presses Resume.') }}</p>
          <InputError :message="pauseForm.errors.until" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Cancel') }}</button>
          <button type="button" :class="primaryClass" :disabled="pauseForm.processing" @click="submitPause">{{ $t('Pause') }}</button>
        </div>
      </div>
    </Modal>

    <!-- Remove from machine -->
    <Modal :open="modal === 'unbind'" @modalClose="closeModal">
      <template #header>{{ $t('Remove :ref from machine :code', { ref: current?.ref_number, code: current?.binding?.vend_code }) }}</template>
      <div class="space-y-3 text-sm">
        <p class="text-gray-600">{{ $t('No machine will sell this store, so it is paused on Grab. Its history is kept.') }}</p>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Why') }}</label>
          <select v-model="unbindForm.reason" :class="inputClass">
            <option v-for="(name, key) in unbindReasons" :key="key" :value="key">{{ $t(name) }}</option>
          </select>
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Remarks') }}</label>
          <input v-model="unbindForm.remarks" type="text" :class="inputClass" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Cancel') }}</button>
          <button type="button" :class="dangerClass" :disabled="unbindForm.processing" @click="submitUnbind">{{ $t('Remove from machine') }}</button>
        </div>
      </div>
    </Modal>

    <!-- Edit store -->
    <Modal :open="modal === 'edit'" @modalClose="closeModal">
      <template #header>{{ $t('Edit Grab store :ref', { ref: current?.ref_number }) }}</template>
      <div class="space-y-3 text-sm">
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Operator') }}</label>
          <select v-model="editForm.operator_id" :class="inputClass" :disabled="!!current?.binding">
            <option v-if="current?.operator && !operatorOptions.some(option => option.id === current.operator_id)" :value="current.operator_id">{{ current.operator.name }}</option>
            <option v-for="option in operatorOptions" :key="option.id" :value="option.id">{{ option.full_name ?? option.name }}</option>
          </select>
          <p v-if="current?.binding" class="text-xs text-gray-500 mt-1">{{ $t('Take the store off its machine to change the operator: the operator decides which Grab account serves it.') }}</p>
          <InputError :message="editForm.errors.operator_id" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Grab merchant ID') }}</label>
          <input v-model="editForm.ref_number" type="text" :class="inputClass" />
          <p v-if="merchantIdChanged" class="text-xs text-gray-500 mt-1">{{ $t('ConnectVend asks Grab about the new merchant ID before saving.') }}</p>
          <InputError :message="editForm.errors.ref_number" />
        </div>
        <div>
          <label class="block font-medium text-gray-700">{{ $t('Remarks') }}</label>
          <textarea v-model="editForm.remarks" rows="2" :class="inputClass"></textarea>
          <InputError :message="editForm.errors.remarks" />
        </div>
        <label v-if="merchantIdChanged" class="flex items-center gap-2 text-gray-700">
          <input v-model="editForm.skip_grab_check" type="checkbox" class="rounded border-gray-300" />
          {{ $t('Save without Grab check') }}
        </label>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Cancel') }}</button>
          <button type="button" :class="primaryClass" :disabled="editForm.processing" @click="submitEdit">{{ $t('Save') }}</button>
        </div>
      </div>
    </Modal>

    <!-- What Grab gets for this store now (read only) -->
    <Modal :open="modal === 'menu'" @modalClose="closeModal">
      <template #header>{{ $t('On Grab now: :ref on machine :code', { ref: current?.ref_number, code: current?.binding?.vend_code }) }}</template>
      <div class="space-y-3 text-sm">
        <div v-if="menu.loading" class="text-gray-500">{{ $t('Loading…') }}</div>
        <p v-else-if="menu.failed" class="text-red-600">{{ $t('Could not load the menu.') }}</p>
        <template v-else-if="menu.data">
          <p v-if="menu.data.error" class="text-red-600">{{ menu.data.error }}</p>
          <template v-else>
            <div class="flex flex-wrap items-center gap-2">
              <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-700">
                {{ $t(':available of :items items can be ordered', { available: menu.data.counts.available, items: menu.data.counts.items }) }}
              </span>
              <span v-if="!menu.data.selling" class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">
                {{ $t('The store is not selling: Grab shows it closed.') }}
              </span>
              <span v-else-if="menu.data.grab_has_it === true" class="rounded bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">{{ $t('Grab has this menu') }}</span>
              <span v-else-if="menu.data.grab_has_it === false" class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">{{ $t('Grab has not pulled this version yet') }}</span>
            </div>
            <p class="text-xs text-gray-500">{{ $t('The menu exactly as Grab pulls it, built now from the Grab template and the machine\'s stock. Read only.') }}</p>
            <div class="overflow-x-auto">
              <table class="min-w-full text-xs border">
                <thead class="bg-gray-100">
                  <tr>
                    <th class="px-2 py-1 text-left">{{ $t('Slot') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('Product') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('Grab sub-category') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('Grab price') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('In machine') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('On open orders') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('Offered on Grab') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('On Grab') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, lineIndex) in menu.data.lines" :key="lineIndex" class="border-t align-top">
                    <td class="px-2 py-1 font-mono">{{ line.slot ?? '—' }}</td>
                    <td class="px-2 py-1">
                      <span v-if="line.product_code" class="mr-1 text-gray-500">{{ line.product_code }}</span>{{ line.name }}
                      <div v-if="!line.has_photo" class="text-amber-700">{{ $t('No photo') }}</div>
                    </td>
                    <td class="px-2 py-1">{{ line.sub_category }}</td>
                    <td class="px-2 py-1 text-right whitespace-nowrap">{{ money(line.price) }}</td>
                    <td class="px-2 py-1 text-right">{{ line.machine_qty ?? '—' }}</td>
                    <td class="px-2 py-1 text-right">{{ line.held || '' }}</td>
                    <td class="px-2 py-1 text-right">{{ line.max_stock }}</td>
                    <td class="px-2 py-1">
                      <span v-if="line.available" class="font-semibold text-green-700">{{ $t('Can order') }}</span>
                      <template v-else>
                        <span class="font-semibold text-gray-600">{{ $t('Unavailable') }}</span>
                        <div v-if="line.reason" class="text-gray-500">{{ menuReasons[line.reason] ?? line.reason }}</div>
                      </template>
                    </td>
                  </tr>
                  <tr v-if="!menu.data.lines.length">
                    <td colspan="8" class="px-2 py-3 text-center text-gray-500">{{ $t('The menu has no items.') }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>
        </template>
      </div>
    </Modal>

    <!-- Grab info: what Grab shows, and changes asked of Grab -->
    <Modal :open="modal === 'grabInfo'" @modalClose="closeModal">
      <template #header>{{ $t('Grab info: :ref', { ref: current?.ref_number }) }}</template>
      <div class="space-y-4 text-sm">
        <div v-if="grabInfo.loading" class="text-gray-500">{{ $t('Loading…') }}</div>
        <p v-else-if="grabInfo.failed" class="text-red-600">{{ $t('Could not load the Grab info.') }}</p>
        <template v-else-if="grabInfo.data">
          <div>
            <div class="flex items-center justify-between">
              <h4 class="font-semibold text-gray-800">{{ $t('What Grab shows') }}</h4>
              <button v-if="canUpdate && !profileForm.editing" type="button" :class="actionClass" @click="startProfileEdit">{{ $t('Edit') }}</button>
            </div>
            <p class="text-xs text-gray-500">
              <template v-if="grabInfo.data.profile?.read_at">{{ $t('Read from Grab on :time', { time: formatDateTime(grabInfo.data.profile.read_at) }) }}</template>
              <template v-else-if="grabInfo.data.profile">{{ $t('Typed in, not read from Grab') }}</template>
              <template v-else>{{ $t('Not read from Grab yet: import the GrabMerchant portal\'s store list, or type it in.') }}</template>
              <template v-if="grabInfo.data.profile?.updated_by"> · {{ $t('last changed by :name', { name: grabInfo.data.profile.updated_by }) }}</template>
            </p>

            <dl v-if="!profileForm.editing && grabInfo.data.profile" class="mt-2 grid grid-cols-3 gap-x-3 gap-y-1">
              <template v-for="field in profileFields" :key="field.key">
                <dt class="text-gray-500">{{ field.name }}</dt>
                <dd class="col-span-2 whitespace-pre-wrap" :class="field.key === 'delivery_hours' && grabInfo.data.profile.hours_closed ? 'text-amber-800 font-semibold' : 'text-gray-800'">{{ profileValue(grabInfo.data.profile, field.key) }}</dd>
              </template>
            </dl>

            <div v-if="profileForm.editing" class="mt-2 space-y-2">
              <div v-for="field in profileFields" :key="field.key">
                <label class="block font-medium text-gray-700">{{ field.name }}</label>
                <textarea v-if="field.multiline" v-model="profileForm[field.key]" rows="3" :class="inputClass"></textarea>
                <input v-else v-model="profileForm[field.key]" type="text" :class="inputClass" />
                <p v-if="field.hint" class="text-xs text-gray-500 mt-1">{{ field.hint }}</p>
                <InputError :message="profileForm.errors[field.key]" />
              </div>
              <label class="flex items-center gap-2 text-gray-700">
                <input v-model="profileForm.read_from_grab" type="checkbox" class="rounded border-gray-300" />
                {{ $t('I read these on Grab just now') }}
              </label>
              <div class="flex justify-end gap-2">
                <button type="button" :class="actionClass" @click="profileForm.editing = false">{{ $t('Cancel') }}</button>
                <button type="button" :class="primaryClass" :disabled="profileForm.processing" @click="saveProfile">{{ $t('Save') }}</button>
              </div>
            </div>
          </div>

          <div v-if="grabInfo.data.site" class="rounded border px-3 py-2" :class="siteDiffers ? 'border-red-300 bg-red-50' : 'border-gray-200 bg-gray-50'">
            <div class="font-medium text-gray-800">{{ $t('Machine :code is at :site', { code: grabInfo.data.site.vend_code, site: grabInfo.data.site.name }) }}</div>
            <div class="text-gray-600">{{ siteText(grabInfo.data.site) || $t('The Site has no delivery address.') }}</div>
            <div v-if="siteDiffers" class="text-red-700 font-semibold">{{ $t('Grab lists the store at another postal code: riders go there.') }}</div>
          </div>
          <p v-else class="text-gray-500">{{ $t('The store is on no machine.') }}</p>

          <div>
            <h4 class="font-semibold text-gray-800">{{ $t('Changes asked of Grab') }}</h4>
            <p class="text-xs text-gray-500">{{ $t('Grab takes a new request only on its Help Centre form. ConnectVend writes the text; send it there, then record Grab\'s CRM number.') }}</p>

            <div v-if="canUpdate && !hasOpenRequest" class="mt-2">
              <button v-if="!requestForm.open" type="button" :class="actionClass" @click="startRequest">{{ $t('Ask Grab for a change') }}</button>
              <div v-else class="space-y-2 rounded border border-indigo-200 bg-indigo-50/40 p-3">
                <div v-for="field in requestFields" :key="field.key">
                  <label class="block font-medium text-gray-700">{{ field.name }}</label>
                  <textarea v-if="field.multiline" v-model="requestForm[field.key]" rows="3" :class="inputClass"></textarea>
                  <input v-else v-model="requestForm[field.key]" type="text" :class="inputClass" />
                </div>
                <button v-if="grabInfo.data.site?.address" type="button" :class="actionClass" @click="useSiteAddress">{{ $t('Use the Site\'s address') }}</button>
                <div>
                  <label class="block font-medium text-gray-700">{{ $t('Notes (ours, not sent to Grab)') }}</label>
                  <input v-model="requestForm.notes" type="text" :class="inputClass" />
                </div>
                <InputError :message="requestForm.error" />
                <div class="flex justify-end gap-2">
                  <button type="button" :class="actionClass" @click="requestForm.open = false">{{ $t('Cancel') }}</button>
                  <button type="button" :class="primaryClass" :disabled="requestForm.processing" @click="createRequest">{{ $t('Write the request') }}</button>
                </div>
              </div>
            </div>

            <ul v-if="grabInfo.data.requests.length" class="mt-2 space-y-2">
              <li v-for="request in grabInfo.data.requests" :key="request.id" class="rounded border px-3 py-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="requestStatusClass[request.status]">{{ requestStatusNames[request.status] }}</span>
                  <span class="text-xs text-gray-500">{{ $t('Written :time by :name', { time: formatDateTime(request.created_at), name: request.created_by ?? $t('system') }) }}</span>
                  <span v-if="request.crm_number" class="text-xs font-mono text-gray-700">CRM {{ request.crm_number }}</span>
                </div>
                <ul class="mt-1 text-xs">
                  <li v-for="(change, field) in request.changes" :key="field">
                    <span class="text-gray-500">{{ fieldName(field) }}:</span>
                    <span class="line-through text-gray-400">{{ change.from || '—' }}</span>
                    → <span class="text-gray-800">{{ change.to }}</span>
                  </li>
                </ul>
                <p v-if="request.notes" class="mt-1 text-xs text-gray-600">{{ request.notes }}</p>
                <template v-if="request.status === 'draft' || request.status === 'sent'">
                  <pre class="mt-2 whitespace-pre-wrap rounded bg-gray-50 p-2 text-xs">{{ request.request_text }}</pre>
                  <div class="mt-2 flex flex-wrap items-center gap-2">
                    <button type="button" :class="actionClass" @click="copyText(request.request_text)">{{ copied === request.id ? $t('Copied') : $t('Copy the text') }}</button>
                    <a :href="grabInfo.data.help_centre_url" target="_blank" rel="noopener" :class="actionClass">{{ $t('Open Grab\'s form') }}</a>
                  </div>
                  <div v-if="canUpdate" class="mt-2 flex flex-wrap items-center gap-2">
                    <input v-model="crmNumbers[request.id]" type="text" class="w-40 text-xs border-gray-300 rounded" :placeholder="$t('Grab CRM number')" />
                    <button type="button" :class="actionClass" @click="markSent(request)">{{ request.status === 'draft' ? $t('Sent to Grab') : $t('Save CRM number') }}</button>
                    <button type="button" :class="actionClass" @click="markDone(request)">{{ $t('Grab has made the change') }}</button>
                    <button type="button" :class="dangerClass" @click="cancelRequest(request)">{{ $t('Cancel request') }}</button>
                  </div>
                </template>
                <p v-else class="mt-1 text-xs text-gray-500">
                  {{ request.status === 'done' ? $t('Done :time by :name', { time: formatDateTime(request.closed_at), name: request.closed_by ?? '—' }) : $t('Cancelled :time by :name', { time: formatDateTime(request.closed_at), name: request.closed_by ?? '—' }) }}
                </p>
              </li>
            </ul>
            <p v-else-if="!requestForm.open" class="mt-2 text-gray-500">{{ $t('No change asked of Grab yet.') }}</p>
          </div>
        </template>
      </div>
    </Modal>

    <!-- Import what Grab shows -->
    <Modal :open="modal === 'import'" @modalClose="closeModal">
      <template #header>{{ $t('Import Grab info') }}</template>
      <div class="space-y-3 text-sm">
        <p class="text-gray-600">{{ $t('A CSV in the format of "Grab info CSV": one row per Grab store ID. A blank cell leaves that field as it is. Every change is kept in the store\'s History.') }}</p>
        <input type="file" accept=".csv,text/csv" @change="importFile = $event.target.files[0]" />
        <InputError :message="importState.error" />
        <div v-if="importState.result" class="rounded border border-green-200 bg-green-50 px-3 py-2">
          <div>{{ $t(':updated stores changed, :unchanged unchanged, :skipped skipped', { updated: importState.result.updated, unchanged: importState.result.unchanged, skipped: importState.result.skipped.length }) }}</div>
          <ul v-if="importState.result.skipped.length" class="mt-1 text-xs text-gray-700">
            <li v-for="row in importState.result.skipped" :key="row.line">{{ $t('Line :line (:id): :reason', { line: row.line, id: row.grab_store_id || '—', reason: skipReasons[row.reason] ?? row.reason }) }}</li>
          </ul>
        </div>
        <div class="flex justify-end gap-2">
          <button type="button" :class="actionClass" @click="closeModal">{{ $t('Close') }}</button>
          <button type="button" :class="primaryClass" :disabled="!importFile || importState.loading" @click="submitImport">{{ $t('Import') }}</button>
        </div>
      </div>
    </Modal>

    <!-- History -->
    <Modal :open="modal === 'history'" @modalClose="closeModal">
      <template #header>{{ $t('Grab store :ref', { ref: current?.ref_number }) }}</template>
      <div class="space-y-4 text-sm">
        <div class="flex items-center gap-2">
          <button type="button" :class="actionClass" :disabled="grabCheck.loading" @click="askGrab">{{ $t('Ask Grab now') }}</button>
          <span v-if="grabCheck.loading" class="text-gray-500">{{ $t('Asking Grab…') }}</span>
          <span v-else-if="grabCheck.result" :class="grabCheck.result.ok ? 'text-green-700' : 'text-red-600'">{{ grabCheck.result.message }}</span>
        </div>

        <div v-if="history.loading" class="text-gray-500">{{ $t('Loading…') }}</div>
        <template v-else-if="history.data">
          <div>
            <h4 class="font-semibold text-gray-800 mb-1">{{ $t('Machines over time') }}</h4>
            <div class="overflow-x-auto">
              <table class="min-w-full text-xs border">
                <thead class="bg-gray-100">
                  <tr>
                    <th class="px-2 py-1 text-left">{{ $t('Machine') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('Site') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('From') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('To') }}</th>
                    <th class="px-2 py-1 text-left">{{ $t('By') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('Orders') }}</th>
                    <th class="px-2 py-1 text-right">{{ $t('Sales') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="binding in history.data.bindings" :key="binding.id" class="border-t align-top">
                    <td class="px-2 py-1">
                      <MachineIdLink :vend="binding.vend" :code="binding.vend ? null : binding.vend_code" />
                      <div class="text-gray-400">{{ binding.template }}</div>
                    </td>
                    <td class="px-2 py-1">{{ binding.site }}</td>
                    <td class="px-2 py-1 whitespace-nowrap">{{ formatDateTime(binding.from) }}</td>
                    <td class="px-2 py-1 whitespace-nowrap">
                      <span v-if="binding.to">{{ formatDateTime(binding.to) }}</span>
                      <span v-else class="font-semibold text-green-700">{{ $t('now') }}</span>
                      <div v-if="binding.unbind_reason_label" class="text-gray-500">{{ $t(binding.unbind_reason_label) }}</div>
                      <div v-if="binding.unbind_remarks" class="text-gray-500">{{ binding.unbind_remarks }}</div>
                    </td>
                    <td class="px-2 py-1">
                      <div>{{ binding.bound_by ?? $t('not recorded') }}</div>
                      <div v-if="binding.to" class="text-gray-500">{{ $t('Taken off by :name', { name: binding.unbound_by ?? $t('not recorded') }) }}</div>
                    </td>
                    <td class="px-2 py-1 text-right">{{ binding.orders_count }}</td>
                    <td class="px-2 py-1 text-right">{{ money(binding.orders_subtotal) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div>
            <h4 class="font-semibold text-gray-800 mb-1">{{ $t('What happened') }}</h4>
            <ul v-if="history.data.events.length" class="divide-y border rounded">
              <li v-for="event in history.data.events" :key="event.id" class="px-2 py-1 flex gap-2">
                <span class="whitespace-nowrap text-gray-500">{{ formatDateTime(event.at) }}</span>
                <span class="flex-1">
                  <span class="font-medium">{{ eventText(event) }}</span>
                  <span v-if="event.reason" class="text-gray-600"> — {{ event.reason }}</span>
                  <span v-if="grabNote(event)" class="text-gray-500"> ({{ grabNote(event) }})</span>
                </span>
                <span class="whitespace-nowrap text-gray-500">{{ event.is_system ? $t('system') : event.user }}</span>
              </li>
            </ul>
            <p v-else class="text-gray-500">{{ $t('Nothing recorded yet. Changes are recorded from now on.') }}</p>
          </div>

          <div>
            <h4 class="font-semibold text-gray-800 mb-1">{{ $t('Grab errors (last 30 days)') }}</h4>
            <ul v-if="history.data.errors?.length" class="divide-y border rounded">
              <li v-for="error in history.data.errors" :key="error.id" class="px-2 py-1 flex gap-2">
                <span class="whitespace-nowrap text-gray-500">{{ formatDateTime(error.at) }}</span>
                <span class="whitespace-nowrap font-medium">{{ $t(error.action_name) }}</span>
                <span class="whitespace-nowrap" :class="error.status === null || error.status >= 500 ? 'text-red-600' : 'text-amber-700'">{{ error.status ?? $t('No answer') }}</span>
                <span class="flex-1 text-gray-600 break-all">{{ error.message }}</span>
              </li>
            </ul>
            <p v-else class="text-gray-500">{{ $t('No Grab errors for this store.') }}</p>
          </div>
        </template>
      </div>
    </Modal>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import InputError from '@/Components/InputError.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import Modal from '@/Components/Modal.vue';
import OperatorFilter from '@/Components/OperatorFilter.vue';
import Paginator from '@/Components/Paginator.vue';
import SearchInput from '@/Components/SearchInput.vue';
import TableData from '@/Components/TableData.vue';
import TableHead from '@/Components/TableHead.vue';
import { MagnifyingGlassIcon, PlusIcon } from '@heroicons/vue/20/solid';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import moment from 'moment';
import { computed, ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({
  stores: Object,
  totals: Object,
  filters: Object,
  templateOptions: Array,
  unbindReasons: Object,
  canUpdate: Boolean,
  salesTotals: Object,
})

const page = usePage()
const flashSuccess = computed(() => page.props.flash?.success)
const rows = computed(() => props.stores.data ?? [])

const inputClass = 'mt-1 shadow-sm focus:ring-indigo-500 focus:border-indigo-500 block w-full text-sm border-gray-300 rounded-md'
const actionClass = 'rounded border border-gray-300 bg-white px-2 py-1 text-xs text-gray-700 hover:bg-gray-50'
const dangerClass = 'rounded border border-red-300 bg-white px-2 py-1 text-xs text-red-700 hover:bg-red-50'
const primaryClass = 'rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50'

const statusNames = {
  selling: t('Selling'),
  paused: t('Paused'),
  off: t('Off (Inactive)'),
  no_machine: t('No machine'),
}
const statusClass = {
  selling: 'bg-green-100 text-green-800',
  paused: 'bg-amber-100 text-amber-800',
  off: 'bg-gray-200 text-gray-700',
  no_machine: 'bg-gray-100 text-gray-500',
}
const statusChips = [
  { key: 'all', name: t('All') },
  { key: 'selling', name: t('Selling') },
  { key: 'paused', name: t('Paused') },
  { key: 'off', name: t('Off (Inactive)') },
  { key: 'no_machine', name: t('No machine') },
]
const moveReasons = ['moved', 'replaced', 'template', 'correction']
const pausePresets = [
  { name: t('1 hour'), hours: 1 },
  { name: t('4 hours'), hours: 4 },
  { name: t('24 hours'), hours: 24 },
]
const eventNames = {
  created: t('Store added'),
  bound: t('Put on machine :code'),
  unbound: t('Taken off machine :code'),
  paused: t('Paused'),
  resumed: t('Resumed'),
  switched_off: t('Switched off'),
  switched_on: t('Switched on'),
  renamed: t('Merchant ID changed'),
  edited: t('Store details changed'),
  menu_source: t('Menu changed'),
  grab_info: t('Grab info changed'),
  change_request: t('Change asked of Grab'),
}
const menuReasons = {
  no_rp: t('No RP price (Grab Menu & Prices)'),
  no_custom_price: t('No Grab price (Grab Menu & Prices)'),
  no_sub_category: t('No Grab sub-category (Grab Menu & Prices)'),
  store_paused: t('Store paused'),
  item_off: t('Switched off in the Grab template'),
  slot_fault: t('Slot fault on the machine'),
  no_capacity: t('Slot has no capacity set'),
  sold_out: t('Sold out (after units on open orders)'),
  next_sync: t('Back on Grab at the next stock sync'),
}

// The URL carries operator ids; the filter's tags need the option objects.
const operatorChoices = [{ id: 'all', full_name: t('All') }, ...(page.props.operatorFilterOptions ?? [])]

const filters = ref({
  operators: [].concat(props.filters.operators ?? [])
    .map(id => operatorChoices.find(option => option.id == id))
    .filter(Boolean),
  search: props.filters.search ?? '',
  codes: props.filters.codes ?? '',
  status: props.filters.status ?? 'all',
  numberPerPage: props.filters.numberPerPage ?? 100,
  sort: props.filters.sort ?? null,
})

// Grab sales of the store's machine now: delivered orders less Grab promo.
const salesColumns = [
  { key: 'sales_7d', days: 7, name: t('Grab sales, last 7 days') },
  { key: 'sales_30d', days: 30, name: t('Grab sales, last 30 days') },
]

function sortBy(key) {
  filters.value.sort = filters.value.sort === key ? null : key
  search()
}

// Whole days the machine has been on this store, so a new one is not read as a slow one.
function daysOnMachine(store) {
  if (!store.binding?.since) {
    return Infinity
  }
  return Math.max(0, moment().diff(moment(store.binding.since), 'days'))
}

function search() {
  router.get('/grab-stores', {
    operators: filters.value.operators.map(operator => operator.id),
    search: filters.value.search,
    codes: filters.value.codes,
    status: filters.value.status,
    numberPerPage: filters.value.numberPerPage,
    sort: filters.value.sort,
  }, { preserveState: true, replace: true })
}

function setStatus(key) {
  filters.value.status = key
  search()
}

const operatorOptions = computed(() => page.props.operatorFilterOptions ?? [])

function templatesFor(operatorId, alsoId = null) {
  return (props.templateOptions ?? []).filter(template => template.operator_id === operatorId || template.id === alsoId)
}

function formatDateTime(value) {
  return value ? moment(value).format('DD MMM YY HH:mm') : '—'
}

function money(cents) {
  return '$' + ((cents ?? 0) / 100).toFixed(2)
}

// Modals: one at a time, on the row they were opened from.
const modal = ref(null)
const current = ref(null)

function closeModal() {
  modal.value = null
}

const addForm = useForm({
  operator_id: null, ref_number: '', remarks: '', vend_code: '', delivery_product_mapping_id: null, skip_grab_check: false,
})
const moveForm = useForm({ vend_code: '', delivery_product_mapping_id: null, reason: 'moved', remarks: '' })
const pauseForm = useForm({ reason: '', until: '' })
const unbindForm = useForm({ reason: 'removed', remarks: '' })
const editForm = useForm({ operator_id: null, ref_number: '', remarks: '', skip_grab_check: false })
const merchantIdChanged = computed(() => (editForm.ref_number ?? '').trim().toUpperCase() !== (current.value?.ref_number ?? ''))

const ok = { preserveScroll: true, onSuccess: () => closeModal() }

function openAdd() {
  addForm.reset()
  addForm.clearErrors()
  addForm.operator_id = page.props.auth?.user?.operator_id ?? operatorOptions.value[0]?.id ?? null
  addForm.delivery_product_mapping_id = templatesFor(addForm.operator_id)[0]?.id ?? null
  modal.value = 'add'
}

function submitAdd() {
  addForm.post('/grab-stores', ok)
}

function openEdit(store) {
  current.value = store
  editForm.clearErrors()
  editForm.operator_id = store.operator_id
  editForm.ref_number = store.ref_number
  editForm.remarks = store.remarks ?? ''
  editForm.skip_grab_check = false
  modal.value = 'edit'
}

function submitEdit() {
  editForm.post(`/grab-stores/${current.value.id}/update`, ok)
}

// On Grab now
const menu = ref({ loading: false, failed: false, data: null })

async function openMenu(store) {
  current.value = store
  menu.value = { loading: true, failed: false, data: null }
  modal.value = 'menu'
  try {
    const { data } = await axios.get(`/grab-stores/${store.id}/menu`)
    menu.value = { loading: false, failed: false, data }
  } catch (e) {
    menu.value = { loading: false, failed: true, data: null }
  }
}

function openBind(store) {
  current.value = store
  moveForm.reset()
  moveForm.clearErrors()
  moveForm.delivery_product_mapping_id = templatesFor(store.operator_id)[0]?.id ?? null
  modal.value = 'bind'
}

function openMove(store) {
  current.value = store
  moveForm.reset()
  moveForm.clearErrors()
  moveForm.delivery_product_mapping_id = store.binding.template_id
  modal.value = 'move'
}

function submitMove() {
  if (modal.value === 'move') {
    moveForm.post(`/grab-stores/bindings/${current.value.binding.id}/move`, ok)
  } else {
    moveForm.post(`/grab-stores/${current.value.id}/bind`, ok)
  }
}

function openPause(store) {
  current.value = store
  pauseForm.reset()
  pauseForm.clearErrors()
  modal.value = 'pause'
}

function setPauseFor(hours) {
  pauseForm.until = moment().add(hours, 'hours').format('YYYY-MM-DDTHH:mm')
}

function submitPause() {
  pauseForm.post(`/grab-stores/bindings/${current.value.binding.id}/pause`, ok)
}

function resume(store) {
  router.post(`/grab-stores/bindings/${store.binding.id}/resume`, {}, { preserveScroll: true })
}

function openUnbind(store) {
  current.value = store
  unbindForm.reset()
  unbindForm.clearErrors()
  modal.value = 'unbind'
}

function submitUnbind() {
  unbindForm.post(`/grab-stores/bindings/${current.value.binding.id}/unbind`, ok)
}

function closeLeftover(store, other) {
  if (!window.confirm(t('Close the leftover binding on machine :code? The store keeps selling from :live.', { code: other.vend_code, live: store.binding?.vend_code }))) {
    return
  }
  // Stored data: always English, never the viewer's language (or edit-mode markers).
  router.post(`/grab-stores/bindings/${other.id}/unbind`, { reason: 'correction', remarks: 'Leftover open binding closed' }, { preserveScroll: true })
}

function toggleOff(store) {
  const question = store.is_off
    ? t('Switch :ref on? It reopens on Grab if it is on a machine.', { ref: store.ref_number })
    : t('Switch :ref off? It is paused on Grab at once and stops selling.', { ref: store.ref_number })
  if (!window.confirm(question)) {
    return
  }
  router.post(`/grab-stores/${store.id}/status`, { active: store.is_off }, { preserveScroll: true })
}

// History
const history = ref({ loading: false, data: null })
const grabCheck = ref({ loading: false, result: null })

async function openHistory(store) {
  current.value = store
  grabCheck.value = { loading: false, result: null }
  history.value = { loading: true, data: null }
  modal.value = 'history'
  try {
    const { data } = await axios.get(`/grab-stores/${store.id}/history`)
    history.value = { loading: false, data }
  } catch (e) {
    history.value = { loading: false, data: null }
  }
}

async function askGrab() {
  grabCheck.value = { loading: true, result: null }
  try {
    const { data } = await axios.post(`/grab-stores/${current.value.id}/check-grab`)
    grabCheck.value = { loading: false, result: data }
  } catch (e) {
    grabCheck.value = { loading: false, result: { ok: false, message: t('Could not ask Grab.') } }
  }
}

function eventText(event) {
  const name = eventNames[event.event] ?? event.event
  const code = event.vend_code ?? event.data?.vend_code ?? ''
  if (event.event === 'edited') {
    const parts = []
    if (event.data?.operator_id) {
      parts.push(t('operator changed'))
    }
    if (event.data?.remarks) {
      parts.push(t('remarks: :text', { text: event.data.remarks.to ?? '—' }))
    }
    return parts.length ? `${name}: ${parts.join(', ')}` : name
  }
  if (event.event === 'menu_source') {
    return `${name}: ${event.data?.machine_menu ? t('lists its machine') : t('back on the old Grab menu')}`
  }
  if (event.event === 'grab_info') {
    const fields = Object.keys(event.data?.changes ?? {}).map(fieldName).join(', ')
    return fields ? `${name}: ${fields}` : name
  }
  if (event.event === 'change_request') {
    return `${name}: ${requestStatusNames[event.data?.status] ?? event.data?.status ?? ''}`
  }
  if (event.event === 'renamed') {
    return `${name}: ${event.data?.from ?? ''} → ${event.data?.to ?? ''}`
  }
  if (event.event === 'paused' && event.data?.until) {
    return `${name} ${t('until :time', { time: formatDateTime(event.data.until) })}`
  }
  return name.replace(':code', code)
}

// Grab info
const profileFields = [
  { key: 'name', name: t('Store name') },
  { key: 'address', name: t('Address') },
  { key: 'postal_code', name: t('Postal code') },
  { key: 'pickup_instructions', name: t('Pick-up instructions'), multiline: true },
  { key: 'delivery_hours', name: t('Delivery hours'), multiline: true, hint: t('One line per day group, as Grab shows it, e.g. Mon-Sun, 12:00 AM-11:59 PM') },
  { key: 'phone', name: t('Phone') },
  { key: 'email', name: t('Email') },
  { key: 'services', name: t('Services'), hint: t('Comma separated, e.g. Food delivery, Self pick-up, GrabPay') },
  { key: 'partner_merchant_id', name: t('Partner merchant ID (Grab\'s External Store ID)') },
]
const requestFields = profileFields.filter(field => ['name', 'address', 'postal_code', 'pickup_instructions'].includes(field.key))
const requestStatusNames = {
  draft: t('Written, not sent'),
  sent: t('Sent to Grab'),
  done: t('Done'),
  cancelled: t('Cancelled'),
}
const requestStatusClass = {
  draft: 'bg-gray-100 text-gray-700',
  sent: 'bg-indigo-100 text-indigo-800',
  done: 'bg-green-100 text-green-800',
  cancelled: 'bg-gray-100 text-gray-400',
}
const skipReasons = {
  no_id: t('no Grab store ID'),
  not_found: t('no such store in ConnectVend'),
  ambiguous: t('more than one store has this ID'),
  not_yours: t('not one of your stores'),
}

function fieldName(key) {
  return profileFields.find(field => field.key === key)?.name ?? key
}

function siteText(site) {
  return site ? [site.address, site.postal_code].filter(Boolean).join(', ') : ''
}

function profileValue(profile, key) {
  const value = profile?.[key]
  if (Array.isArray(value)) {
    return value.length ? value.join(key === 'delivery_hours' ? '\n' : ', ') : '—'
  }
  return value || '—'
}

const grabInfo = ref({ loading: false, failed: false, data: null })
const profileForm = useForm({
  editing: false, name: '', address: '', postal_code: '', pickup_instructions: '', delivery_hours: '', phone: '', email: '', services: '', partner_merchant_id: '', read_from_grab: false,
})
const requestForm = ref({ open: false, processing: false, error: null, name: '', address: '', postal_code: '', pickup_instructions: '', notes: '' })
const crmNumbers = ref({})
const copied = ref(null)
const hasOpenRequest = computed(() => (grabInfo.value.data?.requests ?? []).some(request => ['draft', 'sent'].includes(request.status)))
const siteDiffers = computed(() => {
  const grab = (grabInfo.value.data?.profile?.postal_code ?? '').replace(/\D/g, '')
  const site = (grabInfo.value.data?.site?.postal_code ?? '').replace(/\D/g, '')
  return grab !== '' && site !== '' && grab !== site
})

async function loadGrabInfo() {
  try {
    const { data } = await axios.get(`/grab-stores/${current.value.id}/grab-info`)
    grabInfo.value = { loading: false, failed: false, data }
    crmNumbers.value = Object.fromEntries(data.requests.map(request => [request.id, request.crm_number ?? '']))
  } catch (e) {
    grabInfo.value = { loading: false, failed: true, data: null }
  }
}

async function openGrabInfo(store) {
  current.value = store
  grabInfo.value = { loading: true, failed: false, data: null }
  profileForm.editing = false
  requestForm.value.open = false
  modal.value = 'grabInfo'
  await loadGrabInfo()
}

// The list's flags follow the change once the window closes.
function refreshList() {
  router.reload({ preserveScroll: true })
}

function startProfileEdit() {
  const profile = grabInfo.value.data?.profile ?? {}
  profileForm.clearErrors()
  for (const field of profileFields) {
    const value = profile[field.key]
    profileForm[field.key] = Array.isArray(value) ? value.join(field.key === 'delivery_hours' ? '\n' : ', ') : (value ?? '')
  }
  profileForm.read_from_grab = false
  profileForm.editing = true
}

async function saveProfile() {
  profileForm.processing = true
  profileForm.clearErrors()
  try {
    const payload = Object.fromEntries(profileFields.map(field => [field.key, profileForm[field.key]]))
    payload.read_from_grab = profileForm.read_from_grab
    await axios.post(`/grab-stores/${current.value.id}/grab-info`, payload)
    profileForm.editing = false
    await loadGrabInfo()
    refreshList()
  } catch (e) {
    profileForm.setError(Object.fromEntries(Object.entries(e.response?.data?.errors ?? {}).map(([key, messages]) => [key, messages[0]])))
  } finally {
    profileForm.processing = false
  }
}

function startRequest() {
  const profile = grabInfo.value.data?.profile ?? {}
  requestForm.value = {
    open: true, processing: false, error: null, notes: '',
    name: profile.name ?? '', address: profile.address ?? '', postal_code: profile.postal_code ?? '', pickup_instructions: profile.pickup_instructions ?? '',
  }
}

function useSiteAddress() {
  requestForm.value.address = grabInfo.value.data.site.address ?? ''
  requestForm.value.postal_code = grabInfo.value.data.site.postal_code ?? ''
}

async function createRequest() {
  requestForm.value.processing = true
  requestForm.value.error = null
  try {
    const { open, processing, error, ...payload } = requestForm.value
    await axios.post(`/grab-stores/${current.value.id}/change-requests`, payload)
    requestForm.value.open = false
    await loadGrabInfo()
    refreshList()
  } catch (e) {
    requestForm.value.error = Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? t('Could not save the request.')
  } finally {
    requestForm.value.processing = false
  }
}

async function requestAction(request, action, payload = {}) {
  try {
    await axios.post(`/grab-stores/change-requests/${request.id}/${action}`, payload)
  } catch (e) {
    window.alert(Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? t('Could not save the request.'))
  }
  await loadGrabInfo()
  refreshList()
}

function markSent(request) {
  requestAction(request, 'sent', { crm_number: crmNumbers.value[request.id] ?? '' })
}

function markDone(request) {
  if (window.confirm(t('Has Grab made this change? Its new values become what Grab shows.'))) {
    requestAction(request, 'done')
  }
}

function cancelRequest(request) {
  if (window.confirm(t('Cancel this change request?'))) {
    requestAction(request, 'cancel')
  }
}

async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = grabInfo.value.data.requests.find(request => request.request_text === text)?.id ?? null
    setTimeout(() => { copied.value = null }, 2000)
  } catch (e) {
    window.prompt(t('Copy the text:'), text)
  }
}

// Import
const importFile = ref(null)
const importState = ref({ loading: false, error: null, result: null })

function openImport() {
  importFile.value = null
  importState.value = { loading: false, error: null, result: null }
  modal.value = 'import'
}

async function submitImport() {
  importState.value = { loading: true, error: null, result: null }
  const body = new FormData()
  body.append('file', importFile.value)
  try {
    const { data } = await axios.post('/grab-stores/grab-info/import', body)
    importState.value = { loading: false, error: null, result: data }
    refreshList()
  } catch (e) {
    importState.value = { loading: false, error: Object.values(e.response?.data?.errors ?? {})[0]?.[0] ?? t('Could not import the file.'), result: null }
  }
}

function grabNote(event) {
  const grab = event.data?.grab
  if (!grab) {
    return null
  }
  if (typeof grab === 'string') {
    return t('Grab: :result', { result: grab })
  }
  return Object.entries(grab).map(([code, result]) => `${code}: ${result}`).join(', ')
}
</script>
