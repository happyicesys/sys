<template>
  <!--
    Product → Edit → Smart Freezer AI Training (ZijiaSkuApplicationService / ZijiaAiTrainingController).
    A product is submitted to Zijia's algorithm for modelling (算法服务接口文档 §5); their approval
    callback (§7) comes back to mark1 and sets the product's barcode, which puts it on the AI's list.
    Every exchange is in the activity log below.
  -->
  <div class="shadow-sm ring-1 ring-black ring-opacity-5 p-5 mb-3 bg-white">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 pb-3">
      <div>
        <h3 class="text-base font-semibold text-gray-900">{{ $t('Smart Freezer AI Training') }}</h3>
        <p class="text-xs text-gray-500">
          {{ $t('Submit this product to the service provider so the freezer\'s camera AI can recognise it. Once the service provider approves, its barcode is set here automatically and freezer sales of it are checked by the AI.') }}
        </p>
      </div>
      <div v-if="app" class="flex flex-wrap items-center gap-2 text-xs">
        <span class="rounded px-2 py-0.5 font-semibold border" :class="statusClass(app.status)">{{ statusLabel(app.status) }}</span>
        <span v-if="app.source === 'vms4'" class="rounded px-2 py-0.5 font-semibold border bg-indigo-50 text-indigo-700 border-indigo-300"
              
              :title="$t('Created in the service provider\'s portal, not submitted by us')">{{ $t('From the service provider\'s portal') }}</span>
        <span class="text-gray-500">{{ $t('Application') }} <span class="font-mono">{{ app.application_no }}</span></span>
      </div>
    </div>

    <!--
      The product code of a product created in Zijia's portal (ZijiaPlannedBarcode). Zijia's library
      gives us the barcode but never the 商品编码, so this — not the name — is what links the product once approved.
    -->
    <div v-if="!productBarcode" class="mt-3 rounded border border-sky-300 bg-sky-50 p-3 text-sm">
      <div class="font-medium text-sky-900">{{ $t('Already created in the service provider\'s portal?') }}</div>
      <p class="mt-0.5 text-xs text-sky-800">
        {{ $t('Key in its product code from their portal (商品条形码, not 商品编码). ConnectVend then pulls the product from the service provider, even if the name there is different. Not created there yet? Leave this blank and submit below.') }}
      </p>
      <div v-for="s in data.suggestions || []" :key="s.id" class="mt-2 rounded border border-indigo-300 bg-white p-2">
        <div class="font-medium text-indigo-900">{{ $t('Is this the same product at the service provider?') }}</div>
        <div class="mt-1 text-gray-800">
          {{ s.name }} <span class="font-mono text-xs text-gray-600">{{ s.product_code }}</span>
          <span v-if="s.spec" class="text-xs text-gray-600">{{ s.spec }}</span>
        </div>
        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs">
          <span class="text-gray-600">{{ $t('Name :score% similar', { score: s.score }) }}</span>
          <span v-if="s.same_size === true" class="text-green-700">{{ $t('Same size') }}</span>
          <span v-else-if="s.same_size === false" class="text-amber-700">{{ $t('Size is different, please check') }}</span>
          <button v-if="canEdit" type="button" class="rounded bg-indigo-600 px-2 py-1 font-medium text-white hover:bg-indigo-700 disabled:opacity-50" :disabled="busy || dirty" @click="linkSuggestion(s)">
            {{ $t('Yes, link this product code') }}
          </button>
        </div>
      </div>
      <div v-if="plannedBarcode && !editingPlanned" class="mt-2 flex flex-wrap items-center gap-2">
        <span class="rounded border border-sky-400 bg-white px-2 py-1 font-mono text-base font-semibold text-gray-900 select-all">{{ plannedBarcode }}</span>
        <button type="button" class="rounded border border-sky-300 bg-white px-2 py-1 text-xs text-sky-800 hover:bg-sky-100" @click="copyPlanned">
          {{ copied ? $t('Copied') : $t('Copy') }}
        </button>
        <span class="text-xs text-gray-600">{{ $t('Not found at the service provider yet, checked every 30 minutes (set :time).', { time: data.planned_barcode_at || '' }) }}</span>
        <template v-if="canEdit">
          <button type="button" class="text-xs text-sky-700 underline disabled:opacity-50" :disabled="busy || dirty" @click="startEditPlanned">{{ $t('Change') }}</button>
          <button type="button" class="text-xs text-red-700 underline disabled:opacity-50" :disabled="busy || dirty" @click="clearPlanned">{{ $t('Clear') }}</button>
        </template>
      </div>
      <div v-else-if="canEdit" class="mt-2 flex flex-wrap items-center gap-2">
        <input v-model="plannedInput" type="text" :disabled="busy || dirty" :placeholder="$t('e.g. :example', { example: '8859003200342' })" class="block w-56 rounded-md border-gray-300 text-sm font-mono" />
        <button type="button" class="rounded border border-sky-300 bg-white px-2 py-1 text-xs text-sky-800 hover:bg-sky-100 disabled:opacity-50" :disabled="busy || dirty || !plannedInput.trim()" @click="savePlanned">
          {{ $t('Save') }}
        </button>
        <button v-if="editingPlanned" type="button" class="text-xs text-gray-600 underline" @click="editingPlanned = false">{{ $t('Cancel') }}</button>
      </div>
      <p v-if="dirty && canEdit" class="mt-1 text-xs text-amber-700">{{ $t('Save the AI training draft below first.') }}</p>
      <p v-if="err('planned_barcode')" class="mt-1 text-xs text-red-600">{{ err('planned_barcode') }}</p>
    </div>

    <div v-if="!data.configured" class="mt-3 rounded border border-amber-300 bg-amber-50 p-2 text-xs text-amber-800">
      {{ $t('The service provider\'s algorithm service is not configured on this server, so nothing can be submitted.') }}
    </div>

    <!-- Where the application stands -->
    <div v-if="app && !app.editable" class="mt-3 rounded border p-3 text-sm space-y-1" :class="statusPanelClass(app.status)">
      <div v-if="app.status === 'sending'">
        <span class="font-semibold">{{ $t('Sending to the service provider in the background.') }}</span>
        {{ $t('They can take several minutes. You may leave this page and check back later; it updates by itself while open.') }}
        <span v-if="app.submitted_at" class="block text-xs">{{ $t('Submitted :time', { time: app.submitted_at }) }}<span v-if="app.submitted_by"> {{ $t('by :name', { name: app.submitted_by }) }}</span></span>
      </div>
      <div v-else-if="app.status === 'processing'">
        <span class="font-semibold">{{ $t('The service provider is processing it.') }}</span>
        {{ $t('They did not answer in time, but usually have it within 6 minutes. ConnectVend keeps checking their library and does a final check 10 minutes after the send; check back then.') }}
        <span v-if="app.submitted_at" class="block text-xs">{{ $t('Submitted :time', { time: app.submitted_at }) }}<span v-if="app.submitted_by"> {{ $t('by :name', { name: app.submitted_by }) }}</span></span>
      </div>
      <div v-else-if="app.status === 'submitted'">
        <span v-if="app.sys_sku_id" class="font-semibold">{{ $t('Received by the service provider (it is in their library), not approved yet.') }}&nbsp;</span>
        {{ $t('Waiting for the service provider\'s review — submitted :time', { time: app.submitted_at }) }}<span v-if="app.submitted_by"> {{ $t('by :name', { name: app.submitted_by }) }}</span>.
        {{ $t('The barcode') }} <span class="font-mono">{{ app.product_code }}</span> {{ $t('is set on the product when they approve.') }}
      </div>
      <div v-else-if="app.status === 'approved' && app.source === 'vms4'">
        <div class="font-semibold">{{ $t('From the service provider\'s portal, not submitted by us. It cannot be edited, sent or withdrawn here; changes are made in their portal.') }}</div>
        {{ $t('Details and photos below are mirrored from their library (last changed there :time) and kept in step every 30 minutes.', { time: app.library_updated_at || $t('unknown') }) }}
        {{ $t('Barcode') }} <span class="font-mono">{{ app.product_code }}</span> {{ $t('is on the AI\'s list.') }}
        <span v-if="productBarcode !== app.product_code" class="block text-red-700">
          {{ $t('The product\'s barcode is :barcode — see the log below.', { barcode: productBarcode || $t('empty') }) }}
        </span>
      </div>
      <div v-else-if="app.status === 'approved'">
        {{ $t('Approved by the service provider :time.', { time: app.decided_at }) }} {{ $t('Barcode') }} <span class="font-mono">{{ app.product_code }}</span> {{ $t('is on the AI\'s list.') }}
        <span v-if="productBarcode !== app.product_code" class="block text-red-700">
          {{ $t('The product\'s barcode is :barcode — see the log below.', { barcode: productBarcode || $t('empty') }) }}
        </span>
      </div>
      <div v-else-if="app.status === 'rejected'">
        {{ $t('Rejected by the service provider :time:', { time: app.decided_at }) }} <span class="font-medium">{{ app.decision_msg || $t('no reason given') }}</span>
        <span class="block">{{ $t('Tell the service provider\'s reviewer what to correct. They change it on their side and approve it, and this page follows. Sending it again may be declined as a duplicate.') }}</span>
      </div>
      <div v-else-if="app.status === 'failed'">
        {{ $t('The service provider did not accept the submission:') }} <span class="font-medium">{{ app.last_error }}</span>
        <span class="block">{{ $t('Fix what the service provider says, then send it again.') }}</span>
      </div>
      <div v-if="canEdit && !['submitted', 'sending', 'processing'].includes(app.status) && app.source !== 'vms4'" class="pt-1">
        <Button type="button" class="bg-sky-700 hover:bg-sky-800 text-white disabled:opacity-50 disabled:cursor-not-allowed" :disabled="busy" @click="startNew">
          {{ app.status === 'failed' ? $t('Fix and send again') : $t('Start a new application') }}
        </Button>
        <span class="ml-2 text-xs text-gray-500">{{ $t('Copies this one into a new draft (new pack, photos, or a fix after rejection).') }}</span>
      </div>
    </div>

    <!-- What this application was sent / approved with (read-only) -->
    <div v-if="app && !app.editable" class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-6 text-sm">
      <div class="sm:col-span-3"><span class="text-gray-500">{{ $t('Name for the AI:') }}</span> {{ app.sku_name }}</div>
      <div class="sm:col-span-3"><span class="text-gray-500">{{ $t('Service provider product code:') }}</span> <span class="font-mono">{{ app.product_code }}</span></div>
      <div class="sm:col-span-2"><span class="text-gray-500">{{ $t('Brand:') }}</span> {{ app.brand_name }}</div>
      <div class="sm:col-span-1"><span class="text-gray-500">{{ $t('Spec:') }}</span> {{ app.spec || '—' }}</div>
      <div class="sm:col-span-3"><span class="text-gray-500">{{ $t('Category / package:') }}</span> {{ optionName(data.categoryOptions, app.category) }} · {{ optionName(data.packageTypeOptions, app.package_type) }}</div>
      <div class="sm:col-span-6 flex flex-wrap gap-2 items-end">
        <div v-if="app.package_image_url" class="text-xs text-gray-500">
          <a :href="app.package_image_url" target="_blank"><img :src="app.package_image_url" class="h-24 w-24 rounded border border-gray-200 object-contain bg-white" alt="" /></a>
          {{ $t('package') }}
        </div>
        <template v-for="angle in angles" :key="'ro-' + angle.key">
          <div v-for="url in (app.model_pics[angle.key] || [])" :key="url" class="text-xs text-gray-500">
            <a :href="url" target="_blank"><img :src="url" class="h-24 w-24 rounded border border-gray-200 object-contain bg-white" alt="" /></a>
            {{ angle.short }}
          </div>
        </template>
      </div>
    </div>

    <!-- The draft -->
    <div v-if="!app || app.editable" class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-6">
      <div class="sm:col-span-3">
        <label class="block text-sm font-medium text-gray-700">{{ $t('Product name for the AI') }} <span class="text-red-600">*</span></label>
        <input v-model="form.sku_name" type="text" :disabled="!canEdit" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
        <p class="mt-1 text-xs text-red-600" v-if="err('sku_name')">{{ err('sku_name') }}</p>
      </div>
      <div class="sm:col-span-3">
        <label class="block text-sm font-medium text-gray-700">{{ $t('Service provider product code') }}</label>
        <input :value="form.product_code" type="text" readonly disabled :placeholder="$t('Generated when you submit')" class="mt-1 block w-full cursor-not-allowed rounded-md border-gray-300 bg-gray-100 text-sm font-mono text-gray-700" />
        <p class="mt-1 text-xs text-gray-500">{{ $t('Generated automatically when you submit. It cannot be typed or changed here.') }}</p>
      </div>
      <div class="sm:col-span-2">
        <label class="block text-sm font-medium text-gray-700">{{ $t('Brand') }} <span class="text-red-600">*</span></label>
        <input v-model="form.brand_name" type="text" :disabled="!canEdit" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
        <p class="mt-1 text-xs text-gray-500">{{ $t('其他/其他 when there is none.') }}</p>
        <p class="mt-1 text-xs text-red-600" v-if="err('brand_name')">{{ err('brand_name') }}</p>
      </div>
      <div class="sm:col-span-1">
        <label class="block text-sm font-medium text-gray-700">{{ $t('Spec') }}</label>
        <input v-model="form.spec" type="text" :disabled="!canEdit" placeholder="120克" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
      </div>
      <div class="sm:col-span-3 grid grid-cols-2 gap-3">
        <div>
          <label class="block text-sm font-medium text-gray-700">{{ $t('Category') }} <span class="text-red-600">*</span></label>
          <select v-model="form.category" :disabled="!canEdit" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
            <option :value="null">{{ $t('Select') }}</option>
            <option v-for="o in data.categoryOptions" :key="o.id" :value="o.id">{{ o.name }}</option>
          </select>
          <p class="mt-1 text-xs text-red-600" v-if="err('category')">{{ err('category') }}</p>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700">{{ $t('Package type') }} <span class="text-red-600">*</span></label>
          <select v-model="form.package_type" :disabled="!canEdit" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
            <option :value="null">{{ $t('Select') }}</option>
            <option v-for="o in data.packageTypeOptions" :key="o.id" :value="o.id">{{ o.name }}</option>
          </select>
          <p class="mt-1 text-xs text-red-600" v-if="err('package_type')">{{ err('package_type') }}</p>
        </div>
      </div>

      <!-- Package photo -->
      <div class="sm:col-span-6">
        <label class="block text-sm font-medium text-gray-700">{{ $t('Package photo') }} <span class="text-red-600">*</span></label>
        <div class="mt-1 flex flex-wrap items-center gap-3">
          <a v-if="packageImageUrl" :href="packageImageUrl" target="_blank">
            <img :src="packageImageUrl" class="h-24 w-24 rounded border border-gray-200 object-contain bg-white" alt="" />
          </a>
          <span v-else class="text-xs text-gray-500">{{ $t('None yet — the product photo above is used by default.') }}</span>
          <div v-if="form.package_image" class="relative">
            <img :src="preview(form.package_image)" class="h-24 w-24 rounded border border-emerald-400 object-contain bg-white" alt="" />
            <span class="absolute bottom-0 left-0 right-0 bg-emerald-600 text-[10px] text-white text-center">{{ $t('new') }}</span>
          </div>
          <input v-if="canEdit" type="file" accept="image/jpeg,image/png,image/webp" @input="setPackageImage($event)" class="text-sm" />
        </div>
        <p class="mt-1 text-xs text-gray-500">{{ $t('The pack\'s main photo (front). Max 5 MB.') }}</p>
        <p class="mt-1 text-xs text-red-600" v-if="err('package_image_url') || err('package_image')">{{ err('package_image_url') || err('package_image') }}</p>
      </div>

      <p class="sm:col-span-6 rounded border border-sky-200 bg-sky-50 p-2 text-xs text-sky-900">
        {{ $t('The service provider needs every photo square (1:1). mark1 makes each one square when you save: the whole photo is kept and white space is added to the short side (nothing is cropped or stretched), up to :edge px. The previews show exactly what is sent — if a pack looks small in its square, take the photo closer.', { edge: data.square_edge || 2048 }) }}
      </p>

      <!-- Model photos per angle -->
      <div v-for="angle in angles" :key="angle.key" class="sm:col-span-6">
        <label class="block text-sm font-medium text-gray-700">
          {{ angle.label }} <span v-if="angle.required" class="text-red-600">*</span>
          <span class="ml-1 text-xs font-normal text-gray-500">{{ angle.hint }}</span>
        </label>
        <div class="mt-1 flex flex-wrap gap-2">
          <div v-for="url in existing(angle.key)" :key="url" class="relative">
            <a :href="url" target="_blank">
              <img :src="url" class="h-20 w-20 rounded border object-contain bg-white" :class="form.remove.includes(url) ? 'opacity-30 border-red-400' : 'border-gray-200'" alt="" />
            </a>
            <button v-if="canEdit" type="button" @click="toggleRemove(url)"
                    class="absolute -right-1 -top-1 rounded-full bg-white px-1 text-xs border"
                    :class="form.remove.includes(url) ? 'text-gray-600 border-gray-300' : 'text-red-600 border-red-300'"
                    :title="form.remove.includes(url) ? $t('Keep') : $t('Remove')">{{ form.remove.includes(url) ? '↺' : '✕' }}</button>
          </div>
          <div v-for="(file, i) in form.photos[angle.key]" :key="'new-' + i" class="relative">
            <img :src="preview(file)" class="h-20 w-20 rounded border border-emerald-400 object-contain bg-white" alt="" />
            <span class="absolute bottom-0 left-0 right-0 bg-emerald-600 text-[10px] text-white text-center">{{ $t('new') }}</span>
          </div>
        </div>
        <input v-if="canEdit" type="file" accept="image/jpeg,image/png,image/webp" multiple class="mt-1 text-sm" @input="addPhotos(angle.key, $event)" />
        <p class="mt-1 text-xs text-red-600" v-if="angle.required && err('model_pics.high')">{{ err('model_pics.high') }}</p>
        <p class="mt-1 text-xs text-red-600" v-if="photoError(angle.key)">{{ photoError(angle.key) }}</p>
      </div>

      <!-- What Zijia is likely to refuse it for: advice only, Zijia does the blocking (Brian, 2026-12-02) -->
      <div v-if="missingList.length" class="sm:col-span-6 rounded border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
        <div class="font-semibold">{{ $t('The service provider may refuse it for this (you can still submit):') }}</div>
        <ul class="list-disc pl-5">
          <li v-for="m in missingList" :key="m">{{ m }}</li>
        </ul>
      </div>
      <div v-if="app && app.last_error" class="sm:col-span-6 rounded border border-amber-300 bg-amber-50 p-2 text-sm text-amber-900">
        {{ $t('The service provider gave no answer in time (sent :time). They may have received it: their library is checked every 5 minutes. Send it again any time: it goes as the same application.', { time: app.submitted_at || '' }) }}
        <div class="mt-1 text-xs break-all">{{ app.last_error }}</div>
      </div>
      <div v-if="err('application')" class="sm:col-span-6 text-sm text-red-600">{{ err('application') }}</div>
      <div v-if="notice" class="sm:col-span-6 text-sm text-amber-700">{{ notice }}</div>

      <div v-if="canEdit" class="sm:col-span-6 flex flex-wrap justify-end gap-2">
        <Button type="button" class="bg-gray-600 hover:bg-gray-700 text-white disabled:opacity-50 disabled:cursor-not-allowed" :disabled="busy" @click="save">
          {{ busy ? $t('Saving…') : $t('Save draft') }}
        </Button>
        <Button type="button" class="bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-40 disabled:cursor-not-allowed" :disabled="busy || !app || !data.configured || dirty" @click="submit"
                :title="dirty ? $t('Save the draft first') : ''">
          {{ app && app.status === 'no_answer' ? $t('Send again') : $t('Submit to the service provider') }}
        </Button>
      </div>
      <p v-if="canEdit && dirty" class="sm:col-span-6 text-right text-xs text-gray-500">{{ $t('Unsaved changes — save the draft, then submit.') }}</p>
    </div>

    <!-- Activity log: every exchange between mark1 and Zijia -->
    <div v-if="app && app.events.length" class="mt-4">
      <h4 class="text-sm font-semibold text-gray-800">{{ $t('Activity log — application :no', { no: app.application_no }) }}</h4>
      <ul class="mt-1 divide-y divide-gray-100 rounded border border-gray-200 text-xs">
        <li v-for="e in app.events" :key="e.id" class="px-2 py-1">
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-mono text-gray-500">{{ e.at }}</span>
            <span class="font-semibold" :class="e.level === 'error' ? 'text-red-700' : (e.level === 'warning' ? 'text-amber-700' : 'text-gray-800')">{{ eventLabel(e.event) }}</span>
            <span v-if="e.user_name" class="text-gray-500">· {{ e.user_name }}</span>
          </div>
          <details v-if="e.detail" class="mt-0.5">
            <summary class="cursor-pointer text-gray-500">{{ $t('details') }}</summary>
            <pre class="mt-1 max-h-64 overflow-auto whitespace-pre-wrap break-all rounded bg-gray-50 p-2 text-[11px]">{{ JSON.stringify(e.detail, null, 2) }}</pre>
          </details>
        </li>
      </ul>
    </div>

    <!-- Earlier applications -->
    <div v-if="data.history.length > 1" class="mt-3 text-xs text-gray-600">
      <span class="font-semibold">{{ $t('Earlier applications:') }}</span>
      <span v-for="h in data.history.slice(1)" :key="h.id" class="ml-2">
        <span class="font-mono">{{ h.application_no }}</span> {{ statusLabel(h.status) }}<span v-if="h.source === 'vms4'"> ({{ $t('The service provider\'s portal') }})</span><span v-if="h.decided_at"> {{ h.decided_at }}</span>
      </span>
    </div>
  </div>
