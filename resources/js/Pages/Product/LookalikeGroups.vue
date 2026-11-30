<template>

  <Head :title="$t('Look-alike Groups')" />

  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $t('Products') }}
      </h2>
    </template>

    <div class="m-2 sm:mx-5 sm:my-3 px-1 sm:px-2 lg:px-3 space-y-4">
      <ProductTabs current="lookalike" class="-mx-3 sm:-mx-6 lg:-mx-8" />

      <section class="-mx-3 sm:-mx-6 lg:-mx-8 rounded-md border bg-white p-3">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="max-w-3xl">
            <h3 class="text-base font-semibold text-gray-800">
              {{ $t('Packs a freezer camera cannot tell apart') }}
              <span class="ml-2 align-middle inline-flex items-center rounded px-1.5 py-0.5 text-xs font-bold border bg-sky-100 text-sky-800 border-sky-300">{{ $t('Smart Freezer') }}</span>
            </h3>
            <p class="mt-1 text-sm text-gray-600">
              {{ $t('Put look-alike products in one group. The freezer basket editor then warns when two of them sit in the same basket (red) or in neighbouring baskets (amber). It warns, it never blocks.') }}
            </p>
          </div>
          <button
            v-if="canEdit && !creating"
            type="button"
            class="inline-flex items-center gap-1 rounded-md bg-green-500 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-green-600"
            @click="startCreate"
          >
            <PlusIcon class="h-4 w-4" />{{ $t('New group') }}
          </button>
        </div>

        <!-- New group: a name and at least two products. -->
        <div v-if="creating" class="mt-3 rounded-md border border-green-200 bg-green-50/50 p-3 space-y-2">
          <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
            <div>
              <label class="block text-sm font-medium text-gray-700">{{ $t('Group name') }}</label>
              <input
                v-model="draft.name"
                type="text"
                maxlength="100"
                class="mt-1 w-full rounded-md border-gray-300 py-1.5 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                :placeholder="$t('e.g. Eclair, gold box')"
              />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700">{{ $t('Products') }}</label>
              <LookalikeProductPicker class="mt-1" :exclude-ids="draft.products.map(p => p.id)" @pick="addToDraft" />
            </div>
          </div>
          <div v-if="draft.products.length" class="flex flex-wrap gap-2">
            <div v-for="p in draft.products" :key="p.id" class="flex items-center gap-2 rounded-md bg-white px-2 py-1 ring-1 ring-gray-200">
              <img v-if="p.photo_url || p.thumbnail_url" :src="p.photo_url || p.thumbnail_url" class="h-8 w-8 rounded bg-gray-50 object-contain" alt="" />
              <span class="text-sm"><span class="font-semibold">{{ p.code }}</span> {{ p.name }}</span>
              <span v-if="p.group_name" class="text-[11px] text-amber-700">{{ $t('moves from ":group"', { group: p.group_name }) }}</span>
              <button type="button" class="text-gray-400 hover:text-red-600" :title="$t('Remove')" @click="draft.products = draft.products.filter(x => x.id !== p.id)">
                <XMarkIcon class="h-4 w-4" />
              </button>
            </div>
          </div>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-md bg-green-600 px-4 py-1.5 text-sm font-semibold text-white shadow-sm hover:bg-green-700 disabled:cursor-not-allowed disabled:bg-green-300"
              :disabled="busy || !draft.name.trim() || draft.products.length < 2"
              @click="createGroup"
            >{{ $t('Create group') }}</button>
            <button type="button" class="rounded-md border bg-white px-4 py-1.5 text-sm text-gray-700 hover:bg-gray-50" @click="creating = false">{{ $t('Cancel') }}</button>
            <span v-if="draft.products.length < 2" class="self-center text-xs text-gray-500">{{ $t('Pick at least two products.') }}</span>
          </div>
        </div>

        <LookalikeSuggestPanel v-if="canSuggest" @groups-changed="(g) => (groups = g)" />
      </section>

      <p v-if="!groups.length" class="rounded-md border bg-white p-4 text-sm text-gray-500">
        {{ $t('No look-alike groups yet.') }}
      </p>

      <div class="-mx-3 sm:-mx-6 lg:-mx-8 grid grid-cols-1 gap-4 xl:grid-cols-2">
        <section v-for="g in groups" :key="g.id" class="rounded-md border bg-white p-3">
          <div class="flex flex-wrap items-center gap-2">
            <h4 class="text-base font-semibold text-gray-900">{{ g.name }}</h4>
            <span class="text-xs text-gray-500">{{ $tc(':count product|:count products', g.products.length) }}</span>
            <div v-if="canEdit" class="ml-auto flex items-center gap-2">
              <button type="button" class="text-gray-400 hover:text-indigo-600" :title="$t('Rename look-alike group')" @click="rename(g)">
                <PencilSquareIcon class="h-5 w-5" />
              </button>
              <button type="button" class="text-gray-400 hover:text-red-600" :title="$t('Delete group')" @click="removeGroup(g)">
                <TrashIcon class="h-5 w-5" />
              </button>
            </div>
          </div>

          <!-- Members side by side, as the freezer camera sees them. -->
          <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-4">
            <div v-for="p in g.products" :key="p.id" class="relative flex flex-col items-center rounded-md border p-2 text-center">
              <button
                v-if="canEdit"
                type="button"
                class="absolute right-1 top-1 text-gray-300 hover:text-red-600"
                :title="$t('Take out of this group')"
                @click="removeMember(g, p)"
              >
                <XMarkIcon class="h-4 w-4" />
              </button>
              <img
                v-if="p.photo_url || p.thumbnail_url"
                :src="p.photo_url || p.thumbnail_url"
                class="h-24 w-24 rounded bg-gray-50 object-contain"
                :title="p.photo_url ? $t('AI training photo (top-down)') : $t('Product photo: no AI training photo yet')"
                alt=""
                loading="lazy"
              />
              <div v-else class="flex h-24 w-24 items-center justify-center rounded bg-gray-100 text-[11px] text-gray-400">{{ $t('No photo') }}</div>
              <Link :href="`/products/${p.id}/edit`" class="mt-1 text-xs font-semibold text-indigo-700 hover:underline">{{ p.code }}</Link>
              <span class="line-clamp-2 text-xs text-gray-700">{{ p.name }}</span>
              <span v-if="!p.photo_url && p.thumbnail_url" class="mt-0.5 text-[10px] text-gray-400">{{ $t('No AI photo') }}</span>
              <span v-if="!p.is_active" class="mt-0.5 rounded bg-gray-100 px-1 text-[10px] text-gray-600">{{ $t('Inactive') }}</span>
            </div>
          </div>
          <p v-if="g.products.length < 2" class="mt-2 text-xs text-amber-700">{{ $t('Add another look-alike to this group') }}</p>

          <LookalikeProductPicker
            v-if="canEdit"
            class="mt-3"
            :exclude-ids="g.products.map(p => p.id)"
            @pick="(p) => addMember(g, p)"
          />

          <!-- Active freezer planograms where members sit too close. -->
          <div class="mt-3 border-t pt-2">
            <p v-if="!g.clashes.length" class="flex items-center gap-1 text-xs text-green-700">
              <CheckCircleIcon class="h-4 w-4" />{{ $t('No active freezer mapping has these in the same or neighbouring baskets.') }}
            </p>
            <ul v-else class="space-y-2">
              <li
                v-for="c in g.clashes"
                :key="c.mapping_id"
                class="rounded-md border px-2 py-1.5 text-xs"
                :class="c.worst === 'same_basket' ? 'border-red-300 bg-red-50 text-red-900' : 'border-amber-300 bg-amber-50 text-amber-900'"
              >
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                  <ExclamationTriangleIcon class="h-4 w-4 flex-none" />
                  <Link :href="`/product-mappings/${c.mapping_id}/edit`" class="font-semibold underline">{{ c.mapping_name }}</Link>
                  <span v-if="c.machines.length" class="flex flex-wrap gap-1">
                    <MachineIdLink v-for="m in c.machines" :key="m" :code="m" class="font-medium" />
                  </span>
                  <span v-else class="text-gray-500">{{ $t('no machine bound') }}</span>
                </div>
                <div v-for="(pair, i) in c.pairs" :key="i" class="mt-0.5 pl-6">
                  {{ pair.level === 'same_basket'
                    ? $t(':a in :a_code and :b in :b_code: same basket', { a: pair.a.product, a_code: pair.a.code, b: pair.b.product, b_code: pair.b.code })
                    : $t(':a in :a_code and :b in :b_code: next basket', { a: pair.a.product, a_code: pair.a.code, b: pair.b.product, b_code: pair.b.code }) }}
                </div>
              </li>
            </ul>
          </div>
        </section>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>

