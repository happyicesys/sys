<template>

  <Head :title="$t('APK OTA Updates')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('APK OTA Updates') }}
      </h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3 space-y-4">

      <!-- Channel tabs: one Android build per fleet, independent version streams -->
      <div class="border-b border-gray-200 overflow-x-auto">
        <nav class="-mb-px flex space-x-2 sm:space-x-4" :aria-label="$t('APK channel')">
          <button
            v-for="c in channels"
            :key="c.key"
            type="button"
            @click="switchChannel(c.key)"
            :class="[
              'shrink-0 whitespace-nowrap border-b-2 px-2 sm:px-3 py-2 text-left text-sm font-medium',
              c.key === channel
                ? 'border-indigo-500 text-indigo-600'
                : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'
            ]"
          >
            {{ c.label }}
            <span class="block sm:inline sm:ml-1 font-mono text-xs text-gray-400">{{ c.package_name }}</span>
          </button>
        </nav>
      </div>

      <!-- Fleet version spread -->
      <div class="bg-white rounded-md border px-4 py-3">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div class="min-w-0">
            <h3 class="text-sm font-semibold text-gray-800">{{ $t('Fleet version spread') }}</h3>
            <p v-if="isVmc" class="text-xs text-gray-500">
              {{ $t(':count active machine(s), by the VMC version each last reported. :inactive inactive machine(s) not counted.', { count: fleetCount, inactive: fleetInactiveCount }) }}
            </p>
            <p v-else class="text-xs text-gray-500">
              {{ $t(':count machine(s) on :channel. Each reports its running APK version when it polls for updates.', { count: fleetCount, channel: activeChannel.label }) }}
            </p>
          </div>
          <Button
            v-if="canUpdate"
            class="inline-flex shrink-0 self-start sm:self-auto space-x-1 items-center whitespace-nowrap rounded-md border bg-indigo-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-indigo-700"
            @click="pushOtaCheck"
          >
            <ArrowPathIcon class="h-4 w-4" />
            <span>{{ $t('Push OTA check to fleet') }}</span>
          </Button>
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
          <span v-if="!fleetVersions.length" class="text-xs text-gray-400">{{ $t('No machines on this channel yet.') }}</span>
          <button
            v-for="row in fleetVersions"
            :key="row.version_code ?? 'unknown'"
            type="button"
            class="inline-flex items-center rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-200 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            :title="$t('Show the :count machine(s) on this version', { count: row.total })"
            @click="openFleetBucket(row)"
          >
            {{ row.label ?? (row.version_code ? $t('code :code', { code: row.version_code }) : $t('never checked in')) }}
            <span class="ml-1 rounded-full bg-gray-700 px-1.5 text-white">{{ row.total }}</span>
          </button>
        </div>
      </div>

      <!-- Fleet version spread: machines behind one bar -->
      <Modal :open="fleetModal.open" @modalClose="closeFleetBucket">
        <template #header>
          <span>
            {{ fleetModal.label ? `VMC ${fleetModal.label}` : fleetModal.versionCode ? $t('APK code :code', { code: fleetModal.versionCode }) : $t('Never checked in') }}
            <span class="text-base font-normal text-gray-500">— {{ activeChannel.label }}</span>
          </span>
        </template>

        <div class="text-sm">
          <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3 mb-3">
            <p class="text-xs text-gray-500">
              <span v-if="fleetModal.loading">{{ $t('Loading…') }}</span>
              <span v-else>
                {{ $t(':count machine(s).', { count: fleetModal.total }) }}
                <span v-if="fleetModal.truncated" class="text-amber-600">
                  {{ $t('Showing the first :count by machine ID.', { count: fleetModal.machines.length }) }}
                </span>
                <span v-if="canOpenSettings"> {{ $t('Click a row to open its Setting/Edit.') }}</span>
              </span>
            </p>
            <input
              v-model="fleetModal.filter"
              type="text"
              :placeholder="$t('Filter machine ID or site…')"
              class="w-full sm:w-56 rounded-md border-gray-300 text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
            />
          </div>

          <p v-if="fleetModal.error" class="text-xs text-red-600">{{ fleetModal.error }}</p>

          <div v-else class="max-h-96 overflow-auto rounded-md border">
            <table class="min-w-full divide-y divide-gray-200 text-left">
              <thead class="bg-gray-50 sticky top-0">
                <tr class="text-xs font-semibold text-gray-600">
                  <th class="px-3 py-2">{{ $t('Machine ID') }}</th>
                  <th class="px-3 py-2">{{ $t('Site') }}</th>
                  <th class="px-3 py-2">{{ $t('Status') }}</th>
                  <th class="px-3 py-2">{{ $t('Last OTA check-in') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 bg-white text-xs">
                <tr v-if="!fleetModal.loading && !filteredFleetMachines.length">
                  <td colspan="4" class="px-3 py-4 text-center text-gray-400">{{ $t('No machines match.') }}</td>
                </tr>
                <tr
                  v-for="m in filteredFleetMachines"
                  :key="m.id"
                  :class="canOpenSettings ? 'cursor-pointer hover:bg-indigo-50' : ''"
                  @click="openMachineSettings(m)"
                >
                  <td class="px-3 py-2 font-mono font-medium text-gray-900">{{ m.code }}</td>
                  <td class="px-3 py-2 text-gray-700">
                    <span v-if="m.site_ref || m.site_name">
                      <span v-if="m.site_ref" class="font-mono text-gray-500">{{ m.site_ref }}</span>
                      <span v-if="m.site_ref && m.site_name"> — </span>
                      <span>{{ m.site_name }}</span>
                    </span>
                    <span v-else class="text-gray-400">{{ $t('No site') }}</span>
                  </td>
                  <td class="px-3 py-2">
                    <span v-if="m.is_disposed" class="rounded-full bg-red-100 px-2 py-0.5 text-red-700">{{ $t('Disposed') }}</span>
                    <span v-else-if="m.is_active" class="rounded-full bg-green-100 px-2 py-0.5 text-green-700">{{ $t('Active') }}</span>
                    <span v-else class="rounded-full bg-gray-100 px-2 py-0.5 text-gray-600">{{ $t('Inactive') }}</span>
                  </td>
                  <td class="px-3 py-2 text-gray-500">{{ m.apk_checked_in_at ?? '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </Modal>

      <!-- Upload a new APK build -->
      <div v-if="canCreate" class="bg-white rounded-md border px-4 py-3">
        <h3 class="text-sm font-semibold text-gray-800 mb-1">{{ $t('Upload new build — :channel', { channel: activeChannel.label }) }}</h3>
        <p class="text-xs text-gray-500 mb-3">
          {{ $t('Goes into the') }} <span class="font-mono">{{ activeChannel.package_name }}</span> {{ $t('channel only. Uploads land as') }} <strong>{{ $t('draft') }}</strong>{{ $t('; nothing reaches a machine until you publish.') }}
        </p>
        <form @submit.prevent="submitUpload" class="grid grid-cols-1 md:grid-cols-2 gap-3">

          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">{{ isVmc ? $t('Signed VMC firmware file (.bin)') : $t('Signed APK file') }} <span class="text-red-500">*</span></label>
            <!--
              No `accept` filter: iOS has no file type for .apk, so Safari greyed out every APK in
              the picker and the build could not be uploaded from an iPhone (2026-09-17). The name
              is checked on pick; the server checks the file itself (AndroidManifest, hash, size).
            -->
            <input
              type="file"
              @change="onApkPicked"
              class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700"
            />
            <p v-if="uploadForm.errors.apk" class="text-xs text-red-500 mt-1">{{ uploadForm.errors.apk }}</p>
            <p class="text-xs text-gray-400 mt-1">{{ $t("Must be signed with this channel's pinned release key. SHA-256 & size are computed on the server.") }}</p>
          </div>

          <div v-if="isVmc" class="text-xs text-gray-500 self-center">
            {{ $t('The version is read from the file. Machines on 916 or older need it once by memory card.') }}
            <p v-if="uploadForm.errors.version_code" class="text-red-500 mt-1">{{ uploadForm.errors.version_code }}</p>
          </div>
          <div v-else>
            <label class="block text-sm font-medium text-gray-700">{{ $t('versionCode') }} <span class="text-red-500">*</span></label>
            <input v-model="uploadForm.version_code" type="number" min="1" class="mt-1 block w-full rounded-md border-gray-300 text-sm" :placeholder="$t('e.g. 302')" />
            <p v-if="uploadForm.errors.version_code" class="text-xs text-red-500 mt-1">{{ uploadForm.errors.version_code }}</p>
            <p class="text-xs text-gray-400 mt-1">
              {{ $t('Unique within this channel, and strictly greater than the build it replaces (Android refuses downgrades).') }}
              <span v-if="liveRelease">{{ $t('Live now: code :code.', { code: liveRelease.version_code }) }}</span>
            </p>
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('versionName') }} <span v-if="!isVmc" class="text-red-500">*</span></label>
            <input v-model="uploadForm.version_name" type="text" class="mt-1 block w-full rounded-md border-gray-300 text-sm" :placeholder="$t('e.g. 3.0.2')" />
            <p v-if="uploadForm.errors.version_name" class="text-xs text-red-500 mt-1">{{ uploadForm.errors.version_name }}</p>
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Rollout (‰, 0–1000)') }}</label>
            <input v-model="uploadForm.rollout_permille" type="number" min="0" max="1000" class="mt-1 block w-full rounded-md border-gray-300 text-sm" />
            <p class="text-xs text-gray-400 mt-1">{{ permilleLabel(uploadForm.rollout_permille) }} — {{ $t('start small (10 = 1% canary), then ramp after publishing.') }}</p>
          </div>

          <div>
            <label class="block text-sm font-medium text-gray-700">{{ $t('Min supported versionCode') }}</label>
            <input v-model="uploadForm.min_supported_version_code" type="number" min="0" class="mt-1 block w-full rounded-md border-gray-300 text-sm" placeholder="0" />
            <p class="text-xs text-gray-400 mt-1">{{ $t('Informational — builds at/below this are flagged end-of-life.') }}</p>
          </div>

          <div class="flex items-center mt-6">
            <input id="mandatory" v-model="uploadForm.mandatory" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-indigo-600" />
            <label for="mandatory" class="ml-2 text-sm text-gray-700">{{ $t('Mandatory (bypass rollout — security fixes only)') }}</label>
          </div>

          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">{{ $t('Release notes') }}</label>
            <textarea v-model="uploadForm.release_notes" rows="2" class="mt-1 block w-full rounded-md border-gray-300 text-sm" :placeholder="$t('What changed in this build')"></textarea>
          </div>

          <div class="md:col-span-2 flex justify-end">
            <Button
              type="submit"
              :disabled="uploadForm.processing"
              class="inline-flex items-center rounded-md bg-green-600 px-5 py-2 text-sm font-medium text-white shadow-sm hover:bg-green-700 disabled:opacity-50"
            >
              {{ uploadForm.processing ? $t('Uploading… :percent%', { percent: uploadProgress }) : $t('Upload as draft') }}
            </Button>
          </div>
        </form>
      </div>

      <!-- Releases table -->
      <div class="bg-white rounded-md border px-4 py-3">
        <h3 class="text-sm font-semibold text-gray-800 mb-3">{{ $t('Releases — :channel', { channel: activeChannel.label }) }}</h3>
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead>
              <tr class="text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                <th class="px-2 py-2">{{ $t('Version') }}</th>
                <th class="px-2 py-2">{{ $t('Status') }}</th>
                <th class="px-2 py-2">{{ $t('Rollout') }}</th>
                <th class="px-2 py-2">{{ $t('Mandatory') }}</th>
                <th class="px-2 py-2">{{ $t('Size') }}</th>
                <th class="px-2 py-2">SHA-256</th>
                <th class="px-2 py-2">{{ $t('Uploaded') }}</th>
                <th class="px-2 py-2 text-right">{{ $t('Actions') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-if="!releases.length">
                <td colspan="8" class="px-2 py-4 text-center text-gray-400">{{ $t('No builds uploaded to this channel yet.') }}</td>
              </tr>
              <tr v-for="r in releases" :key="r.id" :class="{ 'bg-green-50': r.is_live }">
                <td class="px-2 py-2">
                  <div class="font-medium text-gray-800">
                    {{ r.version_name }}
                    <span v-if="r.is_live" class="ml-1 rounded bg-green-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">{{ $t('live') }}</span>
                  </div>
                  <div v-if="!isVmc" class="text-xs text-gray-500">{{ $t('code :code', { code: r.version_code }) }}</div>
                </td>
                <td class="px-2 py-2">
                  <span :class="statusClass(r.status)" class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium capitalize">{{ r.status }}</span>
                </td>
                <td class="px-2 py-2">
                  <div v-if="canUpdate" class="flex items-center space-x-1">
                    <input v-model.number="rolloutEdits[r.id]" type="number" min="0" max="1000" class="w-20 rounded-md border-gray-300 text-xs py-1" />
                    <button type="button" class="text-indigo-600 text-xs hover:underline" @click="saveRollout(r)">{{ $t('save') }}</button>
                  </div>
                  <span v-else class="text-xs text-gray-600">{{ r.rollout_percent }}%</span>
                </td>
                <td class="px-2 py-2">
                  <button v-if="canUpdate" type="button" @click="toggleMandatory(r)" :class="r.mandatory ? 'text-red-600' : 'text-gray-400'" class="text-xs hover:underline">
                    {{ r.mandatory ? $t('YES') : $t('no') }}
                  </button>
                  <span v-else class="text-xs">{{ r.mandatory ? $t('YES') : $t('no') }}</span>
                </td>
                <td class="px-2 py-2 text-xs text-gray-600">{{ r.size_mb }} MB</td>
                <td class="px-2 py-2">
                  <button type="button" class="font-mono text-xs text-gray-500 hover:text-indigo-600" :title="r.sha256" @click="copy(r.sha256)">{{ shortHash(r.sha256) }}</button>
                </td>
                <td class="px-2 py-2 text-xs text-gray-500">
                  <div>{{ formatDate(r.created_at) }}</div>
                  <div v-if="r.uploaded_by">{{ r.uploaded_by }}</div>
                </td>
                <td class="px-2 py-2">
                  <div class="flex items-center justify-end space-x-2 whitespace-nowrap">
                    <button type="button" v-if="canUpdate && r.status !== 'published'" @click="publish(r)" class="rounded bg-green-600 px-2 py-1 text-xs text-white hover:bg-green-700">{{ $t('Publish') }}</button>
                    <button type="button" v-if="canUpdate && r.status === 'published'" @click="unpublish(r)" class="rounded bg-amber-500 px-2 py-1 text-xs text-white hover:bg-amber-600">{{ $t('Unpublish') }}</button>
                    <a :href="r.file_url" target="_blank" class="rounded border px-2 py-1 text-xs text-gray-600 hover:bg-gray-50">{{ isVmc ? 'BIN' : 'APK' }}</a>
                    <button type="button" v-if="canDelete && r.status !== 'published'" @click="destroy(r)" class="rounded border border-red-200 px-2 py-1 text-xs text-red-600 hover:bg-red-50">{{ $t('Delete') }}</button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="text-xs text-gray-400 mt-3">
          {{ $t("The live manifest served to this channel's fleet is its highest-versionCode") }} <strong>{{ $t('published') }}</strong> {{ $t('release. To roll back, publish a higher versionCode carrying the previous good build.') }}
        </p>
      </div>

    </div>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import Button from '@/Components/Button.vue';
import Modal from '@/Components/Modal.vue';
import axios from 'axios';
import { Head, useForm, router, usePage } from '@inertiajs/vue3';
import { ArrowPathIcon } from '@heroicons/vue/20/solid';
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { useToast } from 'vue-toastification';
import { t } from '@/i18n';

const props = defineProps({
  channel: { type: String, default: '' },
  channels: { type: Array, default: () => [] },
  releases: { type: Array, default: () => [] },
  fleetVersions: { type: Array, default: () => [] },
  fleetCount: { type: Number, default: 0 },
  fleetInactiveCount: { type: Number, default: 0 },
});

const page = usePage();
const toast = useToast();
const permissions = page.props.auth?.permissions ?? [];
const canCreate = permissions.includes('create apk-releases');
const canUpdate = permissions.includes('update apk-releases');
const canDelete = permissions.includes('delete apk-releases');
// The Setting/Edit route is gated on machine-settings, not on apk-releases, so a
// user can legitimately read this page and still have nowhere to click through to.
const canOpenSettings = permissions.includes('update machine-settings')
  || permissions.includes('read machine-settings');

const activeChannel = computed(
  () => props.channels.find(c => c.key === props.channel) ?? { key: props.channel, label: props.channel, package_name: '' }
);
const isVmc = computed(() => !!activeChannel.value.is_vmc);
const liveRelease = computed(() => props.releases.find(r => r.is_live) ?? null);

/* --- Fleet version spread drill-down ------------------------------------- */

const fleetModal = reactive({
  open: false,
  loading: false,
  versionCode: null,
  label: null,
  total: 0,
  truncated: false,
  machines: [],
  filter: '',
  error: '',
});

const filteredFleetMachines = computed(() => {
  const q = fleetModal.filter.trim().toLowerCase();
  if (!q) return fleetModal.machines;
  return fleetModal.machines.filter(m =>
    String(m.code ?? '').toLowerCase().includes(q)
    || String(m.site_ref ?? '').toLowerCase().includes(q)
    || String(m.site_name ?? '').toLowerCase().includes(q)
  );
});

function openFleetBucket(row) {
  fleetModal.open = true;
  fleetModal.loading = true;
  fleetModal.versionCode = row.version_code ?? null;
  fleetModal.label = row.label ?? null;
  fleetModal.machines = [];
  fleetModal.total = row.total ?? 0;
  fleetModal.truncated = false;
  fleetModal.filter = '';
  fleetModal.error = '';

  axios.get('/apk-releases/fleet-machines', {
    params: {
      channel: props.channel,
      // Omitting version_code would read as "unknown", so send it explicitly.
      version_code: row.version_code ?? 'unknown',
    },
  }).then(({ data }) => {
    fleetModal.machines = data.machines ?? [];
    fleetModal.total = data.total ?? 0;
    fleetModal.truncated = !!data.truncated;
  }).catch((e) => {
    fleetModal.error = e?.response?.status === 403
      ? t('You do not have permission to list these machines.')
      : t('Could not load the machine list. Please try again.');
  }).finally(() => {
    fleetModal.loading = false;
  });
}

function closeFleetBucket() {
  fleetModal.open = false;
}

function openMachineSettings(m) {
  if (!canOpenSettings) return;
  router.visit(`/settings/vend/${m.id}/update`);
}

const uploadForm = useForm({
  channel: props.channel,
  apk: null,
  version_code: '',
  version_name: '',
  rollout_permille: 10,
  min_supported_version_code: 0,
  mandatory: false,
  release_notes: '',
});
const uploadProgress = ref(0);

// Keep the upload bound to whichever tab is open.
watch(() => props.channel, (c) => { uploadForm.channel = c; });

// Editable rollout value per release row.
const rolloutEdits = reactive({});
const seedRollouts = () => props.releases.forEach(r => { rolloutEdits[r.id] = r.rollout_permille; });
onMounted(seedRollouts);
watch(() => props.releases, seedRollouts, { deep: true });

// Surface server flash messages and blocked actions as toasts.
watch(() => page.props.flash?.success, (msg) => { if (msg) toast.success(msg); });
watch(() => page.props.errors?.release, (msg) => { if (msg) toast.error(msg); });

const reloadOpts = {
  preserveScroll: true,
  onError: () => toast.error(t('Something went wrong.')),
};

function switchChannel(key) {
  if (key === props.channel) return;
  router.get('/apk-releases', { channel: key }, { preserveScroll: true, preserveState: false });
}

/** Keep the picked file only if it is named like an APK; say so on the field otherwise. */
function onApkPicked(e) {
  const file = e.target.files?.[0] ?? null
  uploadForm.clearErrors('apk')
  const ending = isVmc.value ? '.bin' : '.apk'
  if (file && !file.name.toLowerCase().endsWith(ending)) {
    uploadForm.apk = null
    uploadForm.setError('apk', isVmc.value
      ? t('":name" is not a .bin file.', { name: file.name })
      : t('":name" is not an .apk file.', { name: file.name }))
    e.target.value = ''
    return
  }
  uploadForm.apk = file
}

function submitUpload() {
  uploadForm
    .transform(d => ({ ...d, mandatory: d.mandatory ? 1 : 0 }))
    .post('/apk-releases/releases', {
      forceFormData: true,
      preserveScroll: true,
      onProgress: (e) => { uploadProgress.value = e ? Math.round(e.percentage) : 0; },
      onSuccess: () => { uploadForm.reset(); uploadForm.channel = props.channel; uploadProgress.value = 0; },
      onError: () => { uploadProgress.value = 0; toast.error(t('Upload failed — check the fields.')); },
    });
}

function publish(r) {
  if (!confirm(isVmc.value
    ? t('Publish v:name to :channel?', { name: r.version_name, channel: activeChannel.value.label })
    : t('Publish v:name (code :code) to :channel?', { name: r.version_name, code: r.version_code, channel: activeChannel.value.label }))) return;
  router.post(`/apk-releases/releases/${r.id}/publish`, {}, reloadOpts);
}
function unpublish(r) { router.post(`/apk-releases/releases/${r.id}/unpublish`, {}, reloadOpts); }
function toggleMandatory(r) { router.post(`/apk-releases/releases/${r.id}/mandatory`, {}, reloadOpts); }
function saveRollout(r) {
  router.post(`/apk-releases/releases/${r.id}/rollout`, { rollout_permille: rolloutEdits[r.id] ?? 0 }, reloadOpts);
}
function destroy(r) {
  if (!confirm(isVmc.value
    ? t('Delete firmware v:name? This removes the file too.', { name: r.version_name })
    : t('Delete APK v:name (code :code)? This removes the file too.', { name: r.version_name, code: r.version_code }))) return;
  router.delete(`/apk-releases/releases/${r.id}`, reloadOpts);
}
function pushOtaCheck() {
  if (!confirm(t('Notify all active machines on :channel to check for updates now?', { channel: activeChannel.value.label }))) return;
  router.post('/apk-releases/push-ota-check', { channel: props.channel }, reloadOpts);
}

function copy(text) { navigator.clipboard?.writeText(text); toast.success(t('SHA-256 copied.')); }
function shortHash(h) { return h ? h.slice(0, 10) + '…' : ''; }
function permilleLabel(p) { const n = Number(p) || 0; return t(':percent% of the fleet', { percent: (n / 10).toFixed(1) }); }
function statusClass(s) {
  return {
    published: 'bg-green-100 text-green-700',
    draft: 'bg-gray-100 text-gray-600',
    archived: 'bg-gray-200 text-gray-500',
  }[s] || 'bg-gray-100 text-gray-600';
}
function formatDate(d) { return d ? new Date(d).toLocaleString() : ''; }
</script>