</template>

<script setup>
import Button from '@/Components/Button.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({
  productId: { type: [Number, String], required: true },
  data: { type: Object, required: true },
});

const permissions = usePage().props.auth.permissions;
const canEdit = computed(() => permissions.includes('update products'));
const app = computed(() => props.data.application);
const productBarcode = computed(() => props.data.product_barcode || '');
const busy = ref(false);
const errors = ref({});
const notice = ref('');
// The server's max_file_uploads: PHP silently drops every file past it from one request.
const maxFiles = computed(() => props.data.max_files_per_save || 20);
const pendingFiles = computed(() => Object.values(form.value.photos).reduce((n, list) => n + list.length, 0) + (form.value.package_image ? 1 : 0));

const angles = [
  { key: 'high', short: t('top'), label: t('Model photos — top view'), required: true, hint: t('At least 1; the service provider suggests 5–10, from above like the freezer cameras, different sides and angles, background removed (see an approved product).') },
  { key: 'horizontal', short: t('side'), label: t('Model photos — side view'), required: false, hint: t('Optional.') },
  { key: 'low', short: t('low'), label: t('Model photos — low angle'), required: false, hint: t('Optional.') },
];

function blankForm() {
  const source = app.value && app.value.editable ? app.value : props.data.defaults;
  return {
    sku_name: source.sku_name ?? '',
    brand_name: source.brand_name ?? '',
    spec: source.spec ?? '',
    category: source.category ?? null,
    package_type: source.package_type ?? null,
    product_code: source.product_code ?? '',
    package_image: null,
    photos: { high: [], horizontal: [], low: [] },
    remove: [],
  };
}
const form = ref(blankForm());
const saved = ref(JSON.stringify(fieldsOf(form.value)));
watch(() => props.data, () => {
  form.value = blankForm();
  notice.value = '';
  saved.value = JSON.stringify(fieldsOf(form.value));
}, { deep: true });