<script setup>
// Products → Look-alike Groups (Brian, 2026-11-30): one card per group with every member's photo side by side,
// the controls to build it, and the freezer mappings where members sit too close. Server rules:
// App\Services\SmartFreezer\LookalikeGroups (writer) and LookalikeGroupOverview (this page's data).
import axios from 'axios';
import { ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { useToast } from 'vue-toastification';
import { CheckCircleIcon, ExclamationTriangleIcon, PencilSquareIcon, PlusIcon, TrashIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue';
import MachineIdLink from '@/Components/MachineIdLink.vue';
import ProductTabs from '@/Components/Product/ProductTabs.vue';
import LookalikeProductPicker from '@/Components/Product/LookalikeProductPicker.vue';
import LookalikeSuggestPanel from '@/Components/Product/LookalikeSuggestPanel.vue';
import { t } from '@/i18n';

const props = defineProps({
  groups: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: false },
  canSuggest: { type: Boolean, default: false },
});

const toast = useToast();
const groups = ref(props.groups);
watch(() => props.groups, (g) => { groups.value = g });

const busy = ref(false);
const creating = ref(false);
const draft = ref({ name: '', products: [] });

// Every write answers the fresh list; a bad reply (e.g. PHP notices before the JSON) leaves the page as it was.
async function send(method, url, body, success) {
  busy.value = true;
  try {
    const { data } = await axios({ method, url, data: body });
    if (!data || !Array.isArray(data.groups)) throw new Error('bad reply');
    groups.value = data.groups;
    if (success) toast.success(success, { timeout: 2000 });
    return true;
  } catch (e) {
    toast.error(e?.response?.data?.message || t('Could not save the look-alike group'), { timeout: 5000 });
    return false;
  } finally {
    busy.value = false;
  }
}

function moveOk(product, targetName) {
  if (!product.group_name) return true;
  return window.confirm(t(':code is in ":from". Move it to ":to"?', { code: product.code, from: product.group_name, to: targetName }));
}

function startCreate() {
  draft.value = { name: '', products: [] };
  creating.value = true;
}

function addToDraft(product) {
  if (!draft.value.products.some(p => p.id === product.id)) {
    draft.value.products = [...draft.value.products, product];
  }
}

async function createGroup() {
  const name = draft.value.name.trim();
  const moving = draft.value.products.filter(p => p.group_name);
  if (moving.length && !window.confirm(t('These products move out of their current group: :codes. Continue?', { codes: moving.map(p => p.code).join(', ') }))) {
    return;
  }
  if (await send('post', '/products/lookalike-groups', { name, product_ids: draft.value.products.map(p => p.id) }, t('Look-alike group saved'))) {
    creating.value = false;
  }
}

async function addMember(group, product) {
  if (!moveOk(product, group.name)) return;
  await send('post', `/products/lookalike-groups/${group.id}/members`, { product_ids: [product.id] }, t('Look-alike group saved'));
}

async function removeMember(group, product) {
  const last = group.products.length === 1;
  const message = last
    ? t('Take :code out? ":group" has no other product, so the group is deleted.', { code: product.code, group: group.name })
    : t('Take :code out of ":group"?', { code: product.code, group: group.name });
  if (!window.confirm(message)) return;
  await send('delete', `/products/lookalike-groups/${group.id}/members/${product.id}`, null, t('Look-alike group saved'));
}

async function rename(group) {
  const name = window.prompt(t('Rename look-alike group'), group.name);
  if (!name || !name.trim() || name.trim() === group.name) return;
  await send('post', `/products/lookalike-groups/${group.id}/rename`, { name: name.trim() }, t('Look-alike group renamed'));
}

async function removeGroup(group) {
  if (!window.confirm(t('Delete ":group"? Its products stay; they just leave the group.', { group: group.name }))) return;
  await send('delete', `/products/lookalike-groups/${group.id}`, null, t('Look-alike group deleted'));
}
</script>