function fieldsOf(f) {
  return [f.sku_name, f.brand_name, f.spec, f.category, f.package_type];
}
const dirty = computed(() => JSON.stringify(fieldsOf(form.value)) !== saved.value
  || !!form.value.package_image || form.value.remove.length > 0
  || Object.values(form.value.photos).some(list => list.length > 0));

const packageImageUrl = computed(() => (app.value && app.value.editable ? app.value.package_image_url : props.data.defaults.package_image_url) || '');
const missingList = computed(() => (app.value && app.value.editable ? Object.values(app.value.missing || {}) : []));

function existing(angle) {
  const source = app.value && app.value.editable ? app.value.model_pics : props.data.defaults.model_pics;
  return (source && source[angle]) || [];
}
function err(key) {
  return errors.value[key] || null;
}
function addPhotos(angle, event) {
  const picked = Array.from(event.target.files || []);
  const room = Math.max(0, maxFiles.value - pendingFiles.value);
  form.value.photos[angle] = [...form.value.photos[angle], ...picked.slice(0, room)];
  notice.value = picked.length > room
    ? t('Up to :max new photos per save — :skipped not added. Save these, then add the rest.', { max: maxFiles.value, skipped: picked.length - room })
    : '';
  event.target.value = '';
}
function setPackageImage(event) {
  const file = (event.target.files || [])[0] || null;
  if (!file) return;
  if (!form.value.package_image && pendingFiles.value >= maxFiles.value) {
    notice.value = t('Up to :max new photos per save — save first, then add the package photo.', { max: maxFiles.value });
  } else {
    form.value.package_image = file;
    notice.value = '';
  }
  event.target.value = '';
}
// Laravel reports a bad file as photos.<angle>.<n>; without this a refused file looked like a save that did nothing.
function photoError(angle) {
  const key = Object.keys(errors.value).find(k => k.startsWith(`photos.${angle}.`));
  return key ? errors.value[key] : null;
}
function toggleRemove(url) {
  const i = form.value.remove.indexOf(url);
  if (i >= 0) form.value.remove.splice(i, 1); else form.value.remove.push(url);
}
const previews = new WeakMap();
function preview(file) {
  if (!previews.has(file)) previews.set(file, URL.createObjectURL(file));
  return previews.get(file);
}

function post(url, payload, opts = {}) {
  busy.value = true;
  errors.value = {};
  router.post(url, payload, {
    forceFormData: true,
    preserveScroll: true,
    onError: (e) => { errors.value = e; },
    onFinish: () => { busy.value = false; },
    ...opts,
  });
}
function save() {
  const f = form.value;
  post(`/products/${props.productId}/ai-training`, {
    sku_name: f.sku_name, brand_name: f.brand_name, spec: f.spec, category: f.category, package_type: f.package_type,
    package_image: f.package_image, photos: f.photos, remove: f.remove,
  });
}
function startNew() {
  post(`/products/${props.productId}/ai-training`, { start_new: 1 });
}

// Barcode for Zijia's portal (ZijiaPlannedBarcode).
const plannedBarcode = computed(() => props.data.planned_barcode || '');
const plannedInput = ref('');
const editingPlanned = ref(false);
const copied = ref(false);
watch(() => props.data.planned_barcode, () => { editingPlanned.value = false; plannedInput.value = ''; });
function savePlanned() {
  post(`/products/${props.productId}/provider-barcode`, { action: 'set', code: plannedInput.value.trim() });
}
function linkSuggestion(s) {
  if (!confirm(t('Link this product to the service provider\'s ":name" (:code)?', { name: s.name, code: s.product_code }))) return;
  post(`/products/${props.productId}/provider-barcode`, { action: 'set', code: s.product_code });
}
function clearPlanned() {
  if (!confirm(t('Clear the product code :barcode? The product will then only be linked by its name.', { barcode: plannedBarcode.value }))) return;
  post(`/products/${props.productId}/provider-barcode`, { action: 'set', code: '' });
}
function startEditPlanned() {
  plannedInput.value = plannedBarcode.value;
  editingPlanned.value = true;
}
async function copyPlanned() {
  try {
    await navigator.clipboard.writeText(plannedBarcode.value);
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 1500);
  } catch (e) {
    // Clipboard blocked (http, old browser): the code is select-all, so a person can copy it by hand.
  }
}
function submit() {
  if (!confirm(t('Submit ":name" (product code :code) to the service provider for AI modelling?', { name: form.value.sku_name, code: form.value.product_code || t('generated now') }))) return;
  post(`/products/${props.productId}/ai-training/submit`, {}, {
    // The page stays where it is, so Zijia's refusal is put in front of the person (it also stays on the page).
    onSuccess: (page) => { if (page.props.flash?.error) alert(page.props.flash.error); },
    onError: (e) => { errors.value = e; alert(Object.values(e).join('\n')); },
  });
}

// While it is being sent, follow it: only this section's data is read again.
let poll = null;
watch(() => ['sending', 'processing'].includes(app.value?.status), (sending) => {
  clearInterval(poll);
  poll = sending ? setInterval(() => { if (!busy.value && !document.hidden) router.reload({ only: ['aiTraining'] }); }, 10000) : null;
}, { immediate: true });
onBeforeUnmount(() => clearInterval(poll));

const STATUS = {
  draft: [t('Draft'), 'bg-gray-100 text-gray-700 border-gray-300'],
  no_answer: [t('No answer, send again'), 'bg-amber-50 text-amber-800 border-amber-300'],
  processing: [t('Service provider is processing'), 'bg-sky-50 text-sky-800 border-sky-300'],
  sending: [t('Sending…'), 'bg-sky-50 text-sky-800 border-sky-300'],
  submitted: [t('Waiting for the service provider'), 'bg-amber-50 text-amber-800 border-amber-300'],
  approved: [t('Approved'), 'bg-green-50 text-green-700 border-green-300'],
  rejected: [t('Declined by the service provider'), 'bg-red-50 text-red-700 border-red-300'],
  failed: [t('Error, fix and send again'), 'bg-red-50 text-red-700 border-red-300'],
};
function statusLabel(s) { return (STATUS[s] || [s])[0]; }
function statusClass(s) { return (STATUS[s] || [s, 'bg-gray-100 text-gray-700 border-gray-300'])[1]; }
function statusPanelClass(s) {
  return { processing: 'border-sky-200 bg-sky-50', sending: 'border-sky-200 bg-sky-50', submitted: 'border-amber-200 bg-amber-50', approved: 'border-green-200 bg-green-50', rejected: 'border-red-200 bg-red-50', failed: 'border-red-200 bg-red-50' }[s] || 'border-gray-200';
}

const EVENTS = {
  'vms4.imported': t('Imported from the service provider\'s library — details and photos copied to mark1'),
  'vms4.updated': t('Updated from their portal (changed in the service provider\'s portal)'),
  'vms4.rejected': t('No longer approved — the service provider rejected our application'),
  'library.received': t('Received by the service provider — found in their library, waiting for their review'),
  'library.not_found': t('Not in the service provider\'s library 10 minutes after the send — it can be sent again'),
  'draft.created': t('Draft started'),
  'draft.saved': t('Draft saved'),
  'photos.squared': t('Photos made square (1:1) for the service provider'),
  'submit.queued': t('Submitted, sending in the background'),
  'submit.not_sent': t('Sending stopped by an error'),
  'submit.sending': t('Sending'),
  'submit.sent': t('Sent to the service provider'),
  'submit.accepted': t('The service provider accepted the application for review'),
  'submit.no_answer': t('The service provider gave no answer in time'),
  'submit.refused': t('The service provider did not accept the application'),
  'callback.approved': t('The service provider approved (callback received)'),
  'callback.rejected': t('The service provider rejected (callback received)'),
  'approval.copied': t('Approval copied from the original product'),
  'code.generated': t('Product code generated'),
  'barcode.set': t('Barcode set on the product — on the AI\'s list now'),
  'barcode.already_set': t('Barcode already on the product'),
  'barcode.cleared': t('Barcode removed from the product'),
  'barcode.conflict': t('Barcode NOT set — the product has a different one'),
  'barcode.not_ours': t('Product barcode left unchanged'),
  'barcode.not_in_library': t('Barcode NOT set — not found in the service provider\'s library'),
  'barcode.library_unreachable': t('Barcode NOT set — the service provider\'s library did not answer'),
};
function eventLabel(e) { return EVENTS[e] || e; }
function optionName(options, id) { return (options.find(o => o.id === id) || {}).name || '—'; }
</script>
