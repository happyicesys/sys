# mark1 — working notes

## Push is a deploy: run the pre-push guard

`git push` on `main` deploys. The repo carries its own guard in `.githooks/`,
but **`core.hooksPath` is config, and config is never cloned** — a fresh clone
runs no hook at all and fails open. After any clone, once:

```
git config core.hooksPath .githooks
```

Worktrees inherit it from the shared `.git/config`, but the hook file itself is
resolved from *that worktree's* checkout — a worktree parked on a commit from
before the hook existed silently has none. Keep worktrees current.

`.githooks/pre-push` blocks five things, each one an incident that already
happened here. Override with `git push --no-verify` when you genuinely mean it:

1. **Stale checkout** — >20 tracked files in HEAD are missing from disk. That is
   the *mixed* `git reset` signature: HEAD and the index move, the files do not,
   so the tree sits at an old commit while `git status` reads as mass deletion
   (2026-09-22: 379 files).
2. **`public/build` not fully committed** — any untracked or modified asset.
   `git commit <path>` does not pick up untracked files; that took prod down on
   2026-09-18. Always `git add -A public/build`.
3. **Broken manifest** — `manifest.json` naming files that do not exist, i.e. a
   half-finished `npm run build`. The site would 404 its own bundle.
4. **Frontend source without its bundle** — a `resources/js|css` change pushed
   with no `public/build` change. Production serves the committed bundle, so
   users would get stale JS.
5. **Advisory only**: uncommitted work outside `public/build`, since another
   session may share this checkout.

Config this repo also sets: `pull.ff only` (no surprise merge commits — decide
rebase or merge deliberately), `fetch.prune` , `merge.conflictStyle zdiff3`,
`rerere.enabled`.

## Page and API speed: rules from the 2026-11-07 audit

`AUDIT_2026-11-07.md` has the evidence. Keep these when adding to a page or an endpoint:

- **A prop that queries is a closure** whenever the page reloads part of itself (`router.reload({ only: [...] })`, a poll,
  a deferred prop). Inertia evaluates every plain value on a partial reload and then throws it away: Ops Job edit rebuilt
  ~880 machines' options on each channel click, AI Recognition its coverage and holds every 30 s. A full load is identical.
- **No `ziggy` shared prop.** `route()` reads the global Ziggy that `@routes` writes into the HTML once; the prop was ~60 KB in
  every Inertia response and nothing read it.
- **Never load a whole `vends` or `customers` row where a few columns do**: a vends row averages ~28 KB (channel JSON) and a
  Site's four `snap_*` columns ~30 KB. Heartbeat jobs select their columns; Ops Job edit selects every Site column but `snap_*`.
  When selecting columns on a model that is then saved, include what its hooks read (`Vend`: `machine_type`,
  `is_using_server_price`, `customer_id`, `is_testing`).
- **A Vite build is not deterministic**: identical source gives different minified names, so every rebuild rewrites
  every asset hash (a separate `vendor` chunk was tried 2026-11-07 and reverted for that reason). Do not rebuild "to be
  sure"; check the committed bundle for the new code instead.
- **Log tables get a prune when they are created** (Grab Errors 30 days, `card_payment_events` status polls 30 days).

## Settings lists, machine endpoints, clean-up: rules from the 2026-12-24 audit

- **Every change on a settings list needs its menu entry's permission.** `gate.writes:<resource>` on the route group
  (`GateWrites`): reads stay open, a write asks `create|update|delete <resource>`. New list = one such group, never a
  bare one. Lists with no permission of their own use `product-categories` (tags, holidays, uoms, statuses, criteria,
  channel errors) or `operators` (countries, taxes, payment methods, profiles). Modem units ask `read modem-imei`,
  because technicians edit them. Product changes need `update products`, chiller Open Door / Pull `update operations`.
- **An order is confirmed only by the machine it was sent to** (`GetPurchaseConfirm`): anything else is logged and dropped.
- `/SetPara2` runs without the `web` group: no session, no shared page data. Do not read either in `VendDataController`.
- Voucher and staff-card checks: 30 a minute per machine (`machine-code-check`). The dcvend voucher list answers the
  dcvend server only (`DCVEND_SERVER_IPS`).
- **`retry_after` must stay above the longest job** (`redis` 1860 s, `redis-high` 360 s with its Horizon timeout 330 s);
  at 90 s a long export was handed to a second worker while still running.
- A slot that reports fine and has no open fault starts no `SyncVendChannelErrorLog`; the 7-day slot error rates are
  kept 5 minutes per machine.
- `storage:prune-old-records` (04:20 daily, 200,000 rows a table a night): temperature alerts and Grab call probes after
  30 days, raw rainfall after 60 (only days with hourly figures), raw request/response text of UNPAID QR payments after
  90. Payment rows, and everything about paid ones, are never touched.

## Telling many machines to re-read: always paced, never all at once

Outage 2026-11-26 10:18–10:28 (SG down for every user): Halal ticks on five products in a minute sent all ~224
boards the full menu re-read, every board downloaded every channel photo at once, and `/thumbnails`' photo endpoint
downloaded + resized each from Spaces per request. The 20 PHP-FPM workers filled, boards gave up at 10 s and asked
again, and nginx ran out of connections. Three rules came out of it:

- **A fan-out goes through `App\Services\Vend\MachineNudgePacer`** (`schedule($vendIds, $kind)`), never a loop of
  `VendJobService` calls. It queues one `SendMachineNudge` per machine on ONE shared clock (`vend.nudge_pace`:
  `MACHINE_NUDGE_UNITS_PER_SECOND` 10; a full menu or settings re-read weighs 5 = 2 machines/s, a JSON-only re-read 1 =
  10/s; 0 = send at once) and drops a request while the same frame waits for that machine (a waiting full menu covers
  a light one). Kinds: `menu`, `settings`, `ota_check` (weight 5); `menu_light`, `menu_auto` (NudgeFreezerMenu's
  freezer/315+ choice), `payment_menu`, `prepaid_voucher` (weight 1). Users: `PushMappingMenuSync`,
  `PushApkSettingSync`, the UI Setting Push button and unbind, `PushPaymentMenu`, `HappyHourWelcomeFallback::nudgeUnbound`,
  the mapping bind, the Happy Hour planner (every campaign member shares the same slot times — ~440 `/thumbnails` reads
  used to land at :59, p90 3.6 s), welcome sketch nudges, the voucher settings save, Push OTA check and
  `ota:nudge-stale`. A single machine's own button / Stock In still sends at once. Tests that fake the queue run the
  paced jobs with `Tests\Support\RunsPacedNudges`. Full audit: `AUDIT_FLEET_BURSTS_2026-11-26.md`.
- **Modem resets are capped per minute** (`vend.modem_reset.max_per_run`, 3): many boards silent at once is usually our
  own outage (4 modems were reset at 10:36 that day for nothing).
- **Send the lightest frame that carries the change.** A product save without a new photo sends `textOnly`
  (HAPPYHOUR on big board 315+, which re-parses names, Halal, Healthier Choice, description from the same JSON without
  photos); only a new photo needs TYPESYNCAPICHANNELSLOTLIST.
- **The menu photo is made once**: `VendController::channelThumbnailJpeg` caches the 300×300 JPEG 7 days + up to a day
  (staggered expiry) by photo URL; one worker makes it under a lock while the others wait, the Spaces download has a 5 s
  timeout, a failure is not retried for a minute. Never add a long `Cache-Control`: the URL is per CHANNEL, so a board
  could keep the old product's photo after a re-map.

Regression coverage: `tests/Feature/MachineNudgePacerTest.php`, `tests/Feature/VendChannelThumbnailCacheTest.php`,
`tests/Feature/MappingMenuAutoPushTest.php`, `tests/Feature/ModemResetTest.php`.

## File storage: everything goes to DO Spaces

Prod's default disk is `digitaloceanspaces` (bucket `happyice-space`, sgp1), so
`storePublicly()`, `Storage::put/url/delete` with no disk name land on Spaces.
Write new upload code that way — **never name the `public` or `local` disk for an
uploaded file**: prod has no files there, so `exists()` is false, copies are
skipped and deletes do nothing (both happened until 2026-10-09).

- **Deleting an `attachments` row goes through `Attachment::deleteFileIfUnshared()`.**
  Mapping replicate shared files until 2026-10-09 (52 files held by 158 rows in
  prod), so a file is deleted only when no other row points at it. Rows whose
  `local_url` holds a full URL (product thumbnails, machine photos) are never
  deleted from disk.
- **Private files never get a URL.** Card settlement reports, refund ticket
  photos and bank payout files sit PRIVATE on Spaces and are served only through
  their authed routes. Bank payout files (refund CIMB / PayNow CSV / PayPal
  worklist, commission CIMB) go through `App\Support\PayoutFiles`, which reads
  Spaces first and falls back to `local` for older files. Incoming Stock batch
  files (supplier invoices / DOs, cost prices) are private since 2026-10-17
  (audit UI-02): served by `product-movements.incoming-attachments.show`, which
  is what `IncomingBatchAttachment::full_url` returns; each row carries the
  batch's `operator_id` under `OperatorIncomingBatchAttachmentScope`; add needs
  `update products`, delete `delete products`. Regression coverage:
  `tests/Feature/IncomingBatchAttachmentTest.php`.
- **View Screen history** (2026-10-15): each delivered Setting/Edit "View Screen"
  picture is kept PRIVATE under `vend-screenshots/{vend}/` with a `vend_screenshots`
  row (who clicked). `App\Services\Screenshot\VendScreenshotHistory` is its only
  writer and prunes each machine to the newest five, file then row, on every save —
  a screen can show a customer's QR or member details, so never raise that or
  serve them by URL. The system also captures every eligible online machine at
  07:00 and 17:00 (Brian, 2026-10-16; `screenshots:capture-scheduled`, spread over
  `vend.screenshot.auto_spread_minutes`, off with `SCREENSHOT_AUTO_CAPTURE=false`),
  kept in the same five with `requested_by` NULL ("Auto") — every request, click or
  schedule, goes through `VendScreenshotRequester`. "View Screen" opens on the newest
  kept picture; "Capture again" asks the machine. The Operation Dashboard's Operator
  column shows the newest one as a thumbnail (`VendController::attachLatestScreenshot`,
  only for `MachineSettingsAccess::canOperate`, the image route's gate). Regression coverage:
  `tests/Feature/VendScreenshotTest.php`, `tests/Feature/OpsDashboardLatestScreenshotTest.php`.
- **Local on purpose:** `storage/app/ota-cache` (the verified APK copy MQTT OTA
  serves), the customer-summary state JSON, logs and temp files.

Regression coverage: `tests/Feature/SpacesFileStorageTest.php`.

## Dates posted back as UTC ISO strings: convert, never store the wall time

Laravel serializes every date cast as UTC ISO-8601 (`2023-10-21T16:00:00.000000Z` for a Singapore midnight),
and the Site and Machine edit pages post the whole record back as received. Eloquent keeps a parsed string's
WALL time and drops its zone, so until 2026-10-19 each save moved `begin_date` / `termination_date` /
`last_invoice_date` 8 hours back — a day every second or third save (1,954 saves since the audit log began; ~490
Site and ~356 machine begin dates were left at 16:00 / 08:00). `App\Models\Concerns\StoresDatesInAppTimezone`
(on `Customer` and `Vend`) converts a date STRING that names its zone to the app timezone before storing; plain
strings and Carbons are untouched. A new model edited by posting its own JSON back takes the trait too.
Regression coverage: `tests/Feature/DateRoundTripTimezoneTest.php`.

## UI language: English, Simplified Chinese or Bahasa Indonesia, every text wrapped

Brian, 2026-10-26 (Bahasa Indonesia added 2026-10-30). Each user picks English (default), 简体中文 or Bahasa
Indonesia with the top-right language menu (`users.locale`, NULL = English; `LocaleController`); `SetUserLocale`
sets it for the server too. **Every text a person reads is written in English and wrapped**: `$t('Save')` in templates, `t('…', { count })` / `tc('one|many', n)` in
scripts (`resources/js/i18n/index.js`), `tk('…')` where a text is stored in a script and shown later with
`$t()` (menus, option lists), `__('…')` in PHP for messages a page shows. The English text is the key, so
an untranslated text shows in English. Never glue pieces (`t('Last sale :hours ago', { hours })`, not
`t('Last sale') + hours`). Not wrapped: database data, request ids / filter values, CSV/Excel headers,
anything sent to machines.

The languages are `TranslationCatalog::LOCALES` (code => its own name); adding one is that line, `lang/<code>.json`
and `lang/<code>/*.php` — the switch, the Translations page, Edit wording and `i18n:scan` all follow the list.

Wording = `lang/{zh_CN,id}.json` (shipped) with `ui_translations` (one row per text a person changed, any
language, English too) on top — `App\Services\I18n\TranslationCatalog`, the one reader for the Vue pages
(`/i18n/{locale}.json?v=<version>`, fetched before mount, refetched when the shared `i18n.version` moves)
and for `__()` (`OverridingTranslationLoader`). Admins change wording without a deploy on **Admin →
Translations** (each text says where it is shown — `TranslationPlaces`: menu section › entry › page title ·
web address, never a file name; Brian, 2026-10-26; forms / pop-ups count as the page that opens them, a piece on
> 6 pages is "Shared", server messages name their area; a Page filter lists one page's texts) or with **Edit
wording** on any page (`Components/I18n/WordingEditor.vue`: t() output then
carries invisible markers naming its key; every click is captured so nothing on the page acts). Permission
`translations` (read, update): superadmin, admin. Glossaries: `lang/GLOSSARY_zh_CN.md`, `lang/GLOSSARY_id.md`.

**After adding or changing text**: `php artisan i18n:scan --sync` (every language; `--locale=id` for one), then
translate the new keys in `lang/zh_CN.json` AND `lang/id.json` — `tests/Feature/I18nTest.php` fails while any
marked text has no wording in either. `php artisan i18n:scan --hardcoded` (or `--file=Pages/X`) lists text not wrapped yet: the to-do list of the full pass
(2026-10-26: ~10,800 findings in 308 files before it started). IDN runs this code (its users can pick Bahasa Indonesia).

## Machine IDs link to the Operation Dashboard

Brian, 2026-10-29: every Machine ID on screen, unless a page says otherwise, opens that machine on the
Operation Dashboard in a new tab. Render it with `Components/MachineIdLink.vue` (`:code` = the label as
shown, "C6003" included, or `:vend`), never a hand-built `/vends/customers?codes=` link. The URL is
`opsDashboardUrl()` in `utils/vendCode.js`: label + trailing comma (exact match), `autoload=true`;
Dashboard (Lite) for a product-restricted viewer (shared prop `auth.productRestricted` — the full
Dashboard 403s them) or a Lite-only role; plain text for anyone who can open neither. Not linked: the Operation
Dashboard pages themselves (CustomerIndex, CustomerIndexLite, Components/OpsDashboard, SmartChillerRowCells), inputs / filters / options, and an ID that already opens something else
(e.g. Setting/Index → Setting/Edit). On User edit's machine list the Site opens its Site edit page and
Machine L30d Sales opens Sales Transactions for that machine over today and the 29 days before.

## Roles and permissions: one file, always

`database/seeders/RolePermissionSyncSeeder.php` is the **single source of truth**.
Its `$permissionsData` table declares every permission the app checks and every
role that holds it.

- To change access, **amend that table**. Nothing else.
- Do **not** write a one-off seeder for a permission.
- Do **not** seed permissions from a migration.

Both of those get silently undone, because the sync seeder rebuilds the entire
permission set from its own table every time it runs.

```
php artisan db:seed --class=RolePermissionSyncSeeder
```

**A push deploys sys AND lsh, but nothing runs the seeder on lsh** (own DB, `forge@206.189.39.162`,
`/home/forge/lsh.happyice.com.sg/current`). A new `can:`/`permission:` gate therefore 403s every lsh
user until someone seeds it there. 2026-10-17: the UI Setting per-verb gate locked out lsh
operator_admin (Edit refused). lsh turned out ~170 grants behind (Stock Count, Service Notice,
Happy Hour, the `picker` role, …); the full sync was run there the same day (Brian's go-ahead)
and lsh now matches sys grant for grant. **After every deploy that touches the seeder, run it on
lsh too.** **Indonesia (`idn-sys.happyice.net`, `forge@178.128.31.69`, plain checkout
`/home/forge/idn-sys.happyice.net`, DB `idn_sys`) has deployed on push too since 2026-10-31, and nothing runs the
seeder there either**: run it on IDN as well after a seeder change. On 2026-10-28 (Brian: "same roles and
permission access level" on all three) sys, lsh and IDN were made to match exactly (331 permissions, 18 roles,
1,580 grants). `observer_transactions` holds zero permissions on both hosts (it did before, too).

Amending it:

| Want | Do |
|---|---|
| New permission | add a tuple `['thing', ['read','export'], ['role', …]]` |
| Grant to a role | add the role name to that tuple's third array |
| New role | just name it — roles are created automatically |
| Revoke | remove the role from the tuple |

Removing a *tuple* deletes the permission itself, so anything still checking it
starts 403ing. Grep before deleting.

The rebuild is atomic in the DB *and* in Spatie's permission cache (the cache is
what actually decides access and is not transactional, so the seeder isolates it
on an `array` store for the duration and republishes once, in a `finally`). There
is no window where live users hold zero permissions, and a failed run cannot
leave a half-built map cached.

Changes apply on the **next page load** — no logout needed.
`HandleInertiaRequests` shares permissions from a plain `share()` closure, which
Inertia evaluates every response. The real caveat: that closure reads the FIRST
role's permission names (one plain `role_has_permissions` query since 2026-12-07,
never Permission models: those cost 16–46 ms a page, `PERF_BASE_PAGE_COST_2026-12-07.md`),
so a user with two roles only ever sees the first role's permissions in the sidebar.

Superseded, kept only as history — do not run:
`ProdOwnerPermissionsSeeder`, `ProdOwnerRoleSeeder`,
`DashboardPerformanceLitePermissionSeeder`.

## Operator isolation: the global scopes are not a safety net

`Vend` and `VendTransaction` carry operator/user global scopes
(`OperatorVendFilterScope`, `OperatorTransactionFilterScope`, …). They only fire
on Eloquent queries **rooted at those models**. Three routes bypass them, and
each has already shipped a cross-operator leak:

1. **Raw joins.** `->join('vends', …)` from a table with no scope of its own
   (`vend_channel_error_logs`, `payment_gateway_logs`) reaches machine data with
   no boundary at all. Apply `OperatorVendFilterScope::viewerOperatorId()` by
   hand — that static exists so the rule has one definition.
2. **`whereDoesntHave()` / `doesntHave()`.** Global scopes are applied INSIDE the
   existence subquery, so "no row exists" silently becomes "no row exists **that
   I may see**" — which is true of every other operator's rows. Never use it to
   test for absence across a tenancy boundary; write a raw `whereNotExists`.
   (`whereHas()` is the opposite and is *useful*: it inherits the scope, so
   `->whereHas('vend')` is a working viewer boundary. Do not delete it as a
   no-op.)
3. **Shared caches.** A cache key built from request filters alone is one entry
   shared by every operator, so whoever warms it decides what everyone else
   sees. Any cached payload cut by the viewer must key on `auth()->id()`.

A request filter — including an "All" chip — is a **preference, not an
entitlement**. Apply the viewer ceiling first and let the filter only narrow it;
see `App\Support\OperatorScope` (sibling-group rule) and
`OperatorVendFilterScope::viewerOperatorId()` (the narrower rule the vend and
transaction grids enforce). The two are deliberately different — do not swap one
for the other, it moves live numbers.
A queue worker has no viewer: an export resolves `OperatorScope::salesCeiling()` (the narrower rule as an id list) in
the request and its jobs apply it as their own predicate (Sales CSV, Payment Gateway Txn; `SalesExportAccessTest`).
Attachment rename / delete follows the parent record (`AttachmentController::PARENT_PERMISSIONS`, `AttachmentAccessTest`).

What an HIPL viewer's Operator filter **opens with** is a third list,
`OperatorScope::DEFAULT_FILTER_CODES` (HIPL, HIMD, LEA, HIESG, UL-ST, XO, MSW, CB —
XO and MSW since 2026-09-11, Brian: their machines take payment on our Omise
account and NETS terminals; CB (Citybox) since 2026-10-01, Brian: HIPL ops run
the Smart Chillers). It also decides whose sales the Dashboard's
monthly sales popup totals. PHP reads it through
`OperatorScope::defaultFilterIds()`; Vue through `hiplDefaultOperators()`
(`resources/js/constants/defaultOperators.js`, fed by the shared
`defaultOperatorCodes` Inertia prop). It used to be copied into ~50 controllers,
exports and pages; `tests/Unit/NoInlineOperatorGroupTest.php` fails on a new
copy. Change who HIPL sees by default there and nowhere else.

Symptom to watch for: a summary card showing money against an empty grid. That
means the card and the grid are drawn from different populations, and the card
is almost always the one that has escaped the boundary. Regression coverage:
`tests/Feature/OperatorScopeLeakTest.php`.

**Products follow the operator group, parent only** (Brian, 2026-10-27). A product belongs to one operator
(`products.operator_id`), but HIPL's group sells HIPL's catalogue — HIMD owns no product at all. So a member of
`PARENT_GROUP_CODES` works with its OWN products plus HIPL's, never another member's (CB / XO / LEA / MSW
catalogues stay apart); anyone outside the group with its own; HIPL sees every product.
`App\Support\ProductOwners` (scoped, memoised per request) is the one rule: `OperatorProductFilterScope`, every
Operator filter on a product list (Products index, Warehouse Qty + export, Product Movement — picking HIMD lists
HIPL's products) and the Access Product(s) lists on User / Operator edit read it. The user's own product allow-list
(`ProductAccess`) still narrows on top. Regression coverage: `tests/Feature/ProductOperatorGroupVisibilityTest.php`.

**The same SKU for another operator = a replicated product** (Brian, 2026-12-03). The warehouse ledger, unit cost, prices,
Available tick and pick limit are per PRODUCT with no operator in them, so operators never share one: Product → Edit
"Replicate" (`App\Services\Product\ProductReplicator`, `create products`) copies it for another operator under a code
that is new in the whole table (CMS quantities, CMS invoices and Zijia find a product by code). **That rule covers Create
and Edit too** (Brian, 2026-12-04): `App\Support\ProductCode` is the one check — trimmed, case-blind, every operator,
inactive included — used by store, update (only a CHANGED code: prod still holds 28 old duplicate codes, which stay
saveable as they are), replicate and the forms' live check (`GET /products/code-check`, `ProductCodeCheck.vue`: says
taken + a free code, never whose). Selling prices are copied only while "Copy the selling prices" is ticked (default on). Copied too: the AI
Training form and photos (`copyDraft`, never sent) with the Zijia product code (`barcode`, planned code) and its approval —
so two products may share ONE code: a sale reads it as the one paid for (`productByCode`), a rejection clears it on both,
a person still cannot key a code another product holds — and the finished
welcome sketches with the live one (`copyTo`, rows only, files shared). Never copied: stock, remarks, Available tick, pick
limit, CMS link, look-alike link; blind and CityBox-owned products are refused. A new product's "Qty in Warehouse from" defaults by owner, `WarehouseQtySource::defaultFor()`:
HIPL = CMS API, everyone else = self-system ledger (existing products untouched).
Regression coverage: `tests/Feature/ProductReplicateTest.php`.

**What a user may see: three levels, in order — operator, products, machines** (Brian, 2026-10-27; User edit shows
them in that order). Operator = the rules above. Products = Access Product(s) (`App\Support\ProductAccess`).
Machines = `App\Support\VendAccess`, the ONE reader for every machine limit (the transaction / record / UI Setting /
delivery scopes, `HasFilter`, the dashboard and report raw queries, the Sales Transactions page and both CSV jobs,
the Ops Dashboard per-site money endpoint, Warehouse Qty's machine counts and low-stock drill-down) — never read
`$user->vends` to restrict a query again. Its modes: **ALL**; **ONLY** = the bind-a-machine list (`user_vend`, empty =
all), for users on "All products"; **EXCEPT** = for a user on "Only the product(s) listed below", every machine but
the ones switched to **No Show** (`user_hidden_vends`). User edit lists such a user's machines LIVE — active machines
carrying their products now (`App\Services\Access\UserMachineVisibility`, the only writer of that table) plus any No
Show one — each Show (default) / No Show, saved at once (`POST /users/{id}/machine-visibility`, `update users`). Each row also shows Prefix, SKU Start Date (Brian, 2026-10-27: when each of their products went into the machine — the first completed refill visit carrying it after the last visit without it, from `ops_job_item_channels`; never the Site's Begin Dt), Machine L30d Sales (the machine's own `vend_transaction_totals_json`, hidden from an editor who is product-limited) and SKU L30d Sales (`ProductScopedSales::thirtyDaysFor`, the user's products only); every header sorts client-side. A
deny-list on purpose: a product owner keeps the history of a machine that stopped carrying their product. Product-limited
users ignore `user_vend`; the two such users bound on prod (test1, powerpop) were carried over to No Show rows on
2026-10-27 so their view did not change. Regression coverage: `tests/Feature/UserMachineAccessLevelsTest.php`.

`users` can never carry a global scope — auth, notifications and the driver
APIs all read it unfiltered — so any user-picker has to apply the boundary
itself, and several still don't. The "Assign Job(s)" driver dropdown
(`VendController::indexCustomer`) is the one that has been fixed: own operator
only, `OperatorVendFilterScope::viewerOperatorId()`, so operator 1 keeps seeing
everyone. Regression coverage:
`tests/Feature/OpsJobDriverOperatorScopeTest.php`.

Where a model is reachable by id from write endpoints (`findOrFail`), prefer a
**global scope** over a `where` in `index()` — the listing is rarely the only
door. `OperatorDeliveryProductMappingScope` is the worked example: it also
covers edit/update/delete/bindVend and two `::all()` option lists.
Regression coverage: `tests/Feature/DeliveryProductMappingOperatorScopeTest.php`.

`ProductMovement` deliberately has NO global scope — ops-job pick / unpick read
movements across operators. The Incoming Stock pages (history, batch detail, both
exports, tracking) apply `ProductMovement::visibleToViewer()` /
`capOperatorsToViewer()` by hand instead (2026-10-17), and keying stock needs
`update products`. Regression coverage: `tests/Feature/IncomingStockAccessTest.php`.

## Pricing source: the Site owns the tier, the machine only follows it

`customers.selling_price_type` (RP1–RP5, Customer/Site edit) is the **only**
place a reference-price tier is chosen. A machine carries just a switch,
`vends.is_using_server_price` ("Is Using Server Price?"):

- **No** → the terminal sells at the VMC board price.
- **Yes, follow Site's pricing** → mark1 selling prices in the Site's tier.

There is no per-machine RP override (`vends.server_price_type` was dropped
2026-08-21 — Brian). Derive, never store: `Vend::usesServerPrice()` /
`Vend::serverPriceType()`, and the raw-query equivalent in
`VendChannel::getServerAmountAttribute()`.

On the wire, `/api/vends/{code}/parameters` emits `selectedPricingSource`
**per vend** from that flag — the `selectedPricingSource` stored in the shared
`apk_settings` row is ignored (kept in `ApkSettingParameters::SCHEMA` only so
old rows normalize and Gson keeps a schema-complete payload). `/thumbnails` and
`/menu` carry `server_price` only while the flag is on.

Every write path goes through `VendPricingSourceService` (or nudges via it):
Machine Settings save, the per-machine "Is Server Price?" switch on the Site edit
page (`CustomerController::updateVendPricingSource`, `update customers`, saves at
once), and a Site RP change — each tells the terminal to re-read settings **and**
re-fetch its menu. Both switches write the one column, so the two pages always
agree, and the save is in `user_logs`, so Setting/Edit's "last changed" names a
change made from the Site page too. **The UI Setting page only SHOWS it** (Brian,
2026-10-15): its per-machine dropdown and the unprotected
`/apk-settings/vends/{id}/pricing-source` route are gone. Wording everywhere is
"Server Price" / "Machine Price" (Server Price = the Site's RP, so the RP is not
repeated). The Machine Settings index and the Site index filter on it (request
`is_server_price` = server / machine, in `Vend::scopeFilterIndex` and
`Customer::scopeFilterIndex`). Regression coverage: `tests/Feature/VendServerPriceSourceTest.php`.

**The machine page shows whether the machine has taken the price** (Brian, 2026-11-11, machine 10033 in Indonesia: the
channel view said "Ref Price(3)" over RP2 figures, so staff could not tell what the machine charged and flipped the Site's
RP back and forth). `App\Services\Product\MachinePriceDelivery` is the one rule, copied from the payment menu's tracking:
- **Proof = the machine's own `/thumbnails` fetch.** It records `vends.price_menu_fetched_at` and
  `price_menu_prices_json` ({channel code: `server_price` served}) — only for a request whose User-Agent is the app's
  OkHttp (`isMachineClient`), because the URL is public and a person opening it must not mark prices as delivered. Plain
  updates: neither `updated_at` nor the audit log moves, and a failure never costs the machine its menu.
- **Push.** Every re-read mark1 asks for on a price change stamps `price_menu_pushed_at`: `VendPricingSourceService::nudge`
  (Site RP change, switch flip, rebind) and `PushMappingMenuSync` with `serverPriceOnly` (a selling price added or
  deleted). A price-only push sends a big board on 315+ the light `HAPPYHOUR` re-read (JSON only; the APK applies
  `server_price` from it) instead of TYPESYNCAPICHANNELSLOTLIST, which re-downloads every photo; older apps keep the full one.
- **The page's snapshot follows at once.** The channel view and the dashboard's price mismatch mark read
  `vends.vend_channels_json`, refreshed until now only on the machine's next CHANNEL frame. Both pushes queue
  `SaveVendChannelsJson` for every machine they touch (a price change: every vending machine on the mapping, board price
  included, since Ref Price shows there too; a Site RP change: every machine of the Site).
- **Page.** `GET /vends/{id}/price-delivery` (`report()`, operator scope via `Vend::find`) gives each channel the LIVE Ref
  Price (Site tier, replacing the snapshot's on screen), the price the machine should hold (the `/thumbnails` rule), the
  price it loaded, and who set the price and when. ChannelOverview shows a badge under Ref Price — green On machine /
  amber Waiting / grey Not checked yet — with the details on hover, a summary above the table, and polls every 5 s for
  2 min while anything is waiting. "Send to machine again" (`POST …/price-delivery/push`, `update machine-settings`) runs
  `nudge()`. A machine on Machine Price gets no badge: its board prices are what it charges. Tracking began 2026-11-11, so
  a machine reads Not checked yet until its next menu load.
- **Machine Price on a server-price machine** (Brian, 2026-11-11): the column shows what the machine SELLS at (its server
  price) with the VMC board's own price as a small "(VMC price …)" note only when it differs, never in red; the dashboard
  row's channel code is not red for it either. A board-price machine keeps the red board-vs-Ref mismatch.
- **Server Price with no Site is flagged, never "Up to date"** (Brian, 2026-11-24: IDN 10030 had its mapping but no
  Site, so `/thumbnails` sent `server_price` null and the board sold at its VMC prices — Rp99.900, Rp39.900 and Rp1
  instead of RP2's Rp32.000 — while the check read null = null as current). `MachinePriceDelivery::noSiteServerPrice()`
  is the rule (chillers excluded); `report()` gives state `no_site`. Setting/Edit shows a red banner and a red note under
  "Is Server Price?", the channel view a red "No Site bound" badge (no "Send to machine again": resending cannot help),
  and the Operation Dashboard's Needs attention a critical group "Server Price, but no Site bound" — active machines
  heard on MQTT or sold within 7 days (`CriticalAttention::GROUP_NO_SITE`). The page lists Sites, so these machines
  are read with "Include unbound?" on, only for a viewer with `admin-access vend-customers` (the toggle's gate); the
  page's other filters and the viewer ceiling still apply, and they join no other group. The machine's own screen
  does not say anything yet: that needs an APK change.
Regression coverage: `tests/Feature/MachinePriceDeliveryTest.php`, `tests/Feature/OpsDashboardCriticalAttentionTest.php`.

**A basket line is stored at what the screen charged** (Brian, 2026-11-24, IDN 10027: a 60,000 basket stored Watermelon
Berry at the 32,000 board price while the machine sells it at RP2's 28,000). The vending TRADE and the QR log carry one
total for a basket and no line prices, so mark1 prices each line. `App\Support\Sales\ChannelChargedPrice::serverPrices`
is the one rule, read by `VendTransactionService::determineUnitPriceAmount` and the gateway pre-create: on a server-price
machine, the `server_price` the machine last loaded (`price_menu_prices_json`), else what `/thumbnails` would serve now; a
null / 0 there means the machine charges its board price, which stays the fallback. A line that carries its own price
(freezer, a single sale's header) is never second-guessed. Baskets stored before: `sales:backfill-server-price-basket-lines
[--days=31] [--vend=] [--apply]` — re-prices a basket only when the new line prices add up exactly to what was paid (Happy
Hour baskets are left to `happy-hour:reprice-vending-baskets`). Regression coverage: `tests/Feature/BasketLineServerPriceTest.php`.

**A basket's GST rate is the SELLING operator's** (2026-12-04). Prices are GST-inclusive, and `revenue` / `gross_profit` on the
sale are without GST. A single sale takes its product's operator's rate; a basket header (no single product) and a sale whose
product is unknown take the rate of the operator stored on the sale (`VendTransactionService::usesSellingOperatorGst`,
`PreCreatedSaleFactory::operatorGstRate`; a TRADE filling a pre-created row uses that row's own operator). Until then the
TRADE ingest stored 0 on every basket, erasing the QR pre-create's rate too. Rows stored before were not backfilled; figures:
`BASKET_GST_2026-12-04.md`. Regression coverage: `tests/Feature/BasketGstRateTest.php`.

**A Smart Freezer has no choice: always Yes** (Brian, 2026-09-14). The freezer
APK has no board price and drops every menu row without `server_price`, so No
means an empty kiosk (50001 was created that way). `Vend::requiresServerPrice()`
plus a `saving` hook on `Vend` force the flag on every write — creation,
Machine Settings, API — and the Site page switch refuses No with an error.
The selector is locked in Setting/Edit and APK Settings → Edit. The menu nudge
(`VendJobService::syncChannelSlotListToVend`) reaches freezers too — only
chillers are skipped; the freezer APK re-fetches `/menu` only on boot or on that
frame, so skipping it left the kiosk stale until a reboot.

**CityBox chillers are outside all of this.** A CityBox-owned product — one
their catalog sync created, so `products.code` IS the `citybox_product_id`
(`Product::isCityboxOwned()`) — is priced by their portal: channel amounts come
from their API through `ChillerPlanogram` / `ChannelFrameAdapter`, never from
`selling_prices`. Their **price groups** (OPS Pro 价格组, `price_group_list`) are
mirrored hourly into `citybox_price_groups` by `CityboxPriceGroupSync`, and a group
NAMED RP1–RP5 is written onto that RP's `selling_prices` row of every owned product
(delete + add, `previous_amount`, a `user_logs` pair "CityBox price group", source
`citybox-sync`) — Brian, 2026-10-13. So for an owned product Product → Edit shows
those groups READ-ONLY, `ProductController@update` refuses a price and
`deleteSellingPrice` refuses a delete (the next sync would put it back), the same
way OpsJob → Edit Item already suppresses the RP label for a chiller. Which group a
chiller is on is not in their API yet, so the charged price stays their live one.
Regression coverage: `tests/Feature/CityboxPriceGroupSyncTest.php`. **Unit Cost is NOT affected** —
that one is ours and still drives COGS/GP, and every CB product is missing it
today. A product a human mapped by hand to a CityBox SKU keeps its own code, is
not "owned", and keeps its selling prices — it may also sell in vending
machines. Regression coverage: `tests/Feature/ProductEditCityboxPricingTest.php`.

## Auto-refund integrity: `is_refunded` means the money has already gone back

`vend_transactions.is_refunded` is the ONE boolean every refund surface reads —
Sales Transactions "Auto-refunded?", Refund Request "Auto Refunded?", the
validation 3rd icon and the server Approve-guard (`RefundTicket::isAlreadyRefunded`).
Because of that it is written **only after** the customer's money has actually
been returned, and always together with `auto_refund_source`
(`App\Support\AutoRefundSource`):

- **Omise** — every Omise refund is recorded through
  `App\Services\Refund\OmiseRefundRecorder`, whoever made it: `RefundOmiseJob`
  on API success (sources `omise_no_dispense` / `omise_stale_approve` /
  `omise_trade_fail` / `omise_manual`), the `refund.create` webhook for refunds
  made on the Omise dashboard or by a dispute (`omise_external` — map them by
  `data.charge`, NOT `data.metadata.order_id`, which only our own refunds carry),
  and `refund:sync-omise` to reconcile from Omise's records. Never pre-mark
  before the money has moved. The dispense ACK
  (`payment_gateway_logs.is_dispensed`, set on the APK's `CONFIRM`) is sent
  **before the motor runs** — it is "order received", not "product dropped",
  and must never out-rank the TRADE (`VendTransactionService::resolvePreCreatedSettlement`).
  A single-item TRADE with `success_qty = 0` and a machine fault per
  `DispenseVerdict` (code ∉ {0, 6, 99}) is refunded;
  multi-item purchases are never auto-refunded.
- **Card terminals (NETS) — the settlement report is the ONLY source of
  truth for `is_refunded` (Brian, 2026-09-08).** mark1 gets no processor
  callback from a NETS reader; the TRADE frame carries no acquirer reference.
  The NETS MerchantConnect daily CSV carries an explicit reversal line per
  reversal ("Reversal Code = Y", negative amount, same terminal, same
  timestamp as the purchase — the "Void Txn Indicator" column is never set);
  `CardSettlementMatcher` pairs it with the purchase line it undoes and
  `CardSettlementRefundReconciler` (run by `CardSettlementSyncService` on
  Sync, or by `card-settlement:reconcile-refunds` over already-synced days)
  applies the report to every card sale of the day: reversal line → tick on,
  source `settlement_report_reversal`; captured-not-reversed → tick OFF
  (customer still charged); no line on a bound, fully covered terminal →
  **"NA in NETS"** (source `settlement_report_not_captured`, Brian
  2026-09-09) when the sale is a FAILED single item — the approval was voided
  before batch upload, the only way a Visa/MasterCard failure is ever made
  good — otherwise tick OFF (dispensed / multiple / no TRADE; those sit on the
  verify list). **The terminal's `card_terminal_units.is_will_auto_refund` does
  NOT gate this** (Brian, 2026-09-09, revising the same day's first rule): the
  flag describes the terminal model, while "no line in either file that could
  carry this sale" is direct evidence no money was taken, so a No / Unknown
  terminal ticks too and the flag stays informational (the "Auto refund"
  badge). Nets-Auresys terminals
  (`config('card_settlement.report_coverage_gap_companies')`) → `uncovered`,
  never ticked from a missing line; unbound machine → untouched. **A terminal of
  another rail is not a NETS binding** (audit CARD-01, 2026-10-17): the reconciler
  only counts units whose `settlementProvider()` is `nets`, so a freezer on a
  Payrallel (T05) reads `unbound` ("No NETS terminal"), never "NA in NETS" — before
  the fix 13 freezer 50001 sales (2026-10-05, 10-09) were left `not_captured`;
  `card-settlement:reconcile-refunds --from=2026-10-05 --to=2026-10-09 [--apply]`
  rewrites them. The verdict
  is persisted in `vend_transactions.card_settlement_state` (reversed at
  once; the rest once the day is final). The "NA in NETS" badge on Sales
  Transactions and both Refund Request screens states the REPORT FACT behind
  the tick: it shows for any failed single vend whose state is `not_captured`
  (`VendTransactionResource.na_in_nets` and `RefundController`, both from
  `CardSettlementRefundReconciler::isVoidableShape()`), and the auto-refund
  tick beside it always follows it (Brian, 2026-09-09). Both Refund Request
  screens also carry its opposite, **"Matched in NETS"**
  (`RefundController.matched_in_nets`, state `captured`): the report HAS a line
  and no reversal, so the customer was charged and a valid claim still has to
  be paid — without it "Auto refunded? No" looked identical on a captured sale
  and on one nothing had ruled on yet. Not shown on Sales Transactions, where
  the Settle Sync column already says it and nearly every card row would carry
  the badge. **Every other state is badged too**, from one shared map
  (`resources/js/constants/netsReportBadge.js`, fed by
  `RefundController.nets_report_state`): `uncovered` → "NETS covers this
  terminal partly", `unbound` → "No NETS terminal", a card sale whose day is
  not final → "NETS report pending", `not_captured` on a shape that cannot be
  voided (dispensed / multiple) → "No line in NETS". `reversed` returns none —
  the source badge beside it already reads "NETS reversal". A silent row was
  the actual complaint (Brian, 2026-09-09, on an Auresys claim: "single
  purchase, error 7, and no badge?").
  A tick is only CLEARED once the day
  is final (files D and D+1 both synced — a late capture or reversal can sit
  in the next day's file); a reversal sets it as soon as its report is synced.
  Every clear also releases the ticket the tick had crossed
  (`RefundTicketService::clearAutoRefundByCharge`). **No TRADE footprint or
  machine signal may set `is_refunded` any more** — the 2026-08-23 inference
  (`card_terminal_reversal`, right 46 times in 322 against the report) was
  removed 2026-09-08 along with `config('refund.card_reversal_terminals')`
  and `refund:backfill-card-reversals`; the source value survives only to
  label legacy rows until the reconciler relabels or clears them. Consequence:
  a NETS reversal is known to mark1 only once that day's report is uploaded
  and synced, never at TRADE time, and the refund ticket page shows the
  report's verdict ("NETS report": Reversed / Captured, not reversed / Not
  captured / No report yet / No NETS terminal) so ops decide on evidence.
  See `CARD_SETTLEMENT_2026-09-01.md`.
- **Payrallel (T05) — refunded by staff through their API (2026-11-03; first real ones 2026-11-04, part of a charge
  answers status `partially_refunded`, success)**, per SKU or whole, from the
  T05 panel (`T05RefundPanel.vue`) on AI Recognition and on a Refund Request; permission `verify refunds`.
  `CardRefundService` + `card_refunds`, `POST transactions/actions/refund` (`transactionId` + `amountInCents`,
  given to us by Payrallel, not in their public guide). **Name `card_payment_intents.capture_txn_id`, never
  `provider_txn_id` or `customOrderId`:** a capture is its own transaction ("C2611…", type `sale`,
  `customOrderId` null, `parentTransactionId` = the hold), so those two point at the hold. No charge id on
  record = the panel refuses and it is done in their portal. Their staff say never on the day of the charge
  (`payrallel.refund_same_day` off blocks it). Written ahead: a timeout or a dead run leaves the refund
  `uncertain`, and nothing more goes out on that charge until a person checks the portal and says (the
  panel's buttons). Only a confirmed refund moves `refunded_cents`, the sale and the claim: part of a charge
  lowers `amount` / revenue / GP and flags the units' item rows `is_refunded`; nothing left sets
  `is_refunded` + `payrallel_refund` + settlement REFUNDED, keeping `amount`. **Stock never moves** (the goods
  left the cabinet). Revenue = `captured_cents − refunded_cents`. A claim already being paid another way blocks the
  refund, and any T05 refund blocks approving a claim for payout.
- Every write of `is_refunded` must also call
  `RefundTicketService::markAutoRefundedByCharge` so an open ticket's frozen
  verdict crosses and approved/scheduled ones are pulled out of payout.
- **Retained-credit settlements (2026-08-29, bench-proven on 2031):** a card
  TRADE with `CSHL_ARMED_MS` < 5000 was approved from credit the VMC/reader
  banked after an earlier failed paid vend — no card presented, no terminal
  settlement will ever match it. `RetainedCreditSettlementRecorder` (called
  from `VendTransactionService::create`) marks the row
  (`is_retained_credit_settlement`), links the failed sale it consumed
  (`retained_credit_settles_txn_id`, most recent prior failed paid trade on
  the machine, 7-day lookback — the credit is NOT slot- or amount-bound). It
  writes nothing on the source sale's tick (the NETS report owns it; a
  retained credit shows there as a capture with no reversal). The
  `retained_credit_revend` source — is_refunded meaning "made whole by
  goods" — has no writer since 2026-09-08 and the reconciler leaves any such
  row alone. Revenue/gp aggregates do
  NOT yet exclude these rows — the flag is the hook for that follow-up. The
  fault itself is VMC firmware (survives error-clear, VMC restart, re-power;
  only a dispense consumes the credit): see
  `apk/mark1-apk/VMC_VENDOR_TICKET_2026-08-29.md` and
  `CARD_RETAINED_CREDIT_2026-08-22.md` before "fixing" any of this.

Every refund surface also shows WHY, from one map: the card-terminal sources
badge what the settlement report showed ("NETS reversal", "NA in NETS"), while
the gateway sources badge WHO fired it — `AutoRefundSource::trigger()` returns
`server` (mark1 decided and called Omise: trade fail, no dispense ACK, stale
approve) or `user` (a person: `refund:omise` by hand, or a refund made at the
gateway / a dispute). It returns null for the card sources on purpose: calling
a terminal's own reversal "server" would credit us with money we did not
return. Adding a gateway source without a trigger fails
`tests/Unit/AutoRefundTriggerTest.php`.

**The public refund form follows the machine's country** (Brian, 2026-11-03; `App\Services\Refund\RefundRegion`,
the one rule): the machine's operator's country, else the server's when every operator shares one, else today's
default ("$", two decimals, PayNow + PayPal). An IDR machine shows Rp with no decimals, opens in Bahasa Indonesia for
a visitor who is not signed in, and pays back by **E-wallet or bank** (`local_transfer`: provider + account + holder,
stored as one `payout_destination` line) or PayPal — never PayNow, which the server refuses there as it refuses
`local_transfer` elsewhere. `local_transfer` is paid by hand like PayPal: no settlement, Mark as Done on Refund
Requests. **Rupiah has two units:** `vend_transactions` / `refund_tickets` ×100 (Rp 20,000 = 2000000), Midtrans'
`payment_gateway_logs.amount` whole (20000.00) — cross only through `gatewayCents()` / `gatewayAmount()`. Regression
coverage: `tests/Feature/RefundFormIndonesiaTest.php`, `tests/Feature/RefundStaffIndonesiaTest.php`.

Manual payouts (PayNow, PayPal, e-wallet or bank) never set `is_refunded` — they live on
`refund_tickets`. History + reasoning: `REFUND_INTEGRITY_AUDIT_2026-08-23.md`.
Regression coverage: `tests/Unit/PreCreatedSettlementResolverTest.php`,
`tests/Feature/CardSettlementRefundReconcilerTest.php`,
`tests/Feature/CardSettlementSyncTest.php`.

## Channel error codes: one rule, `App\Support\DispenseVerdict`

What a `vend_channel_errors.code` means for money, for the dispense verdict
and for machine health is defined ONCE, in `App\Support\DispenseVerdict`
(2026-09-08, Brian). Three questions, three answers:

| question | yes for | used by |
|---|---|---|
| `isSaleCode` (the query scope `VendTransaction::countsAsSale()` is the settlement gate, not this) | NULL, 0, 6, **99** | every `$`/revenue/GP/sold-qty aggregate, rollup, export and dashboard filter |
| `isDispensed` | NULL, 0, 6 | display only (`SaleStatus`) — 99 is "not found", never "dispensed" |
| `isMachineFault` | present code ∉ {0, 6, 99} | error counts, error rates (`SyncVendChannels` via `sqlFaultId`), Machine Health, refund "genuine non-dispense" |
| `hasVerdict` | anything but a server-reserved code | `SaleStatus::itemDispense` — a 99 item is blank, not Failed |

Code **99 = "Machine transaction not found (NA)"**: a payment rail (Omise
today, the NETS report later) received the money and the TRADE never came.
Payment truth is the rail, dispense truth is the TRADE — so 99 stays in sales
and product data, shows a blank Dispense column, and is never a fault. It is
**server-reserved**: only the marking jobs write it and the TRADE ingest
refuses it from a frame (`VendChannelError::forFrameCode()`, which every
frame-code lookup goes through). Plan and evidence: `NA_ERROR_CODE_PLAN_2026-09-08.md`.

Never spell the predicate inline again. Raw SQL takes the fragment builders
(`sqlSale`, `sqlSaleById`, `sqlFault`, `sqlFaultById`, `sqlFaultStrict` — keep
the FK-vs-code shape the call site already had), query builders take
`DispenseVerdict::SALE_CODES`, PHP takes the three predicates.
`tests/Unit/NoInlineDispensePredicateTest.php` greps `app/` and fails on any
new `code = 0 OR …` / `IN (0, 6)` / `[0, 6]` outside that class.

## Missing TRADEs: mark nightly, trust frame time for 30 days, rebuild dirty days

Three rules from `NA_ERROR_CODE_PLAN_2026-09-08.md` Part 1, all live:

- **`sales:mark-missing-trade --apply` runs at 00:01** and stamps code 99 on
  every gateway row whose day is over and whose TRADE never came — header and
  item rows, `meta_json.missing_trade.marked_at`, nothing else. Watermark:
  `settings.missing_trade_marked_until`; it advances only when the applied
  window starts at or before it, and `--to` is clamped to today. No grace
  period: the day boundary is the rule. Each chunk re-reads its rows FOR
  UPDATE and re-checks `is_found_in_transaction = 0`, so a TRADE landing
  mid-run is never stamped. It moves no figure (99 is a sale code), so it queues no rebuild;
  `store:previous-day-vend-records` runs after it (00:06) on purpose.
- **A live TRADE keeps its frame `TIME` when that is within 30 days back / 5
  min ahead** (`App\Support\TradeTimestampResolver`, `config('sales')`);
  otherwise it books at arrival with `meta_json.frame_time.rejected`. The
  frame is read in the operator's timezone (the board's clock) and booked in
  the app zone. The
  APK replays a month of queued frames unchanged after a reconnect, but ~3.7%
  of frames carry a clock that is years off — never trust TIME blindly.
- **A TRADE (or orphan row) landing on a past day records that date** in the
  Redis set `sales:rollups:dirty-days` (`App\Services\Sales\DirtyDayRegistry`,
  container singleton, O(1), after the ingest commit, never throws) and
  `reconcile:sales-rollups --dirty` rebuilds exactly those days at 02:00,
  unconditionally, as one job chain per day whose tail clears the day — a
  failed rebuild keeps its date for the next night. Syncing a NETS settlement
  report rebuilds ITS OWN days at once (`CardSettlementSyncService` →
  `App\Services\Sales\RollupRebuilder`, the one recipe both reconcile modes
  use), so a report that creates orphan sales does not leave the dashboards
  a day behind; the dirty entry stays for the nightly cascade. Locked Site Summary
  months are rebuilt in vend_records / gp_metrics but their summary rows stay
  frozen — the command lists them for finance. The amount-drift passes at
  02:15 / weekly / monthly remain the safety net. A late TRADE that clears a
  99 mark stamps `meta_json.missing_trade.cleared_at`
  (`App\Services\Sales\LateTradeTracker`).

## Payment vs dispense: `is_payment_received` is not a payment flag

The machine's TRADE carries only the dispense verdict (`SErr` per channel;
`ISOK` is hard-coded 1 on APK-built frames). There is no "payment collected"
field, and `vend_transactions.is_payment_received` is derived from the error
code in `VendTransactionService::processMapping` (dispensed codes → true, forced true for
QR gateways) — on cash and card sales it is the dispense result under a
payment name. Never read it as "was the money taken".

Both labels are deduced in one place, `App\Support\SaleStatus`, from
`App\Support\SaleFacts::fromRow($row)` (Brian's rule, 2026-09-02):

- **Payment** — only what a payment rail has CONFIRMED. Gateway sales
  (payment method with a `payment_gateway_id`: Omise / Midtrans / Fiuu) are
  Paid because the gateway API created the row, Refunded when the API/webhook
  or `refund:sync-omise` returned the money. NETS card sales are Settled once
  the uploaded acquirer report matched them (`card_settlement_synced_at`) and
  Refunded when that report carried the reversal line. Not reconciled by any
  rail — cash, a card sale before its report is synced — stays **blank**.
  Retained-credit rows read "Retained credit" (the sale that consumed banked
  credit, `is_retained_credit_settlement`) and "Re-vended" (the failed sale it
  made whole, `auto_refund_source = retained_credit_revend`) — goods, not
  money; see the card-terminal bullet above.
- **Dispense** — the machine's verdict: a `DispenseVerdict` dispensed code or no code = Dispensed, else
  Failed. A single sale carries it on its row; a **multiple purchase carries
  it on each item row and the parent row is blank**. A row with no matched
  TRADE — waiting, never reported, or marked code 99 — is **blank**, never
  Dispensed and never Failed; the Error Code column says why (the grid shows
  the row's description "Machine transaction not found (NA)", the CSV exports
  print "NA" via `DispenseVerdict::displayCode`). `SaleStatus::dispenseReason()`
  tells the two blanks (no TRADE vs. verdict on the items) apart.

**A line that failed to dispense keeps its price** (Brian, 2026-10-21: "we already receive the payment, so
payment will not reduced because of error, since we can not do partial auto refund"). A multiple purchase is
paid as a whole — none of 1,099 baskets with a failed line in the 90 days to 2026-10-21 left it out of the
header amount — and is never partly auto-refunded; a claim is paid on request from the line's price
(`RefundItemPrice`). So `VendTransactionService::determineUnitPriceAmount` prices a failed line exactly like
a dispensed one (the TRADE's line price, else the channel's), where it used to store 0. Nothing that counts
SOLD moves: every revenue / GP / sold-qty reader leaves a failed line out by its error code
(`DispenseVerdict::sqlSale`), and `GpMetricsAggregator` already spread the header over zero-priced lines.
Lines stored at 0 before the fix: `sales:backfill-failed-item-prices [--days=31] [--apply]` — run once on
2026-10-21 for the last 31 days, where today's channel price is still what was charged; older lines stay 0.
Regression coverage: `tests/Feature/FailedItemKeepsPriceTest.php`.

The Sales Transactions grid, both CSV export jobs (+ the appended unreported
gateway rows) and the refund screen's related transactions all call it — add
a new consumer there, do not re-derive; a consumer's query must select the
`payment_methods.payment_gateway_id AS payment_method_gateway_id` alias (or
load `paymentMethod`) or every row reads as unconfirmed. **Selecting the column
is only half the contract when the CELL decides in Vue**: `VendTransactionResource`
must emit it too. "Settle Sync" was decided client-side from five fields the
resource never listed, so from 2026-09-01 to 2026-09-09 it drew a grey cross on
every row — `undefined === null` is false, so even a card sale whose report was
synced took the gateway branch. Decide in `SaleStatus` server-side where you
can; when a cell must decide in Vue, pin the payload (types included, the cell
compares with `===`) in `tests/Feature/TransactionIndexStatusColumnsTest.php`.
The grid's "Dispense
Status" filter still travels as request key `is_payment_received` (bookmarked
URLs) and lists no blank-Dispense (no-TRADE) row on either side; its
"pending" / "no_report" option ids are that request contract.
Regression coverage: `tests/Unit/SaleStatusTest.php`,
`tests/Feature/TransactionIndexDispenseFilterTest.php`,
`tests/Feature/TransactionIndexStatusColumnsTest.php`.

## Midtrans (IDN QRIS): QR life, signatures, missed confirmations

Plan and evidence: `IDN_MIDTRANS_MISSING_SALES_PLAN_2026-11-04.md`. Midtrans is IDN's only gateway; sys and lsh have none.

- **A QR lives at most 180 s** (`Midtrans::MAX_QR_SECONDS`), under `PaymentController`'s 210 s cutoff. Old boards send
  `expiry_seconds = 120000` (120 s in milliseconds), which was 33 hours to Midtrans.
- **Each notification is signed** (`WebhookVerifier::verifyMidtrans`: SHA512 of order_id + status_code + gross_amount +
  `key1` of the LOG's operator gateway; checked on every event, because a forged `expire` loses the real payment). It has
  its own switch, `PAYMENT_WEBHOOK_VERIFICATION_MIDTRANS` (`log` default, `enforce`), apart from the Omise one sys enforces.
  9,981 stored IDN notifications with a key on file matched the formula on 2026-11-04, none failed.
- **`payment:reconcile-midtrans`** (`MidtransReconciler`, every 10 min once `MIDTRANS_RECONCILE_ENABLED=true`; no `--apply` =
  asks, writes nothing) asks `GET /v2/{order_id}/status` about status-1 rows whose QR expired over 5 min ago, last 90 days.
  Paid → status 2 with `approved_at` NULL, `expire` / `cancel` / `deny` → 99, refund → 98 through `OmiseRefundRecorder`,
  anything else stays and is logged. **It never dispenses and never creates a sale.** Turn it on only after enforcing.
- **Paid, not served** (`PaymentGatewayLog::scopePaidNotServed`): Midtrans, status 2, `is_dispensed = 0`, over 30 min old,
  with no sale or a PENDING one, minus swept test amounts. Never revenue (Brian, 2026-11-04); a person checks and refunds at
  Midtrans, and the refund notification or a late TRADE takes the row off. `is_dispensed = 0` does not prove the customer
  got nothing, so Dispense stays blank. Shown on Payment Gateway Transactions (`paid_not_served=true`, dated by
  `COALESCE(approved_at, created_at)`, count over the last 45 days = GoPay's refund window) and as a Needs attention group
  that appears only when it has machines. Rows that stay forever past 45 days drop out of the count, not the list.
- **Still open:** `nofound_txn` (`LogNofoundTxnIfStillMissing`) cannot fire under unified transactions, because the
  pre-created row always exists; it is fleet-wide, so it was left alone. No Midtrans refund API yet: widening
  `supportsApiRefund()` also switches on failed-vend demotion, `HandleFailedVendTransaction` and the 10-minute sweep.

Regression coverage: `tests/Feature/MidtransSalesGapTest.php`.

## Product Mapping warns about a mapped product with no selling price

Brian, 2026-12-05 (50002: tiles 41–44 "Unavailable", EZ-101/102/106/110 mapped with no RP2 price). The edit page lists
every mapped product with no price for the RP of the Sites whose machines on the mapping sell at the server price
(freezers always), or with no price at all, as a red banner (RP badge, Set price link) and a "No RP2 price" chip on the
freezer cell / vending row. `App\Services\ProductMapping\MissingSellingPrices` is the rule (derived on each load, chiller
mappings skipped: their portal prices them). A warning, never a block. A price added on Product → Edit now reaches a
freezer at once (`PushMappingMenuSync::nudgeFreezersOn`). Regression coverage: `tests/Feature/ProductMappingMissingPriceTest.php`.

## Product Mapping draws a mock of the machine's menu screen

Brian, 2026-12-11 ("virtual generate the menu screen view … RP2 as reference … auto update after every save"). Between
Attachment(s) and the basket / channel editor, `Components/ProductMapping/MenuScreenPreview.vue` draws the menu a machine
on this mapping would show: vending = the big board's 3 × 3 pages (Display Sequence, then channel; or Product No), freezer =
the landscape shop page (baskets 1-2-3 left, 4-5-6 right, shared divisions up/down or left/right from `utils/freezerSlots.js`).
Prices at **RP2 by default** (`MenuPreviewPrices::DEFAULT_TYPE`), any RP pickable, chips for the RPs the bound machines'
Sites really sell at. It draws only the SAVED mapping (`productMapping` + the `menuPreview` closure prop, both in every
`only: [...]` reload), so it changes after a save, never while typing. Under it, a list of what to fix: no price at the
picked RP (freezer: "Unavailable"; vending: sells at the VMC price), no photo, inactive product, empty divisions. Happy
Hour, NEW and Sold out are not drawn (they depend on the machine and the hour). Chiller mappings get none: CityBox draws
their menu. Mock only: the freezer's real shop page is Setting/Edit's "Menu on the freezer". Words drawn INSIDE the mock
screen are the machine's own English and stay unwrapped.
**The same card on Setting/Edit, for one machine** (Brian, 2026-12-15: "Mock menu card"): every machine but a chiller shows
its SAVED mapping as its menu, above the channel table (freezer: under the planogram, above the real picture), with its
Machine ID and no RP picker. `App\Services\ProductMapping\MachineMenuPreview::forVend` (closure prop `machineMenuPreview`)
prices each channel the way that machine charges: Server Price = the Site's RP (newest row), a vending board with no RP
price falls back to its own channel price (amber ring + note), a freezer shows "Unavailable"; Machine Price or Server Price
with no Site = `vend_channels.amount` for that code. Regression coverage: `tests/Feature/ProductMappingMenuPreviewTest.php`.
**The same drawing on a Smart Freezer Ops job item** (Brian, 2026-12-16: "after picking, during stock-in … show the
current mapping, or to-be mapping if got implement new mapping"): Picked and Stock In items show it under the restock
photos as "Planogram" (`variant="job"`: no RP line, no list of checks, the 1152 px screen fitted to the card's width with
Full size / tap to enlarge). `OpsJobController::stockInPlanogram` (closure prop `stockInPlanogram`) draws an Implement New
Mapping item's UPCOMING mapping (badge "New mapping", the one its lines are staged from), any other item the current one;
an upcoming mapping whose start date has not come draws the current one. `MachineMenuPreview::forVend($vend, $mappingId)`
prices it at the machine. Regression coverage: `SkuStockIdentityTest::test_a_freezer_job_item_carries_its_planogram_current_or_new_mapping`.

## Product dropdowns: active products only, filters at 11 px

Brian, 2026-12-08 for filters, widened 2026-12-17 to **every product dropdown in the app** ("only those currently active
products", video of Happy Hour's Exclude list showing "000 TESTING SKU"). A dropdown, filter or form alike, offers active
products only. Where something is already picked (a saved filter, a campaign's Exclude / Prioritize, a voucher campaign's
Exclude) use `Product::scopeForFilterOptions($selected)`, which keeps the picked ones, and label with
`Product::optionLabel()` ("CODE Name (Inactive)"), so the chip still shows and a save does not silently drop it.
Swept 2026-12-17; active-only already, or made so: Dashboard (Lite), Stock Count (Dashboard), Movements Log, Happy Hour,
Next-visit Voucher, Vouchers, Product Mapping (+ freezer), Delivery Platform, Access Product(s) on User / Operator, Machine
channel picker (Vend Index / Operation Dashboard), Vend Criteria, Batch Incoming, Blind flavours, Stock Check's product pick
(its machine-wide random draw still counts every channel), CityBox product link search, AI SKU Links suggestions.
**Deliberate exceptions**: Look-alike Groups search (inactive SKUs are grouped before they go live, active listed first),
the public refund form (lists what the customer's machine carries), and tables / reports, which are not dropdowns.
Filters also wear `class="product-filter-select"` (11 px options and chips, `resources/css/app.css`).
Regression coverage: `tests/Feature/DashboardPerformanceProductFilterTest.php`, `HappyHourVendingTest`,
`PrepaidVoucherTest`, `StockCheckTest`, `CityboxProductScreenTest` (each `…active_products_only…`).

## Create in CMS: the CMS inventory item for a CMS-sourced product

Brian / Daniel, 2026-12-18 (new SKUs were keyed twice, in ConnectVend and in CMS). Product → Edit shows **Create in CMS**
under "Qty in Warehouse from" when that is CMS API (pulled); once linked it reads **Check in CMS** + "In CMS as item #id".
`App\Services\Cms\CmsItemCreator` is the one rule:
- **Who**: HappyIce staff only (operator code HIPL) with `update products`, and only while `CMS_ITEM_CREATE_KEY`
  (`app.cms_item_create_key`) and `CMS_URL` are set; otherwise the button is hidden and both routes 403. LSH and IDN have
  no key, so nothing shows there.
- **CMS side** (cms repo, `SysItemController`): `GET /api/sys/items/options` (categories without the retired ones, units,
  the item for `?code=`) and `POST /api/sys/items/create`, both checked against cms `SYS_ITEM_CREATE_KEY` (header
  `X-Sys-Api-Key`, same value) and CLOSED while it is unset. It creates the item with `is_inventory` 1, active, qty 0,
  under a MySQL lock; an existing code (inactive included, case-blind) is answered as it is, never changed; a name another
  item holds is refused (CMS names are unique).
- **The dialog keys what mark1 does not hold**: Unit (default CTN) and Total pieces per carton (CMS `base_unit`; mark1's
  warehouse qty = CMS cartons × this), and the CMS item category. Name, description, Halal and Healthier Choice are copied.
  CMS `item_uoms` are not created (CMS's own form does not create them either).
- **On success** `products.cms_refer_id` = the CMS item id, written with a plain query update + `UserLogger::recordChanges`
  (a product save would nudge the fleet's menus).
- **A SKU CMS already holds is never offered Create** (Brian, 2026-12-19: MC-02 was in CMS with no `cms_refer_id`, and
  the page said "Create in CMS"). Only ~140 old products carry the link, so an unlinked product's button first asks CMS
  for its code ("Checking CMS..."); an item of that code is linked there and then (`CmsItemCreator::linkExisting`, same
  plain update + audit) and the button reads "Check in CMS", green (blue = not in CMS yet, Brian 2026-12-19). CMS unreachable = the button shows and the dialog asks again.
Regression coverage: `tests/Feature/ProductCmsItemTest.php`.

## Freezer Product Mapping warns about a SKU the AI cannot recognise yet

Brian, 2026-12-07: a SKU mapped onto a freezer that the service provider has not trained (no application, photos never
sent, still in review, declined, or a barcode their library lacks) gets a badge, so ops know before customers buy it.
`App\Services\ProductMapping\FreezerAiTrainingStatus` is the rule: trained = a barcode not in
`ZijiaBarcodeSync::barcodesNotInLibrary()` (the same test as `ZijiaSkuLinks::coverage()`), otherwise the state of the
product's NEWEST AI Training application (`none`, `draft`, `waiting`, `no_answer`, `declined`, `error`, `not_on_list`;
a planned code from their portal = `waiting`). The edit page's `aiTraining` prop (smart freezer mappings only) drives an
amber banner, a chip on each basket cell, a "· Not trained" tag in the product picker and a confirm at Bind; labels in
`utils/freezerAiTraining.js`, each linking to Product → Edit `#ai-training`. A warning, never a block (a new SKU may be
mapped before it is trained). Regression coverage: `tests/Feature/ProductMappingAiTrainingStatusTest.php`.

## Every sales figure adds up to the sales transactions table

Brian, 2026-12-24: "make sure everywhere is tally, source of truth always from sales transactions table". A sale counts when it is
settled, its amount is above 0 and its code is a sale code or it is a basket (`VendTransaction::scopeIsSuccessful`, which no longer
reads `GET_TYPE`: it counted failed single sales as sold). Every total uses that rule.
- **Cost = what dropped.** A basket's cost is its sold items' cost (`DispenseVerdict::sqlSoldItemCost`), never a failed line's. The
  basket's own row carries it too (`App\Support\Sales\BasketHeaderCost::sync`, call it after writing item rows); reports still
  read the items, never both.
- **Product figures are without GST**, at the sale's own rate (`BasketLineShare`).
- **The nightly check compares everything**: `reconcile:sales-rollups` also compares `vend_product_records` sales and the revenue of
  `vend_records`, `gp_metrics` and `vend_product_records` with the transactions. Days from `sales.full_tally_from` are rebuilt;
  earlier ones are only listed, because their stored history is corrected on Brian's word.
- **Past baskets**: `sales:backfill-basket-figures --from=YYYY-MM [--to=] [--operator=] [--keep-gst] [--apply]` (dry run by default, old
  figures saved to a CSV). Rebuild the daily rollups after it, never `customer-summary:compute` for a paid month: SG Site months
  before May 2026 are paid but NOT locked.
- **Missing cost is said on the four profit pages** (`MissingCostNotice.vue`, `reports.gp.missing-cost`, `read reports-gp`): sales
  with no product or no unit cost count as full profit until the cost is filled in.
Regression coverage: `tests/Feature/SalesFiguresTallyTest.php`, `tests/Feature/ProductRollupMatchesHeaderTest.php`.

## Selling prices: never edited in place, so each row records who set it

Product → Edit changes an RP by deleting its `selling_prices` row and adding a new one. So a row's
`created_at` IS when that price was set, `created_by` who set it and `previous_amount` (cents) the
same RP's price before it (2026-10-12). `ProductController::update` writes both on every add, through
`App\Services\Product\SellingPriceHistory::previousAmount()`; rows from before the audit log
(2026-07-18) stay NULL — `SellingPriceAuthorBackfillSeeder` filled the 147 that the log covers. The
page's "Show price history" is read from `user_logs` by the same class (a delete + re-add of an RP =
one change). A new writer of `selling_prices` must set both columns the same way. Regression coverage:
`tests/Feature/SellingPriceHistoryTest.php`.

## Machine Settings for operators: the record above the mapping is view-only, the rest is theirs

Brian, 2026-12-10 (EATZ, freezer 50002: an operator runs its freezer from Setting/Edit; second message on the same page:
"at top … Operator only can view, can not change; the rest at below, Operator can change and update").
`App\Support\MachineSettingsAccess` is the one reader. Three permissions:
- `read machine-settings` opens the page (operator_admin and operator_supervisor too). `SettingController::edit` loads
  the machine unscoped for staff, so for a limited user it first checks the SCOPED query (`Vend::query()->whereKey`):
  another operator's machine is a 404.
- `update machine-settings` = everything, HappyIce staff and driver.
- `operator-update machine-settings` (operator_admin, operator_supervisor): **Begin Date to Modem IMEI is view only**
  (a disabled fieldset with a note on the page; `LOCKED_FIELDS` / `LOCKED_KEYS` server-side: `VendController::update`
  calls `keepLockedFields()`, which puts the machine's current values back and drops status, stickers, card terminal and
  CityBox serial, so a crafted post moves nothing there). **Everything below it they change**: Label, mapping +
  upcoming mapping (only their operator's or shared ones, `mappingAllowed()`, on Save and promote), Replace Mapping,
  server price, fan reset, Site bind (their own unbound Sites; a raw NOT EXISTS, never `doesntHave`) / unbind / unbind
  & deactivate Site, stock qty, View Screen, Sync APK Settings, freezer controls and the setpoint schedule
  (`OPERATE_MIDDLEWARE` or the controller's `|operator-update` gate). Every route reaches the machine through a scoped
  lookup (`{vend}` binding or `Vend::findOrFail`), never `withoutGlobalScopes`.
- **Freezer controls are a short list**: `FreezerControlService::OPERATOR_OPS` (status, setpoint, fans, demist,
  light, volume, costume, photo, selfcheck, beep, restart). `FreezerControlController::store` refuses any other op
  403 for a limited user; `show` sends the list as `allowed_ops` (null = staff) and the panel hides the rest
  (compressor, compressor mode, delta, provider AI, logs, diagnostics, reboot, raw SDK). Door lock / unlock and the
  passcode button keep their own permissions.
- **Fleet-wide option lists are trimmed** for a limited user to the machine's own pick (terminals, keys, modems,
  operators, SIMs, contracts, serial numbers): they name every operator's hardware. A new option list on the page that
  names another operator's data gets the same `$ownOnly`.
- `update vends` (operator_admin) also reaches `VendController::update` from the Machine View form; the same locked
  fields apply there.
Regression coverage: `tests/Feature/OperatorMachineSettingsTest.php`.

## Per-field attribution on Machine Settings: every editable field carries one

Setting/Edit shows "who last changed this, and when" under each control
(`Components/FieldAudit.vue`, fed by `VendController::fieldAudit`). Nothing is
stored for it — the endpoint derives it from the app-wide `user_logs` audit
(`App\Services\UserLogger`), taking the newest row per changed column. So:

- **A new editable field on that page needs its `<FieldAudit :entry="fieldAudit.<column>" />` line**,
  and nothing else. No migration, no controller change — the audit is already
  being written.
- The endpoint discards type-only diffs (`is_active [1 -> true]`, `key_id
  [100 -> "100"]`), because the form posts booleans/strings against int
  columns and an unchanged save would otherwise stamp every field.
- **A pivot is invisible to it.** `belongsToMany::sync()` fires no Eloquent
  event on the parent, so the Machine Stickers picker calls
  `UserLogger::recordChanges($vend, ['sticker_ids' => [$before, $after]])` by
  hand — a synthetic column named after the form field. Any future pivot on
  this page does the same.
- The lines re-read after each save (`loadFieldAudit()`); the page stays
  mounted across Inertia's redirect-back, so `onMounted` alone lags a save.

## Card terminals: three tables, and only one of them binds a machine

Easy to confuse, so name them precisely:

| Table | UI name | What it is |
|---|---|---|
| `card_terminals` | Data Management → **Card Terminal Company** | The supplier list: Nayax, Nets, Nets-Auresys, PAX, MLS, HID, Payrallel (T05). `vends.card_terminal_id` points here. `can_bind_multiple_vends` (default **off**, 2026-10-03): off = binding one of the company's terminals to a machine releases it from any other machine; on = it stays bound to every machine it is given (`CardTerminalBindingService::assignToVend` skips closing the other open bindings; the T05 binder skips deactivating the same token elsewhere). Turning it on for a NETS company makes a TID open on two machines, which the settlement matcher cannot attribute — leave NETS off. |
| `card_terminal_units` | Data Management → **Card Terminal** | One physical terminal: acquirer TID + its company. `terminal_id` is unique fleet-wide. |
| `card_terminal_bindings` | machine **Setting/Edit** | That terminal sat on that machine over a date range. |

**A terminal can carry a SIM** (Brian, 2026-11-03: we supply the T05's SIM). `card_terminal_units.simcard_id` points
at the same `simcards` pool machines use, set from the dropdown on the Card Terminal edit form (any company). **One
SIM, one place:** the column is unique, and the form refuses a SIM in a machine (`assertSimcardFree`, unscoped; its
options use a raw NOT EXISTS, never `whereDoesntHave('vends')`), while Setting/Edit and the SIM Card page refuse a SIM
in a terminal. Only a CHANGE is checked, so an unrelated save never 422s on it. No dated history: unlike a machine
binding, no settlement rule reads it. The SIM Card page's Card Terminal column shows who holds it. Regression
coverage: `tests/Feature/CardTerminalSimcardTest.php`.

The standalone `/card-terminal-bindings` page was removed 2026-09-05. Since then:

- **Data Management can never bind a machine.** `CardTerminalUnitController` does
  CRUD on the TID + company only; its Machine ID column is read-only display.
  Adding a machine field there would let ops write bindings with no dated
  history, which is what breaks settlement.
- **Bindings are time ranges to the second** (2026-09-25): `from_at` /
  `until_at` DATETIME, `[from_at, until_at)`, NULL = open. A technician swaps a
  terminal at 14:30, not at midnight — the matcher resolves each NETS line by
  ITS time (`CardTerminalBinding::coversAt`), the sale snapshot by the sale's
  moment (`terminalIdAt`), so morning lines go to the old machine. `bound_from`
  / `bound_until` are DERIVED dates kept by the model's `saving` hook for the
  day-level screens and SQL; write the `_at` columns (a raw `DB::table` insert
  skips the hook — the app has none; tests that do must set both). Where legacy
  day-precision rows overlap on a swap day, the latest `from_at` wins.
  `source`: `manual` (a person on Setting/Edit), `report` (NETS evidence),
  `import` (the seed CSV).
- **Two writers, both through `App\Services\CardSettlement\CardTerminalBindingService`.**
  `VendController::update` (`assignToVend`) only acts when the request carries
  `card_terminal_unit_id`; Bound From is a date-time input, blank = the save
  moment, a bare date = that day 00:00 (today = now). **It is never pre-filled**:
  pre-filling it with the CURRENT terminal's start back-dated 13 of 18 human
  bindings by 44–470 days (fixed 2026-09-25; the server also treats that exact
  stale date from an old tab as "now"; repair: `card-settlement:repair-backdated-bindings`).
  `CardSettlementController::fixBindings` / `bindUnbound` (`moveToVend`) write
  NETS evidence as a SEGMENT from the first proving line: it runs to the next
  recorded thing (a later binding of the terminal or the machine) and **never
  past the moment a person recorded a change** (`created_at` of a `manual`
  row) — a person's back-dated claim yields to evidence only before that
  moment. Evidence that contradicts a change a person recorded BEFORE it is
  refused with "check which is right"; another terminal's FINISHED stay on the
  machine is refused too (two owners); an OPEN binding there is displaced.
- **Move suggestions are change points** (2026-09-25). The matcher flags a line
  "found on machine X" only when the terminal matched no real sale on its bound
  machine AFTER it (day before → day after); a graze between home sales is an
  NA orphan. The report page suggests a move only with ≥ 2 such lines on ONE
  machine, clearly ahead of any other, gathered over the day before and the
  report's days from EVERY report; the move starts at the first such line, to
  the second. Unbound TIDs follow the same ≥ 2, day-before rule.
- **A terminal that moves is never edited in place.** The old row is CLOSED
  (`until_at`) and a new one opened at the same instant — rewriting the row
  would re-point last month's report at this month's machine. One open-ended
  binding per terminal, always; two make matching pick a machine arbitrarily.
- **`cashless_mfg` is NOT the supplier.** The board reports `"Nets"` for every
  NETS-family reader, Auresys included, so a Nets-Auresys terminal (28 units,
  21 machines) read as plain "Nets" on Sales Transactions and Refund Request
  while the reconciler treated it as partially covered — the label and the
  verdict disagreed with nothing on screen to explain it (Brian, 2026-09-09).
  Both grids now put the bound unit's COMPANY in that bracket
  (`card_terminal_company`, from `attachTerminalFlags()` in `RefundController`
  and `VendController::transactionIndex`), falling back to `cashless_mfg` when
  no binding covers the sale's date; the hover names both when they differ.
  The Pay Method **filter** request id `cc:<terminal>` is a request contract
  (bookmarked URLs) — keep the ids. What an id MATCHES follows the label
  (2026-09-26, Brian): `VendTransaction::applyPaymentMethodFilter` resolves the
  sale's terminal exactly as the bracket does — the bound unit's company at the
  sale's moment, else `cashless_mfg` — because matching raw `cashless_mfg`
  put 4610's "(Nets-Auresys)" rows under "Credit Card (Nets)". Legacy board
  codes map through `VendTransaction::CASHLESS_MFG_ALIASES` (NYX ⇒ Nayax: boards
  sent "NYX" until 2026-05-14, "Nayax" after) in the filter, the grid label and
  both CSV exports; the STORED value stays raw, because refund classification
  (`config('refund.auto_refund_terminals')`) reads it. Keep the filter's
  subquery and `VendController::transactionIndex`'s `card_terminal_company`
  loop in step. Regression coverage:
  `tests/Feature/RefundIndexPaymentMethodFilterTest.php`.
- **`provider` is derived from the company**, via
  `config('card_settlement.company_provider')` (`CardTerminalUnit::settlementProvider()`).
  Nets **and** Nets-Auresys both resolve to `'nets'` — Auresys terminals appear
  on the same NETS MerchantConnect report, and all 312 pre-2026-09-05 rows carry
  `'nets'`. A company with no entry gets a slug of its own name, which matches
  no report on purpose: better unreconciled than mis-assigned to NETS.
- **`vend_transactions.terminal_id` is a frozen snapshot, not a lookup**
  (2026-09-12, Brian). Every card-terminal sale records the TID bound to its
  machine AT THE SALE'S MOMENT at write time (`CardTerminalBinding::terminalIdAt`,
  latest `from_at` wins where rows overlap — the matcher's tie-break); a NETS-report
  orphan takes the TID straight off the report line. A later rebind never
  rewrites it, so it is the sibling of `cashless_mfg`. Null on cash and QR
  sales, on a card sale with no binding that day, and on every row written
  before the column existed (no backfill — the binding history can derive
  one, but that is the live view, not what mark1 knew at the time). The
  Sales / Refund grids still derive `card_terminal_unit_id` from the binding
  history per page: that view FOLLOWS a binding repair ("Move N terminals &
  rematch"), the column does not — they disagree exactly when a binding was
  wrong at the moment of sale. Regression coverage:
  `tests/Feature/VendTransactionTerminalSnapshotTest.php`, `tests/Feature/CardTerminalBindingTimeTest.php`.
- **A Nets-Auresys unit has TWO ids.** `card_terminal_units.terminal_id` is the
  NETS TID — the only one settlement matching, the bindings and the
  MerchantConnect report ever resolve on. `auresys_terminal_id` (2026-09-12) is
  Auresys' own EZ terminal ID, the key THEIR report is written against; ops had
  been typing it into remarks as "EZTID: 25670011" and
  `CardTerminalAuresysTerminalIdSeeder` backfills it from there (idempotent,
  never overwrites a set value, keeps the remark). Nullable, not unique, no
  behaviour hangs off it yet — it exists so an Auresys report can be matched
  later without parsing free text. Never swap the two.
- **The form finds the fitted terminal by its ID string, so a blank field is not always "none"**
  (2026-11-19, 50002's T05). Setting/Edit opens on the open binding's `terminal_id` looked up in
  `card_terminal_units`. Correcting a serial on the Card Terminal page now moves the unit's OPEN
  bindings with it (`CardTerminalBindingService::renameOpenBindings`; closed rows keep their name).
  Before that, the binding kept the old string, the form opened blank, and the next save of any other
  field ended the binding and switched the freezer's T05 off (LiangBao's SIM change, 2026-11-18).
  `VendController::syncCardTerminalBinding` also refuses to treat blank as "none" when the open
  binding names no unit, because the form could not have shown it (logged warning). Choosing another
  terminal still replaces it. Regression coverage: `tests/Feature/CardTerminalUnitTest.php`,
  `tests/Feature/RemoteCardTerminalBindingTest.php`.
- `card-settlement:import-bindings` creates the `card_terminal_units` row
  alongside the binding, or the imported terminal would be invisible in the
  Setting/Edit picker and could never be moved.
- **`card_terminal_units.batch` + `is_will_auto_refund`** (Yes / No / Unknown,
  Card Terminal Index column and filter) is the per-terminal capability the
  partner documented. It gated the reconciler's "NA in NETS" tick for one day
  and no longer does (Brian, 2026-09-09) — it is now informational only: the
  "Auto refund" badge on Sales Transactions, the Operation Dashboard and both
  Refund Request screens (it says what the TERMINAL does, never that this sale
  will be refunded — renamed from "Will refund" 2026-09-09 because a page of
  ordinary card sales read as a page of pending refunds). Seeded from the partner's
  workbook (`card-settlement:import-terminal-flags database/data/card_terminal_auto_refund_seed_2026-09-08.csv --apply`,
  source `seed`, batches Nets #3–#7 Yes, #1–#2 No, Auresys Unknown); a Yes/No
  set on the Card Terminal edit form is source `manual` and survives
  re-imports ("Auto" lifts it). The workbook is authoritative — nothing
  derives or flips the flag from observed statistics.

## NETS ↔ TRADE gap: orphan sales and adoption

Both directions of "the report and the machine disagree" are handled at Sync
(`NA_ERROR_CODE_PLAN_2026-09-08.md` Part 2):

- **Line, no TRADE** → `CardSettlementOrphanSales::createForReport()` turns each
  `UNMATCHED / "No matching sale in window"` purchase line on a bound terminal
  (full time only) into a real `vend_transactions` row via
  `App\Services\Sales\PreCreatedSaleFactory::fromSettlementLine()`: code 99,
  Dispense blank, no product, `order_id CS-<row>`, `card_settlement_row_id`
  set, SETTLED (REFUNDED when the line is reversed), operator GST rate; the
  line flips to MATCHED and claims it. Double taps, wrong-machine lines,
  unbound TIDs and hour-less lines are never turned into sales. Neither are
  lines at a test-rig amount (`VendTransaction::ODD_TRANSACTION_AMOUNTS`, off
  the retained rigs): the nightly `RemoveOddTransactions` sweep deletes every
  sale at those amounts by `created_at`, so the NA sale vanished that night and
  left the line pointing at nothing (77 lines, 09-09 → 09-24). They are
  Ignored with `NOTE_TEST_AMOUNT` instead.
  `card-settlement:create-orphan-sales --apply` seeds reports synced before
  this existed. Assign / Ignore on such a line deletes an orphan still awaiting
  its TRADE (`release()`); an adopted one is a real sale and stays — `release()`
  re-reads it FOR UPDATE and deletes only `WHERE is_found_in_transaction = 0`, and
  Assign / Ignore run in one transaction, because a live TRADE may be adopting it
  at that moment (audit CARD-05).
- **A late card TRADE adopts the orphan** (`VendTransactionService::findSettlementOrphan`:
  same machine, same cents, report time within −300/+60 s of EITHER the frame
  time or the moment we received the frame — the same two anchors the matcher
  uses, closest to the expected lag wins — row-locked) and overwrites the
  synthetic order id; `applyTradeToPreCreatedRow`
  fills the rest exactly as for a gateway row. "Pre-created by a rail" is ONE
  rule, `VendTransaction::scopeAwaitingTrade()` / `isAwaitingTrade()`
  (gateway log OR settlement row, no TRADE yet) — the ingest, the nightly 99
  marker and `CreateVendTransaction::isAlreadyApplied` all read it.
- `card-settlement:orphans-audit` (weekly, report only) lists orphans that
  have an unclaimed same-amount card TRADE nearby — the double count a TRADE
  more than 30 days late or with a broken clock leaves; a human Assigns the
  line to the real sale, which deletes the orphan.
- Matcher hygiene that came with it: candidates are Card Terminal sales only
  (`PaymentMethod::CODE_CARD_TERMINAL`), and a line nothing fits inside the
  60/300 s window is paired by a second pass within
  `config('card_settlement.match_wide_window_seconds')` ONLY when the pairing
  is unique both ways (note "Matched in wide window").
- **Two time anchors per sale, never one** (2026-09-15). A NETS line is tested
  against the sale's `transaction_datetime` (the frame's own TIME — for
  TXN_SRC 0 keypad sales the VMC **board** builds the whole TRADE JSON, so
  ORDRID and TIME are the same board-RTC instant, and ~60 boards drift by
  whole minutes: 2760 −314 s, 2116 −611 s) AND against `received_at` (our
  clock at ingest, which agrees with the NETS terminal — but is wrong when an
  offline machine flushes its outbox in one burst, 2502 on 2026-09-03).
  `CardSettlementMatcher::timeDeltaDetail()` returns the fit closer to the
  expected +15 s lag; a receive-anchor match carries the note "Matched on
  receive time". Rows older than the column fall back to `created_at` only
  when the TRADE itself created them (`receivedAnchor()`); the receive anchor
  is ignored beyond `match_received_anchor_max_lag_seconds` (24 h) so a
  replayed TRADE cannot claim a line at its arrival time. **Do not "fix"
  matching by switching to the order-id timestamp** — it is the same clock as
  TIME. Every candidate query must select `CardSettlementMatcher::candidateColumns()`
  — which also pulls the raw frame TIME out of `vend_transaction_json` for
  rows with no `received_at`: before 09-09 `transaction_datetime` WAS the
  server time, so for those rows the board's stamp lives only in the JSON
  (`legacyFrameAnchor()`; the August reports still in review hit this).
  `card-settlement:repair-orphans [--from --to --vend] [--apply]`
  (`CardSettlementOrphanRepair`) replaces orphans the single-anchor era
  created with the real sale that fits on either anchor (greedy, unique both
  ways, normal window only), carries the Sync stamp over, dirties the days
  and re-runs the refund reconciler; the line keeps the note
  "Repaired: orphan replaced by the machine's sale".

- **The leftover pass — when no window can reach the TRADE** (Brian,
  2026-09-24; `App\Services\CardSettlement\LateTradePairer`). Same machine,
  same cents, then two tiers. **A. Learned clock:** the machine's board-clock
  offset (raw frame `TIME` − NETS time) is learned from its own matched
  sales within `match_clock_offset_reference_days`; a sale within
  `match_clock_offset_tolerance_seconds` of a learned offset is the line's
  sale (2300 on 2026-09-23: board reset to 2001, offset −811,226,089 s, ±3 s;
  the raw TIME is read from the JSON because the 30-day guard booked those
  frames at arrival). **B. Sequence:** the TRADE reached us within
  `match_late_max_lag_seconds` (3 h) of the tap, and a sane board clock still
  puts the sale inside the NORMAL window of it (only a broken clock — 2001,
  "14:06:112" — leaves arrival order as the evidence) — late delivery is
  forgiven, a late sale is not (prod dry run: 2760's second charge would
  otherwise have taken a sale its clock put 23 min later); per machine+amount, equal counts pair in order, otherwise
  only unique-both-ways pairings, ties stay queries. Failed TRADEs pair too.
  Notes: "Matched on the machine's learned clock" / "Matched late (same
  machine, amount, order)"; sequence and wide matches never serve as clock
  references. **C. Same day** (Brian, 2026-09-24: the NETS report is proof
  the money came in): once NETS is FINAL for both days involved
  (`isDayFinal`: files D and D+1 synced), an NA line and an unclaimed card
  TRADE on the same machine, same cents, same date pair up — the sale's time
  is its sane board clock else its arrival, `match_same_day_margin_seconds`
  (3 h) either side of midnight. Several same-amount NAs and TRADEs on one
  machine are an order-preserving minimum-cost assignment (DP): most pairs
  first, then least total gap, earlier tap ↔ earlier TRADE, a TRADE stamped
  before its tap costs double. Note "Matched
  same day (NETS confirms the charge)", kept by the repair so it is never a
  clock reference. **Sync** runs the orphan repair over the days it covers
  right after creating orphans, so the report that makes day D final pairs
  D's orphans at once. It runs in ONE logic on upload and **Rematch** (`CardSettlementMatcher::assignLate`,
  before the wrong-machine check), on Rematch over the report's own NA orphans
  (`MatchCardSettlementReport::repairOrphans`), in `repair-orphans`, and
  nightly at 01:40 (`repair_orphans_nightly_days`, 45; 0 = off) ahead of the
  02:00 dirty-day rebuild. Live TRADE adoption at ingest still uses the
  normal window only — a later arrival is fixed that night.
- **"Found on machine X" needs evidence that outweighs the binding.** A
  same-amount sale on another machine inside six minutes is flagged as a
  binding query only when that machine fits at least as many of the
  terminal's lines that day as the bound machine matched (real TRADEs only);
  otherwise the line is `No matching sale in window` and becomes an NA orphan
  at Sync. Measured 2026-09-24: 44 of 51 such flags were coincidences
  (23104091: 67 matched at home vs 2 grazes).

- **Hands-off (Brian, 2026-09-26: "I need come and run check every week is
  not a way").** A person only uploads the daily NETS file:
  - **NETS lines only meet NETS machines**: every candidate query goes through
    `CardSettlementMatcher::restrictToProvider()` — judged by the MACHINE's
    `vends.card_terminal_id` company (`foreignCompanyIds`), never the sale's
    `cashless_mfg` (2114's board labels its NETS sales "Nayax"). A machine with
    no company set stays eligible and is listed by the nightly check.
    `moveToVend` refuses a machine whose reader belongs to another provider.
  - **Retained credit from the report** (`RetainedCreditLinker`): a failed vend
    NETS charged, then within 15 min on that machine — a same-amount dispense
    with no line = RE-VEND (linked at Sync / nightly once NETS is final), or a
    line equal to (sale − that charge) = TOP-UP (LateTradePairer tier, first,
    note "Matched as top-up"). The dispensed sale becomes a retained-credit
    settlement of the failed one (same columns `RetainedCreditSettlementRecorder`
    writes for TXN_SRC 1). Nothing writes `is_refunded`. **A link is not proof
    the claimant got the item** (Brian, 2026-09-28: on 5073 the failed $1.70
    was card …9265, the $0.70 top-up that took the item card …2599 — two
    people). `RetainedCreditRetry` compares the NETS card on both sales:
    `same_card` → "Retained credit used by same card" (the customer got the
    item on the retry — don't pay), `different_card` → "Retained credit used by
    another card" (a new customer used the stuck credit; this claim stands, left
    out of the email), `unknown` → no card on one side (EFTPOS, a re-vend with
    no line, a TXN_SRC 1 phantom days later) → check. A claim on the RETRY sale
    itself (the second customer, `RetainedCreditRetry::forRetrySales`) reads
    "Paid with retained credit" — they got the item. Refund rows carry
    `retained_credit_retry` / `retained_credit_source` (batched in
    `buildRows`); badged by `netsReportBadge.js`, and said again beside
    Approve on the ticket page (`retainedCreditAdvice`) — advice only, Approve
    is never blocked by it.
  - **Card last 4** (2026-09-28): `card_settlement_rows.card_last4`, from the
    NETS "CashCard Application Number (CAN)" column
    (`NetsMerchantConnectParser::cardLast4` — kept only when the value truly
    ends in 4 digits: EFTPOS lines are blank, a cross-border line showing one
    digit or an Excel-mangled `1.11E+15` stays NULL). Never stored on
    `vend_transactions`: read through `matched_vend_transaction_id` (unique)
    by `CardLast4Lookup`, one query per chunk. Surfaces: the converted-time
    download ("Card Last 4") and both Sales Transactions CSV jobs ("Card Last
    4" + "Credit From Card" = the failed sale's card on a retained-credit
    row, the last two columns). Reports ingested before it:
    `card-settlement:backfill-card-last4 [--report=] [--apply]` re-parses the
    stored file and writes only NULL cells, skipping a whole report if any
    line's terminal/date/amount disagrees with the stored row.
  - **Strong terminal moves apply themselves** after matching
    (`MatchCardSettlementReport::autoMove`, via `TerminalMoveSuggestions`, the
    service the page buttons also use): ≥ `auto_move_min_lines` (3) on one
    NETS machine, clear winner, nothing synced broken, and the machine's
    current terminal silent there since. Weaker evidence waits for a human.
  - **Reports sync themselves** after matching (`auto_sync`); query lines never
    block a Sync.
  - **Undo sync, then Delete** (Brian, 2026-10-05: a wrong or partial file could
    never be removed). A synced report cannot be deleted; **Undo Sync** on its page
    (`CardSettlementUnsyncService`, permission `update card-settlements`) puts it back
    in review and takes back what its Sync wrote: NA sales it created that are still
    awaiting a TRADE are deleted (lines back to "No matching sale in window"; an
    adopted one stays), the `card_settlement_synced_at` stamp comes off its sales,
    its two days stop being final, report-made re-vend links there are removed (an
    APK-recorded one — `CSHL_ARMED_MS` — stays), and every day it touched is unwound
    (`CardSettlementRefundReconciler::unwindDay`: reversal / NA-in-NETS ticks no
    synced report supports any more are cleared and their tickets released, states
    the day can no longer support go to NULL, then the day is reconciled again) and
    rebuilt. Matching and terminal moves are not undone. Delete does the same unwind
    for what the file vouched for beyond its own rows — a purchase in ANOTHER report
    its reversal line undid, and top-up links its lines proved. **One action per
    report at a time** (audit CARD-06): Sync, Undo Sync, Delete and the match job's
    auto-sync all go through `CardSettlementReport::exclusively()` (cache lock,
    status re-checked under it; a busy report answers "try again in a minute").
    Undo Sync records the days still to unwind (`unwind_pending_json`) in the same
    transaction that flips the report to review and clears it when the unwind
    finishes; a failure part-way stays listed in the 08:30 email until
    `card-settlement:finish-unwind` re-runs it (idempotent). Delete removes the
    rows in one transaction and the file only after it commits; if its unwind
    fails, the page and the log give the `finish-unwind --days=…` command.
    Regression coverage: `tests/Feature/CardSettlementUnsyncTest.php`.
  - **`card-settlement:health` at 08:30** emails the HIPL alert-email list
    (`alert_operator_code`) ONLY what needs a person — missing NETS files,
    unsynced reports, weak moves, open refunds on retried vends (same card,
    card unknown, or a claim on the retry itself — never a different card), machines with
    no reader company, double-bound terminals, NETS lines on non-NETS
    machines, days above `alert_unexplained_per_day` dispensed-but-uncharged
    sales, lines pointing at deleted sales. Nothing to act on → no email.

Regression coverage: `tests/Feature/CardSettlementLateTradeTest.php`, `tests/Feature/CardSettlementHandsOffTest.php`,
`tests/Feature/CardSettlementCardLast4Test.php`,
`tests/Feature/CardSettlementOrphanSalesTest.php`,
`tests/Feature/CardSettlementStateAndVoidTickTest.php`,
`tests/Feature/CardSettlementWideMatchTest.php`,
`tests/Feature/CardSettlementDualAnchorMatchTest.php`,
`tests/Feature/CardSettlementOrphanRepairTest.php`,
`tests/Feature/CardTerminalAutoRefundFlagTest.php`.

Regression coverage: `tests/Feature/CardTerminalUnitTest.php` (including an
end-to-end proof that a terminal bound from Setting/Edit still matches a
settlement report).

## Machine payment menu: one list per country + gateway, plus optional variants

`GET /api/v1/payment-merchants/{country}/{gateway}` is the QR menu a terminal shows; each board GETs, at app
start (and big-board 321+ also on a `PAYMENTMENU` frame, below), whatever URL its mqtt-config `mqtt_settings.payment_gateway_menu_url` holds (every APK — big, small,
freezer — uses it byte for byte). Brian, 2026-10-29: a **variant** adds methods to the normal menu — the
methods whose `payment_methods.menu_variant` equals it; the plain menu lists only `menu_variant IS NULL` rows and
an unknown variant is just the normal menu. An optional URL tail `/{menuVariant}` (`/SG/omise/mindef`) wins.
Without one, the machine's OPERATOR decides (Brian, 2026-10-29): **Operator → Edit → Machine Payment Menu** lists
every active method of each gateway the operator holds keys for, each Show / No Show, saved at once (`POST
/operators/{id}/payment-menu`, `read` + `update operators` = superadmin/admin). `App\Services\Payment\OperatorPaymentMenu`
is the one rule and the only writer of `operator_payment_methods`: a method with `menu_variant` NULL shows unless
switched off, one with a variant (opt-in) only where switched on, and a row is stored ONLY where the operator
differs from that default (switching back deletes it) — so an operator nobody touched has no rows and gets the
normal menu byte for byte, under the shared cache key; one with rows has its own (`:op{id}`, cleared on every
switch). Everything switched off = the normal menu; the gateway's default switched off = the first method shown
becomes `is_default` (the vending APK falls back to the first anyway). The machine is found from `?machineID=<bare
code>`, which mqtt-config appends to the URL it hands out (same as for the refund form), so a machine moved into or
out of an operator follows at its next app start, with no mqtt-config row to edit; a missing, malformed or unknown
machineID is the normal menu — a board must never lose its menu over this. `operators.payment_menu_variant` (the
first, one-variant version) was carried into rows by `2026_10_29_220000` and is no longer read. First opt-in method:
`mindef` — "Ace Credits & Apex Credits" (code 802, slug `paynow`), switched on for HIMD. Payment logos live on DO Spaces under
`payment-merchant/` like every other upload (no page manages them; Ace & Apex was moved there from
`public/img/payment-merchant/` by migration `2026_10_29_180000`, then replaced by the newer artwork as
`mindef-ace-apex-v2.png` by `2026_10_29_200000`, source file in `database/data/payment-merchant/`). **A new logo
takes a new file name**, never an overwrite: a board keeps the URL it loaded until its next app start, so the old
file stays on Spaces and the new name stops any URL-keyed image cache from serving the old picture. **A `paynow`-slugged entry charges as plain Omise PayNow** (LifeSG 801, GrabPay 202 and 802
alike): the vending APK sends only the slug, so those sales are booked as "Omise (Paynow)" — the menu entry
is a logo, not a separate rail. Cache keys come from `PaymentMethod::menuCacheKey()`; `OptionCacheBuster`
forgets every variant and every operator's own menu. Regression coverage:
`tests/Feature/PaymentMerchantsMenuVariantTest.php`, `tests/Feature/OperatorPaymentMenuTest.php`.

**A change reaches the machines at once, and the page shows which have it** (Brian, 2026-10-30). A board keeps
the wallet list in memory, so until then a change waited for an app restart (2003 showed ten wallets after six
were hidden). Now:
- **Push.** Every Machine Payment Menu switch queues `App\Jobs\Vend\PushPaymentMenu` for that operator, and any
  PaymentMethod / PaymentGateway / PaymentMerchant save queues it for every operator (`OptionCacheBuster`).
  It is debounced 10 s, like `PushMappingMenuSync`. It sends the bare `PAYMENTMENU` frame
  (`VendJobService::nudgePaymentMenuToVend`) to active or testing big-board vending machines on app ≥
  `payment.menu_push_min_vending_apk` (321). Big-board 321+ re-reads only its wallet list, on a background thread.
  A failed read keeps the old list; from 323 an EMPTY answer to the machine's own URL (`?machineID=`) replaces it
  (`PaymentMethodUtils.replaces()`: empty = this machine takes no QR); 321–322 kept the old list on an empty answer
  too. Older apps, small boards and freezers just log the frame
  and update at their next start, so they are not sent it. `PAYMENT_MENU_PUSH=false` turns the push off.
- **Proof.** The machine's own fetch (`?machineID=`) is the proof, written by `OperatorPaymentMenu::recordFetch`:
  `vends.payment_menu_fetched_at` / `_hash` (md5 of the exact reply) / `_path` (`SG/omise[/variant]`), plus
  `payment_menu_pushed_at` when a frame was sent. These are plain updates, so neither `updated_at` nor the
  audit log moves.
- **Page.** `deliveryState()` compares the stored hash with what the menu answers now: `current` / `stale`
  (fetched an older menu) / `unknown` (no fetch since tracking began). Operator → Edit lists the operator's
  machines that way (`machinesFor()`, `GET /operators/{id}/payment-menu/machines`). It re-checks every 5 s for
  2 min after a save, and has "Send to machines again" (`POST …/payment-menu/push`).
- **mqtt-config dependency.** The tracking only sees a machine whose mqtt-config URL carries `machineID`.

Regression coverage: `tests/Feature/PaymentMenuPushTest.php`.

**QR off for a whole operator** (Brian, 2026-12-15: Enterprise Singapore (HIESG) is HID card only, yet its machines
showed QR because the operator holds Omise keys; 2642 took five PayNow sales 11-05 → 12-14). The "QR payment on
machines" On / Off switch at the top of Machine Payment Menu (`operators.is_machine_qr_off`, not fillable, saved at once
by `POST /operators/{id}/payment-menu/qr`, `update operators`) is separate from the per-method switches, because
everything switched off there falls back to the normal menu on purpose. Off: `OperatorPaymentMenu::machineQrOff()` makes
the machine's menu `[]` on every URL, variant tails included (`PaymentController::getPaymentMerchantsApi`), the switch
queues `PushPaymentMenu`, app 323+ then offers no QR (a machine with HID alone goes straight to the HID card step), and
`PaymentGatewayService::createPaymentRequest` refuses a QR for that operator. Refunds of earlier QR sales do not go
through that path, so they still work. Keep the Omise keys: removing them would also take QR away but breaks those refunds.
Regression coverage: `tests/Feature/OperatorMachineQrOffTest.php`.

**HID card payment and items per purchase from ConnectVend** (Brian, 2026-12-15, same operator: "for those not on 334,
the machine itself must still control it"). Two dropdowns beside the QR switch, saved at once by `POST
/operators/{id}/payment-menu/controls` (`operators.machine_hid_pay` NULL / on / off, `operators.machine_cart_limit` NULL /
0 = no limit / 1–10; neither fillable). NULL = "Machine decides", the default: nothing is sent and every machine keeps
its own Setting page tick-boxes. A value goes out on `/parameters` as `serverHidPay` / `serverCartLimit`, which big board
**334+** follows (`MachineControls` in the APK, stored apart from the ticks so "Machine decides" hands them back) and
older apps ignore; a save nudges only 334+ boards (`payment.machine_controls_min_vending_apk`, paced `settings`). 334
reports the limit in force as FEATUREAPKSETTING `cartLimit` → `vends.apk_cart_limit`. The machine list shows each
machine's HID and limit, "Set on the machine (app below 334)" where ConnectVend cannot reach, and "No way to pay on the
screen" when QR is off and a machine offers no HID, card or cash. Regression coverage:
`tests/Feature/OperatorMachineControlsTest.php`.

## Next-visit vouchers: bought after a full-price sale, kept by phone number

Brian, 2026-11-20 (`PrepaidVoucherProgram`, `apk/mark1-apk/UNRELEASED_V329.md`). The big board (app
`prepaid_voucher.min_vending_apk_version`, 330 — moved from 329 on 2026-11-21, when 329 became the Christmas bear build) holds a single full-price card/QR touchscreen sale and offers a voucher
for the same SKU at the operator's discount; the customer gives a mobile number and pays again (QR or card). Settings:
Machine Management → Next-visit Voucher, its own menu entry below Happy Hour, never a tab on it (Brian, 2026-11-20) (`prepaid_voucher_campaigns`, one per operator; an HIPL row covers the group),
permission `prepaid-vouchers`. Rules that are not obvious from the code:
- **The purchase IS the sale** (Brian): its `vend_transactions` row carries the money and `unit_cost` 0; the redemption
  is a $0 Free Vend (or the balance paid) carrying the goods' cost. `meta_json.prepaid_voucher` = {role purchase|redemption,
  id} drives the "Voucher sold / used" badge. A voucher is spent on any machine of its owner's operator group.
- **QR purchase**: REQQR carries `PV`; `PrepaidVoucherSales::fromGatewayApproval` writes the voucher at approval AND marks
  the log `is_dispensed` (the voucher is the delivery; the 10-minute no-dispense sweep must never refund it); the dispense
  frame says `pv:1` and the board never drops it. A refund of that charge voids an unused voucher (`OmiseRefundRecorder`).
  If no voucher can be written, the log stays undelivered and Omise is refunded at once (the board's CONFIRM would
  otherwise mark it delivered). The purchase row's gross profit is recomputed with no cost (ingest took the cost off once).
- **Card purchase** has no server-side trigger: the board's TRADE with `PV` role buy writes it. A card approval with no
  vend after it is the retained-credit risk (`apk/mark1-apk/CARD_RETAINED_CREDIT_2026-08-22.md`); "Card can pay for the
  voucher" is OFF by default (2026-11-21) until bench 2031 proves no retained credit; it switches without an app change.
  A new operator's settings also open Paused: nothing offers until a person turns it on.
- **A redemption TRADE spends only its own hold**: a failed one releases only the reservation its token names, and a
  dispensed one is a `conflict` when another machine holds the voucher now (ours lapsed) or the voucher belongs to an
  operator group this machine may not spend. Release needs the token. The machine API checks the signature first,
  then a per-machine AND per-address limit (every board signs with the same family of keys).
- **Value redemption = what was PAID**, never the list price; the same SKU is free whatever it costs now; a cheaper item
  loses the rest (no refund). Expiry = end of the local day N days after purchase (1 = end of tomorrow), operator timezone,
  fixed at issue.
- **Machine API** is signed (`vending.signed`): the board signs with mqtt-config's client id + "A", while
  `vends.private_key` stores the id without the "A", so the freezer middleware (`device.signed`) refuses big boards.
- Numbers are shown masked, searched by the full number only, and erased 90 days after a voucher is finished
  (`prepaid-vouchers:prune-phones`).
Regression coverage: `tests/Feature/PrepaidVoucherTest.php`.

## Cash Back: a code worth part of what was paid, off a later order

Brian, 2026-12-08 (`CASH_BACK_PLAN_2026-12-08.md`, built + deployed 2026-12-08, boards off: `CASH_BACK_MIN_VENDING_APK`
default 999 until the APK side ships). Every time on the page reads yymmdd hh:ii a (`CashBack::shownAt`); each row names the order that earned, used and was given back its code, each opening Sales Transactions on that order's day. On Sales Transactions an order that keyed in a code carries a badge (`cash_back_spent`, from `meta_json.cash_back.spent`): green "Cash Back -$x", grey "given back" when nothing dropped, amber "check" on a conflict / unknown code. Machine Management → Cash Back, permission `cash-backs` (read, update:
superadmin, admin). `App\Services\CashBack\CashBackProgram` is the one rule for who may run it; `cash_back_campaigns`
one per operator (an HIPL row covers the group), `cash_backs` one code per earning order. Rules that are not obvious:
- **Switched on per operator** (`operators.is_cash_back_enabled`, Operator → Edit "Cash Back" switch, saved at once by
  `OperatorController::setCashBack`, `update operators` + `update cash-backs` = HappyIce admins; Brian 2026-12-12:
  "control based on operator"). Off by default; SG started with HIPL, HIMD, UL-ST, MSW, HI-SCF on. Off = `campaignFor`
  gives the machines no settings: no earning, no spending, and its operators' codes are not spendable elsewhere
  (`redeemableOperatorIds`). The Cash Back page shows each covered operator's state. It replaced the short-lived
  `excluded_operator_ids` list (dropped). A switch nudges that operator's ready boards, paced.
- **One program per operator**: Cash Back and the Next-visit Voucher are never both active (`CashBackProgram::conflict`,
  checked on BOTH saves). Turning one off leaves its issued codes / vouchers working.
- **The code is 6 characters, 0-9 and lowercase letters without i, l, o, u** (Brian 2026-12-11: "6 number-alphabet,
  no need capital, unique, never clash with our vouchers"; stored lowercase, SHOWN in capitals with no space "KKKR5Q" on the board and the staff list like every voucher code (a space would be keyed in too), Brian 2026-12-11; typed case-blind, i / l read as 1, o as 0).
  `CashBackCode::for` = a keyed 4-round Feistel shuffle (HMAC-SHA256, `code_key` = `CASH_BACK_CODE_KEY` or derived from
  APP_KEY, sent to the board) of the machine's id (`machine_no`, 13 bits: an id over 8191 earns nothing) and the sale
  minute of the board's wall clock (17 bits, a 91-day cycle). One-to-one, and the board never prints one minute twice,
  so `cash_backs` unique (vend_id, earned_at) is one code; it repeats only after 91 days, longer than any code lives
  (max_expiry_days 60). The TRADE carries the minute as `CB.t` (yyyyMMddHHmm) and mark1 makes the code again; one
  that differs earns nothing. The key keeps neighbouring minutes from giving neighbouring codes; guessing is stopped
  by the signed, rate-limited machine API (`throttle:cash-back`) and `CashBackLockout`: 5 wrong codes lock that
  machine's field for 10 minutes (429).
- **Never the same as a voucher.** The board's one code box ("CashBack or Voucher") asks Cash Back first. A NEW voucher
  code of 6 letters or digits is refused (`CashBackCode::isVoucherClash`, VoucherController), batch voucher items are 8
  characters (`VoucherService::getVoucherRunningNumber`, 6 until 2026-12-11), and the live vouchers / batch items that
  already had that shape (SG 11, IDN 50 on 2026-12-11) go to the board as `blocked_codes` (`CashBackProgram::blockedCodes`,
  cached 10 min): the board skips such a code like a used minute. A lookup that matches no Cash Back but a voucher
  answers `voucher` (no wrong-code strike, also while the box is locked) and the board goes on with it as a voucher.
- **Two levels** (Brian 2026-12-11: "we give more for those who really use it earlier"): level 1 = `percent` /
  `fixed_cents` for `expiry_days`; level 2 = `percent_2` / `fixed_cents_2` until `expiry_days_2` (0 = one level; must
  be longer than level 1 and give less, both checked on save). A code keeps both amounts (`balance_cents`,
  `balance2_cents`) and the end of level 1 (`tier1_until`); `CashBack::valueAt()` is what it takes off now. The board
  shows both as dollar amounts with their use-by dates, the current one big; the lookup answers `tier`, `tier1_cents`,
  `tier1_until`, `tier2_cents`. A hold keeps the amount shown (`reserved_cents`), so a TRADE after midnight settles at
  it. A code given back after a part-failed basket holds the failed share at both levels.
- **Earned from the TRADE's `CB`** {code, t, cents, cents2, cfg} (`CashBackSales::fromTrade`, after the Buy1More hook, never throws,
  returns at once without the key). QR (a gateway method) or card terminal only; never on an order that spent Cash Back
  (`CBR`). mark1 keeps the amount the screen showed when it is > 0, ≤ half of what was paid and ≤ the cap, else its own
  `rewardFor`. A code over 24 h ahead or 60 days old is written voided (board clock). Expiry = end of the local day N
  days later, fixed at issue; usable from earned + wait.
- **Happy Hour items earn their own percent** (Brian + Daniel, 2026-12-23, replacing 2026-12-12's "earn nothing", which ended
  about 1 in 5 customer trails: no new code, so the next visit could not be linked): `happy_hour_percent` (Settings "Happy
  Hour items percent", 5 on SG, NULL / 0 = nothing), the SAME at level 1 and level 2, percent rewards only.
  `CashBackCampaign::rewardsFor(paid, hh, hhp)` is the one sum (other items at the usual percent + Happy Hour items at
  theirs, each rounded, capped together); the big board (335, `CashBackConfig.rewardsFor`) and the freezer (72) copy it, with
  the same figures in all three test suites. The app names the percent it used in `CB.hhp`; **no `hhp` (334 / 71 and older)
  = Happy Hour items earn nothing**, so those machines keep working as before. Spending is unchanged.
- **Spent through lookup → reserve (token, 15 min) → the TRADE's `CBR`** {id, token, used, lost}
  (`CashBackRedeemer::settle`). Nothing dispensed = the code is back as it was (same expiry, or the end of tomorrow if
  that has passed); part of a basket failed = the code comes back holding the failed lines' share; a code another
  machine holds now = conflict. A TRADE that never comes leaves the code unspent (the hold lapses).
- **A full refund voids an unspent code** (`OmiseRefundRecorder`, `CardSettlementRefundReconciler`); a used one is left.
- Settings save nudges only boards at or above the gate, paced (`MachineNudgePacer::CASH_BACK`, bare `CASHBACK` frame).
- **Each Results pill opens its codes** (Brian 2026-12-15: "show the connection from first txn to next and next next").
  `GET /cash-backs/results/codes?bucket=` (`read cash-backs`), `App\Services\CashBack\CashBackChains`: the SAME SQL
  fragments as the figures (`fragments()` / `bucketSql()`), so a pill lists exactly what it counts; newest 200; each code
  followed by primary key only (code → `redeemed_vend_transaction_id` → that sale's `meta_json.cash_back.earned.id` →
  next code, up to 5 codes; `cash_backs.vend_transaction_id` has no index, never walk by it), codes read within the
  viewer's operators. A new pill = a bucket in `BUCKETS` + `bucketSql` + the page's `pills`. Pills (Brian 2026-12-15):
  within 2 h, the same day (calendar day, app local time; was 12 h + 24 h), later in level 1 (= level 1, another day), level 2; last, used on the same machine / on a different machine (Brian 2026-12-21; `used_other_machine`), which add up to Used. Each visit box follows the
  Sales Transactions order (time, order, machine · full site, paid, code used, code given) and ends with what the sale
  sold: photo × qty per product (a basket = its item rows grouped, a single sale its own product; "n failed" = machine
  fault only, 99 is not), products read through the viewer's product scope.
- **Operator filter and the graph's Used parts** (Brian 2026-12-16). Results and Codes take request `operators` (ids or
  `all`) through `OperatorScope::narrow`; not sent = the usual default (own operator, plus `defaultFilterIds()` for an
  HIPL viewer, inside the ceiling; `CashBackController::operatorIds`), and the page shows what was applied
  (`filters.operators`). "Used within 2 h" is within 2 h AND the same calendar day, so the graph's Used bar stacks four
  parts that add up to Used: within 2 h, the rest of the same day (`used_same_day − used_2h`), later in level 1, level 2. The pills match the graph (Brian 2026-12-16 13:56: "same day" read 45 = 35 within 2 h + 10): the second pill is
  "Used the same day, after 2 h" (bucket `used_same_day_after_2h`, ≥ 2 h and the same day), so no code is in two pills;
  `used_same_day` (whole day) stays for the graph and old links.
- **Second graph, "Codes used per day", and the pop-up's sort + machine filter** (Brian 2026-12-17). `results.used_days`
  (`CashBackController::usedDays`): the SAME codes as the pills (given between the dates), counted on the day each was
  used, split into the pills' four parts with each part's discount (`*_cents`) and what was paid on that visit; the days
  run on past the range end to the last use, so the whole graph adds up to the pills. The pill pop-up asks the server for
  `sort` (newest, oldest, fastest, slowest, code_high, discount_high, return_high; unknown = newest) and `machine` (a code
  given OR used there), and gets `machines` (each with the count of the pill's codes touching it) and `all` (the pill
  before the machine filter), so both reach every code, not only the 200 listed.
  **Its line** (Brian 2026-12-17, second answer: "today use / today given = 38 / 753 = 5%"): `used_given_pct` =
  codes used that day (`code_sales_count`, WHENEVER given) ÷ codes given that day (`given_day_count`), same operators,
  source, Paid by and machine (given there) as the page (`CashBackController::codeShareByDay`). His first ask, used ÷
  every paid order that day of the operators in view with Cash Back on, on the source's machine kind (`sales_count`;
  prod 12-12 → 12-16: 0.07% → 1.67%), stays in the hover box as ":used of :sales sales used a code". Both graphs' hover
  boxes give each figure's % (first: of the codes given that day; second: of that day's Used), and each bar carries its day total on
  top (`utils/cashBackPctScale.js`, chartjs-plugin-datalabels). In both, the line is drawn in front of the bars (bars `order: 2`) and is the first row of the hover box (`itemSort`); its % (one decimal) sits above each dot (`linePctLabel`, Brian 2026-12-18), and a bar total the % would cover is lifted above it (`totalOffset`).
  **Each day after the sale day is its own part** (Brian 2026-12-17: "break down to D1 D2 D3 D4 … Day0 same colour with 2
  tones, D1 to D4 different colour, grey for expired"). Pills and both graphs show day 0 within 2 h, day 0 after 2 h, then
  `used_d1` … `used_dN` = used N calendar days after the day the code was given (`CashBackChains::dayOf` / `daysAfterSql`,
  buckets `used_d1`…`used_d60` for the pop-up). N = `results.used_day_count` = the settings' last day (else a later day
  some code was used on). A day past the settings' level 1 reads "(level 2)". `used_level1` / `used_level2` are still
  served for old links but no longer drawn. Colours: `cashBackDayColor()` in `utils/cashBackColors.js`; Index.vue
  `usedParts` is the one list the pills and both graphs draw.
- **Sales Transactions "Cash Back?" filter** (request `cash_back` = earned / spent / any / none on `meta_json.cash_back`,
  `scopeFilterTransactionIndex`, so the CSV jobs follow it) and **six Cash Back columns in the Excel and both CSVs**
  (`App\Support\Sales\CashBackExportCells`: earned code / amount / order that used it, used code / amount / order that
  gave it). In the CSVs they sit before Card Last 4 / Credit From Card, which stay last.
- **Keypad and cash sales earn too, counted apart** (Brian 2026-12-15, `apk/mark1-apk-wt-334/KEYPAD_CASH_BACK_PLAN_2026-12-15.md`).
  The campaign's "Keypad and cash sales earn too" switch (`is_keypad_earn`, off by default) with its own reward
  (`keypad_percent` / `keypad_fixed_cents` / `_2`; NULL = the touch screen's figure, `CashBackCampaign::forKeypad()`);
  cap, minimum, days and wait are shared. `/cash-back` sends `keypad_earn` only when the switch is on and the board runs
  ≥ `cash_back.keypad_min_vending_apk_version` (`CASH_BACK_KEYPAD_MIN_VENDING_APK`, 334) (`CashBackProgram::earnsOnKeypad`).
  The board splices `CB` with `src: keypad` into the VMC's TRADE and shows the code for 30 s. `CashBackIssuer` takes a
  keypad `CB` only on an `interface_type` 0 sale (and a touch `CB` never on one), allows the cash rail
  (`CashBack::RAIL_CASH`) for keypad only, and writes `cash_backs.source` (`touch` | `keypad`). **Never in the same
  figures**: Results, the codes list and the summary read one source at a time (request `source`, default touch, the
  page's "Touch screen | Keypad & cash" switch); a code belongs to the source that EARNED it. Sales Transactions: "Earned
  a code on the keypad" filter option (`meta_json.cash_back.earned.src`) and a "Keypad" chip; the exports carry a 7th
  Cash Back column "Cash Back Earned On".
- **Smart freezers earn and spend too, source `freezer`** (Brian 2026-12-16, `apk/smart-freezer/CASH_BACK_FREEZER_PLAN_2026-12-16.md`,
  freezer app 71). A freezer is ready only at app ≥ `cash_back.min_freezer_apk_version` (`CASH_BACK_MIN_FREEZER_APK`,
  default **999** = no freezer yet; HI-SCF and TEST freezers already sit under switched-on operators, so never lower it
  before 71 is on OTA). Its own signed routes `/api/v1/vends/{code}/freezer/cash-back`, `…/cash-backs/lookup`,
  `…/{id}/reserve`, `…/{id}/release` (`device.signed` + `throttle:cash-back`; big boards keep `vending.signed`), same
  controller. **One pool of codes across machine types** (Brian 2026-12-16): a code is found by the code alone within the campaign
  owner's group (`redeemableOperatorIds`), never by machine, type or `source`, so a freezer code is spent on any vending
  machine or freezer of the group and a vending code on a freezer, the earning machine included; HI-SCF has no campaign
  of its own and runs under HIPL's, so its freezers share HIPL, HIMD, UL-ST and MSW's codes. Giving a group member its
  own campaign row would cut it off (its group would be itself alone). `CashBackIssuer` writes `source` = `freezer` for a freezer `CB` (no keypad `src`), and neither earning nor
  spending happens on a Testing Mode sale (TRADE `TEST`). **Happy Hour items are never paid for by a code** (they earn their own percent from app 72, nothing before) on
  the freezer (the app sends `hh`; a code takes at most `cart − HH items − S$1`), stricter than the big board, where a code
  may come off a Happy Hour item. **A code follows the hold, the intended purchase** (Brian 2026-12-16; `CashBackSales::followFreezerCharge`, from
  `FreezerSaleAudit` on every final amount): the earned code is made on what was held and shown before the door opens
  (app 71 holds the unlock up to 5 s or until "Open the lid" is tapped, then shows it small on the door page), so a
  charge above $0 never changes it; only a hold released to $0 voids it, and a code spent on such a sale is given back. The AI
  judged amount (and so a person's suggestion) takes off the Cash Back the sale used (`CardPaymentService::lessCashBack`),
  and the freezer receipt shows a "Cash Back" line. Results reads the freezer apart (third source). Tests:
  `tests/Feature/FreezerCashBackTest.php`.
Regression coverage: `tests/Feature/CashBackTest.php`.

## Menu NEW badge: new to THIS machine, no expiry

Brian, 2026-11-15 / 11-16. A SKU is NEW on a machine once it appears in that machine's product mapping after launch —
it moves to another mapping, or a SKU is added to its own — and stays NEW until it leaves that mapping (**no expiry**,
Brian 2026-11-16, replacing the first 60 days). New to the machine, not to the company: one mapping can badge a SKU on a
machine that just switched and not on one that carried it before launch. `App\Services\Menu\NewSkuBadge` is the one rule
and the only writer of `vend_product_arrivals` (one row per vend + product: `arrived_at`, `left_at`, `source` seed /
mapping / returned / backfill):
- **Recorded on every menu read** (`/thumbnails`, `/menu` call `newUntilByProduct`, which syncs first, so a board that
  re-reads right after a mapping change already sees it) and by the hourly `menu:track-new-skus` scan. A sync writes
  only on a change: a SKU first seen, gone from the mapping (`left_at`), or back.
- **Back within `RETURN_AFTER_DAYS` (3) keeps what it had** (old stays old, NEW stays NEW); back after a longer absence
  arrives again as NEW (`returned`). Brian, 2026-12-01: 3 days (was 60), only to absorb noise — a SKU swapped out and
  straight back. Absence is only what was SEEN to leave (`left_at`), so a machine nobody read for
  months never turns new again.
- **A machine seen for the first time takes its mapping as the baseline** (`seed`): a new installation does not badge
  every tile. Only a CHANGE after that is new.
- **Deploy day, no backfill** (Brian, 2026-11-16): the migration seeds every pair on every machine as old, so nothing
  lights up; only changes from launch on are new. **Revised 2026-11-30** (Brian, on 2101 + 2299 showing no NEW: their
  October switches predate launch): `menu:backfill-new-skus [--since=2026-10-01] [--vend=] [--apply]`
  (`App\Services\Menu\NewSkuBackfill`) replays each machine's mapping switches from `user_logs` (Vend
  `product_mapping_id` [old, new], from `since` − `RETURN_AFTER_DAYS`) with the live rules and turns a still-on SEED row NEW
  (`source` backfill, `arrived_at` = the switch) when the SKU arrived at a switch on/after `since`. Only seed rows
  change; a machine's first bind ([null, X]) is its baseline. It cannot see a scheduled upcoming-mapping switch (not in
  `user_logs`) or an in-place mapping edit (items are rewritten, so old mappings are read as they are today).
- **Wire**: a NEW row gets `new_until` = `NO_EXPIRY` (2099-12-31T23:59:59+08:00) — the apps draw while now is before it,
  so a later expiry rule needs no app change. Every other row is byte-identical. Big board 328+ and freezer 58+ draw a
  red photo frame + "★ NEW" tag; older apps ignore the key; the small board has no product grid (no change there). A
  failure (e.g. the deploy gap before the table exists) serves the menu with no badge.
- **A freezer learns of a mapping edit from `SmartFreezerCatalogPush`**, which selects freezers by `machine_type`
  (2026-11-16). It used to select model "Smart Vend", which no freezer has (all are "SCF 338"), so a planogram edit
  reached a freezer only at its next reconnect or reboot (bench 2009). `PushMappingMenuSync`'s own job stays vending-only;
  a PRODUCT change (price, name, photo: `scheduleForProducts`) also paces a `menu_auto` re-read to active freezers
  carrying it (2026-12-05, `nudgeFreezersOn`).
Regression coverage: `tests/Feature/NewSkuBadgeTest.php`, `tests/Feature/NewSkuBackfillTest.php`.

## Dashboard stock totals: claw slots 50–59 are a vending-machine rule

`SaveVendChannelsJson` writes `vends.vend_channel_totals_json` (the Operation Dashboard's "Stock Balance Qty" qty / capacity,
balance %, sales gap) and leaves out channel codes 50–59, the claw slots, **on vending machines only**. On a Smart Freezer
51–56 is basket 5 (2026-12-09: 50001 read 338/324 when its 29 SKUs held 384); chiller codes are 101–599. A SKU-stocked
machine (`Vend::isSkuStocked()`) counts every active channel. Regression coverage: `tests/Feature/VendChannelTotalsClawTest.php`.

## Freezer stock cap: the kiosk never sells more than mark1 counts

Brian, 2026-11-21 (50001 #222: mark1's ledger held 1 Samanco, the kiosk sold 2, the customer found 1). Two halves:
- **The ledger remembers a shortfall.** `FreezerStockLedger::sale()` never takes the count below 0; when a TRADE asks for
  more than the count holds it records the gap on the sale (`meta_json.stock_short`, product => units). A later correction
  (AI charge or a person's Adjust Qty) pays that off first (`applyMovement`, cumulative `meta_json.stock_applied`), so
  adjusting such a sale to what was really taken no longer puts back stock the count never took. A sale with no shortfall
  moves exactly as before. `audit.stock_moved` stays against the TRADE, so `unitsOut()` and `freezer:rebuild-stock` (the
  last Stock In's count minus each sale's final units) are unchanged.
- **The menu carries the count.** For a freezer listed in `smart_freezer.stock_cap.vends` (`FREEZER_STOCK_CAP_VENDS`,
  default `*`; empty = off everywhere with no app update) `/menu` rows carry `stock` = the SKU's active slots' qty; a
  product with no stock row carries no key (no cap rather than "Sold out"). Freezer app 59+ greys a product at 0 ("Sold
  out"), stops "+" at the count, trims an open cart when a refresh lowers it, takes its own paid units off at once, and
  ignores the cap in Testing Mode. Every ledger change (sale, Stock In / undo, correction, a manual qty edit through
  `ChannelQtyAdjuster`) has the freezer re-read `/menu` (`FreezerStockLedger::nudgeMenu`: `NudgeFreezerMenu` on the
  `default` queue, `nudge_delay_seconds` 15, once per freezer per window).
- **Our AI** (freezer-ai) reads `stock_short` from its export and never auto-accepts such a sale ("paid for more than was
  in stock").
Regression coverage: `tests/Feature/FreezerStockLedgerTest.php`.
- **Staff set a basket from AI Recognition's Adjust Qty pop-up** (Brian, 2026-12-01: the video shows the customer give up
  because the basket is already empty). The pop-up's "Machine stock" section (`FreezerRecognitionStock`, permission
  `charge ai-recognition`) writes through `ChannelQtyAdjuster` like Setting/Edit's Stock Qty, source `ai_recognition`.
  **A basket set together with a count is applied AFTER the count**: the count moves the ledger by its difference, and
  the usual case (paid 1, took nothing) puts that unit BACK, so a basket zeroed first would end at 1. The figure the
  person saw is checked before the count (a moved basket refuses the whole save, nothing charged), then each basket takes
  it. A basket saved on its own ("Save stock only") is re-sent with a later count from the same pop-up for the same
  reason. A charge that failed applies no basket. Regression coverage: `tests/Feature/FreezerSaleCorrectionTest.php`.

## Freezer passcode: the technician pad's code, per operator

Brian, 2026-12-02: the 4-digit code behind a freezer's 9 corner taps is set per operator on **Operator → Edit → Freezer
Passcode**, shown and accepted only for an operator with an active smart freezer (Brian, 2026-12-03; its own save, never the operator form, whose payload is mass-assigned from several screens).
`App\Services\Freezer\FreezerPasscodes` is the only reader and writer of `freezer_passcodes` (every code ever set, newest =
current, `code` encrypted AND hidden) and `freezer_passcode_states` (which version a freezer says it holds).

- **The freezer asks** (app 64+, `POST /api/v1/vends/{code}/passcode`, `device.signed`, `{"held": version|null}`): the answer
  carries the code only when the held version is not the current one. Its second check-in, after saving, is what counts as
  received. The `FREEZERPASSCODE` frame is only a nudge: **never put a code on the broker**, which is plain.
- **No code set answers `version: null` and never clears one**: a freezer keeps the last code it received, and one moved to
  an operator with no code keeps the old one. An `operator_id` change on a freezer nudges it (AppServiceProvider).
- **Show the held code, not just current + previous**: offline across two changes a freezer takes neither. Shown on Operator
  → Edit and, for the person at the freezer, by the "Freezer Passcode" button (`FreezerPasscodeButton.vue`, fetched on the
  press) on Setting/Edit only (`GET /vends/{vend}/freezer-passcode`, `update machine-settings`; taken off the ops job
  pages, Brian 2026-12-03). A code must never enter `OperatorResource`, which every role's dropdowns carry.
- **Smart freezers only** (Brian, 2026-12-03: "not yet" for vending machines, planned later): the button is hidden and
  its route refuses any other machine type.
- **The default passcode is 9134** (Brian, 2026-12-03; `FreezerPasscodes::DEFAULT_CODE`): built into every freezer app, it
  opens a freezer that has not received an operator code and is shown as such. Never sent; it changes only with the app.
- `version` is a ULID, not the row id, so a freezer moved between servers never mistakes another server's code for this one's.
- Too easy (four equal digits, a straight run) is refused. Limit: freezers still share one signing key (no `private_key`), so
  whoever has it can ask for a code. Regression coverage: `tests/Feature/FreezerPasscodeTest.php`.

## Freezer menu picture: the shop page, drawn by the freezer after each mapping push

Brian, 2026-12-11 ("take a screenshot of the Smart Freezer menu page whenever you have pushed the product mapping").
Setting/Edit shows, under the basket planogram and above Site, the freezer's own picture of its shop page
(`Components/SmartFreezer/FreezerMenuScreenshot.vue`, "Menu on the freezer"). `App\Services\Screenshot\FreezerMenuScreenshots`
is the one rule and the only writer of `freezer_menu_screenshots` (one row per freezer, replaced with its file).
- **Not View Screen.** The glass nearly always shows the welcome page, so nothing is copied off it: on a signed
  `MENUSHOT` frame (`maxEdge` 1280, `quality` 70) freezer app 70+ re-reads `/menu`, waits until nobody uses it (up to
  10 min), draws its shop page OFF SCREEN with an empty cart (the customer's screen never changes; the toolbar bear is
  left out) and posts the JPEG to `POST /api/v1/vends/{code}/menu-screenshot` (`device.signed`, raw body).
- **When**: 60 s after the LAST planogram push (`SmartFreezerCatalogPush::pushQuery`), switch to another mapping
  (`Vend`'s `updated` hook: Setting/Edit, Stock In's Implement New Mapping, a scheduled switch; it re-reads the row, which
  may have been loaded slim) or product change (`PushMappingMenuSync::nudgeFreezersOn`) to that freezer (`RequestFreezerMenuScreenshot`, debounced on a cache due
  time), and on "Refresh" (`OPERATE_MIDDLEWARE`, 20 s cooldown). Never the stock re-reads after a sale.
- **Only when asked**: the upload is refused (409) unless a request is open (30 min), and must be a JPEG/PNG under
  2 MB. No customer data (empty cart), so it is kept apart from the five-picture View Screen history; still private and
  served only through `vends.menu-screenshot.image` (operator-scoped `{vend}`, `read machine-settings`).
- **Inert below app 70** (`smart_freezer.menu_screenshot.min_app`, `FREEZER_MENU_SCREENSHOT_MIN_APP`); the card says
  which app the freezer runs. `FREEZER_MENU_SCREENSHOT=false` stops the automatic requests. Freezers still share one
  signing key, so the key's holder could replace a picture while a request is open — staff-only display, accepted.
Regression coverage: `tests/Feature/FreezerMenuScreenshotTest.php`.

## Look-alike groups: packs a freezer camera cannot tell apart

Brian, 2026-11-29 (Zijia's modelling team: Kit Kat / Pistachio Kunafa eclair, Citron Yuzu / White Chocolate Velvet look
the same on their camera). Both AIs name a product by the basket the hand went into, so two look-alikes in one basket
read as either. `App\Services\SmartFreezer\LookalikeGroups` is the one rule and the only writer of
`product_lookalike_groups` + `products.lookalike_group_id` (not fillable: the product form can never write it).
- **Groups, not pairs** (Brian: more than two SKUs can look alike). A product sits in at most one group; an emptied
  group is deleted. **Managed on its own tab, Products → Look-alike Groups** (`/products/lookalike-groups`, Brian
  2026-11-30: the group is what staff manage): one card per group with every member's top-down AI training photo
  side by side (`trainingPhotos`, else the product photo), new group (name + ≥ 2 products), add by search (a product
  already in another group moves, after the page asks; inactive SKUs are offered too, active first, and Suggest
  compares them: a new SKU is trained with Zijia and grouped before it goes live — the flagged eclairs were inactive), take out, rename, delete; view `read products`, change
  `update products`, JSON answering the fresh list. Each card also lists the active freezer mappings where members sit
  too close (`LookalikeGroupOverview`, viewer's mapping + machine scopes). The Products column and Product → Edit only
  SHOW the group and link to the tab: one place edits it.
- **Warn, never block.** The freezer basket editor (`SmartFreezerLayout.vue`, same rule in JS) shows a red banner for
  two members in one basket, amber for baskets sharing an edge (1-2-3 down the left, 4-5-6 down the right, so 1↔4,
  2↔5, 3↔6), "Looks like …" tags on the cells, and asks before such a Bind. Ops may have no other place.
- **Suggest with Claude** (on the tab; Brian: SKUs are added rarely, so no model of our own is trained for this).
  `LookalikeSuggester` sends one photo per active product with a Zijia training application (its first `high`
  top-down photo, else the pack shot), shrunk to 256 px as the camera sees it, plus the saved groups; Claude
  (`smart_freezer.lookalike`, Opus 5.5, server-side fallback) answers groups as JSON. Queued (`SuggestLookalikeGroups`,
  `low`, one try, answer in cache `lookalike-suggest` for a day, one run at a time); nothing is saved until a person
  presses Apply on a group (`applySuggestion`: joins the group a member is already in, else a new group, "Name (2)"
  when the name is taken). Needs `admin-access products` too, because the job reads every operator's products.
- The group list follows the viewer's product scope (`ProductOwners`): a group with none of their products is hidden.
Regression coverage: `tests/Feature/ProductLookalikeGroupTest.php`.

## Smart Freezer job items created since 2026-12-03: baskets, one page, confirm card

Daniel + Brian's call 2026-12-03 and Brian's written answers that day. `ops_job_items.stock_in_flow` = `one_page`, set once
in `createOpsJobItem` for a Smart Freezer (`OpsJobItem::stockInFlowFor`); **no backfill**: a freezer item created before it
(NULL) and every CityBox chiller item keep the per-SKU steps of the next section, untouched. A change to one flow must not
leak into the other (`usesOnePageStockIn()` on the server, `onePage` in `EditItem.vue`).
- **Basket = series**: `App\Support\FreezerBasket` (first digit of the code: 11–16 = the 10 series). The page draws each basket
  as one box (`BasketHead.vue`, colours in `utils/freezerBaskets.js`; ticked = purple for every basket since 2026-12-04, solid head in the border's shade, unticked = grey, Brian 2026-12-03), in channel order; no Driver tasks column, no Pick last.
- **One tick per basket** = stock-take AND remove expired/defect for every SKU in it (`FreezerStockTake::setBasketTasks`,
  `POST /ops-jobs/items/{id}/driver-tasks/basket`; Planner while Pending, the driver adds a basket on site once Picked and may
  take off only those). The per-SKU routes refuse a one-page item. A SKU added to a ticked basket joins it. Target: a third of
  the baskets, rounded up.
- **The due row is ticked when the item is made** (Brian, 2026-12-03; `Freezer\FreezerRowRotation`): 20s & 50s, 30s & 60s, 10s & 40s.
  Nothing stores whose turn it is: the due row is the one uncounted the longest, read from the confirmed counts still in the
  database, so a deleted, cancelled or unticked row stays due. A row ticked on another unfinished job dated today or later
  waits; a row half counted is still due. Ticked again when a Stock Action comes off, never after the office unticked it. The
  ticks are the office's (a driver cannot take them off) and wear a "Selected by system" badge (`isSystemTicked`). Each head shows the basket's last whole count (`lastCounted`; a changed SKU keeps it).
  Tests: `FreezerRowRotationTest`.
- **Picked**: the count (Stock-Take Qty, Removed) sits beside Stock In for ticked baskets only, shut until the before photo and
  Open Door; no confirmed card, no Total adj., no Freezer Inventory Count and no after-photo box on the page.
- **Stock In opens the confirm card** (`StockInConfirmCard.vue`: Freezer Inventory Count per SKU, after photo, final confirm).
  `OnePageStockIn`: the after photo is required (server too), then the count (`FreezerStockTake::confirmLocked`), the refill and
  the status move in ONE transaction; a sale since the page loaded refuses all of it. Undo Stock In puts the count back as well.
- **Statuses: 1 Pending, 2 Picked, 3 Stock In, 4 Verified** on freezers and vending (Brian: Stock Take merged into Stock In). A
  chiller, and a freezer item from before, still has Stock Take and 4 Stock In / 5 Verified (`keepsStockTakeStatus`).
- **One photo button on a phone** (`CameraOrGalleryButton.vue`, freezer restock photos only): Take photo / Choose from gallery.
  Two hidden inputs, because an images-only input on Android Chrome has no camera. Chillers keep the two tiles.
- **Implement New Mapping is drawn in the NEW mapping's places** (Brian, 2026-12-08, 50001 job item 36418). A staying SKU's
  row keeps its OLD code until Stock In and an arriving one may sit on a placeholder (negative code), so grouping by the
  stored code put lines in the wrong baskets. `utils/skuSwapPlaces.js` gives each line its `place` (staying SKU = its new
  code with an amber "was #old" chip, arriving = its staged code, leaving = where it is now); the page groups, sorts, numbers
  and colours by `place`. Display only: saves, Stock In and the ledger still send the stored `code`. Freezer and chiller alike.
Tests: `FreezerOnePageStockInTest`, `SkuStockIdentityTest` (changeover page places).

## Smart Freezer planogram: two SKUs in one physical slot

Brian + Daniel 2026-12-03. Two NEIGHBOURING divisions (codes) may share one physical slot, `up_down` or `left_right`; any
basket may (needed in 1 and 4). **How many physical slots** (Brian, 2026-12-04; he calls a physical slot a "division"; 5 since
2026-12-07, his partner's call): up to **5** while nothing is shared, up to **3** once any slot holds two SKUs, and a shared
slot holds exactly two. So 4 or 5 slots never share (the editor's Share slot is off there, even a join), a 4th slot cannot be
added beside a pair, a pair cannot be split when that makes a 4th slot beside another pair, and the most SKUs in a basket is 6 (three pairs). `FreezerBasketLayout::
breaksSlotRule()` is the rule (JS `slotRoom()`); the arranger refuses a breaking basket, the page save refuses only a basket
it CHANGES (an older layout still saves), and the editor's Divisions stepper counts physical slots. A stored layout that
breaks it still reads and draws, with a red note in the editor. Codes still run 11, 12, 13 … (letters are
impossible: the freezer app drops a slot that is not a number). `App\Support\FreezerBasketLayout` is the one reader/writer of
`product_mappings.basket_layout_json` (`groups: [{from, to, split, since}]`, absent = as before) and of the drawn geometry
(`cells()`); JS twin `utils/freezerSlots.js`.
- **Editor**: every change of a basket's shape (add / remove / move / share / badge) is one request, saved at once —
  `POST /product-mappings/{id}/baskets/arrange`, `Freezer\BasketArranger`. Later codes renumber; a SKU takes its Real Capacity
  with it (halved when it starts sharing, doubled when it stops). `baskets/reorder` stays for an old open page only.
- **One word on screen: "division"** (Brian, 2026-12-08: "Product Edit says slot, the mapping says division, then no one
  knows which controls which"). The editor's Divisions stepper, Product → Edit's "Pieces per division" (3 / 4 / 5 divisions),
  Share division, Real Capacity, the counters and server messages all say division (zh 分隔, id sekat). Counters say
  ":count of :total bound" with no noun: they count codes, and a shared division holds two. "Slot" in code and column names
  stays; Happy Hour time slots, Grab and vending keep their own words.
- **Capacity default**: Product → Edit carries one figure per basket width (Daniel, 2026-12-07; his example 20 / 14 / 10):
  `freezer_slot_qty` for a basket of up to 3 physical slots, `freezer_slot_qty_4` and `freezer_slot_qty_5` for 4 and 5 (blank =
  the 3 figure; `Product::freezerSlotQtyFor`, JS `freezerSlotQtyFor`). **0 on the 4 or 5 figure = "No"** (Brian, 2026-12-08: a pack too wide for that basket's divisions): the
  form shows a "No" link, then a No box with Undo (Brian: the screen just says "No"), the list says No, the default capacity there is 0, and the planogram
  editor warns (red "No" banner naming the products + a "No" chip on the tile; `Product::fitsFreezerBasket`, JS `tooWideFor`). A warning, never
  a block. The 3 figure still refuses 0.
- **Total qty** (Brian, 2026-12-08): the editor's header shows the pieces the freezer holds when full (each division's Real
  Capacity, else its Default; "n not counted" for divisions at 0 that are not "No") and each basket head its own "· n pcs".
  Derived in the page only.
- **Product picker** (Brian, 2026-12-08): a freezer mapping offers only ACTIVE products of the mapping's operator
  (`ProductOwners::of`: own + HIPL's for the group), in the tiles' 11 px text. Vending and chiller mappings keep their lists. Then half in baskets 1 and 4, half again in a shared slot
  (20 → 10 → 5); a shared slot only exists in a basket of up to 3, so it always halves the 3 figure. A basket's slot count
  changing (arrange) re-syncs the freezers, so their capacity follows. A typed Real Capacity is never rescaled for a width change.
- **Freezer app 65+** reads `/menu` `slot_split` + `slot_place` (`up`/`down`/`left`/`right`), sent only on shared rows. An older
  app draws the pair side by side: **do not share a slot on a machine before it runs 65.**
- **AI**: both cameras look from the far side, so the picture is the planogram turned half round: section 1 at the right, "up"
  (far from the customer) LOWER in the picture. Claude's `SectionMap` and HappyIce AI (`freezer-ai` `refs.split_boxes`, export key
  `basket_groups`) read the groups that existed at the session (`since`, `FreezerBasketLayout::at`).
Tests: `FreezerBasketLayoutTest`, `FreezerBasketArrangeTest`.

## CityBox chiller, and Smart Freezer items created before 2026-12-03: Driver tasks (stock-take + expired/defect)

Daniel's spec v8 (2026-11-28, `docs/smart-freezer-job/`), Brian's answers 2026-11-29. `App\Services\Freezer\FreezerStockTake`
is the only writer of the task ticks (`ops_job_item_channels.task_stock_take` / `task_check_expired`), the
`stocktake_*` columns, `ops_job_items.stocktake_confirmed_*` and `stock_loss_records`. Smart Freezer **and CityBox
chiller** items with NO Stock Action (`Vend::isSkuStocked()`; chillers since 2026-12-02, Brian: "stock take enabled in
both Smart Freezer and the City Box"); vending machines are untouched, and setting a Stock Action (item or job) clears
the ticks. On a chiller the same service runs with two differences: Open Door = an opened row in
`citybox_door_open_logs` since the pick (any page: item, job, Settings — `doorOpened()`), and the confirmed count is
set in OUR ledger only (`ChillerStockLedger`; a door-open "B" frame only seeds, never overwrites it) and reaches
CityBox with the Stock In push, which sends the page's live qty + refill (`RestockVisitService::submitCount`). No
freezer menu nudge for a chiller.
- **Pending:** a Planner (`update ops-job-driver-tasks`: superadmin, admin, supervisor, operator_admin,
  operator_supervisor) ticks per SKU on the item page, saved at once; pickers and drivers see them read-only. A Pending
  freezer item shows no photo boxes. Ticks change no pick figure.
- **Stock-take SKUs are picked last** (Brian, 2026-12-02, job 61200: so they sit on top for the count on site): while
  the item is Pending, its rows ticked "Stock-take & New in first" sit in a bottom section "Pick last · Stock-take"
  on the item page (`EditItem.vue` `loadingData`, `pickLastIds`), each part in channel order. Read from the saved ticks
  at load, so a row does not jump while the office ticks; it moves on the next load. The job page's pick list is not
  reordered.
- **Picked, with ticks: the stock-take list replaces the Stock In table at once** (Brian, 2026-12-01, changing the
  spec's "before Open Door nothing changes"): Stock In table, capped-qty buttons, attachments and the Stock In button
  stay hidden until Confirm; with no tick the page is unchanged. Its boxes stay shut ("Take the before photo, then Open
  Door" / "Open Door first") until Open Door (an `ok` ops-job `unlock` on that freezer since `picked_at`, or the
  driver's "Door already open?" link); until then Site details show, after it only the
  ticked SKUs do. Back and Undo Picked stay all the way to Confirm (Brian, 2026-12-03). Stock-Take Qty is a dropdown prefilled with the
  live qty (0 … the larger of qty and capacity + 10, Brian 2026-12-04: same format as Removed and Stock In); Removed starts at 0 (Brian, 2026-12-02: no "?" to pick first; the server still refuses an empty value). A SKU ticked only for Chk Expired/defect shows the count too
  (Brian, 2026-12-02, job 61159: CC-02 read 0 with expired packs in the basket, so Removed offered only 0), prefilled
  and sent only when changed; a changed count is a COUNT_DIFF row like any other. Removed offers up to the count + 2 (Brian, 2026-12-02: "Allow 2 more qty from the current qty"); removing more than the count sends the count as the removed number (the packs were there), so the SKU ends at 0 — the server still refuses removed > counted. Confirm (assigned driver or `update operations`) sets each SKU to
  counted − removed in `vend_channels.qty` (the freezer's ledger: it reads `/menu` `stock`, nudged at once), refusing if
  the qty moved since the page loaded. Nothing goes back to the warehouse (no ProductMovement); each change is a
  `vend_channel_qty_adjustments` row (`ops_job_stock_take`) and each non-zero part a loss row (COUNT_DIFF signed,
  EXPIRED_DEFECT negative). Stock In and Undo Picked are refused server-side until confirm / until undo.
- **On site the driver adds SKUs** (Brian, 2026-12-02: "allow onsite staffs to add channels for stock-take and check
  defect"): once Picked and before Confirm, "+ Add SKU to count or check" (`Components/OpsJob/StockTakeAddSkus.vue`,
  `POST /ops-jobs/items/{id}/stock-take/lines`, assigned driver / `update operations` / Planner) switches either task on
  for any SKU of the item, saved at once (`FreezerStockTake::setOnSite`). The office's ticks are locked (only the task
  it left off can be added); a line ticked on site records `task_added_by` / `task_added_at`, shows "Added on site", and
  may be switched off again. An item the office ticked nothing on shows the same button above Stock In, and an on-site
  add makes Stock In wait for the count like an office tick.
- **Undo** (Planner, item still Picked) reverses exactly what moved, marks loss rows `reversed_at`, keeps the ticks.
- **Tick names** (Brian, 2026-12-02): the office column reads "Stock-take & New in first" and "Remove Expired/Defect"
  (the driver's step c badges stay the short "Stock-take" / "Expired/defect"). **Target: every job stock-takes 1/3 of
  the machine's SKUs** — the Pending summary shows "Stock-take target n / ⌈SKUs ÷ 3⌉" (amber until met, green ✓).
- **Last done, beside each tick** (Brian, 2026-12-01, format 2026-12-02): a small chip after the label, "261129 (L2d)" =
  date + days since; only the stock-take chip is coloured, amber at 15–30 days, red over 30 ("n days ago" on hover) = the latest CONFIRMED stock-take that carried
  that tick, on this freezer, at this basket code, for this SKU (`FreezerStockTake::lastDone`, derived, nothing
  stored; an undone stock-take does not count). Blank when never. It starts over when the basket held another SKU on
  a completed visit, or the SKU arrived on the machine again (`vend_product_arrivals`, seed rows excluded).
- **Phone layout** (Brian, 2026-12-01 mobile audit): tick rows 44 px, step c as one card per SKU (photo, − / + count,
  44 px controls, 16 px text so iOS does not zoom), Confirm fixed to the bottom of the screen (the page's scroll
  containers defeat `position: sticky`), after confirm the page scrolls to the Stock In table, and the after-photo box
  waits greyed ("Appears after Stock In") on a Picked item whose stock-take is confirmed. Desktop keeps the table.
- **Restock photos on a phone: Camera and Gallery tiles** (2026-12-02, job 61159): Android Chrome opens an images-only
  file input with no `capture` as the system Photos picker, which has no camera. `StopAttachmentSlot` shows two tiles on
  a touch screen for an images-only slot (Camera = `capture="environment"`, Gallery = none); keep Brian's 2026-11-10
  "camera OR gallery" rule by keeping both, never by dropping `capture` from the Camera tile.
- **"Stock Take" is a shown status, never a stored one** (Brian, 2026-12-02): a Picked item whose stock-take is
  confirmed reads "Stock Take" (`OpsJob::itemStatusName`, used by `OpsJobItemResource.status_name`; violet badge on the
  job page) until Stock In. The database keeps `STATUS_PICKED`, so filters, reports, driver apps and the Undo rules
  are unchanged; never add a status code for it.
- Stock In then adds the refill on the new count as always, and its line `qty` snapshot is the counted figure, so
  `freezer:rebuild-stock` starts from it. A T05 hold decided after the count moves the ledger again; the page only warns.
Regression coverage: `tests/Feature/FreezerStockTakeTest.php` (the spec's worked example).

## Ops job item: sales since the last refill (Stock Out)

Each stop stores, at Stock In, the machine's sales since its previous completed stop (`OpsJobItemSalesWindow`, every
machine kind; chillers recomputed nightly). **Qty = items sold** (Brian, 2026-12-04: a basket of 3 read as 1, so 50001's
stop said 57 for 97 items): `acc_total_count` = each sale's `success_qty`, or its `qty` when the TRADE never came (code
99). The number of sales is `acc_total_txn_count`, shown as "Transactions" on the item page (null on stops not
recomputed since). Every page reading `acc_total_count` (job list, Summary, Operation Dashboard "(qty)") therefore shows
items. Recompute old stops: `ops-jobs:recompute-sales-window --all-types --days=N [--dry-run]`.
Regression coverage: `tests/Feature/OpsJobItemSalesWindowTest.php`.

## Ops job item: current status → next status

Brian, 2026-12-02: the item page header shows two pills instead of the old status badge
(`Components/OpsJob/ItemStatusSteps.vue`): the current status, filled in its colour with its number, then the next one,
dashed, in Brian's wording (Pending → "To Pick goods", Picked → "To Stock Take" or "To Stock In", Stock In → "To
Verify"; Verified has none). **Just those two** — Brian turned down a full timeline with descriptions the same day.
**Numbers** (changed 2026-12-03, Stock Take merged into Stock In): 1 Pending, 2 Picked, 3 Stock In, 4 Verified; an item that still
has Stock Take (a chiller, a freezer item from before) keeps 3 Stock Take, 4 Stock In, 5 Verified
(`OpsJob::itemStatusStep`, `OpsJobItemResource.status_step`, the job page's Channel pop-up badge "2 · Picked"); only an item with
`keepsStockTakeStatus()` and driver tasks (no Stock Action) shows Stock Take. Flagged / Cancelled show
one red pill. The job page's item list shows the same pills stacked (`stacked`, current over next; its row carries
`has_stock_take_step`, and its explicit item column list must keep `stocktake_confirmed_at` or a confirmed count reads
"Picked" there). A new status goes in that component's `STATUS` table and `currentKey`, and in `itemStatusStep`.

## Emptied mappings deactivate themselves 3 days after the last machine left

Brian, 2026-11-21: ops deactivated old mappings by hand once every machine had moved to the upcoming one.
`App\Services\ProductMapping\MappingRetirement` (hourly `product-mappings:retire-emptied --apply`, :23; without
`--apply` it lists) deactivates — never deletes — an ACTIVE mapping that has its own upcoming mapping, no machine
bound in ANY status (an inactive or factory machine still on it has not moved), no machine waiting to move ONTO it
(the "at upcoming stage" rule: the vend's own upcoming, else its mapping's), and whose last machine left
`RETIRE_AFTER_DAYS` (3) ago. "Left" needs proof: `product_mappings.last_machine_left_at`, stamped on every rebind (a
`Vend` `updated` hook for Eloquent saves, and by hand in `bindVends`, whose bulk update fires no event — a new bulk
writer of `vends.product_mapping_id` must call `MappingRetirement::machinesLeft()` too), or the `user_logs` audit
(Vend `product_mapping_id` [from, to], since 2026-07-01). A mapping no machine was seen leaving (a fresh or replicated
copy) is never touched. Each deactivation writes a `user_logs` row (source `mapping-retire`, "Auto: all machines
moved") and clears the Operation Dashboard mapping dropdowns (`OptionCacheBuster::forgetProductMappingOptions`; the
raw update fires no Eloquent event). The Product Mapping list shows "All machines moved · deactivates <date>" under an emptied mapping's Active
badge. Switched on again and left empty, a mapping goes again on the next run (its stamp is old): to keep an empty
mapping, clear its upcoming mapping. Regression coverage: `tests/Feature/ProductMappingRetirementTest.php`.

## Txn, Revenue & Settlement: one sale, three sources, one line

Transactions → **Txn, Revenue & Settlement** (`/vends/txn-revenue-settlement`,
Brian 2026-09-28) follows each sale machine → rail → bank. All rules live in
`App\Services\Sales\TxnRevenueSettlement`; the page only draws them.

- **Revenue is what a RAIL confirms, never the machine's amount.** Card = the
  matched NETS line's `amount_cents` (a retained-credit top-up line is smaller
  than its sale — that is correct); QR = the approved Omise charge; a smart
  freezer's Payrallel (T05) card sale = its intent's `captured_cents` (2026-10-17,
  the open half of audit CARD-01 — no NETS report carries T05). The sale finds its
  intent by vend + TRADE `SFREF` = `card_payment_intents.session_ref` (freezer app
  26+; newest intent per session, card sales on freezers only — `joinT05Intent`):
  captured → Matched (an AI-judged charge can differ from the sale), voided →
  Refunded ("Hold released"), declined / cancelled / error → "No T05 charge",
  anything else → Pending. A sale with no intent keeps the NETS rules (`unbound` →
  Not verifiable). Payrallel's MDR and payout dates are not in mark1, so T05
  revenue counts under "No rate on file" (`unpriced_cents`) with no bank-in. Cash, HID
  and Grab have no rail and stay blank. No figure when the rail returned the
  money (reversal line, `settlement_status` REFUNDED, Omise status 98,
  `is_refunded`) — **except `retained_credit_revend`**, whose money was kept.
- The verdict is ONE SQL expression, `revenueStateSql()`, shared by the grid,
  the Revenue Status filter and the totals. Add a state there, not in Vue.
- **MDR arithmetic reads only `mdr_bps` / `mdr_plus_gst` / `mdr_deducted`** in
  `config('card_settlement.payout_terms')` (`PayoutTerms::mdrCents`), integer
  cents, half-up per line — an ESTIMATE for NETS (the acquirer may round per
  batch). The `mdr` string is a label; keep the two in step by hand. `mdr_deducted`
  false ("full back in") = bank-in is the gross and MDR is billed separately.
  Omise MDR/net are Omise's ACTUAL `fee + fee_vat` / `net` on the charge; the
  Omise transfer date is not tracked, so its Settlement Date is blank.
- Totals group card lines by (terms, amount) and multiply, so they equal the sum
  of the per-line rounding the grid shows. Testing machines are excluded.
- Permission `transactions-revenue-settlement` (read, export): superadmin,
  admin, supervisor. Regression coverage: `tests/Feature/TxnRevenueSettlementTest.php`.

## GST & Reconciliation: the quarter's F5 figures, and what must be in before filing

Transactions → **GST & Reconciliation** (`/accounts`, Brian 2026-12-05; plan `BANK_RECONCILIATION_PLAN_2026-12-03.md`, kept OUT of git on purpose: it carries bank-statement figures).
One page, a quarter picker, tabs GST · Files · Settings, worded for a non-accountant. Phase 1 = the GST figures and the
NETS file check; the bank statement match (Omise live, NETS and T05 receivables) is phase 2 and not built.
- **Quarters are calendar quarters, due the end of the next month** (`GstQuarter`; Q1 Jan–Mar is due 30 Apr).
- **`accounting_day_totals` is the only source of the figures**, rebuilt per day by `DayTotalsBuilder` (its only writer,
  delete + insert) in the rollup recipe (`RollupRebuilder`, so a late TRADE or a NETS sync refreshes it), nightly at
  03:20 for the last 3 days, and by Refresh on the page. Never the basket `revenue` column (GST 0 on baskets): GST is
  worked out from what customers paid. Counted: settled, not refunded, live machine, sale code or basket (`sale`); a
  failed single vend on card or QR whose money was kept (`failed_kept`), unless a later retained-credit sale used it
  (`retained_credit_settles_txn_id`, else it counts twice); manual refunds paid (PayNow, PayPal, e-wallet / bank) on the
  day paid, subtracted. A failed cash vend is out (coins go back); automatic refunds are out (`is_refunded`).
- **A finished day with no totals, or totals made before the day ended, blocks "Ready to file"** (`QuarterReview::daysNotBuilt`;
  2026-12-24: 27 of 84 days were built and the page did not say so). Refresh on the page rebuilds the whole quarter.
- **GST = net × rate ÷ (100 + rate), once per rate on the period's total** (`GstReturn::gstIn`, integer cents, half away
  from zero), never summed from rounded rows: the months may differ from the quarter by a cent, said on the page. Box 1
  = standard-rated before GST, Box 2 zero-rated, Box 3 exempt, Box 6 output tax; Boxes 5 and 7 come from the
  accounting software.
- **Which operator is on our return is a dated rule, never edited** (`operator_gst_terms`: standard + rate, zero_rated,
  exempt, not_our_sale, undecided; a change = a new row from a later date, the same date is refused). Each day takes the
  rule in force that day; no rule = not on the return. An `undecided` operator with sales blocks "Ready to file". An
  operator whose rule changes inside a quarter shows in each list with only that rule's days (XO undecided in October,
  on the return from November). Set on
  the Settings tab, permission `accounting-settings` (superadmin only). Seeded on SG by `accounting:seed-gst-terms
  --apply` (HIPL, HIMD, HIESG, UL-ST, HI-SCF standard 9%; XO, MSW undecided, from 2024-01-01; only operators with no rule).
- **NETS file check** (`NetsFileCoverage`): every day from the first NETS file ever to yesterday needs a synced file.
  A day is missing, not synced, or incomplete when a product group has under a quarter of its 28-day median lines
  (median ≥ 20; 28 Oct 2026 had 32 Scheme Credit/Debit lines against ~1,100–2,200). A person can answer "It is
  complete" (`reconciliation_notes`, kind `nets_day_complete`; undo deletes it). Flags are derived, so a later file
  clears them; notes are a person's answers.
- **A file already in is refused, never stored twice** (`card_settlement_reports.file_sha1`, checked by
  `CardSettlementUpload`, the one way a settlement file enters, used by Card Settlement and the Files tab). Reports
  from before: `card-settlement:backfill-file-hashes --apply`. A report whose every purchase line was a duplicate
  reads "Duplicate file" on Card Settlement and counts nothing.
- **Access**: `bank-reconciliations` (read, update: superadmin, admin), and HIPL users only (the figures are
  HIPL's GST return; any other operator gets 403 even with the permission).
Regression coverage: `tests/Feature/GstReconciliationTest.php`.

## Smart Freezer videos + AI recognition (Zijia)

**The supplier's name never reaches a browser** (Brian, 2026-12-03: freezers may be shared with other operators). Screens,
translations, page keys, URLs and JS file names say "service provider" (服务商 / penyedia layanan); stored or machine text
passes `App\Support\SupplierName::hide`. Code, tables, env, the wire op `zijiaai` and the webhook URLs keep their names
(`config/ziggy.php` leaves the webhooks out of `@routes`). Door videos play OUR copy first; the supplier's link goes only to
an unrestricted (HIPL) viewer when we hold no copy. Files stored before are under `/zijia/` and `zijia-sku` folders until
`smart-freezer:rename-supplier-paths --apply` (copies, never deletes). A changed callback token: the old one goes in
`ZIJIA_SKU_CALLBACK_TOKEN_PREVIOUS` until no open application carries it. Regression coverage: `tests/Feature/SupplierNameTest.php`.

`POST /api/smart-freezer/zijia/videos` (`SmartFreezer\ZijiaVideoWebhookController`)
receives the door-session camera video URLs Zijia's servers push. Static shared
token (`config('smart_freezer.zijia.video_webhook_token')`, env
`ZIJIA_VIDEO_WEBHOOK_TOKEN`; Bearer / `X-Api-Key` / `?token=`), 503 until set.
The payload shape is still not final, so every push is kept whole in
`smart_freezer_videos` (`raw_body` exact bytes, `payload` parsed) and
`App\Services\SmartFreezer\Zijia\ZijiaVideoPush` lifts out imei / device no /
their `tradeId` / OUR session ref / video URLs — tighten THAT class when the
contract is final, nothing else parses the body. Every refusal is logged
(`zijia video push refused`), and nginx logs every request to
`/var/log/nginx/sys.happyice.com.sg-access.log` (query string included — the
token is in it, Zijia cannot send headers). **Their notifier counts a push as
delivered only on a plain-text `SUCCESS` body** — anything else is retried every
few minutes, forever (2026-09-30). Their live push carries their session id as
`orderNo` ("SDK…"); an `orderNo` that is not our SF- ref is taken as the trade id.

Each push opens one `smart_freezer_recognitions` row per door session — `trade_id`
is UNIQUE and the row is made with `createOrFirst`, so concurrent pushes (one per
camera) land on ONE row, and a later push fills in the freezer if an earlier one
could not name it (`FreezerRecognitionService`, 2026-09-27): **open** (the freezer is named by
`FreezerDeviceResolver` — our session ref, else the IMEI / device no each freezer
reports in its own status snapshot `identity`, so there is no second copy of the
identity) → **submit** to Zijia's algorithm (`ZijiaAlgorithmClient`,
`dynamic.cabinet.add.queue`, videos + the freezer's LIVE planogram products by
`products.barcode`) → **complete** on `POST /api/smart-freezer/zijia/algorithm/notify`
(`cabinet.algorithm.order.result`, MD5-signed envelope) → **evaluate** against the
paid sale (`RecognitionVerdict`: match / took_more / took_less / mixed /
unrecognised). Rules:

- **Requests are signed with our appSecret** (`ZijiaSigner`) — proven live
  2026-09-27; the key printed in their document is rejected. Their callbacks are
  signed with it too (first live results 2026-09-30), so prod runs
  `callback_verification = enforce`: an unsigned or mis-signed callback is refused.
  The verdict is stored as `callback_verified`. The callback also carries an
  undocumented `jsOrderStatus` / `jsOrderStatusName` — the finer reason behind
  `orderStatus` (501 came with 503 商品未上架) — shown by `RecognitionResult::statusLabel()`.
- **A recognition is metered on their side.** Only a `pending` row is ever sent;
  `submit()` claims it (`pending` → `submitting`) so it is never sent twice, and
  saves the proof of the call (`request_id`, status) before anything else. The
  job has one try; a failed row goes back only on request
  (`smart-freezer:zijia-recognition <id> --retry`, `--force` for one stuck in
  `submitting` — its first call may have landed). `auto_submit` is ON in prod
  (`ZIJIA_ALGO_AUTO_SUBMIT=true`, since 2026-10-02; config default off). Every stop records `status_reason` — the row alone
  must explain why nothing happened.
- **An unverified callback** (log mode) may complete a row mark1 sent, but never
  overwrites a verified answer and never creates a row for a trade mark1 did not
  send; the signature is checked on the raw body (`JSON_BIGINT_AS_STRING`).
- **A door session may arrive as several pushes** (one per camera is possible —
  Zijia has not said). Each `smart_freezer_videos` row points at its recognition
  (`smart_freezer_recognition_id`); the submit job waits until the session has
  been quiet for `submit_delay_seconds` (60) since its LAST push, and sends all
  their videos. A camera arriving after the send is kept and logged, not sent. On
  the sync queue driver the job cannot wait and submits at once (re-queueing
  there would recurse).
- **Door tries (freezer app 54+, Brian 2026-11-08): only the try that opened reaches the AI.** When the host answers a
  paid open with a lock timeout, the app tries again, up to five times, each a NEW host order `<SFREF>R<n>` (try 1 is
  the plain ref), and names the one that opened as `SFORD` on the TRADE. Every try still gets a Zijia video push.
  `ZijiaVideoPush` reads `R<n>`: `sessionRef` stays the sale's ref, `tradeId` / `orderRef` is the try's order, `doorTry`
  its number. `FreezerRecognitionService::doorTryNotOpened` keeps a try's row but marks it `skipped` ("Not sent to AI")
  when the sale's `SFORD` names another try, when the freezer reported the session failed with a never-opened reason
  (`unfulfilled_refund.reasons`), or when a later try of the same sale is already in; asked at push time and again at
  send time. A try sent anyway (its push beat everything) is skipped in `evaluate()` and never judges the sale: its
  "nothing taken" would release the sale's card hold. `CardPaymentService` and `RecognitionBadges` ignore skipped rows;
  AI Recognition lists a sale's tries once (the opened try, badged "Door opened on try n", else try 1). Their own trade
  ids (not our pattern) are never skipped. Regression coverage: `tests/Feature/FreezerDoorTryTest.php`.
- **Early order video: mark1 does not wait for the push (Brian, 2026-11-09).** The order mp4 is on Zijia's OSS
  ~1 s after the door closes, but their push reaches us ~5 min 50 s later (26/26 sales on 50001, 333–358 s;
  `apk/smart-freezer/ZIJIA_VIDEO_PUSH_DELAY_2026-11-07.md`). On a freezer TRADE (it lands at door close ±3 s)
  `EarlyOrderVideo::afterTrade` queues `FetchEarlyFreezerVideo` (`default` queue): every 5 s for 90 s it HEADs
  cameras 3 AND 4, built from the machine's own LAST REAL push with the order number swapped for the TRADE's `SFORD`
  (the try that opened), else `SFREF`, and the query (`?door=unopened`) dropped. Both there → both sent at once. One
  there → the other gets `camera_grace_seconds` (10 s, `FREEZER_EARLY_VIDEO_CAMERA_GRACE`; both land within ~1 s when
  both work), then what exists is sent. **No camera is required because the last push had it** — 2026-11-10 a push
  with 50001's flapping camera 4 made the next sale wait 90 s for a file that never came, then the full ~6 min. It
  stores a `smart_freezer_videos` row (`payload.source = mark1_early_fetch`, no `raw_body` — `isEarlyFetch()`) and
  calls `FreezerRecognitionService::open` like a push. Zijia's algorithm accepts it at once, but on 3 of the first 4
  sales (11-09) its RESULT still came only after Zijia's own push — the real cut needs Zijia. The later push lands on the same
  recognition (same trade id): sent already → logged "zijia push confirmed an early-fetched session", or a WARNING
  "zijia push names videos the early fetch did not send" (their naming moved); not sent yet → the push's videos
  are the ones sent (`sendableVideos`). Nothing is guessed: no recent push (14 days) to copy, a link off
  `early_video.hosts`, or no file there in 90 s → nothing stored, the push works exactly as before. Off unless
  `FREEZER_EARLY_VIDEO_VENDS` lists the machine ("50001,50002" or "*"; SG runs "*" since 2026-11-19, Brian: every freezer, future ones too; restart the MQTT subscriber `daemon-808704` after changing it) and `auto_submit` is on; an outbox replay
  (TRADE > 15 min from now) is not looked for. A door that never opened sends no TRADE, so it always waits for
  the push. Regression coverage: `tests/Feature/FreezerEarlyVideoTest.php`.
- **We keep our own copy of every Zijia video** (Brian, 2026-11-09). Their files sit on Zijia's Alibaba OSS (Hangzhou,
  `jishi1.oss-cn-hangzhou.aliyuncs.com`) behind OPEN links with no agreed lifetime. Each push queues `CopyZijiaVideo`
  (`low`, 30 s after the row is stored — a push or an early fetch alike, from `SmartFreezerVideo`'s `created` hook — 4
  tries) and `ZijiaVideoCopier` (only writer of `smart_freezer_video_copies`, one row per
  URL by `url_hash`) downloads each file and stores it PRIVATE on our default disk under `freezer-videos/{vend}/door/`
  — https on `ZIJIA_VIDEO_COPY_HOSTS` only (default `.aliyuncs.com` = any subdomain), no redirects, video content type,
  ≤ `ZIJIA_VIDEO_COPY_MAX_BYTES` (100 MB). The AI is still sent THEIR link. AI Recognition's "▶ Door n · Cam n" links go
  through `/freezer-provider-videos/{video}/{index}` (`read ai-recognition` + operator boundary): a 30-min signed link
  to our copy, else (HIPL viewers only) their link while a HEAD answers 200 (cached `probe_cache_minutes`), else 404. The copy also records the
  file's length (`duration_ms`, ffprobe at copy time, `smart_freezer.clips.ffprobe_bin`), shown as "▶ Door 1 · Cam 3 · 10s"
  like our camera-5 clips; the page does not say whether a copy exists (Brian, 2026-11-09: staff need not know), and it no
  longer shows "n pushes" (an early fetch + their push made every 50001 sale read "2 pushes"). Missed or failed files, and
  copies made before lengths were kept: `smart-freezer:copy-zijia-videos [--days=90] [--apply]`. `ZIJIA_VIDEO_COPY=false`
  stops copying. No prune: these are the evidence behind AI-judged charges. **Camera 5 too** (Brian, 2026-11-28): the
  host records and uploads camera 5 (the customer view) on every sale next to camera 3's file, but Zijia's push names
  cameras 3 and 4 only. `ZijiaVideoCopier::extraUrls` builds it from a pushed link (camera swapped, query dropped;
  `ZIJIA_VIDEO_COPY_EXTRA_CAMERAS`, default `5`, empty = off) and `CopyZijiaVideo` copies it AFTER telling our own AI
  (never throws: a file not there yet only leaves a failed row, retried by Zijia's own push ~6 min later and the
  backfill). It is never in `video_urls`, so no AI ever reads it; AI Recognition lists it as "▶ Door 1 · Cam 5" once
  copied (`extra_videos`, played at the index past the push's own videos). This replaced our APK's own camera-5 door
  clips, which `FREEZER_CLIP_VENDS="2009:3"` has kept off on field units since 2026-11-22 (they cut the host's own
  recording). Regression coverage: `tests/Feature/ZijiaVideoCopyTest.php`.
- **The sale is found by the TRADE's `SFREF`** (freezer APK v20: our txnRef, the
  same string the door-open hands Zijia as `orderNo`) inside
  `vend_transaction_json`, narrowed by the ref's own epoch on the
  `(vend_id, transaction_datetime)` index (`FreezerSaleLocator`). No column on
  vend_transactions, no TRADE-ingest change. The ref's epoch is the BOARD's
  clock, so a miss falls back to OUR clock (`created_at` ± 2 days of the push).
  A result that lands before the TRADE waits; `smart-freezer:zijia-evaluate-pending`
  (every 10 min, last 7 days) judges it once the sale arrives.
- **The verdict moves money and stock only on a T05 hold.** A sale paid on a
  Payrallel (T05) terminal by a freezer on app 26+ is charged when its session's verdict is a
  match, else a person decides (nothing taken included, since 2026-11-21)
  (`CardPaymentService::settleAwaitingAi`, see the Remote card terminals section). Its stock follows
  the AI only once a person accepts its count (Brian, 2026-11-03) or a person releases the hold: the
  TRADE takes off the paid cart, then charging exactly the AI count or a person's own count on Correct
  moves the difference to that basket, or puts it all back when the count is nothing taken and the
  hold is released (`FreezerSaleAudit::stockBasket`,
  `FreezerStockLedger::followCharge`, once, recorded as `meta_json.audit.stock_moved`). Any other
  keyed-in amount or release, a device void and a Testing Mode sale move nothing. Sales audited
  before this: `freezer:apply-ai-stock {vend} --since= [--apply]`.
  NETS and QR sales were charged at the machine and nothing here touches
  them. A paid product the algorithm could
  not have named (no barcode, or a slot with no product) makes the verdict
  `incomplete`, never `took_less` — its "0 taken" is not evidence (a T05 hold then
  waits for a person to key in the charge).
- **A camera that drops while the door is open makes every video incomplete** (Brian, 2026-11-29; 50001 #309,
  #313). Lifting 50001's lid knocked camera 3 off USB, Android's camera server crashed with it, every recording
  stopped, and Zijia's host never reopened the cameras: the videos end as the hand reaches the lid. Zijia answers
  401 (video error / frames lost), and our AI and Claude counted "nothing taken, sure 97%". `CameraDropInSession`
  is the one rule: the freezer app's own camera event (op `camera`, `source` event, "camera N disconnected" or an
  exception other than code 4 = long offline) between the session ref's start − 5 s and the door's close + 10 s
  (no close known: start + 300 s). Such a T05 hold never charges on its own, even on a match, and waits for a
  person at once (`CardPaymentService::PERSON_VIDEO_INCOMPLETE`, no AI suggestion); Claude is not called
  (`ClaudeShadowRecognitionService::VIDEO_INCOMPLETE`, a person's command still sends it); AI Recognition shows
  "Camera N dropped hh:mm:ss · video incomplete" and marks every AI count on the row as not evidence. Since
  2026-11-15 the rule matches exactly the four 401s it explains (#207, #210, #309, #313). An event that reaches
  mark1 late (MQTT down) falls outside the window and is missed. Cause and the Zijia report:
  `apk/smart-freezer/SHORT_VIDEO_AND_LOCK_JAM_50001_2026-11-29.md`. Regression coverage:
  `tests/Feature/FreezerCameraDropTest.php`, `AiGatedCardCaptureTest`, `ClaudeFreezerRecognitionTest`.
- **A lost video gets a camera-3 photo right after the sale** (Brian, 2026-11-29, #321: "check the previous video last scene
  and the screenshot of cam 3 now, and compare whether customer taken or not"). `LostVideoPhoto::consider` runs when a
  session opens and when Zijia's result is not normal; for a smart freezer whose session has a camera drop
  (`CameraDropInSession`) or Zijia's 401 it queues `TakeLostVideoPhoto` once (`delay_seconds` 20 after the session opens).
  The job sends the ordinary `photo` op for camera 3 (`requested_by_name` "HappyIce AI: after lost video #<id>", so the
  Setting/Edit photo history names it), waits while another command is pending, asks again when the camera does not answer
  (`max_photos` 3), and stops once a photo arrived, a NEWER session started on that freezer (the photo would show the next
  customer) or the session is over `max_age_minutes` (60) old. A photo never touches the door and the app allows it
  mid-sale. Nothing here decides money: our own AI (freezer-ai `fast.photo_backup`) reads the photo from its export
  (`after_photo` = the first camera-3 photo after the door closed and before the next session, a person's included),
  compares it with the sale's own first frames (else the previous sale's last scene) and sends a backup answer that always
  goes to a person (model `ph-<date>`). Off: `FREEZER_LOST_VIDEO_PHOTO=false`. Regression coverage:
  `tests/Feature/FreezerLostVideoPhotoTest.php`.
- **`goodsList.sn` is the product's BARCODE** — the 商品条形码 it was modelled with in
  Zijia's portal (vms4.zjoyvd.cn → 商品管理 → 商品申请, or their mini program), which
  their algorithm library stores as `productCode`. It is NOT the 商品编码, even though
  ops type our mark1 code there: proven 2026-09-30 on 50001 — "CC-01" was refused
  ("goodsList入参异常，存在sku商品为null"), its barcode 9726436016148 was accepted and the
  AI answered 1 × 9726436016148, the paid item. Put that barcode in the mark1 product's
  Barcode. ANY `sn` their library lacks rejects the whole request (free: no requestId),
  and a tradeId they refused once is burnt ("订单保存失败" on every resend). Their central
  library (`smart-freezer:zijia-skus`) holds China packs; check it before modelling
  a product that may already exist. **`smart-freezer:zijia-barcode-sync` runs every 30 minutes** (every 3 until Brian's call of 2026-11-04)
  (Brian, 2026-10-05, until Zijia offers an approval callback): for each product on a smart
  freezer's planogram with no barcode it writes the barcode ONLY on a unique exact name match
  (case/punctuation aside) — their library is shared by all their customers and carries no link to
  our product, so a near name ("Cat, Basque Cheesecake Original") or two entries with our name are
  left for a person; an existing barcode is never touched. Each write is a `user_logs` row (`source`
  zijia-sync, "Zijia sync"). **Their search takes our `appId` (2026-12-04) and lists ours alone** (77 of 59k; `ownLibrary()`
  reads it whole, an unknown appId answers an EMPTY list, so empty or halved never counts as removed; only "is this code
  free" searches every customer). **Names are compared against a local copy of it**
  (`ZijiaLibraryMirror`, `zijia_library_skus`, Brian 2026-11-03), not their search, which only
  finds a substring of the exact text sent, so one space or hyphen hid a registered SKU for weeks. The
  copy also links a product on no freezer yet when its name is one product's in the whole table. A
  server with no smart freezer makes no call. **`ZijiaSkuLinks` is the one coverage rule**: a product
  reaches the AI when it is active on the planogram with a barcode their library lists. AI Recognition
  (count per freezer), **SKU Links** (`/ai-recognition/sku-links`: a person confirms a near match; view
  `read ai-recognition`, link `update products`; never links by score, re-checks their live library,
  never replaces a barcode or shares one code between products), Needs Attention (`ai_list`) and the
  08:30 email all read it; the planogram editor marks a product with no barcode. Background and the
  request to Zijia for an exact key: `ZIJIA_SKU_LINKS_2026-11-03.md`. **Barcode first, then the name** (Brian, 2026-11-29: E-02
  "Italian Coffee Tiramisu Eclair" here, "Italian Tiramisu Eclair" in the portal, never linked). Their library
  carries the barcode but never the 商品编码, so the barcode is the only exact key: Product → Edit → AI Training's
  "Barcode for Zijia's portal" box (`ZijiaPlannedBarcode`, `POST /products/{id}/provider-barcode`, `update products`)
  generates one (`{Ymd}NN`, skipping any code a product, application, our library copy or their live library
  holds) or takes a typed one, kept in `products.zijia_planned_barcode` — NEVER `products.barcode`, which goes into
  goodsList, where a code their library lacks rejects the whole sale. Staff type it as 商品条形码 in the portal; each
  sync run first links every product (on a freezer or not) whose planned barcode their library lists
  (`ZijiaBarcodeSync::linkPlanned`: our copy, then their live search; not over another product's barcode =
  `planned_taken`), then runs the name rule for the rest, planned ones included. SKU Links and the 08:30 email say
  "Waiting for Zijia to approve barcode …". Regression coverage: `tests/Feature/ZijiaPlannedBarcodeTest.php`. Regression coverage:
  `tests/Feature/ZijiaSkuLinksTest.php`. **Product approvals land on `POST /api/smart-freezer/zijia/sku/notify`**
  (`ZijiaSkuNotifyController`) in two shapes. (1) Their DOCUMENTED one — 算法服务接口文档 §7
  商品审批回调 (the doc is in Brian's WeChat files, `智佳算法服务接口文档 20260914.md`): plain
  UNSIGNED JSON `{pass, msg, sku:{productCode, skuName, sysSkuId, applicationNo, attach…}}`, sent
  to the `callbackUrl` set on each application (§5 `sys.sku.sync.put`; portal applications may
  have none). No signature exists, so (audit SF-02, 2026-10-17 — an unsigned push could CLEAR any
  freezer product's barcode or plant ANOTHER product's real barcode, and the barcode decides what
  the AI names and so what a T05 hold is charged): **every §7 callback must carry `?token=`
  `ZIJIA_SKU_CALLBACK_TOKEN`, and while that env is unset every callback is REFUSED**
  (`refused_no_token`, listed in the 08:30 health email) and AI Training refuses to Submit
  (`callbackUrl()` carries the token, so an application sent without one could never be decided).
  Even tokened, a change needs our own application (its `applicationNo`) or their public library
  (§8): an approval is applied only when the library files that barcode under THIS product's name
  (the 30-minute crawl's rule; else `library_name_differs`), a rejection only when the library no
  longer lists it (else `still_in_library`); both wait for a person. Product: `attach` /
  `applicationNo` = `products.code`, else a unique exact name among freezer-planogram products.
  (2) The signed envelope we proposed (2026-10-05), signed like the result callback (enforce:
  unsigned changes nothing), matched by 商品编码 = `products.code`. In both, a code shared by
  several products resolves only to the one on a smart freezer's planogram.
  **The product code is the one reference both systems share** (Brian, 2026-12-03): Zijia's `productCode` = our
  `products.barcode` = `goodsList.sn` = the AI answer's `code` (not the portal's 商品编码, which no API returns). An
  application sent with none gets the time it is sent, `YmdHis` (`ZijiaPlannedBarcode::assignTo`), kept on a resend;
  nobody types it (read-only on the form, ignored on save). Submit only
  queues it (`SubmitZijiaSkuApplication`, sends once, waits up to 300 s; state `sending`, 10 min at most). It is
  stopped only for a field §5.2 requires (name, top photo, which is also the package photo …); content is Zijia's to judge. While
  Zijia reviews our application the sync never links that product by name. Zijia, 2026-12-03: the last callback counts,
  `pass` = usable, `status` is not used, a rejected product is corrected by their reviewer (who may also change a portal
  product's name and barcode), not submitted again.
  After each sync `ZijiaSkuLinks::refreshSuggestions` caches "is this the same product in Zijia?" pairs (names compared
  without the trailing size Zijia's reviewer adds, "（65g）"; ≥ 85 %, or ≥ 70 % with the same size; each other's best match
  only), asked on Product → Edit and flagged on Products; a person links. A code keyed in there links at once (`pullPlanned`).
  **What a person sees** (`ZijiaSkuApplication::state()`, Brian 2026-12-03): Draft · No answer (unanswered, or refused without a
  reason: the same number is sent again, after a look in their library, one send at a time) · Error (their reason: fix, new
  number) · Waiting · Approved · Declined (their reviewer corrects it). A `vms4` row is "From Zijia's portal": no control here,
  and it is shown instead of a draft older than it.
  **Smart Freezer AI Training** (Product → Edit, 2026-10-06; `ZijiaSkuApplicationService`, only
  writer of `zijia_sku_applications` + `zijia_sku_application_events`): staff draft a product's
  modelling application (name, barcode, brand, spec, §5.3 category / package type,
  model photos per angle — `high` required), saved to DO Spaces `sys/freezer-sku/{product}`. **No separate package
  photo** (Brian, 2026-12-08, product 1120: the product thumbnail went as it, a drawn picture, and Zijia want photos of the
  real pack): §5.2's required `packageImageUrl` is always the FIRST top-view photo (`packageImageFrom`, set on every save
  and before a send, so an older draft holding the thumbnail sends the top photo); there is no upload for it. Submit
  sends `sys.sku.sync.put` with `applicationNo` (ours, digits), `attach` = products.code and
  `callbackUrl` = our `/sku/notify`. Every exchange is an event (draft, photos, the exact signed
  envelope, their answer, the §7 callback, the barcode outcome) shown as the section's activity
  log. The §7 callback (tokened) finds the application by `applicationNo`; approving the barcode we submitted
  sets it on the product (no library check needed), anything else is library-checked; a rejection
  keeps their `msg`. Submitted = locked, and the same SKU (or a replica whose planned code is in review) takes no new application until
  they decide (`assertNoneUndecided`, 2026-12-03); after a rejection a new one copies the last (new number).
  Permission `update products`. **Naming (the service provider's rule, 2026-12-09; Brian: staff type the normal name):** they want
  Brand + Name + Spec ("EATZ EXPRESS Japanese Chicken Yakiniku with Katsuo Furikake 350g"). Staff type the plain name
  and the spec in its own box; at Submit `nameToSend()` puts the brand in front = the code of the product's operator
  (Brian: "HIPL", "EATZ"; `brandFor()`, skipped when the name already starts with it as a whole word; the `brandName`
  field itself stays 其他/其他) and adds the spec as printed ("350克" → "350g") unless
  the name already says it ("77 G", "77克"; "5g" is not in "15g"), and the application keeps the name sent, because
  their library lists it and the receipt check compares it. The form shows "Sent as: …" live. A blank spec is sent and
  saved as `SPEC_UNKNOWN` (1克) and never put in the name. They also asked for the retail price, but
  `sys.sku.sync.put` has no price field: nothing is sent until they name one.
  The barcode is NEVER set at submit — only on approval. **We block nothing in its
  content** (Brian, 2026-12-02): `missing()` is advice on the page, any barcode is sent (one digit included), and Zijia's
  refusal is put in front of the person (alert + red panel + log). Their library is shared and short codes are taken
  ("1" is 红球). No answer from Zijia (their gateway 504s at ~60 s) is not a refusal: it stays the draft (`submit.no_answer`),
  shown as "Service provider is processing" and locked (2026-12-03). `CheckZijiaSkuReceipt` looks in their library 10 min
  later: found = submitted, absent = "Send again" under the same application number, library down = Send again at 15 min. Meanwhile `smart-freezer:zijia-receipts` (every 5 min, no call when none
  waits) looks for it in their library by exact barcode AND name; found = `submitted` + `library.received` ("Received
  by Zijia, not approved yet"). **Listed is not approved for our own applications** (2026-12-03: both EZ rice products
  were linked while undecided, then rejected): a code whose newest SENT application is undecided or rejected
  (`ZijiaSkuApplication::unapprovedCodes`) is never linked by the sync nor offered on SKU Links; only their callback's
  `pass` or a person sets it. A rejection also closes the vms4 mirror that called it approved (`withdrawRejectedMirrors`,
  each sync). **Never gate on the library's `status`**: Zijia says 0 = not approved, but on 2026-12-03 all 50 of our
  linked products were 0, ones in daily use included, and so were their own `pass: true` callbacks; only older entries are 1.
  **Every photo sent is square (1:1)** (Zijia's rule, 2026-10-09; `ZijiaTrainingPhoto`): PADDED, never
  cropped or stretched (Brian) — white on a photo (JPEG q90), transparent white on a cut-out (PNG/WebP
  with alpha → PNG), EXIF rotation applied first, long side capped at 2048 px, never enlarged. Uploads
  are squared on save (before the DB transaction; original kept under `…/original/`); a link a draft
  starts with (product thumbnail, photos copied from an earlier / vms4 application) is squared on the
  next save and again at submit; one still not square is listed (`missing()['photos.square']`), not refused.
  The folder `sys/freezer-sku/{product}/square/{sha1}` IS the proof (`isSquare()`, no download), so never
  put a file there by any other route. vms4 mirrors stay as Zijia approved them. Prod PHP's
  `max_file_uploads` is 20 and drops extra files silently, so the page caps one save at that
  (`max_files_per_save`). Regression coverage: `tests/Feature/ZijiaTrainingPhotoSquareTest.php`.
  **vms4 mirror** (2026-10-06; `ZijiaLibraryImport`, run by the 30-minute
  `smart-freezer:zijia-barcode-sync` for every smart-freezer planogram product WITH a barcode, and any
  other product whose barcode is in `zijia_library_skus`, so it has photos before it goes on a freezer):
  what a product was approved with in Zijia's vms4 portal is read from their public library by
  barcode and kept as a `source = vms4`, approved application — name, brand, spec, category,
  package type, package + model photos COPIED to DO Spaces `sys/freezer-sku/{product}/vms4/`
  (their link kept only when a copy fails, logged as a warning). Refreshed when their
  `updatedTime` moves (only new photos downloaded); skipped when mark1 itself already has an
  approved application for that barcode. A draft or pending application always stays the
  section's current one. Training happens in mark1 from now on (Brian); vms4 is mirrored. Approved → fills an empty barcode
  (a different existing one is left and reported); rejected / withdrawn → clears a barcode
  equal to theirs (an unsigned §7 one only once their library no longer lists it) (an unknown sn would make Zijia reject the whole session). Every push is
  kept in `zijia_sku_notifications` with its outcome; the ones needing a person are in the
  08:30 health email. The 30-minute crawl stays as the backstop. `modelIdList` is optional ("可以先不用传"):
  empty config sends `[]`, never omits the key.

**Freezer welcome sketches** (Brian, 2026-10-08). The freezer's welcome scene drops a hand-drawn
sketch of each mapped product; mark1 owns them, not the APK. `ProductWelcomeSketchService` is the only
writer of `product_welcome_sketches` (one LIVE row per product) and its album
`product_welcome_sketch_versions` (2026-10-12, Brian: "save to an album to let us shortlist and select"):
every drawing, cut-out, upload and seed is kept as a version; the live row carries a copy of the picked one
(`version_id`) so the menu still reads one row. **A person's Draw (1–4 at once, at most 4 in flight per product)
never replaces the live drawing** — it waits in the album until someone presses Use (`selected_by` /
`selected_at`), except a product with no drawing yet takes the first one that finishes. Automatic draws (new
photo, freezer sweep) still go live, unless the live drawing is curated: seed, upload, or a person's pick.
Product → Edit drives it over JSON (`ProductWelcomeSketchController`: show / regenerate {count} / upload /
versions/{id}/select | shortlist | DELETE) so an unsaved product form is never reloaded. A Draw may carry a
person's **instructions** (2026-10-14, ≤ 1000 chars) — appended after the fixed prompt and ranked above it, kept on
that album entry (`product_welcome_sketch_versions.instructions`); automatic draws never carry any; the live drawing cannot
be deleted, and a file is removed only when no other entry shares its content-hash path. Redraws before
2026-10-12 left their files on Spaces: `products:welcome-sketches --recover [--dry-run]` turns them into
`recovered` album entries (seed art recognised by hash). Served on `/api/vends/{code}/menu` as
`welcome_sketch` — smart mappings only, `?v=` versioned, null = the freezer drops the photo; vending
menus are byte-for-byte unchanged. The Products index shows the live drawing as its Artwork column (`ProductResource.welcome_sketch_url`, the same versioned URL; eager-loaded only there). Beside it, **Smart Freezer AI Photo / Smart Chiller AI Photo** (Brian, 2026-11-04; `ProductAiPhotos`, `Components/Product/AiPhotoCell.vue`) show what each AI holds: the freezer's from its Zijia application, reaching the AI by `ZijiaSkuLinks`' rule; the chiller's from the linked `citybox_products` row. A product on such a machine's live planogram that the AI lacks is marked red. Regression coverage: `tests/Feature/ProductAiPhotosTest.php`. Sources: **seed** (the approved set in
`resources/welcome-sketches/{product code}.webp`, `ProductWelcomeSketchSeeder`, idempotent, never over an
upload; a duplicated code resolves to the freezer-planogram product), **generated** (OpenAI image edit,
`OpenAiSketchGenerator` behind `SketchGenerator`, the photo + three seed sketches as the style;
config `smart_freezer.welcome_sketch`, inert without `OPENAI_API_KEY`), **upload** (Product → Edit →
Freezer Welcome Sketch), and **cutout** — the free fallback when no model key is set or its drawing
fails: rembg (MIT, `RembgCutout`, CLI at `/home/forge/.local/bin/rembg` installed with uv, model in
`/home/forge/.rembg`, ~7 s / 1.2 GB per photo on prod) removes the background and `finishCutout()` trims it:
the product alone, nothing added. A cut-out made only because no key was set is upgraded to a drawn sketch once
`OPENAI_API_KEY` exists (next save / hourly sweep). **Every draft has a transparent background** (Brian,
2026-12-05: the cut-outs came out as a white box and staff had to upload a transparent PNG by hand). Until then
`sticker()` grew a white outline from the alpha mask, and prod's ImageMagick 6 (Ubuntu 20.04) hands that mask
back inverted, so the "outline" filled the whole box. Never separate the alpha channel there again; local
ImageMagick 7 hides the bug. `hasTransparentBackground()` (a corner see-through, < 97 % opaque, judged before the trim)
gates it: a cut-out still on its photo background fails with the reason, and a model drawing on a solid background is
cut out by rembg first, or refused without it. Live cut-outs from before: `products:welcome-sketches --redo-cutouts
[--dry-run]` (automatic reason `cutout_redo`, goes live by itself, never over a person's pick or upload). Prod's
OpenAI key has answered "The model 'gpt-image-1' does not exist" on every draw since at least 2026-11-25, so every
draft there is a cut-out until `WELCOME_SKETCH_MODEL` names a model that key can use. Automatic drawing is queued (`GenerateProductWelcomeSketch`, `low`, one try) when a
product is created with a photo, gets a new photo, or is a freezer product saved without a sketch, and by
the hourly `products:welcome-sketches --missing-freezer` sweep (a product just added to a mapping). Rules:
each paid call happens once (the version's pending → generating claim; redis `retry_after` is shorter than a
generation), a photo already drawn or failed is not re-paid automatically until the photo changes, a
pending/generating version older than 15 min is abandoned, a failed draw never touches the live drawing, and
curated art (seed / upload / a person's pick) is never redrawn automatically. Images are trimmed, ≤ 512 px, transparent WebP under
`sys/products/{id}/welcome-sketch/`. A freezer re-reads `/menu` only on boot or a nudge, so every stored
sketch nudges the active freezers carrying that product (`NudgeFreezerMenu`, 90 s delay, debounced per
freezer). The model prompt forbids text not printed on the product (it invented labels on plain bars,
2026-10-08) and asks for the food as eaten — no separate wrapper/packet beside an ice bar; a container
only when eaten from it (cup, tub, fruit tray) (Brian, 2026-10-08: Magnum/Yakoo/Oukuk came with wrappers). Freezer APK 29+ drops the sketch (`welcome_sketch`), then its built-in drawing, then the
photo. Regression coverage: `tests/Feature/ProductWelcomeSketchTest.php`.

**The AI check of each drawing** (Brian, 2026-11-04; inert without `ANTHROPIC_API_KEY`). Claude cannot draw, so OpenAI stays
the image model; `ClaudeSketchChecker` behind `SketchChecker` compares each finished DRAWN entry (never a cut-out, upload or
seed) with the photo it came from, against `OpenAiSketchGenerator::PROMPT`, so changing the brief changes the check.
`CheckProductWelcomeSketch` (`low`, one try, the pending → checking claim) runs it after the drawing is stored; the answer lands
on the album entry (`check_status` passed / flagged / failed, `check_issues`) and Product → Edit badges it. **Advice only:
nothing reads it to decide what goes live**, so an automatic drawing with a flagged fault still goes live, and a failed check
never touches the drawing. A person's instructions outrank the brief, so what they asked for is not a fault. It uses the official
`anthropic-ai/sdk`, whose own timeout is advisory, so the checker hands it a Guzzle client with one (config
`smart_freezer.welcome_sketch.check_*`). `products:welcome-sketches --check-live [--dry-run]` checks what is already live. Regression
coverage: `tests/Feature/ProductWelcomeSketchCheckTest.php`.

**Happy Hour campaigns** (Brian, 2026-10-09; Machine Management → Happy Hour Campaign, permission
`happy-hour-campaigns`: superadmin, admin, and since the 2026-10-15 sheet sync supervisor and technician).
Audit 2026-10-30: `HAPPY_HOUR_AUDIT_2026-10-30.md` (its nine "fix first" items are in; the rest is listed there).

Operator isolation (2026-10-12): `happy_hour_campaigns.operator_id` is the OWNER (the creator's operator;
backfilled from `created_by`, else HIPL). `OperatorHappyHourCampaignScope` (global) shows an operator-restricted
viewer only its own operator's campaigns — every route, since update / destroy / preview reach them by id. Owner
only, never "has one of my machines": a HIPL campaign may span operators and editing it would re-price theirs.
The page lists only the viewer's machines (and products, through a hand-applied boundary on the raw `vends` join),
and a save never unbinds a machine the viewer cannot see. The overlap check, the minute planner and the Sales
Transactions badge read every campaign (`withoutGlobalScope`). Regression coverage:
`tests/Feature/HappyHourOperatorScopeTest.php`.

What a campaign is:
- A scheduled percentage discount on a smart freezer's slowest movers, one SKU per slot.
- Settings: days, hours, active dates, duration per SKU, how many SKUs take turns, discount %, stock floor %,
  minimum units, price rounding, exclusions, prioritized SKUs, allow below cost, bestseller hold after Stock In. Sales look back (days) only feeds days of cover,
  so the form shows it only for that rule.
- The page's Status column shows the slot running now; clicking a machine chip opens that machine's lineup
  ranked at this moment (`preview?vend_id=`). There is no per-day slot list any more (Brian, 2026-10-11).
- Each Status box also lists what the machine is NOT offering and why (Brian, 2026-10-17: "a better picture of how
  the HH is being run"): every skipped SKU on its own line with a tag and the reason spelled out, no hover (Brian,
  same day) — held top sellers first ("TOP 1 … held till Mon 05:33"), then LOW / N/A / PRICE / COST / NEVER — and
  "n holding top sellers back" under the machine count. Ranked LIVE by
  `HappyHourSkipped` (the ranker now, not the reasons at pick time; a SKU on offer now is never listed), fetched by
  the page after it renders from `/{id}/skipped` (~9 queries per live machine) and cached 60 s per viewer. The reason
  key is `HappyHourCandidate::$excludedCode` (`HappyHourRanker::EXCLUDED_*`, one per rule of `exclusion()`) — a new
  exclusion rule needs its own key, or the page files it under "Other".
- The Campaign column shows Total sales / Total $disc / Total qty / Avg daily qty per VM, last 24 h over last 30 days,
  and "Show graph" opens daily bar charts for a chosen range (default 7 days, `/{id}/stats`) — Brian, 2026-10-16.
  They are an Inertia deferred prop (Brian, 2026-10-30), and every other prop that queries is a closure: the browser's
  follow-up request names `campaignStats` only, and a plain value is computed again on it (the first cut re-ran the
  whole page). A new prop on this page that queries must be a closure too.
  `HappyHourCampaignStats` owns the figures: the campaign's TAGGED sales (`HappyHourSales::dailyTotals`, the slot
  results' rules) on machines the viewer may see; "per VM" = per machine-day on which it ran a slot (cancelled slots
  never ran), so a young campaign is not divided by 30.
- **Related Total Sales** (Daniel, 2026-10-22, `HAPPY_HOUR_UPLIFT_GRAPH_PLAN_2026-10-22.md`: HH is the bridge to the rest
  of the basket): every settled, not-refunded transaction whose HEADER carries `happy_hour_slot_id`, counted WHOLE (header
  amount; dispensed units = a single sale's verdict / a basket's lines with a sale code) —
  single HH sales from `HappyHourSales::dailyTotals` + tagged baskets from `dailyBasketTotals`, the same set Sales
  Transactions lists under the campaign's label. Window and graph figures are cached 5 min (`HappyHourCampaignStats::CACHE_SECONDS`:
  ~2 s each on prod, as `happy_hour_slot_id` has no index). The graph stacks
  HH + the rest on sales, units and units per machine, with a `non_hh_*_pct` line (0–100%); the Campaign column shows
  "Related sales" and "Non-HH %". The related total is clamped to never read below the HH part.
- **Discount given line = discount ÷ the machines' total sales** (Brian, 2026-11-10, replacing 2026-11-07's ÷ Related
  Total Sales): `machine_revenue` = every sale of the machines that ran the campaign, on each date they ran a slot, the
  WHOLE day (Happy Hour or not), by the related total's rules; never below the related total. Daily and window figures
  carry it; the chart's right axis, tooltip and header read it.

`HappyHourPlanner` is the only writer of `happy_hour_slots`. It runs as `happy-hour:run` every minute (in the
background, so it starts on the minute — at midnight it used to wait behind the daily jobs), and once after each
save or delete. **One writer at a time** (audit 2026-10-30): both hold the `happy-hour-plan` lock
(`HappyHourPlanner::exclusively`); before, a save re-planning during a run gave 1358/1371/1372 two slot groups at
once (2026-10-15 21:57). A save or delete writes the campaign and cancels its old slots in ONE transaction (a save
never stands while its old prices run on); `FollowHappyHourCampaignSave` runs right after the response
(`dispatchAfterResponse`, not queued, still signed in — so the ranker reads products unscoped) under the lock: it
cancels again (a slot a run in flight wrote from the old settings goes too), group campaigns follow, the campaign
plans, unbound machines re-read `/parameters`. A pick that meets this campaign's own CANCELLED row for the same
SKU and start takes that row up again (the unique key would otherwise block it for a minute or two). Without the lock in 120 s it runs anyway (a cancel is never lost); the minute run waits 45 s,
then skips that minute. A save re-plans only when how it picks or prices changes — the SKU lists are SETS (sorted
on save; re-ordering the Prioritize list once cancelled 445 live slots on 223 machines). Each step of the run is
isolated (one bad slot never stops the rest), and it also takes back open slots that no longer belong — campaign
paused or deleted, machine left or no longer eligible (`endOrphaned`). Finished slots are totalled last, at most
300 a run. Slots are picked `lead_minutes` ahead across midnight too (the 00:00 slot at 23:58), and Hours To
"23:59" means the end of the day (`windowOn`: the last slot ends at 00:00). The nudge debounce lives exactly
the 5 s delay (it lived 20 s, so a change 5–20 s after a nudge sent none). It:
1. picks each slot's SKU **just in time**, `lead_minutes` (2) before the slot starts, from that machine's live
   stock (Brian, 2026-10-11 — never a whole day ahead): `HappyHourRanker`, default rule highest balance %
   (qty ÷ Real Capacity; unknown capacity last), or days of cover (stock ÷ average daily sales from
   `vend_product_records`, nothing sold = first); a tie goes to the higher qty. The top `sku_count` ("Total
   SKUs") of the ranking AT THAT MOMENT take turns, `skus_per_slot` ("At the same time", Brian 2026-10-12) of
   them together: each slot time takes the best ones that were not in today's last `sku_count − skus_per_slot`
   SKU-slots (`nextInTurn`) — 4 total, 2 at a time runs ranks 1+2, then 3+4, then 1+2 again; with 1 total the
   best SKU of each moment repeats. Each SKU of a group is its own `happy_hour_slots` row (same start, unique
   `(vend_id, starts_at, product_id)`), so sold-out, swap, sale tagging and totals all work per SKU: a SKU that
   stops qualifying as the group starts, or sells out mid-slot, is replaced by the best one not already on offer;
2. freezes each slot's product and both prices (integer cents, Site tier, rounded UP to the step since 2026-10-14 `72f1b9f0cd` — Brian: ceiling, not floor; if rounding up would remove the discount it rounds down; screens advertise the campaign's own %);
   **the step follows the campaign OWNER's currency** (Brian, 2026-10-31; `HappyHourPriceStep`, operator → country →
   `currency_name`): rupiah offers Rp 100 / 500 / 1,000 (stored 10000 / 50000 / 100000), default **Rp 1,000**, so a
   rupiah promo is always whole rupiah (Midtrans QRIS takes no decimals); every other currency keeps 1¢–$1. The request
   and a `saving` hook on `HappyHourCampaign` both normalise a step the currency does not offer to its default, and the
   page shows amounts in the viewer's currency (Rp, no decimals, where the country hides them). Regression coverage:
   `tests/Feature/HappyHourRupiahPriceStepTest.php`.
3. swaps a SKU that no longer qualifies as its slot starts — the old slot is CANCELLED (keeping its id) and the
   replacement is a NEW row, since a board that missed the nudge still sells the old SKU under the old id;
4. ends a slot early when its SKU sells out;
5. records units / takings / discount when the slot closes, from the settled sales TAGGED with it (below).

Exclusion rules:
- The stock floor % applies only where Real Capacity is set; most freezer SKUs have none, which is why minimum
  units exists.
- A promo below the current unit cost is excluded unless the campaign allows it.
- A SKU whose warehouse **Available?** tick is off (`products.is_available`, Product Movement) is excluded while the
  campaign's `skip_unavailable` box is ticked — on by default, existing campaigns included (Brian, 2026-10-16). Like
  every exclusion it applies when a slot picks or swaps its SKU, so a SKU made unavailable mid-slot keeps that slot.
- **Bestseller hold** (Brian, 2026-10-16: "after stock in within X hours, exclude last 7 days top Y bestseller SKU").
  A Stock In fills every SKU, so balance % handed the first slots after a visit to the fast sellers. For
  `bestseller_hold_hours` (X) after the machine's last Stock In, its top `bestseller_hold_count` (Y) SKUs by units
  sold over `bestseller_lookback_days` are left out (`HappyHourRanker::bestsellerHold`); then they rank like any SKU.
  Either number 0 = off (the default, so existing campaigns are unchanged). **Stock In** = an `ops_job_items` row at
  that machine with `completed_at` set (Undo Stock In clears it, so the hold lifts with it), not cancelled, and not
  a goods-out action (`OpsJobItem::AUTO_PICK_STOCK_ACTIONS`: return / on-site adjustment / melted stock). Sales =
  `vend_product_records` up to yesterday, every sale (Happy Hour ones too, Brian), only SKUs the machine holds now
  and that sold ≥ 1; a tie at the cut goes to the higher on-hand qty, then product id. The window accepts 7 or 14
  days (`HappyHourCampaign::BESTSELLER_LOOKBACK_DAYS`); the page offers only 7 for now (Brian: "for now we use 7"),
  so opening 14 is a form field, not a migration. A slot picked before the driver arrives is swapped as it starts;
  a live slot keeps its SKU, like every exclusion.
- **Prioritize** (Brian, 2026-10-16: "sku will be selected for HH on every other hour" — to clear stock, or when a
  supplier funds the discount). `priority_product_ids` on the campaign. Every other slot time of the day (positions
  0, 2, 4 … from the window start; `HappyHourPlanner::isPriorityTime`) offers the machine's prioritized SKUs first,
  taking turns among themselves, and fills the places left from the normal ranking; the slots between run the normal
  ranking WITHOUT them. A machine holding none runs the normal ranking every slot. A prioritized SKU keeps the
  campaign's discount %, rounding and below-cost rule (Brian) and needs a price, but only 1 unit: the stock floor %,
  minimum units, warehouse-availability box and bestseller hold do not apply, and it takes no place in the hold's top
  Y. "Never discount" wins, and the form refuses a SKU on both lists. Each slot records `is_priority`: the normal
  rotation and the priority rotation each look back only at their own slots (`picksFor` / `inTurn`), so priority
  slots in between never make ranks 1+2 run twice; a priority slot's sold-out or starting swap tries the
  prioritized SKUs first. The flag is also the hook for a supplier-claim report (none yet).

Machine groups (Brian, 2026-10-14): "All VM - Big Board" / "All Smart Freezers" (`machine_groups`) are LIVE —
every ACTIVE machine of that kind of the campaign OWNER's operator GROUP that can run Happy Hour now
(`HappyHourEligibility`; the group is `OperatorScope::groupOf` — an HIPL campaign covers HIPL and its siblings
HIMD, UL-ST, LEA, HIESG, XO, MSW, CB, Brian 2026-10-15, reversing 10-14's own-operator-only; any other owner covers
itself; an owner missing from `operators` covers itself), joining as it qualifies (a big board on reaching
315) and leaving when it stops. `HappyHourMachineGroups` is the only writer of `happy_hour_campaign_vend`: it
materialises members there with `via_group` (NULL = picked by hand), on every save and in the minute planner
(`followGroups`, which cancels a leaver's slots and nudges the bear fallback), so every pivot reader keeps
working. **Picked by name beats a group** (Brian, 2026-10-14): a machine another campaign IN FORCE (on, inside
its active dates — `HappyHourCampaign::inForce`) picked by hand leaves every group campaign for as long as that
campaign is in force — the WHOLE machine, whatever the hours (Brian's choice) — and rejoins when it is paused,
ended or deleted; save and delete call `HappyHourPlanner::followGroups` so the handover is immediate, and the
group campaign's row lists it as "2031 → <campaign>". Clashes on save are only equal-priority ones: two
campaigns naming the same machine at overlapping hours, or the same group on two overlapping campaigns whose
owners' operator groups meet (an HIMD group campaign clashes with HIPL's). The form's picker shows hand-picked machines only.
**Exclude machines** (Brian, 2026-10-30): `excluded_vend_ids` on the campaign lists machines its groups leave out —
`HappyHourMachineGroups::members()` drops them, so they never join, now or when they later qualify; excluding one
already in takes it out at the save (its slots cancelled), removing it brings it back. Groups only: a machine picked
by name is never excluded, and the form refuses one on both lists. The form shows the picker only while a group is
ticked (the ticked kinds' eligible machines); an exclusion of a machine the viewer cannot see survives its save, and a
form without the field keeps the list. Two campaigns ticking the same group cannot overlap at all (above), so
excluding is how one machine sits out a group campaign.
Regression coverage: `tests/Feature/HappyHourMachineGroupsTest.php`.

Machines and the freezer:
- One machine, one campaign at a time: overlap is refused on save, and unique `(vend_id, starts_at, product_id)` is the backstop.
- Only freezers reporting `apk_version_code` ≥ `config('happy_hour.min_freezer_apk_version')` (30) get slots.
  An older app would show the full price while mark1 believed in a discount.
- `/menu` rows carry `happy_hour` (smart mappings; that product's open slots in the next 24 h — in practice the
  live one and the next — ISO times with offset, and the slot's `rank` at pick time). With several SKUs at once,
  freezer app 30/31 prices and badges each of them but its welcome Happy Hour page and guess game feature only the
  FIRST promo product in menu order (`indexOfFirst { it.promo != null }`); `rank` is there for it to feature rank 1. The freezer switches on its own clock, and each slot write
  nudges it (`NudgeFreezerMenu`). A cancel deletes a slot under a minute old, so a second save in the same
  minute can re-take that start time (unique per machine).

Vending machines (Brian, 2026-10-12; contract `apk/mark1-apk/UNRELEASED_V315.md`, built on branch
`vending-happy-hour`):
- **Who:** `App\Services\HappyHour\HappyHourEligibility` is the ONE gate (`HappyHourPricing::supports()`
  delegates to it): freezer app ≥ `min_freezer_apk_version` (30), or a vending machine on the BIG board at
  `Vend::reportedApkVersion()` ≥ `min_vending_apk_version` (315), never the ZC-83A small-board family
  (the board the `vending_small` OTA channel claims). Never widen the freezer number to vending.
- **Price:** the ranker prices a vending SKU at what its screen shows — the highest board price
  (`vend_channels.amount`) of its active channels, or the Site tier where the machine follows server
  price and the product has one. The slot records that; `/thumbnails` re-prices each row from its own
  channel price with the campaign's rounding (`HappyHourPricing::channelSlots`).
- **`/thumbnails`** rows gain `welcome_sketch` for eligible machines, and `happy_hour` (`slot_id`, ISO
  `starts_at`/`ends_at`, `price`, `original_price` = that row's price, `discount_pct`, `rank`; `[]` when
  none) only while the machine is in an ACTIVE campaign (`HappyHourCampaign::hasActiveFor`, 2026-10-14):
  APK 316 re-reads this feed on every MQTT reconnect only when it sees the key. Every other machine's
  payload is byte-identical.
- **Nudge:** `NudgeFreezerMenu` sends an eligible vending board the lightweight `HAPPYHOUR` frame
  (`VendJobService::nudgeHappyHourToVend`, re-reads `/thumbnails` JSON only) — never
  TYPESYNCAPICHANNELSLOTLIST, which re-downloads every image. Freezers keep the menu frame.
- **Failsafe — any UI Setting beats Happy Hour, per machine** (`HappyHourPause`; Brian, 2026-10-15,
  widening 10-12's "only while the UI Setting has a live campaign"): a machine with ANY `apk_setting_vend`
  row runs its UI Setting only, whether it joined through a group or was picked by name. A live campaign
  on that UI Setting is only named in the message. The planner gives such a machine no slot, ends a live
  one at the next minute run (cancelled, nudged), and resumes at the NEXT slot once the machine is
  unbound (a slot time that began while paused is not resumed part-way; `happy-hour-paused-at:{vend}`
  cache). The campaign page shows an exclamation icon with the reason on the chip and warns (never
  blocks) in the form. So Happy Hour runs only on machines with no UI Setting (freezers, and big boards
  served the bear by `HappyHourWelcomeFallback` = the HappyIce default UI Setting + bear, Brian's choice).
- **Tagging:** a vending sale is NEVER tagged by price (its own label/bundle/P2 discounts can hit the same
  figure). A 315 touchscreen TRADE carries `"HH": [{"SId": <channel>, "HHId": <slot>}]`; a line is
  tagged only when its channel is named there, the slot is this machine's (and the line's product), and
  the sale is inside the slot ± grace. Malformed entries are ignored; keypad TRADEs carry no `HH`. A
  board-price machine's slot discount is each line's channel price less what it took.
- **A vending basket's items are repriced at tagging** (Brian, 2026-10-16). The TRADE carries ONE `Price` for the
  basket and none per line, so the ingest stores every item at its channel's board price — a promo line too, which
  made a basket's Happy Hour discount $0 and overstated product revenue / GP. `HappyHourSales::repriceVendingBasket`
  rewrites each tagged item to the slot's discount on that channel's price (HappyHourPricing, as `/thumbnails`
  priced it), ONLY when the items then add up to the header's amount; otherwise nothing is guessed (logged).
  The header's `Price` charged failed lines too (2301, 2026-10-16: $2.40 + failed $2.40 = $4.80 kept the dispensed
  unit at $3.40 until then); since 2026-10-21 a failed line is stored at its channel price like any line and repriced
  like any tagged line. Lines stored at 0 before that count in the proof at their channel price — discounted when
  tagged — and a header that leaves them out still proves with them at 0. `planVendingBasketReprice` is the
  one decision (adds_up / reprice / unprovable / none), shared by the tagger and the command.
  Baskets from before the fix: `happy-hour:reprice-vending-baskets [--since=] [--apply]` (re-opens their slots'
  totals, dirties past days).
- **The bear without a UI Setting** (Brian, 2026-10-14; `HappyHourWelcomeFallback`): an eligible big board
  in an ACTIVE Happy Hour campaign with NO UI Setting gets, from `/parameters`, the schema DEFAULTS
  (`ApkSettingParameters::defaults()`) + `enableWelcomeScene = true` instead of the usual 400. It must be
  the complete payload: the APK writes every field it receives, so a partial one would reset the rest.
  When it leaves the campaign, the next fetch gets the defaults with the bear OFF once (cache
  `hh-welcome-fallback:{vend}`), then 400 again. A bound UI Setting always wins. Campaign
  store/update/delete sends TYPESYNCSETTINGSPARAM to its unbound machines so it applies at once.
- **Sketches:** the hourly sweep also draws products on vending machines that SHOW the welcome scene
  (a UI Setting with `enableWelcomeScene` = Bear welcome screen, or served the bear by
  `HappyHourWelcomeFallback`; being on app 315+ alone is NOT enough since 2026-10-14 — the whole fleet
  on 316 would have paid to draw every vending product; active channels only), at most
  `happy_hour.vending_sketch_sweep_limit` (6) new draws a run; freezer products are never held back.
Regression coverage: `tests/Feature/HappyHourVendingTest.php`.

Where the promo price applies:
- An extra unit the AI saw during a slot is valued at the promo price in the AI count suggested to a person (`CardPaymentService::shelfPrices`).
- The freezer's TRADE carries the promo unit price but NOT the slot.
- A refund claim on a tagged line pays back the promo, not the list price (Brian, 2026-10-16,
  RF-261016005): a failed line was stored at 0 then, and the claim fell back to the channel's LIST price.
  `App\Services\Refund\RefundItemPrice` is the one place a refund prices a `vend_transaction_items` row —
  the customer form's candidates, the ticket's items, Items Flagged and Related Transactions all read it. A
  tagged line stored below its channel price is already the charged price (repriced, or a freezer's
  promo) and is kept; otherwise the slot's discount is applied to it. Regression coverage:
  `tests/Feature/RefundHappyHourPriceTest.php`.

Which sales a slot priced (Brian, 2026-10-11): `happy_hour_slot_id` on `vend_transactions` AND
`vend_transaction_items`, written only by `HappyHourSales::tag()`, called from both TRADE ingest paths
(pre-created gateway row and fresh create) once the items exist, never throws — a freezer by price (below), a vending machine by its `HH` list (above).
- A line is the slot's when the same machine sold the slot's product at EXACTLY its promo price within the
  slot ± `happy_hour.sale_grace_seconds` (300; a cart from the last minute is paid after the slot). Price is
  the proof, time only picks between slots. Tagged once, so a later campaign edit never re-attributes a sale.
- "Within the slot" runs to its **planned end** (`happy_hour_slots.planned_ends_at`, 2026-10-30): `ends_at` moves
  earlier when a slot is cancelled, swapped or sold out, but a machine that missed the nudge charges the promo
  until then. Of two slots at that price, the one the sale fell inside wins. A vending line is also inside when
  the moment the TRADE reached mark1 (`created_at`) is: boards stamp TIME on their own clock, ~29 run 1–4.5 min
  ahead, and the `HH` entry is the proof anyway. A vending single sale at or above its list price is never tagged
  (a stale `HH` entry). Readers search `transaction_datetime` with 15 min of clock slack.
- **The list price is frozen with the tag** (`happy_hour_list_price` on the single sale's header / the basket's
  item, 2026-10-30): a freezer's = the slot's price; a vending line's = what `/thumbnails` priced it from (the
  channel's board price on a board-price machine, else the slot's). Every discount reads it first — it used to read
  today's `vend_channels.amount`, so a later price change or re-map rewrote past discounts (212 sales). Lines
  tagged before it: `happy-hour:freeze-list-prices [--apply]` (of the slot's price and the channel's price now,
  the one whose promo was charged).
- A single sale (`is_multiple = 0`) is its header row only — the freezer writes NO item row for it (prod
  2026-10: 15 sales, 6 items). A multiple purchase is tagged per promo item AND on its header ("includes a
  promo unit"; one slot per machine at a time).
- No index and no FK on purpose (INSTANT add on the 4.7M-row table): every reader goes through
  `(vend_id, transaction_datetime)` first — `HappyHourSales::results()` searches the slot ± grace.
- A TRADE tagged after its slot was totalled clears the slot's `units_sold`; the minute run recounts.
- **Happy Hour is a campaign label** (Brian, 2026-10-15): Sales Transactions shows "★ HH 30%" in Campaign Label(s)
  (`HappyHourBadge.vue`; the sale row for a single sale, the item row for a basket), one slot lookup per page.
  `App\Support\Sales\CampaignLabelFilter` is the one definition of a sale's labels: the filter (request key `tag`:
  `all` / `any` = a product label OR Happy Hour / `hh` / `hhc:<campaign id>` / a product tag id-name-slug; `hh:<pct>`
  is no longer offered but still answers bookmarked URLs), its options (`happyHourOptions()`: "★ Happy Hour (all)" first,
  then one "★ <campaign name>" per campaign the viewer's operator owns — Brian, 2026-10-15: the name, not the % — live
  A–Z, then deleted ones that ran slots, "(deleted)") and the "HH n%" wording the grid and both CSV exports + the Excel
  export put in Campaign Labels. Regression coverage:
  `tests/Feature/TransactionIndexHappyHourBadgeTest.php`.
- Forward-only: sales before the column existed are untagged (none had sold at a promo price by 2026-10-11).

A save never errors on a planning hiccup; the minute run catches up. Regression coverage:
`tests/Feature/HappyHourCampaignTest.php`.

**Remote controls: part bulbs and Test lock** (Brian, 2026-11-10; Setting/Edit → Remote controls). Each status tile for a
part that can drop off carries a bulb (`LinkBulb.vue`, `FreezerStatus::link`): green online, red offline, grey "not known
now". Cameras are one tile EACH (Real-Front / Top / Customer View — renamed from Inner / Planar, Brian 2026-11-10), never "2/3 online". Grey is never "offline": every bulb but
the App's goes grey while the machine is off MQTT (`vends.is_online`), and the thermostat and cameras go grey while the Zijia
host is down, because they are read through it. **Test lock** is three ordinary commands run by the page
(`useFreezerControls::runLockTest`): unlock, 3 s, lock, status. The verdict comes from the host's own replies (开锁成功 /
关锁成功, or refused 开锁超时(损坏,锁舌卡住) for a jammed latch) plus the lock state read back (`lockTestVerdict`: ok /
stuck_locked / stuck_open / busy / no_answer / unclear). A lock is sent even after a failed unlock. No new op, no app change;
the three rows show on the command timeline under the user's name.

**Event costume** (Brian, 2026-11-20; Remote controls row, app 59+). Op `costume` `{on: bool}` switches the welcome bear's
event costume: off = the normal bear, on = the costume the app build carries (the art ships in the app, mark1 sends only the
switch). The app reports `eventCostume: {on, name}` in its status (`name` null when the build has none). Not disruptive,
not refused mid-sale. Coverage: `tests/Feature/FreezerRemoteControlTest.php`.

**Advance Control (Vend/Edit) on a freezer** (Brian, 2026-11-10). The freezer app ignores the vending frames `RESET`,
`REBOOTANDROID` and `UPDATELOG` (it logs "unhandled command"), so for a freezer the page hides Restart VMC, Remote Modem and
the APK Logs table, and its Restart APK sends the panel's `restart` op through `FreezerControlService::requestAppRestart`
(`vends.freezer-restart-app`, app 14+, one pending command at a time) and shows the machine's answer: ok, busy (a sale is in
progress) or timeout. The endpoint takes only `restart`, because Advance Control's audience (`read machine-view` and the other
roles on `restartAPK`) is wider than the panel's `update machine-settings`. The old `restart-apk` route sends the same op for
a freezer; `restart-vmc` and `trigger-log-upload` refuse one. Push Products (`TYPESYNCAPICHANNELSLOTLIST`) and the Log
modal (machine events) work on a freezer and stay. Regression coverage: `tests/Feature/FreezerAdvanceControlTest.php`.

**Our own door recordings — camera 5** (Brian, 2026-10-13: "for our own records"). Zijia's push only
ever carries cameras 3 and 4, so the freezer app (v33+, `data/clip/`) records camera 5 itself through
the host's `takeVideo`: from the door unlocking until it closes + 3 s (max 5 min) — not from payment:
the host grabs its cameras for its own order video while the door opens, and on a shared camera ours
gets nothing (bench 2009, 2026-10-13) — shrinks it to
640×360 H.264 and uploads one mp4 per sale to `POST /api/v1/vends/{code}/clips/{SFREF}/{camera}`
(signed like the card rail, raw mp4 body). `FreezerClipStore` is the only writer of
`smart_freezer_clips` — private on Spaces under `freezer-videos/{vend}/`, one row per (machine, session,
camera), a re-upload replaces. **Never put these in `smart_freezer_videos`**: every URL there goes to
Zijia's metered AI. The switch is `GET …/clips/settings` (`smart_freezer.clips`: `FREEZER_CLIP_CAMERA`,
0 = off everywhere, no OTA; `FREEZER_CLIP_VENDS` = "50001" or "2009:3" to narrow / pick a camera); the
freezer re-reads it every 30 min and records nothing until mark1 has answered once. Shown as "▶ Cam 5" in
the Sales Transactions AI Recognition cell and "▶ Ours · Cam 5" on AI Recognition (`FreezerClipLinks`,
by SFREF), played through `/freezer-clips/{clip}` (permission `read ai-recognition` + operator
boundary → a 30-min signed Spaces link). Remote control op `clip` {cameraId, seconds 3–60} (app 33+,
refused mid-sale) records a camera check under `SF-<code>-<epoch>-0`; the panel timeline links it.
Regression coverage: `tests/Feature/FreezerClipTest.php`, `tests/Feature/FreezerRemoteControlTest.php`.

**Camera guard + unfulfilled PayNow refund (Brian, 2026-10-16; freezer app 34+).** Zijia's AI judges a
session from cameras 3 and 4, so a freezer listed in `FREEZER_CAMERA_GUARD_VENDS` (`smart_freezer.camera_guard`,
empty = off; "50001" uses `FREEZER_CAMERA_GUARD_CAMERAS` default 3,4; "50002:3+4" its own) gets
`guard_cameras` on the same `clips/settings` answer (`FreezerCameraGuard`) and asks the host whether they are
online at checkout and again after payment, before the door unlocks. Down (after one 2 s re-look) stops the
sale; a host that does not answer lets it go ahead. Before payment: "technical problem" page, nothing
charged. After payment: a card hold (T05 / NETS) is voided by the freezer's own abort; a PayNow payment is
reported on signed `POST /api/v1/vends/{code}/orders/{orderId}/unfulfilled` {session_ref, amount_cents,
reason} and `FreezerUnfulfilledRefund` refunds it in full via `RefundOmiseJob` (source
`omise_door_not_opened`) — only for reasons that mean the door was never commanded to open (`cameras_down`,
`unlock_authorization_failed`; never `door_open_failed`), only an APPROVE Omise log of this machine with the
same cents, approved within 6 h, with no TRADE and no Zijia video for the session; once per order (cache).
Without this a paid-but-never-opened freezer order was booked as a code-99 sale and never refunded (the freezer
CONFIRMs before unlocking, so the no-dispense refund cannot fire). 404/409/422 = refused for good, logged
"freezer unfulfilled refund refused", the order waits for a person. Coverage:
`tests/Feature/FreezerUnfulfilledRefundTest.php`.

**Live invoice behind the thank-you QR** (Brian, 2026-11-02; freezer app 41+). After the lid closes the
freezer shows a QR to `GET /r/{code}/{SFREF}?s=<sig>` — public, no login, `noindex`, the link's signature is the
authorisation: first 24 hex of HMAC-SHA256(the vend's signing key — `VerifyDeviceSignature::keyFor`, so the fleet
key on every freezer today — `"receipt\n<code>\n<SFREF>"`), computed OFFLINE on the freezer
(`domain/receipt/ReceiptLinks.kt`, pinned byte for byte by both test suites). `FreezerReceipt` owns the page state:
`calculating` (T05 hold waiting for the AI, or its sale still `audit_pending_at`) → `final` (what was CHARGED, itemised
from `FreezerSaleAudit`'s rebuilt items, "Taken extra" / "Not taken – not charged" badges from `meta_json.audit`
basket_paid vs basket_charged, GST-inclusive subtotal/GST) / `nothing` (hold released) / `review` (a person must key
in the charge — `personNeededBecause`) / `not_completed`. PayNow / NETS sales are `final` as soon as the sale exists.
The page polls `/state` and reloads when its version changes. The first valid open is stored in `freezer_receipts`
and checked against that row afterwards, so a key change never breaks a link a customer holds (links never expire).
The heading reads "Tax Invoice" only once the operator's profile (`operators.profile_id` → `profiles`, HIPL → HAPPY
ICE PTE LTD) has `gst_reg_no`; otherwise "Receipt". Customer-facing, so English only. The
bear art (`public/img/freezer-receipt/`) is the freezer APK's own. Regression coverage: `tests/Feature/FreezerReceiptTest.php`.

**Who follows the invoice QR** (Brian, 2026-11-05): `freezer_receipts.first_opened_at` set = scanned (no separate boolean;
a row with it empty only pinned a signature), `final_seen_at` set = the page showed that viewer a decided outcome (`final`,
`nothing`, `not_completed`), `device` = the kind of phone at the first open. The page has no login, so this names a phone,
never a person, and the raw user agent and IP are not stored. `open_count` skips the page's own reload (`?auto=1`, which it
then removes from the address bar); a manual refresh still counts. Link previews, crawlers and scripts are not viewers
(`FreezerReceipt::viewerDevice`). AI Recognition shows it per session ("Invoice QR" column) and as a box on the AI Dashboard:
scan rate over paid sales from app 41 on, Testing Mode left out. Staff scanning on a real purchase still count as customers.
A row opened before 2026-11-05 has no device and no `final_seen_at`, and its `open_count` includes reloads.

**Claude counts beside Zijia — a trial, shadow only** (Brian, 2026-11-13: "instead of we just sending it to Zijia, we
also send a copy to you … store your response and also your cost … compare whether Zijia's one is reliable or yours").
`App\Services\SmartFreezer\Claude\ClaudeShadowRecognitionService` is the only writer of `smart_freezer_claude_recognitions`
(one row per Zijia recognition row). `FreezerRecognitionService::open` calls `schedule()` (never throws), and
`RunClaudeFreezerRecognition` (`low`, one try, the pending → running claim) runs `delay_seconds` (120) later. It reads
the SAME videos Zijia is sent (`sendableVideos`), **cameras 3 and 4 only**, by the camera in Zijia's file name
(`-d1c3-`). A file whose camera cannot be read is left out, so camera 5, which sees faces, is never sent. It reads our
Spaces copy first, else their allowed link. `FfmpegDoorFrames` cuts `frames_per_session` (30) frames a session, split over the cameras that have a video (camera 3 alone gets all 30; 2026-11-13, after #138 lost two of four items at 12 per camera), 576 px
high: the first and last (the baskets before and after) and the rest over the part where something moves (ffmpeg scene
score > `motion_threshold`, padded `motion_pad_ms`; none found = even spread), with camera 3's black fisheye corners
cropped (`crop_width` 0.8, every basket kept on 50001's video, ~20% fewer image tokens). Each camera also gets two **close-ups** of the baskets at full detail, BEFORE (0 s) and AFTER (end) — `closeups.box` crops the basket area (camera 3: 0.15/0.36/0.87/0.80 of the picture, checked on 50001), enlarged to 1568 px wide — because two identical bars lifted together read as one at 576 px (Brian, 2026-11-13, #141). **The shop's rule, and the lid opening** (Brian, 2026-11-14: "anything that left the freezer door is taken"): the system prompt defines taken as anything carried out past the lid edge (named from its section, else unknown), returned only if seen going back into a basket, counted at the moment the hand leaves; and `exit_sheets` adds 3×4 sheets 8 a second of only the lid-opening band (camera 3 box 0.10/0.00/0.90/0.55) over the motion window. Held-back 50, one Opus count: 35 and 33/50 with them, 27/50 without. Sonnet 5.5 on the same setup 19–24/50 (half the price): Opus stays. Without worked examples 30/50. Final (2026-11-14): Opus, one count, stills + close-ups + basket sheets + lid-opening sheets + examples, ≈US$0.17 a session. **Majority of runs** (off since 2026-11-14, `runs` 1; it was 2, `max_runs` 3): each session is counted twice from the same request (the whole request cached, so a repeat reads it at a tenth) and a third time only when the two disagree; the majority wins (`FreezerCount::byMajority`), `answer.runs` keeps every run and `answer.agreed` how many agreed (0 = none, then the most confident run is kept, confidence ≤ 40, needs_review). Only an agreed count with no run in it asking for a person is "sure". Tuning: one count 15–16/20, majority of three 17/20. **Contact sheets** (`sheets`): over the part of each video where something moves (+600 ms), 3×3 grids of small pictures `fps` a second (4), cropped to the baskets and the space above them, at most `max` (8) sheets, sent after every camera's frames — a reach lasts about half a second (#54: two reaches 1.5 s apart, 12 stills caught one). Examples are sent without sheets. **Past sessions get the products they had then**: the barcodes in their Zijia request (`request_payload.goodsList`) and each product's section from the latest refill before the session (`ops_job_item_channels`); a session under a day old also keeps today's planogram. Judged against today's planogram, 5 of the first 8 tuning misses were products since taken off. Tuning (2026-11-13, 20 sessions on 50001 camera 3 only, Zijia's count as truth, script `/tmp/claude-tune/tune.php` on SG): live setup 13/20, + sheets 3/s 14/20, 4/s 15/20; bigger product photos, effort max, 20 frames, a reach log and zoomed frames did not help. **Camera positions, section map, training photos** (Brian, 2026-11-14). `camera_positions.<vend code>` (`CameraPosition`) says how camera 3 was mounted at the session's time: `since`, `rotate` 180 when the video comes upside down (50001 until 2026-11-02; every picture cut from it — stills, close-ups, sheets — is turned upright first, so one set of crop boxes fits) and `baskets` = basket => [left, right, y] in the upright picture, section 1 at the right end (50001 from #102/#109/#111/#128/#141, 50002 from #136). Re-measure after a camera is moved. **Section map** (`CLAUDE_FREEZER_AI_SECTION_MAP`, `SectionMap`): each section's code written on the session's own BEFORE close-up, sent first, split as the session's catalog says. The prompt: a pack's look decides what it is, the section only picks between look-alikes, a pack clearly not its section's product is named by its look with `misplaced_product` + needs_review (drivers misplace stock). **Training photos** (`CLAUDE_FREEZER_AI_REFERENCE_PHOTOS`, `ProductViews`): the product's approved application (pack shot + model photos, every angle, already on Spaces) as one strip of 180 px tiles in place of the single photo (~270 image tokens a product), cached 30 days per photo list. **Unusual behaviour and "Zijia counts, Claude names"** (Brian, 2026-11-15). Claude also reports what a customer did besides taking goods, in `answer.unusual` (kind, second, one sentence; kinds `FreezerCounter::UNUSUAL`: put_back, swapped_product, hidden_item — a pack carried out behind or under another — moved_between_sections, item_put_in, opened_pack); each is a reason and forces needs_review, and AI Recognition shows it as a ⚠ line. `CombinedCount` judges what the two AIs TOGETHER would do with a session, SHADOW ONLY (nothing charges by it): units from Zijia, products from Claude, because on the 19 person-checked sessions Zijia's unit count was right 17 times and Claude's 11 (Claude's misses: 2–3 of one flavour in one grab), while Zijia's misses are flavours. Settle = Zijia matched the order, or Zijia's total equals the paid total and Claude saw exactly the paid products and either one product was paid for or Claude's own split equals the order; anything unusual, a put-back, something not on the freezer, or any other difference = a person. #154 (6 Butterscotch, Zijia 5 + one Black Currant, Claude 4) settles; #123 (a real swap both saw) does not. Shown per row ("Together: would settle / a person") and on the AI Dashboard (settles / judged, and wrong of person-checked). **Claude only when needed** (`CLAUDE_FREEZER_AI_ONLY_WHEN_NEEDED`, Brian 2026-11-15: "minimize the cost and improve the accuracy"): the job waits for Zijia's verdict (a fresh job each minute, at most `wait_for_zijia_minutes` 30, then it counts anyway) and is not called when Zijia matched the paid order — the together rule settles those whatever Claude says (62 of 116 sessions) — marked skipped with `ClaudeShadowRecognitionService::ZIJIA_MATCHED`, read by the together verdict as settle. Cost: about half the calls; lost: Claude's unusual-behaviour check on sessions Zijia matched. The together rule also settles when Claude's count equals the paid order exactly and Zijia saw no more units (8 of 8 right where a person checked; #79, #41). Tested and NOT kept (2026-11-15, six hard sessions #154 #150 #36 #79 #123 + #93 normal, one Opus run each): 8 stills and no basket sheets (−26% a call, lost #79's count), a stock-on-hand hint per product (no gain), effort medium (−7%, lost #79), one worked example instead of two (lost a product). On live sessions the two examples are a 17k-token cache WRITE every call (~US$0.09): the 5-minute cache never hits between sessions. **Worked examples** (`CLAUDE_FREEZER_AI_EXAMPLES` = AI Recognition ids a person checked; `ClaudeWorkedExamples`): up to `max_examples` (2) earlier sessions, the same freezer's first, never the session itself, each with `example_frames` (8) frames, its close-ups and its confirmed count (the person's Adjust Qty, else Zijia's), sent BEFORE the session as one block with a 5-minute cache breakpoint; Claude cannot be trained on our videos, so this is how it learns these cameras. The row's `frames.examples` lists the ids used. `ClaudeFreezerCounter` sends those frames with the freezer's live planogram (name, item code,
sections, a 256 px photo) and **never what was paid** (blind). It uses the official SDK the way `ClaudeSketchChecker`
does: JSON schema, effort `high`, `fallbacks: default` where the model takes one (Haiku 5.5 does not). **The model is picked on AI Recognition** (`ClaudeModelChoice`, permission `update ai-recognition`: superadmin, admin; kept on `settings.claude_freezer_ai_model` with who and when; the options are `smart_freezer.claude_recognition.models`, each shown with about what a session costs), else `CLAUDE_FREEZER_AI_MODEL` (`claude-opus-5-5`). The answer is taken / returned per
product id, plus things not on the freezer, people seen, confidence, needs_review and reasons. `items` keeps the net units per
product; `evaluate()` puts them through `RecognitionVerdict` exactly as Zijia's (the sweep `--evaluate` every 10 min
judges late sales). **Cost:** usage from the API's reply, priced by the model that ANSWERED (a fallback may) from
`smart_freezer.claude_recognition.prices` (US$/M tokens), stored as integer `cost_usd_micros`, shown only through
`ClaudeCostMoney` in the SITE's currency (Brian, 2026-11-13): `CLAUDE_FREEZER_AI_CURRENCY`, else the one currency every
operator on the server shares (IDN → Rp whole rupiah, LSH → S$), else S$ (sys has SGD/MYR/THB operators); rates in
`usd_rates` (SGD 1.29, IDR 18,200, MYR 4.08 on 2026-11-13), a currency with none shows US$. A declined or cut-off call
is failed but its cost is still kept. **Spend never reaches a card**: Brian's Claude Ultra plan gives US$200 of API
credit a month (each grant expires, nothing carries over), Console auto-reload is off, and `monthly_budget_usd` (150)
stops every call, a person's included, once the calendar month's `cost_usd_micros` reach it. **Nothing reads these rows to
charge, release, refund or move stock**: Zijia's verdict alone drives the T05 hold. AI Recognition gives Claude its own
**Claude Verdict** column beside Verification (Brian, 2026-11-13: the verdict against paid, what it saw, same as / differs
from Zijia and from a person's Adjust Qty, confidence, then the call's cost (site currency) and the model on its last line; Adjust Qty stays on Zijia's answer; the column is shown only while `CLAUDE_FREEZER_AI=true`) and a
"Claude vs Zijia (trial)" box on the AI Dashboard (`ClaudeZijiaComparison`: matches paid, right where a person
counted — the person is the truth — same count, cost). Off until `CLAUDE_FREEZER_AI=true` AND `ANTHROPIC_API_KEY`;
`CLAUDE_FREEZER_AI_VENDS` narrows it; `CLAUDE_FREEZER_AI_DAILY_LIMIT` (100) caps automatic calls a day (a person's
command is not capped). `smart-freezer:claude-recognition {id} [--retry]`, `--backfill --days=30 [--vend] [--limit]
[--dry-run]` for past sessions, `--report --days=30 [--details]`, `--accuracy --days=N` (no calls). Every call is billed.
**Evaluation of past sessions** (Brian, 2026-11-13; `ClaudeFreezerEvaluationSeeder`, run by hand only, after the key and the switch:
`[CLAUDE_EVAL_LIMIT=3] php artisan db:seed --class=ClaudeFreezerEvaluationSeeder --force`, `CLAUDE_EVAL_REPORT_ONLY=1` to
report again without calls): every past session Claude has not counted goes through the live path, then
`ClaudeAccuracyEvaluation` reports against the FINAL result: a person's Adjust Qty, else Zijia's count where it matched
what was paid (Zijia is then right by definition, so its accuracy is measured on amended sessions only); sessions with
neither are left out. Cost per correct result = every call's cost (failed ones too) ÷ sessions Claude got right; a CSV of
every session lands in `storage/app/claude-eval/`. On 2026-11-13: 106 past sessions, 17 amended, 53 matched-not-amended. Regression coverage:
`tests/Feature/ClaudeFreezerRecognitionTest.php`.

**Transactions → AI Recognition** (`/ai-recognition`, `FreezerRecognitionController`,
permission `ai-recognition` read: superadmin/admin/supervisor) lists every recognition:
the sale's Order ID and Transaction DateTime first (Brian, 2026-11-03: the reference and the time
shared with Sales Transactions; they lead the sort, date filter and search, and the door session,
when the videos reached us minutes later, stands in only until a sale is matched), machine, Zijia's
order no + our SF ref, the sale's Site and that Site's current RP (the machine's Site until a sale is matched), how
long the result took from when the videos reached us ("Δ 0d 0h 2m"), links to the original videos (Videos Received, with those times; Machine, Site and RP share a column and the list sent to the AI sits under Status, Brian 2026-11-05), and **Verification** (2026-11-03, a user's sketch: Paid For, AI Saw Taken and Verdict vs Paid
merged, `ai_check` on each row): one line per product, photo (name and item code on hover), price (paid, else the
machine's at that moment, "(HH 30%)" under it when Happy Hour priced it), Paid, AI saw, a verdict of ✓ / +n / −n / ?
with its meaning on hover, problems first, and an Adjusted count per line (a dash until a person adjusts) with who and
when below the lines. The columns are fixed widths, so they line up down the page. A released hold's sale of 0 is deleted
by the nightly odd-amount sweep (a Testing Mode sale is kept), so with no sale the lines take Paid from the verdict. Each refund that went back shows its amount, when it was sent and who sent it. Explanations go in hover popups
(`v-tooltip`), not on the page. Barcodes are in Sent to AI, under Status.

**A paid session with no sale still shows the payment** (Brian, 2026-11-04: 50001's lock refused three doors, the rows read
as if nobody paid). The app names a hold's session only in the door-closed capture and sends no TRADE when the door fails,
so the row has no sale and the hold no `session_ref`. `FreezerRecognitionController::holdsWithoutSession` gives each approved
hold with no session to the latest door session started before it (10 min at most, only a row with no sale, never a `-0`
camera check), by time, shown as "Card approved 4.30 · Mastercard" (not a declined card; the release is in Sale / Card charge) and
the door error from the app's `error:BoxVmc` line naming the session, in red ("Door error 17:27:13: LOCK — 1号门锁开锁超时…"),
or "Door did not complete · no error logged" when no line names it (the app's `EventLogReporter` files one line per tag per 2 min,
so 50001's session 7, 29 s after session 6, was never filed). **Any door error shows on its session**, whatever the fault and
with or without a hold (`doorErrors`, `DoorFault`): hover gives the meaning and the legend above the table lists every code.
Zijia has not defined them all; lock, business, storage and power come from their documents and logs, the rest from the name. App 48+ reports each such session with its cart on `POST /api/v1/vends/{code}/sessions/{sessionRef}/failed` (`freezer_failed_sessions`, a record only: no sale, no stock, no money; rows already parked in the freezer's `sale_outbox` too, kept 90 days there). The row then lists the items, Paid = the cart's qty, AI saw / Verdict / Adjusted N/A (the AI's count stays when it did see goods), the error last, and the report's `payment_ref` picks the hold instead of the time. Below 48, or with no report yet,
only the amount is known. T05 only; a PayNow or NETS door failure is not shown. **How the door went** (Brian, 2026-11-12:
"show how many attempts … how long … then the sorry page"; `FreezerDoorTimeline`): app 57+ sends `door` with the report
(`freezer_failed_sessions.door_log`: every try, the host's answers, the rescue's camera reads, the sorry page, timed on the
MACHINE from the first door order), and the row lists it as "+6.7 s Try 1 refused: …" under the door error, with the
hold's approved / released times (mark1's clock, shown apart: 50001 runs ~2 s ahead). Before 57 the tries come from the
app's `error:BoxVmc` line ("after N tries", none = one; that suffix hid the whole line from `DoorFault::fromLog` until
then) and the sorry page is the report's `ended_at`, which the app writes as the page appears.

**AI Recognition is the control panel** (Brian, 2026-11-03: "not only info"). **Adjust Qty** (`FreezerSaleCorrection`, the
one writer; permission `charge ai-recognition`: superadmin, admin and, since 2026-11-07, supervisor (Brian: LiangBao runs Adjust Qty and Refund like Admin); `ai-recognition/{recognition}/correction`) lets a
person set how many of each product left the cabinet. Valued like the AI's own count: the price paid in that sale,
else the machine's price at the door session, Happy Hour included; Testing Mode 20c. The sale's item rows and the stock
always follow the count (`FreezerSaleAudit::applyCorrection`, `FreezerStockLedger::followCorrection`: only the
difference moves, `audit.stock_moved` stays the whole movement against the TRADE, so correcting again and
`freezer:rebuild-stock` agree). The money depends on where the sale stands: **hold open** → charged now through
`chargeByPerson` with the count as its basket, 0 releases and puts the stock back; **charged or released** → the amount
stays what was collected, revenue follows the money: too much taken shows "To refund" and the refund panel offers the
difference (`KIND_CORRECTION`, `card-refunds/intents/{intent}/correction`, marks no rows, same-day rule applies), sent
only when a person presses it; too little goes to `owed_cents` (a T05 charge cannot be topped up, and the 08:30 email
lists it); **QR / NETS** → items and stock only, a refund goes through Refund Request. The AI's verdict is never
overwritten: the count sits beside it in `meta_json.correction`, each one kept in `meta_json.corrections`. Refused
while a claim other than a rejected one is on the sale (its rows point at the rows a correction rebuilds), after an item
or full refund, and while a refund or charge has no answer. A stale page is refused by the confirmed amount.
**A person's count is final, before the AI's result too** (Brian, 2026-11-21, 50001 #222: paid 2 Samanco, only 1 was
left). Adjust Qty is offered as soon as the session's sale is found (`FreezerSaleCorrection::countableBeforeVerdict`:
any session but a skipped door try), and on an undecided hold it charges at once (`chargeByPerson(..., beforeAi: true)`,
reason "counted by a person before the AI answered"). The verdict that lands later is still stored and shown as "AI saw",
but moves nothing: the sweep (`settleAwaitingAiLocked`) acts only on a hold still `awaiting_ai`, and a person's decision
is kept on the intent. Key in charge (no count) still waits for the AI to answer or for its 30 minutes (`can_key_in`). Key in charge stays for a hold with no sale, and as "Key in an amount instead" (moves no stock). The screens say "adjust" ("Correct" is Sales Transactions' badge for an AI match); the code still says correction.
Regression coverage: `tests/Feature/FreezerSaleCorrectionTest.php`. It reads `smart_freezer_recognitions` only — the sale
link is its `vend_transaction_id`; nothing is added to `vend_transactions`. The table has
no global scope: an operator-restricted viewer gets only its own freezers' rows, and a
session matched to no freezer (a supplier test cabinet) only the unrestricted operator.
Each row is badged **AI** (`orderStatus` 0) or **Human** (any other
code: Zijia's AI could not answer on its own) — one rule, `RecognitionResult::processedBy()`, which
the badge and the Processed By filter (`processed_by`: all / ai / human / none) both read (Brian, 2026-10-09).

**Testing Mode sales go the whole way** (Brian, 2026-11-05: "the entire same process as normal purchase", `App\Support\FreezerTestSale`, TRADE `TEST`, freezer app 45+). A test sale is on Sales Transactions and AI Recognition with a TEST badge and counts like any other in sales, revenue, GP, qty and the AI Dashboard (his call, about -$1.10 GP a unit). `RemoveOddTransactions` keeps it at any amount off the TEST operator; a one-item test sale is 20c, a swept amount, and a released hold's sale is 0, so both used to vanish at 23:59. It still moves no stock (his call), and Happy Hour never tags it (20c is no slot's promo price, and the app drops promos in Testing Mode). A door failure in Testing Mode reports no `TEST` (`/sessions/{ref}/failed`), so that row has no badge. Regression coverage: `tests/Feature/FreezerTestSaleFullPathTest.php`.

**Sidebar badge** (Brian, 2026-11-04; `App\Services\SmartFreezer\RecognitionIssues`, the one rule): the red number beside AI Recognition counts what is new since this user last opened the page, like Refund Requests: any verdict but a match, an AI that could not answer (status `failed`), and each door fault the app filed (`error:BoxVmc`, "Door refused for" / "Door call never reached host for"). A session still waiting for its verdict counts when the verdict lands (`updated_at`), and other `error:*` lines (59 `error:CardDetect` in a week) never count. Opening the page clears it, except a table reload or a link to one session (`?search=`). Never opened = the last 24 h, unlike refunds' 0, or the badge could never bring anyone there. No permission = 0, because the section rolls its children's numbers up. Viewer ceiling as on the page. Regression coverage: `tests/Feature/AiRecognitionSidebarBadgeTest.php`.

**AI Dashboard** (Brian, 2026-11-04; `FreezerRecognitionController::dashboard`): the filter card is the "AI Dashboard" tab, with three boxes under the filters, over everything listed and the viewer may see. The page opens on today (no date in the URL and no `search`); a date cleared on the form stays cleared (`date_from=`), and `?search=` (Sales Transactions' badge) finds a session on any day, so a link meant to reach an older row carries `?date_from=&date_to=` (the 08:30 email does). A cleared `DatePicker` hands back the text "Invalid date", so the page sends it as empty (`pickedDate`). Time From / Time To are gone. **Total Sales $**: Charged = a T05 hold's `captured_cents`, else the amount of a settled sale; Refund = `refunded_cents`, else the amount of an `is_refunded` sale; a claim paid by hand is not in it. **Transaction Count**: each session lands in one outcome, in this order: money collected = Successful; a door error, or a hold with no sale = Machine error; a released hold = Void; the rest = Other, shown only when there is any. **AI Accuracy** counts units (`qtyCheck`) on sessions with a verdict or a person's count: a person's count is the truth, one product swapped for another is one unit wrong (Adjusted Qty), and a difference nobody has adjusted is "Not checked yet", never correct. These replaced the AI Score, Total Transactions and Transactions Adjusted cards (Brian, 2026-11-04), which counted transactions and scored every session not adjusted as correct. Regression coverage: `tests/Feature/AiRecognitionPageTest.php`.

**Sales Transactions → "AI Recognition" column** (`App\Services\SmartFreezer\RecognitionBadges`,
attached per page in `VendController::transactionIndex` as `ai_recognition`): the verdict (or
where the check stands), which links to that session on AI Recognition (what the AI saw is there, not in this narrow
cell, Brian 2026-11-04), and the processing time — `ai_seconds` (sent → result,
their turnaround) and `total_seconds` (videos received → result). A sale is matched by the
recognition's `vend_transaction_id`, or before the verdict by its TRADE's `SFREF` =
`session_ref`: two indexed lookups per page, no column on `vend_transactions`. Built for any
AI-checked machine (a CityBox chiller once their order data exists). **Red means nobody has dealt with it** (Brian,
2026-11-04): once a person adjusted the count (`meta_json.correction`) or keyed in the charge (`ai_decision.by_person`) the
badge reads a solid blue Adjusted / Keyed in with who, the AI's verdict moving to the hover text (`handled`). A released hold
(state `voided`, `released`) charged nothing, so it reads a grey Hold released unless a person released it. AI Recognition
follows the same three looks: red = a difference nobody has dealt with, blue = handled, grey = nothing to do (a released
hold included), the verdict pills grey on all but red rows, and a Refund still owed stays red. Each button turns blue only
for its own action: Adjust Qty once adjusted, Refund once refunded; a refund also ends the row's red. **A count equal to
what the AI saw is a confirmation, not an adjustment** (Brian, 2026-11-12: a customer took a different item than they paid
for, the AI saw it right, and the blue made it look as if the AI was wrong). `App\Services\SmartFreezer\PersonCount` is the
one rule (the AI Dashboard's accuracy reads it too): the AI gave a verdict with its lines and the person changed 0 units.
Then Sales Transactions reads a white Confirmed / "Confirmed by", AI Recognition's bar reads "✓ Confirmed by" in white
(`correction.confirms_ai`) and its Adjust Qty button stays plain; the row's red still ends. Each Adjusted number is blue only
where it differs from AI saw, on any row. **Final verdict = the person's count against what was paid** (Brian,
2026-12-16: "the verdict isn't accurate, should be based on any adjustment"; #512 read "Items differ" while the person's
count was exactly what was paid). `PersonCount::finalVerdict` (with no count, the AI's verdict stands) and
`PersonCount::check` (none / confirmed / adjusted) are the rule. `smart_freezer_recognitions.verdict` is never rewritten:
the filter "AI Verdict" (request `verdict`) still reads it. "Final Verdict" (`final_verdict`) and "Person check"
(`person_check`) read the count, compared in PHP over the sessions the other filters list (only when either is set,
`filterByPersonCount`). On each line the Verdict column follows `final_state` (Adjusted vs Paid) once counted, and "AI saw"
keeps the AI's count; the correction bar carries a "Final: …" pill. Regression coverage:
`tests/Feature/TransactionIndexAiRecognitionColumnTest.php`, `tests/Feature/AiRecognitionPageTest.php`.

**Our own AI on the office Macs — the MQTT link; shadow, or deciding per machine (route A, below)** (Brian, 2026-11-19: "start with our MacBook M1 first, then
eventually when the Mac Mini also come into the picture… most of the time there will be two connections"). Every door
session Zijia is asked about is announced to our own freezer AI (repo `freezer-ai`, on the office Macs) over the fleet
broker. `App\Services\SmartFreezer\OwnAi\OwnAiLink` is the one rule and the only writer of
`smart_freezer_own_ai_recognitions`:
- **Job — sent the moment the Mac can count it, never on a timer** (Brian, 2026-11-19: "at the moment the transactions come
  in … don't drag"). `freezer-ai/jobs` {"v":1,"session":<recognition id>,"vend","session_ref","opened_at","sent_at"} QoS 1,
  through `MqttPublisher`, goes out as soon as the sale's TRADE is in AND our copy of camera 3 is stored
  (`OwnAiLink::readyToCount`, what freezer-ai `fast.py` checks): from `CopyZijiaVideo` the instant a copy lands
  (`videosCopied`), or from `schedule()` when the session opens already complete. The copy itself is queued at once
  (`afterCommit`, was 30 s later). `publishJob` claims `freezer-ai:job-sent:<id>` first, so it goes out ONCE (released on a
  broker failure). `PublishFreezerAiJob` (`low`, 3 tries) is only the safety net, `delay_seconds` (180) after the session
  opens, for one whose copy failed or has no camera 3. With the early video fetch (SG runs `FREEZER_EARLY_VIDEO_VENDS=*`, every
  freezer, new ones included, since 2026-11-19) the session opens seconds after the door closes; on a freezer left out of it,
  only on Zijia's push, ~6 min later. **IDs only — never a
  video link**: the broker is plain TCP. The Mac fetches the session itself (its read-only prod export over ssh).
- **One answer per Mac.** Each Mac is a WORKER (`m1` = the MacBook, `mini` = the Mac mini) with its own broker client id
  (`fai-<worker>`) and a persistent session, so both get every job (a Mac that was off gets the queued ones on reconnect),
  both answer on `freezer-ai/results/<worker>` {session, items {product id: units}, confidence 0–100, auto, why_person,
  model}, and the table keeps one row per (recognition, worker) — re-answers update it (`answers`). Switching a Mac off
  stops only its rows. mark1 acks on `freezer-ai/ack/<worker>`; a Mac re-sends unacked answers every 5 min.
- **Listener.** `php artisan freezer-ai:listen --seconds=55`, run EVERY MINUTE by the scheduler (`Kernel`,
  `withoutOverlapping`) — no daemon (`forge` cannot add supervisor programs), and it returns at once where the link is off
  (LSH, IDN). Own connection `mqtt_freezer_ai` (client id `FREEZER_AI_MQTT_CLIENT_ID`, default `mk1-freezer-ai`, persistent
  session, so answers sent in the seconds between runs wait on the broker), subscribed to `freezer-ai/results/+` and
  `freezer-ai/status/+` only. It handles messages in ONE received-message hook registered before subscribing: on reconnect
  the broker delivers the answers queued while it was down before the subscriptions are re-made, and php-mqtt drops a
  message no subscription callback matches (found on a test broker). `--status` lists the Macs (online / offline = its last
  will / silent = nothing for `worker_offline_after_seconds`) and answers in 24 h; `--send=<id>` re-announces a session.
- **The fleet listener ignores the prefix** (`SubscribeMqttService::isFreezerAiTopic`): it subscribes to `#`, so before that
  filter is live and `subscribe:mqtt` restarted, no Mac may connect — its status and answers would be fed to VendDataService.
- **Mini first** (Brian, 2026-11-19: "when both … are online … choose the Mac Mini … whenever the Mac Mini is offline, then M1
  will be forced to do the job"). The Macs settle it among themselves: each publishes a RETAINED heartbeat on
  `freezer-ai/status/<worker>` (its last will, retained, says offline); a worker answers only while no better-ranked one is
  live, else it stands by and takes over every unanswered job the moment the better one goes offline or silent; on standby
  its 03:15 nightly skips itself. mark1 reads `worker_priority` (`FREEZER_AI_WORKER_PRIORITY`, default `mini,m1`):
  `OwnAiLink::preferredAnswer()` takes the mini's row before the M1's, and `--status` shows each Mac's role.
- **AI Recognition "HappyIce AI" column** (was "Claude Verdict"; Brian, 2026-11-19; then "Our Verdict", then "Mac AI"): our own AI's answer first — its verdict against
  the paid order (`OwnAiLink::verdict`, RecognitionVerdict's rule, computed on the page from the TRADE's `transf_info`), the
  items, how sure, auto-accepted or "a person should check", same as Zijia / the person, and which Mac answered; Claude's count
  underneath when Claude was called. The column shows while `FREEZER_AI_LINK` or `CLAUDE_FREEZER_AI` is on.
- **AI Dashboard boxes count UNITS, not sessions** (Brian, 2026-11-19 recording: transaction count matters only for the
  overall picture, every accuracy is quantity). Four boxes: **Sales & Transactions** (money + session outcomes, the old Total
  Sales and Transaction Count in one), **Zijia AI** (was "AI Accuracy"; `qtyCheck`), **HappyIce AI (trial)**
  (`HappyIceZijiaComparison`), Invoice QR. HappyIce AI = the Mac's preferred answer, else Claude's count where Claude counted
  instead, never both, counted by the Zijia box's own rule: a person's Adjust Qty count is the truth (Correct / Wrong qty),
  with no person units equal to the paid order are correct and the rest "Not checked yet". Beside it, Zijia's units on the
  SAME sessions (`zijia_same_*`, fed by the controller's per-session `qtyCheck`), then who answered and the Claude cost. The
  session figures (matches paid, right by a person, same count, together would settle) stay in the payload, not on screen. The Claude-only figures (Zijia units + Claude
  names) stay in `smart-freezer:claude-recognition --report` (`ClaudeZijiaComparison`).
- **Claude follows Zijia alone; our AI decides nothing** (Brian, 2026-11-21, reversing 11-19's "Claude only when neither
  Zijia nor ours settles a session"). Our AI is still learning and runs alongside on its own: with `only_when_needed`,
  `needed()` skips Claude only when Zijia matched (`ZIJIA_MATCHED`), never because of our answer, and never waits for it.
  Under the old rule #222 (Zijia failed, ours matched the paid order wrongly) got no Claude count. Rows skipped before as
  `OWN_AI_MATCHED` keep reading "not needed" on the page.
- **LIVE on SG since 2026-11-19 13:11** (`969ca4d248`; SG `.env` `FREEZER_AI_LINK=true`, `FREEZER_AI_LINK_VENDS=50001,50002`,
  backup `/home/forge/.env.backup-before-freezer-ai-2026-11-19`; `subscribe:mqtt` restarted 13:09:44 for the prefix filter).
  Worker `m1` (MacBook) answers; the Mac mini joins as `mini`. First answers 189/191/193/195 (catch-up) and a prod-sent job
  for 187, 9 s each. LSH and IDN have the table and code but the link off. To switch off: remove the two env lines, then
  `php artisan horizon:terminate`. The Macs also sweep the last 24 h every 15 min for sessions they missed.
- **Route A — our AI DECIDES, per machine** (Brian, 2026-11-19: skip Zijia's AI "because it will cost us, while the MacBook
  AI it won't"; audit `apk/smart-freezer/SKIP_ZIJIA_AI_ORDER_FREE_DOOR_AUDIT_2026-11-19.md`). **Per machine, the
  freezer's own "Zijia AI recognition" switch** (Brian, 2026-11-29: on the Freezer care panel AND on mark1's Setting/Edit
  freezer controls, op `zijiaai`, app 64+; mark1 sends it only for `update freezer-remote-door` = superadmin/admin). The
  freezer holds it (`sf_zijia_ai`, on by default) and reports `zijiaAi` in every status snapshot, a panel switch included
  (PanelAuditReporter); our AI decides only where the last snapshot says `zijiaAi: false` AND the link is on for the
  machine (`FREEZER_AI_LINK_VENDS`). An app before 64 never reports it = Zijia, as always. `App\Services\SmartFreezer\OwnAi\OwnAiJudge`
  is the one rule:
  - **The deciding answer lives where every reader already looks**: the recognition's `verdict` / `verdict_lines` /
    `vend_transaction_id`, so the T05 charge (`decideForAi`), stock, Adjust Qty, the receipt and the badges need no second
    rule. `judged_by` says whose: NULL = Zijia (all older rows), `own_ai`, `zijia_fallback`. `status` stays Zijia's CALL.
    On an `own_ai` row Zijia's answer goes to `zijia_verdict` / `zijia_verdict_lines` (`evaluate()`); anything comparing
    against ZIJIA (Claude's comparisons, worked examples, the page's "Same as Zijia") reads `zijiaVerdict()` /
    `zijiaVerdictLines()`, never `verdict`.
  - **Open** (`atOpen`, from `FreezerRecognitionService::open`): the row is marked `own_ai`; Zijia is still asked beside it while
    `FREEZER_AI_JUDGE_ZIJIA_SHADOW` (default true, the trial — billed as now); false = Zijia is asked only as the fallback.
    `FallBackToZijiaRecognition` is queued for `FREEZER_AI_JUDGE_FALLBACK_MINUTES` (10), repeated by the 10-minute
    `smart-freezer:zijia-evaluate-pending` (`fallBackOverdue`).
  - **The first answer decides, once** (a claimed update; later answers and the other Mac stay shadow). It goes to a person —
    verdict shown, `judge_note` says why, `decideForAi` returns it as the doubt — when it is not SIGNED, says `auto` false,
    or is under `FREEZER_AI_JUDGE_MIN_CONFIDENCE` (90). An id that is no product → `unrecognised`. A door try that did not
    open is skipped here too (Zijia may never be asked).
  - **Signed answers only**: the broker login is the fleet's, so a Mac answer moves money only with `sig` = HMAC-SHA256 of
    `v1|session|product:units,… (sorted by id)|confidence|auto 1/0` under `FREEZER_AI_RESULT_SECRET` (same value in freezer-ai
    `data/link/secrets.env`; link.py `signing_text`, pinned by `FreezerAiJudgeTest`). Unset = nothing can decide money.
    Stored as `smart_freezer_own_ai_recognitions.signature_ok` and the row's `callback_verified`.
  - **No Mac answer in time** → `zijia_fallback`: Zijia's shadow answer is promoted (`evaluate()`), else Zijia is asked now
    (with `auto_submit`). A Mac answering after that stays shadow.
  - AI Recognition: "HappyIce AI decides" (hover = Zijia's own verdict) / "Zijia decided: no HappyIce AI answer in time" in the
    Verification cell; "Decides the charge" or "A person decides the charge: …" in the HappyIce AI column.
  - Gates before naming a machine (audit §8): two weeks of shadow with no confident wrong answer, the secret set on both
    sides, then one freezer (50001) with the shadow on for two more weeks before `FREEZER_AI_JUDGE_ZIJIA_SHADOW=false`.
  Regression coverage: `tests/Feature/FreezerAiJudgeTest.php`.
- Not built yet: broker logins of their own for the Macs (they use the fleet login until then; `FREEZER_AI_MQTT_USERNAME` /
  `_PASSWORD` let the listener move first), and an "Our AI" box on the AI Dashboard.
Plan and Mac side: `freezer-ai/MARK1_LINK_PLAN_2026-11-18.md`, `freezer-ai/freezer_ai/link.py` (+ `fast.py`, the one-sale
path). Regression coverage: `tests/Feature/FreezerAiLinkTest.php`, `tests/Feature/ClaudeFreezerRecognitionTest.php`
(`…neither_zijia_nor_our_own_ai…`), `tests/Feature/AiRecognitionPageTest.php` (`test_our_verdict_…`).

Integration record, live proofs and open questions for Zijia:
`apk/smart-freezer/ZIJIA_ALGORITHM_2026-09-27.md` (algorithm) and
`ZIJIA_VIDEO_WEBHOOK_2026-09-14.md` (push). Regression coverage:
`tests/Feature/ZijiaVideoWebhookTest.php`, `tests/Feature/ZijiaAlgorithmRecognitionTest.php`,
`tests/Unit/ZijiaAlgorithmPiecesTest.php`.

## Remote card terminals (Payrallel): one writer, void what nobody fulfils

Built 2026-09-30 for the smart freezer, **not yet run against Payrallel** — bench
steps: `apk/smart-freezer/PAYRALLEL_BENCH_RUNBOOK_2026-09-30.md`. Inert until
`PAYRALLEL_API_BASE_URL` is set and a terminal is bound
(a Payrallel (T05) Card Terminal unit picked on Setting/Edit — see below; the
freezer's runtime row is `remote_card_terminals`). Nothing here touches NETS: those
terminals are `card_terminal_units`, reconciled from the NETS CSV.

- **mark1 keeps the first 2 and last 4 digits of a card, nothing else** (Brian, 2026-11-05; `App\Support\CardNumberMask`). Payrallel's
  capture and refund answers carry EMV tag 57, the whole number and expiry in clear text, so `PayrallelGateway` cuts every answer
  and `CardTerminalEventLog` cuts every detail before the table or the log file sees it; expiry and name are dropped. Stored ones:
  `card-payments:mask-card-numbers [--apply]`. Regression coverage: `tests/Feature/CardNumberMaskTest.php`.
- **`App\Services\CardTerminal\CardPaymentService` is the only writer of
  `card_payment_intents`** (state diagram on the model). The device API
  (`Api\V1\FreezerCardController`, `/api/v1/vends/{code}/card/*`) and
  `card-payments:reconcile` (every minute) both go through it.
- **An approval nobody will act on is voided:** a cancel that raced the tap, a
  send that timed out but may have reached the terminal (`CardTerminalException::$mayHaveReachedTerminal`),
  an attempt past `intent_ttl_seconds`. A void is refused after capture or past
  `device_void_window_minutes` — the goods may be gone.
- **Pre-auth is the mode** (`payrallel.mode`, default `preauth` since
  2026-10-01, Brian — Payrallel's flow, auth_incr on their side): the tap holds,
  the freezer's capture after the door opens charges, a failed door voids
  (releases) the hold. A hold the freezer never confirms is captured in full by
  `card-payments:reconcile` once the void window has passed — goods are
  presumed released, and an uncaptured hold expiring (~a month) would give them
  away. **Every capture is written ahead** (audit CARD-02, 2026-10-17): the
  device's capture and that auto-capture move the intent to `capturing`
  (`ai_decision.inflight`) before the call. An answer → `captured`; an explicit
  refusal (4xx) or no connection → back to `approved`, retried every 10 min; a
  timeout / 5xx / a run that died mid-call stays `capturing`, flagged
  `uncertain`, and is NEVER resent — not by the sweep, not by the device's retry
  (which gets `capturing` back), and it cannot be voided. A person checks
  Payrallel and runs `card-payments:resolve-charge {reference} --charged|--not-charged`
  (old name `resolve-ai-charge` still works), the same command as the AI path.
  The per-intent lock lives `CardPaymentService::lockSeconds()` = 3 × (timeout +
  connect timeout) + 10 s, the longest call chain under it; a device request that
  cannot get it answers 409 "busy — retry", never 500 (audit CARD-04).
- **Only a match settles a T05 hold on its own** (Brian, 2026-11-21, narrowing 2026-11-04's temporary three
  outcomes). All ticks = charged. **Nothing taken now waits for a person too**: door never opened, or opened and nothing
  taken (mark1 cannot tell these apart: the app settles a lid-never-lifted visit through the same door close and the AI
  answers both with an empty list as `took_less`, `AiCaptureDecision`) is a `PERSON_AI_MISMATCH` with a $0 suggestion,
  so a person checks the video and releases it (Adjust Qty to nothing, or "Use the AI count"). From 2026-11-04 to
  2026-11-21 it released on its own; it no longer does because **a release cannot be undone**: if the AI missed goods
  that did leave, Adjust Qty only records them as owed. **A hold the device never confirmed** used to be captured in
  full after the void window; it now goes `awaiting_ai` with no session ref, is listed above the table
  and in the health email, and a late door close names its session (it had never fired on prod;
  `PAYRALLEL_AI_CAPTURE=false` keeps the old capture). If such a TRADE arrives with no session on the
  hold, its sale counts at the cart total and does not follow a person's amount.
- **Only a matching AI verdict charges a T05 hold on its own** (Brian, 2026-11-03: "once have any
  dispute or not sure from AI, we should not let AI to finalize the charge", reversing 2026-10-03's
  "the AI verdict decides"; plan `apk/smart-freezer/AI_GATED_CARD_CAPTURE_PLAN_2026-10-03.md`). A
  door-closed capture carrying `session_ref` (the kiosk txnRef = the TRADE's SFREF, freezer app 26+)
  charges nothing: the intent goes `awaiting_ai`, and `card-payments:reconcile` charges the cart once
  `smart_freezer_recognitions` (same vend + session_ref) has a `match` (`AiCaptureDecision`). **A
  mismatch waits for a person** (took_less with something taken / took_more / mixed, `PERSON_AI_MISMATCH`;
  50001 had been captured at 11.30 on an 8.80 hold and 11.40 on a 10.00 hold on 2026-11-03): what the AI saw,
  valued at the price paid in that sale else the machine's `vend_channels.amount`, is only a
  suggestion (`personSuggestedCents`, "Use the AI count" on the key-in dialog). Charging exactly that
  makes the sale's basket follow the AI's; any other amount leaves the basket alone and the invoice
  shows an Adjustment line. **What the AI cannot judge waits too, with no suggestion**
  (`PERSON_AI_UNSURE`): `incomplete` ("Cannot judge", a paid product had no barcode, so the AI was never
  asked about it), unrecognised, a taken product with no price, and any result failing the safety rules
  below (this replaces the 2026-10-05 incomplete "middle ground" and the cart-total fallbacks). Any charge
  above the hold is ONE capture of the whole amount (Brian, 2026-10-04, as Payrallel told us: "you only
  need to do capture, as auth_incr is done on our backend" — never several captures on one order); if
  Payrallel refuses that (a 4xx other than 408/409/423/425/429 — `CardTerminalException::isDefiniteRefusal()`;
  a rate limit or a connect failure is retried at the full amount, audit CARD-08), the hold itself is
  captured at once and the rest recorded in `owed_cents` (`ai_decision.increment_refused`). **So does no verdict**
  (Brian, 2026-10-09 for an AI answer without a verdict — a callback came: `orderStatus`
  ≠ 0 / the "Human" badge, or the sale never matched; 2026-10-10 for a session the AI never
  answered — the old 72 h cart backstop and `ai_capture_backstop_hours` are gone). The hold stays
  `awaiting_ai` until a person presses **Key in charge** on AI Recognition, keys in the final
  amount and confirms it twice (`CardPaymentService::chargeByPerson`, route
  `ai-recognition/card-holds/{intent}/charge`, permission `charge ai-recognition`: superadmin,
  admin). `personNeededBecause()` is the one rule: any verdict but a match or nothing taken, or an
  answer without one, can be keyed in at once; a session the AI never answered only `payrallel.ai_person_after_minutes` (30) after the
  door closed, so a late answer is not pre-empted. A hold whose session Zijia never pushed has no
  row on the page, so it is listed above the table ("T05 card holds with no AI session"). 0 releases
  the hold; above the hold is the same one capture with the hold as fallback; the person is kept
  on `ai_decision.by_person`. Every such hold is in the 08:30 health email with its age — an
  uncaptured hold expires (~a month) with the goods given away. Only T05 holds come here: NETS
  and QR sales were paid at the machine, and the AI moves neither their money nor their stock.
  A charge is decided ONCE (`ai_decision`: `capture_cents`, `fallback_cents`; a person's or a
  match's is final, and until a person acts a later match still charges); a refused capture of the hold amount (4xx) is retried every 10 min.
  **A capture whose outcome is unknown is never resent** (a lost answer may already be
  money taken, and a second capture on one order could double it): the capture is
  written ahead (`inflight`); a timeout / 5xx / a run that died mid-call
  flags it `uncertain`, the intent stays `awaiting_ai` with the error on AI Recognition,
  and a person checks Payrallel's portal and runs
  `php artisan card-payments:resolve-charge {reference} --charged|--not-charged`.
  A DNS / TCP-connect failure is a definite "not sent" (`PayrallelGateway::neverConnected`),
  only a read timeout or 5xx is uncertain. Safety rules from the 2026-10-04 review:
  a verdict charges or suggests only if it is the session's ONLY verdict, its callback is
  signature-verified, and its sale is a card TRADE (`TXN_SRC` 1) for exactly the cart —
  otherwise a person decides unaided; a TRADE price ≤ 0 never counts (shelf price, else no
  suggestion). Each intent snapshots
  its T05 token (`card_payment_intents.access_token`, encrypted; `terminalOf`) because a
  T05 swap edits `remote_card_terminals` in place. Each intent in the sweep is isolated
  (`isolated()`), so one bad row never stops the others; the schedule is
  `withoutOverlapping(5)`. The 08:30 `card-settlement:health` email lists T05 charges
  needing a person (uncertain, refused, increment refused, waiting > 2 days), and no longer
  flags a terminal of a `can_bind_multiple_vends` company as double-bound. A capture with no session ref
  (app 25) still charges at once; `PAYRALLEL_AI_CAPTURE=false` restores that for
  all. Shown on AI Recognition ("Sale / Card charge"). `vend_transactions.amount`
  is NOT changed to the captured figure — revenue follow-up open.
  Regression coverage: `tests/Feature/AiGatedCardCaptureTest.php`, `tests/Unit/AiCaptureDecisionTest.php`.
- **The sale waits for the charge** (Brian, 2026-10-05; on main 2026-10-28). A T05 freezer TRADE whose
  hold is still `awaiting_ai` is written with `settlement_status = PENDING` + `audit_pending_at`
  (`App\Services\Freezer\FreezerSaleAudit::record`, fresh ingest path only): listed, but out of every
  sales / revenue / GP / qty figure ("Pending AI" on Sales Transactions; the Dispense cell still shows
  the TRADE's verdict). When the charge is decided `settle()` writes the CHARGED cents as the amount
  (SETTLED; a released hold = REFUNDED, never a sale), rebuilds the item rows into the basket the
  person charged for (one row per unit, only when they charged the AI count), re-tags Happy
  Hour (a rebuilt row keeps its slot; a slot totalled meanwhile recounts) and dirties the day.
  `CardPaymentService` calls it after every AI capture / void, and `reconcile()` settles any held sale
  whose intent was resolved in the last 48 h by any path (person, `resolve-charge`, device void). A
  TRADE landing after its charge was decided is booked at once. A cabinet with no barcoded product is
  never held. Regression coverage: `tests/Feature/FreezerSaleAuditTest.php`.
  A settle, T05 refund or AI Recognition correction on a closed day runs `RefreshMachineSalesDay`: that
  machine's `vend_records` row, then its totals JSON, so the Ops Dashboard matches Sales Transactions at
  once. The product and GP rollups still wait for the 02:00 dirty pass.
- **Prompt check** (Brian, 2026-11-05; freezer app 49+, `payrallel.prompt_*`, off with
  `PAYRALLEL_PROMPT_CHECK=false`). Payrallel answers "success" to requests the terminal never shows,
  and its query says "not found" both then and while it waits for a tap. So `authorize` tells the app
  the limits (`prompt_resend_seconds` 7, `prompt_give_up_seconds` 15) and each poll of a `processing`
  attempt carries `terminal_state` (`promptTerminalState`: read at most every 2 s, 5 s once past the
  limit; null = unknown, never a verdict). The app decides from those (`TerminalPromptWatch`): spinner
  until `in_payment`, re-send under `<reference>-2` once, then "Technical problem". A withdrawn request
  goes through the ordinary cancel, so a tap landing on it is voided as usual. An app below
  `prompt_check_min_app` gets none of this and causes no extra status reads. Their guide states no rate
  limit for `terminal/status`. Coverage: `tests/Feature/FreezerCardApiTest.php`.
- Only an exact provider `approved` approves (`PayrallelGateway::query`); an
  unknown word stays processing.
- Device requests are HMAC-signed with the vend's `private_key`
  (`VerifyDeviceSignature`, alias `device.signed`); the freezer's
  `DeviceRequestSigner` is pinned to it byte-for-byte. A vend on the fleet
  fallback key is only as private as that key.
- A new provider = one more `RemoteCardTerminalGateway` + a line in
  `RemoteCardTerminalGatewayFactory`; the rules above do not move.
- **Each T05's online / offline log** (Brian, 2026-11-19: "keep tracking the online and offline log … upload to
  mark1 to keep"). A T05 is not wired to the freezer: it has its own SIM and talks to Payrallel's cloud, so its
  link is known only from Payrallel's `terminal/status` (a read on their server; nothing shows on the terminal, a
  payment in progress is untouched). `CardPaymentService::statusOf($terminal)` is the one reader (the freezer's
  readiness poll goes through it, 10 s cache per terminal shared by all callers), and every fresh answer goes to
  `App\Services\CardTerminal\TerminalStatusLog`, the only writer of `remote_card_terminal_status_spans`: one row per
  stretch of the same answer (`online` true / false / NULL = the check itself failed, so a Payrallel outage is
  never read as the T05's), extended while checks agree and are ≤ `GAP_SECONDS` (300) apart; a longer gap is
  shown as "not checked", never guessed. Rows carry the unit and freezer of the time; the panel reads only the
  T05 the row holds now (a swap edits `remote_card_terminals` in place). **Only BOUND terminals are watched**
  (Brian, 2026-11-19): `card-terminals:watch-status` runs every 30 s (background) over active Payrallel rows and
  skips one answered in the last 25 s (`FRESH_SECONDS`), so a working freezer's own 30 s poll costs no extra call.
  A sub-minute task keeps `schedule:run` alive the whole minute, so it is registered only where
  `PAYRALLEL_API_BASE_URL` is set (SG; LSH and IDN unchanged). Change-only, so no prune. Shown in two places:
  Setting/Edit's Remote card terminal panel (uptime over the CHECKED time, drops and the longest drop for 24 h /
  7 days, the newest 30 stretches; Check terminal works with the link off too) and the **Operation Dashboard's
  Card Terminal badge** — a pill "Online · 12 s ago" / "Offline · …" (grey "Last checked …" past 5 min) from
  `t05_status` (`RemoteCardTerminal::dashboardStatusSql()`, a correlated lookup, never a join), which opens the same
  history (`GET /vends/{vend}/remote-card-terminal/history`, the dashboard's own `product.unrestricted` gate, no
  Payrallel call). Regression coverage: `tests/Feature/RemoteTerminalStatusLogTest.php`.
- **The trial timeline** (`card_payment_events`, file `storage/logs/payrallel.log`):
  `CardTerminalEventLog` is its only writer and never throws. It records every
  Payrallel call with the raw body, every intent state change (model hook, so no
  call site can skip it), terminal status changes, binds, refused device
  requests, and the freezer's own `device.*` events (`POST …/card/events`). Read
  it with `php artisan payrallel:timeline {vend} [--since= --ref= --raw]`.
- The freezer picks this rail only where a terminal is bound here
  (`SF_CARD_RAIL=auto`, `SelectingCardRail`): binding is the switch, deactivating
  switches back. **A T05 is a Data Management → Card Terminal unit** (2026-10-03) under
  the company Payrallel (T05): `terminal_id` is its **SN** and `card_terminal_units.access_token`
  its Payrallel token (encrypted, `$hidden`, write-only on the form — blank keeps it; the
  NETS-only fields are hidden for it). It is put on a freezer like any terminal, with the
  **Card Terminal picker on Setting/Edit** (T05 units are offered on smart freezers only), so
  the binding has the usual dated history. `CardTerminalBindingService::assignToVend` then
  drives the rail through `App\Services\CardTerminal\RemoteCardTerminalBinder` — the one
  writer of `remote_card_terminals`: a T05 unit → active row (token + `card_terminal_unit_id`
  copied from the unit); another terminal or none → that row off. **A Setting/Edit save only
  switches off a row bound FROM a unit**: the form posts the terminal on every save, so a row
  made by the old token-prompt command (no unit — 50001 since 2026-10-02) survives unrelated
  saves; `payrallel:bind-terminal {vend} --deactivate` takes off either kind. Editing a unit's
  token/SN reaches every row made from it (`syncUnit`); deleting the unit switches them off.
  One T05, one machine unless the company's `can_bind_multiple_vends` is on (the binding
  service keeps the other open binding, the binder keeps the other row). The Setting/Edit
  panel "Remote card terminal (T05 · Payrallel)" is read-only status (SN, online/state, Check).
  CLI: `php artisan payrallel:bind-terminal {vend} --sn=<SN>` binds a registered unit.
  Regression coverage: `tests/Feature/RemoteCardTerminalBindingTest.php`.

Regression coverage: `tests/Feature/CardPaymentServiceTest.php`,
`tests/Feature/PayrallelGatewayTest.php`, `tests/Feature/FreezerCardApiTest.php`.

## Smart Chiller (CityBox): not a vending machine with extra fields

A `machine_type = smart_chiller` vend is CityBox's hardware running CityBox's
software. It has no APK, no VMC, no modem/simcard/terminal of ours, and its
planogram is theirs. Three rules follow, each enforced in code — extend them
rather than adding a new `if (citybox)` somewhere else:

- **`Vend::isSmartChiller()` is the one question.** Setting/Edit gates every
  vending-machine-only control on it (`isChiller` computed); `VendController::update`
  relaxes the hardware/binding `required` rules on it. A new vending-machine
  field on that page must be gated the same way, or a chiller can no longer be
  saved (prod 2026-09-02: vends 1363/1364 were unsavable for exactly this
  reason). **A Smart Freezer gets the same relaxation** (2026-09-14): our APK
  on a Zijia board, but no VMC, setting chart, prefix, menu frame, LCD / LED
  panel or fan signal, and its APK ignores RESET / REBOOTANDROID / UPDATELOG /
  screenshot frames. Setting/Edit gates those on `isVendingMachine` (neither
  chiller nor freezer) — P1/P2, APK Parameter, APK Logs, Restart VMC/APK and
  View Screen included; a freezer keeps Push Products Info and Sync APK
  Settings, the two frames its `PushMessageParser` acts on. So a new
  VMC-board-only field is gated on `isVendingMachine`, and a chiller-only
  exclusion on `isChiller`. `SettingController::edit` still loads every option list for a
  chiller on purpose: hidden pickers keep resolving and posting the stored ids,
  so an empty list would null hidden columns on save.
- **A chiller's ProductMapping is OURS** (2026-09-21, reversing the 2026-08-19
  mirror) **and its stock is keyed by SKU** (2026-09-22 — see "SKU-stocked
  machines" below). The vend's mapping decides which products exist and where
  they sit (`ChillerChannelMap::forVend`, keyed by product id), the mapping
  item's override or the SKU's `products.chiller_slot_qty` decides capacity,
  and CityBox supplies only qty and price — per PRODUCT, the same unit as a
  row, so nothing is split or summed any more. Codes are typed by ops, 101–599,
  first digit = layer, optionally with one letter (101A / 101B) when a position
  holds several SKUs; the dropdown offers only SKUs linked to CityBox's
  catalogue. `ChillerPlanogram` no longer writes anything: it reads THEIR
  Pre-Stock Setup for the recognition check —
  `StockPollService::unrecognisableSlots()` lists SKUs we map that their
  machine does not carry, which their AI cannot recognise, and the restock
  push WITHHOLDS those SKUs, sends the rest, and ends `failed` with the channel
  labels (an unreadable config withholds nothing — unknown is not missing).
  Two more rules of that push: a SKU that LEFT the planogram on an
  `implement_new_mapping` swap is pushed as 0 (else CityBox keeps counting
  stock the driver removed); and a SKU the live call omits (sold out) keeps its
  price from their config / the catalogue's last price — amount 0 zeroes stock
  value and refill amounts. Setting/Edit also flags the UPCOMING mapping's
  unloaded SKUs, so OPS Pro is fixed before the changeover job. An unbound or
  emptied mapping retires every row; rebinding on Setting/Edit (current AND
  upcoming pickers are live for chillers) and a mapping Save rebuild them at
  once via `StockPollService::rebuildChannels`. Their par is display-only: it
  is not writable through the OpenAPI and caps nothing (a push of 10 against
  par 5 was accepted, 2026-09-19).
  Regression coverage: `tests/Feature/CityboxChannelsTest.php`,
  `tests/Feature/CityboxRestockVisitTest.php`.
- **Its machine ID is OPS Pro's, stored as `vends.code_prefix` + `vends.code`**
  (2026-09-19, Brian: "do not recreate another ID"). Their machine name
  "C6003" → prefix `C`, code `6003`; label via `Vend::codeLabel()` / VendResource
  `code_label` / JS `vendCodeLabel()`. Every other machine has a NULL prefix and
  its label is its code. `App\Support\VendCode` owns the parse. Provisioning
  refuses a name with no ID or a (prefix, code) another vend holds; the minute
  poll (`DeviceSyncService`) follows a rename in OPS Pro and warns-and-keeps on a
  duplicate or unparseable name. The bare number MAY equal an old vending
  machine's (5001–5004, 6001, 6002 exist, inactive), so:
  **a lookup by a number a terminal/board/feed reports uses `Vend::bareCode()`**,
  never `where('code', …)->first()`; search boxes use `VendCode::whereSearch` /
  `whereLabels` so "C6003" matches; and machine create keeps refusing any number
  a prefixed vend holds, so a new vending machine can never collide.
  Regression coverage: `tests/Feature/VendCodePrefixTest.php`, `tests/Unit/VendCodeTest.php`.
- **A chiller is imported with NO site** (2026-09-21, "Site — Primary: Sys"). The
  Create page's CityBox branch imports the machine; the Site is created in mark1
  like any other and bound with the ordinary Site picker on Setting/Edit
  (`CustomerController::update`, `is_existing`). `ProvisionChillerVendRequest`
  PROHIBITS `new_customer`: creating a site from the device name is how the fleet
  got sites called "Singapore5". Picking an existing site at import stays as a
  shortcut. An unbound chiller cannot join an ops job (`ops_job_items.customer_id`
  is NOT NULL) — intended. Manual create (`SettingController::store`) never makes
  a chiller. Regression coverage: `tests/Feature/CityboxProvisioningTest.php`.
- **Their orders are our chiller sales, and they move our stock** (Brian, 2026-10-13;
  `citybox/OPENAPI_REPLY_PLAN_2026-10-13.md`). `order_list` is a PULL by ORDER day —
  no callback — and a past day keeps changing (pay-later captured up to 14 days late,
  refunds 1 → 3 → 4), so `citybox:pull-orders` runs every minute (today), hourly (3
  days) and 01:20 (31 days), each a unique queued job; one call per day, an unchanged
  order (payload hash) costs one bulk `last_seen_at` update. `CityboxOrderSync` mirrors
  each order into `citybox_orders` / `citybox_order_items`, then:
  - **`CityboxOrderProjector`** writes ONE `vend_transactions` row per order —
    `order_id` = their order number, `transaction_datetime` = when the money came in,
    one unit = product on the row, more = `is_multiple` + one item row PER UNIT, unit
    cost / GST / GP as the TRADE ingest, payment method `Citybox - Card / Apple Pay /
    TNG / Other` (codes 900–903, never Card Terminal — card settlement keys on code 1),
    Site frozen at the first projection. Status 1 and 3 (refund applied) are sales; 4 is
    `is_refunded` + REFUNDED + `auto_refund_source = citybox_refunded` through
    `markAutoRefundedByCharge`. Status 0 unpaid / 2 paying (goods taken, money not captured)
    is listed too (Brian, 2026-10-21) as `settlement_status = 3` UNPAID, booked at the order
    time: Payment "Unpaid" on Sales Transactions (filter "Unpaid"), never a sale — every sales
    gate is `= 2` — and the same row turns SETTLED on the pay time once CityBox reports it
    paid. 5 rejected / −1 cancelled move no stock and are not listed (`skip:status`). Last sale
    (`last_vend_transaction_at`) ignores unpaid rows. A test-rig amount (`ODD_TRANSACTION_AMOUNTS`) is never
    projected (`skip:test_amount`) or the 23:59 sweep and the next pull would fight. A day
    the sale lands on or leaves is dirtied for the 02:00 rollup rebuild, so every sales /
    GP / product report picks chillers up with no report change.
  - **`ChillerStockLedger`**: a chiller's `vend_channels.qty` is OUR ledger now, like a
    freezer's. Absolute counts set it — the Stock In A-frame read-back, an Undo Stock In's
    revert, the chiller's first read — each recording `vends.stock_baseline_at` (when their
    count was READ; its own column since 2026-10-17, audit STK-02 — it lived in
    `citybox_status_json`, which six writers save whole from stale copies, so a poll put old
    baselines back). The baseline only moves forward (conditional UPDATE) and is written by
    `SyncVendChannels` in the transaction that writes the count, under the vend row lock
    `ChillerStockLedger::apply` also takes; an order the ledger deducted while that frame waited
    on the queue is taken off again (`countLanded`). A hand overwrite sets ONE SKU and records
    no baseline (the baseline is per vend). Each order takes its units off ONCE
    (`stock_deducted_json` per product, so a corrected / cancelled order moves only the
    difference), unless taken at or before the baseline (already inside that count) or
    corrected after a newer count. A refund returns money, not goods: stock stays out.
    Unpaid orders are in `order_list` too, lines and all (status 0, `pay_succ_time`
    0000-00-00 — first seen 2026-10-19, order 319 paid 32 min later), so their goods leave
    the ledger when taken, not when paid.
  - **Their live count only checks ours.** `device_product` / device state / signal are
    read every `citybox.stock_check_every_minutes` (10), not every minute (fleet status,
    one `box_list` call, still is). The scheduled frame flags `qty_seed_only`, so
    `SyncVendChannels` writes qty only into a row with no ledger yet (new, or back from
    retirement) — never over a live row, or a deduction made after their read would be
    lost. `StockPollService::checkLedger` keeps the per-SKU gap on
    `citybox_status_json.stock_check` (`confirmed` = still there a check later); the
    dashboard row badges it and the overview shows "CityBox n" under our qty.
  - **The Operation Dashboard shows them like any machine's** (Brian, 2026-10-14).
    `SmartChillerRowCells` draws only the chiller's own cells (`part="lead"`: ID →
    Stock; `part="tail"`: Machine Status → Operator); Sales(qty), Last / Upcoming Job,
    Refilling Routes, Lifetime / Accumulated VendEarning and Contract / L30d earning are
    the page's shared cells — they read Site rollups, which the projector already feeds.
    The Machines page (Vend/Index) is split the same way (`lead` / `status` / `tail`
    around the shared Sales(qty) and Last Visited / Avg Per Day cells). Never blank
    them for a chiller again.
  - **A stop's "Transaction S$ (Qty)" counts a chiller's sales by PAY time.**
    `OpsJobItemSalesWindow` (the only writer of `ops_job_items.acc_total_*`) places a
    vending sale by `created_at` as always, a chiller's by `transaction_datetime` — its
    `created_at` is the pull (the 10-13 backfill created every earlier order that day).
    Late orders keep landing in closed windows, so `ops-jobs:recompute-sales-window`
    re-counts chiller stops of the last 31 days at 01:50, after the 01:20 pull.
    Regression coverage: `tests/Feature/OpsJobItemSalesWindowTest.php`.
  `CITYBOX_STOCK_LEDGER=false` restores the old mirror. Regression coverage:
  `tests/Feature/CityboxOrderSyncTest.php`.
- **Restock photos gate the door** (Brian, 2026-10-13: "we locally control and
  detect") — on a chiller stop AND a Smart Freezer stop (same day: "store in local as a
  record in ops job"). The driver takes a BEFORE photo, and the door controller
  (`CityboxOpsJobItemController::openDoor`, `FreezerOpsJobItemController::openDoor`)
  refuses until it exists — only before Stock In (`config('citybox.require_before_photo')`);
  after Stock In the item page asks for the AFTER photo. They are `attachments` in
  `OpsJobItem::PHOTO_RESTOCK_BEFORE / _AFTER` (types 11/12, `RestockPhotoService` the only
  writer: upright, ≤ 1600 px JPEG, public on Spaces; routes in `RestockPhotoController`,
  `RestockPhotoService::appliesTo` = which machine kinds), split out of the generic item
  attachments by `OpsJobItemResource` (`restock_photos`). Only a CHILLER's go further: once
  the stop is stocked in and both exist, the latest before + after URL go to CityBox in ONE
  `deliver_pic_submit` call with the visit's door-open `msg_id` (2026-10-15;
  `PushCityboxRestockPhotos`, `citybox_photo_push_*`, shown under the photo boxes), triggered
  at Stock In or by a photo taken after it; `CITYBOX_RESTOCK_PHOTO_PUSH=false` keeps them in
  mark1. A freezer has no supplier API; its photos are the job's own record. Regression coverage:
  `tests/Feature/CityboxRestockPhotoTest.php`.
- **Signal** comes from their `signal_strength` in the stock check. Since 2026-10-15 it answers
  a STRING, "RSRP-好(-89dBm,31asu)", not the number its doc shows; `ChillerSignal` reads the dBm
  onto 5 bars (≥ -80 → 5, ≥ -90 → 4, ≥ -100 → 3, ≥ -110 → 2, else 1; a plain number is 0–100).
  The bars land on the same `vends.internet_*` columns a SIM reading uses (max 5, network 4G),
  and the dBm + their word go on `citybox_status_json.signal`, so the existing pill reads it with
  no query change. Regression coverage: `tests/Unit/CityboxSignalTest.php`.
- **Their status is a separate layer, not our Status.** `ChillerStatus`
  (`Vend::chillerStatus()`) is their ops status / online / heartbeat, built
  from the last poll on the row and shown read-only. mark1's Status
  (active / factory / disposed / sold) stays manual; nothing auto-flips
  `is_active` from their API (`ChillerStatus::isRetired()` is the hook if that
  is ever decided).

Two Operation Dashboard (`/vends/customers`) row facts that bit the chiller
row: a row's `id` is the **customer** id (use `vend_id` for anything vend-scoped),
and JSON columns arrive as raw strings there (the query hydrates without
Eloquent casts) — decode in `VendResource`, as `citybox_status_json` now does.

The fleet lives in `citybox_devices` (`CityboxDeviceRegistry` is the only
writer — one upsert per poll, rows never deleted, `in_fleet` marks presence in
the latest complete listing). Read it; never write it from a controller.
Regression coverage: `tests/Feature/CityboxChillerGuardsTest.php`,
`tests/Feature/CityboxDeviceRegistryTest.php`, `tests/Unit/CityboxChillerStatusTest.php`.
Field-by-field reasoning: `CHILLER_SETTINGS_AUDIT_2026-09-02.md`.

## SKU-stocked machines: the row is the product, the code is a label

Smart Freezer and Smart Chiller stock is keyed by SKU (Brian, 2026-09-22;
plan: `SKU_STOCK_PLAN_2026-09-22.md`). CityBox's API has no channel at all
and a freezer basket is a placement hint, so on those two machine kinds a
`vend_channels` row is identified by `(vend_id, product_id)`; `code` + the
one-letter `suffix` ("101A") is only where the driver puts the SKU, relabelled
from the mapping on every sync. A vending machine's rows stay identified by the
board's slot code. `Vend::isSkuStocked()` is the ONE question — gate on it,
never on "not a vending machine" at the call site.

- **Storage.** `vend_channels.code` stays `int` (layer/basket grouping, range
  checks, the 50–59 claw exclusion all compare numbers); the letter lives in
  `suffix CHAR(1) NULL`, and the unique index is `(vend_id, code, suffix_key)`
  where `suffix_key` is a stored generated `COALESCE(suffix, '')` — a NULL in
  a composite unique would have let the 2026-08-26 vending duplicates back in.
  `product_mapping_items.channel_code` (varchar) is what ops type;
  `App\Support\ChannelCode` parses / labels / orders it (101 < 101A < 102, SQL
  `CAST(channel_code AS UNSIGNED), channel_code`). `ops_job_item_channels.vend_channel_code`
  is not widened: the label is read through `vendChannel` (`vend_channel_label`).
- **One planogram reader.** `App\Services\Stock\SkuPlanogram::forMapping()`
  gives one `SkuSlot` per product (primary label = its lowest code, `labels` =
  all of them, capacity = the SUM of its items' effective capacity —
  `product_mapping_items.capacity_override` ("Real Capacity" on ProductMapping →
  Edit) else the product's `freezer_slot_qty` / `chiller_slot_qty`). A SKU
  listed on two codes "never happens" but is not forbidden; it is one row.
  In freezer baskets 1 and 4 the default is half the product's number, rounded
  down (Brian, 2026-11-04, `ProductMappingItem::productDefaultCapacity`); a number
  typed on the mapping still wins. Default Capacity keeps showing the listed number.
  **A new number on Product → Edit reaches the machines at once** (Brian, 2026-11-04): a freezer through
  `ProductMappingService::syncFreezerCapacityForProduct` on the save, a chiller through its 3-minute poll. A slot with a
  Real Capacity (the amber box) keeps its own number, and a freezer with no rows yet waits for its first sync.
- **Writers.** `FreezerChannelSync` (qty carried by product — our ledger) and
  `ChannelFrameAdapter` (qty from `device_product` per SKU) build a frame with
  `product_id` + `suffix` per entry; `SyncVendChannels` upserts by product,
  relabels the position (`releaseClaimedLabels()` parks a row whose label
  another SKU is taking on a negative, id-unique code first, so a swap never
  trips the index), and retires rows whose PRODUCT left the frame — qty kept,
  so a SKU that returns gets its ledger back. `ProductMappingService::syncChannelsByVend`
  returns early for these machines: nulling `product_id` by code would destroy
  the identity.
- **Changeover diffs product sets** (`OpsJobController::applyNewMappingBySku`,
  `enforceMappingSwapReturns`): a SKU in both mappings stages nothing and is
  never auto-returned, whatever code it moved to; a leaving SKU is cleared off
  and returned; an arriving SKU gets one `is_upcoming_product` row hung on its
  (reused or new, inactive, position-less) channel row. The post-swap sync
  (`rebuildChannels` / `FreezerChannelSync`) assigns the real codes.
  **The job is picked to the NEW mapping's capacity** (Brian, 2026-11-21, 50001 job 60785): a staying SKU's To
  Pick Qty = its new capacity − what the machine holds (negative = take the extra out), an arriving SKU's = its
  new capacity (not the vending default of 10), a pick frozen under the old capacity goes back to live. The page
  reads the capacities from the `upcomingSkuCapacities` prop and tells staying from leaving rows by the mapping
  item's `product_id`, which `ProductMappingItemResource` did not send until that day, so every current row of a
  freezer read as leaving (struck out, picked and stocked in at −qty).
- **Suffix codes are chiller-only, by decision** (Brian, 2026-09-24: a freezer
  basket does not need 11A/11B). `assertValidChannelCode` keeps freezer codes
  whole numbers; the APK constraint (`MqttPaymentClient.slotIds` drops a
  non-digit slot from the REQQR list) is a second reason, not the only one.
  Freezer sales still resolve the channel from the frame's `SId`; chiller sales
  (CityBox orders, pulled since 2026-10-13) resolve it by PRODUCT — the SKU's row,
  else 0 for an off-planogram SKU (`CityboxOrderProjector`).
- Only an EXACT repeat of a code is refused (`assertUniqueChannelCode`, and the
  red cell + blocked Save in the editor). "102" and "102A" may coexist (Brian,
  2026-09-23): they are distinct rows under the unique index, distinct labels
  everywhere, and they sort 102 before 102A.

Regression coverage: `tests/Feature/SkuStockIdentityTest.php`,
`tests/Unit/ChannelCodeTest.php`, `tests/Feature/FreezerChannelSyncTest.php`.

**Hand overwrite of on-hand qty** (Setting/Edit, 2026-09-30 — ops and technicians
correct a count without an ops job). Neither machine has a separate Stock Qty table: a freezer's
planogram cells carry qty and Adjust (Brian, 2026-10-03), a chiller's mapping table has Qty +
"Last changed by hand" columns (Brian, 2026-10-08). Shown only where the saved machine holds the
same product as the mapping picked on screen (freezer: same code AND product; chiller: by
product, the SKU's first row Adjusts, later facings show "same stock as 101" read-only).
Both draw `Components/StockQtyInline.vue` over `composables/useStockQty.js`. `App\Services\Stock\ChannelQtyAdjuster`
is the only writer, and every applied change is a `vend_channel_qty_adjustments` row
(who, when, before → after), shown on the row as "brian · 260930 11:03 pm (3 → 7)".
Freezer: sets `vend_channels.qty` (our ledger). Chiller: sets our ledger too
(ChillerStockLedger, 2026-10-13) AND sends the new figure to CityBox through
`device_stock_submit` on the machine's LAST door-open session, as the FULL live list with
one line changed (a partial stocktake is unproven), and reads it back; no door-open ever
from mark1 = refused. Vending machine: refused — its VMC's next CHANNEL frame would
overwrite it. Every overwrite carries the qty the person saw and is refused if the machine
moved since (a sale, a Stock In) — for a chiller compared with OUR ledger, so a count that
differs from CityBox's can still be corrected (with `CITYBOX_STOCK_LEDGER=false`, with
theirs). A chiller is checked twice: before the CityBox calls, and again under the row locks
after them, since those calls take seconds and an order can be deducted meanwhile (audit STK-05);
the second refusal says CityBox already holds the new figure. No baseline is recorded, so a
pay-later order for that SKU taken before the count and paid after it is still deducted from the
hand-set figure. A chiller DECREASE made here is recorded by the next stock check as a `sale`
movement in `citybox_stock_movements` (no door-open window) — nothing reads that table yet. Regression coverage:
`tests/Feature/VendStockQtyAdjustTest.php`.

## Dashboard > Performance: a product filter switches the rollup

Daniel, 2026-10-29. `vend_records` (date × machine) has no product column, so Performance reads it only while
no product is picked. The Product / Product Category / Product Category Group filters (same row as Lite) switch
that request to `vend_product_records` (`DashboardController::show()` sets `$lite`; the page stays `Dashboard`,
prop `productGrain`): sales are the picked products' lines, and every machine / site count — "machines in
operation", Historical Analysis, "Based on n machines" — counts only machines that SOLD one of them (a product row
exists only on a day it sold; there is no daily "carried" history). Earnings breakdown is hidden then (site
earnings are not split by product). The filter's one definition is `VendProductRecord::applyProductFilters()`
(Eloquent and the raw "in operation" query) / `hasProductFilter()` (`'all'` and empty = none); today's bar and the
top-10 pie read live sales per product line via `matchingProductIds()`. Every chart cache key carries the filter.
With no product picked, every figure is byte-identical to before (checked 2026-10-29 over 8 filter sets on both
pages). **"All products" equals the whole-machine total to the cent** (2026-12-04): `StoreVendProductRecords` gives each
basket line its share of the header (`App\Support\Sales\BasketLineShare`, GpMetricsAggregator's rule in whole cents, failed
lines included because the basket was paid in full; only units sold leave them out) and puts a sale with no mapped
product on a `product_id` NULL row, which no product filter or product-limited user ever matches. Today's live legs
(`ProductScopedSales::today`, `productTotals`) use the same share. Before that it read BELOW (Nov 2026: SG and
LSH −0.9%, IDN −7.0%: failed lines and unmapped sales dropped), or above where basket lines at list price outweighed that
(SG Jun–Oct 2026, up to +0.8%); days rolled up before the fix
stay low until `vpr:rebuild --from= --to=` (`VPR_REBUILD_2026-12-04.md`). Regression coverage:
`tests/Feature/ProductRollupMatchesHeaderTest.php`. Historical Analysis "Machine Count" = machines selling on an average
day of the month (machine-days ÷ days with a sale), so Daily Sales/ VM × Machine Count × days = Total Sales; it read
a column the query stopped returning on 2025-07-08 and showed 0 until 2026-10-29. Regression coverage:
`tests/Feature/DashboardPerformanceProductFilterTest.php`.

## Operation Dashboard: "Needs attention" before Search

Brian, 2026-10-17. On first load the grid stays empty (Search loads it), and a section under the
Last 30 days / Current cards lists the machines that need someone now, grouped by what is wrong
(`Components/OpsDashboard/CriticalAttentionPanel.vue`, fetched after paint from
`POST /vends/customers/critical-attention`, permission `read vend-customers`). Every rule lives in
`App\Services\OpsDashboard\CriticalAttention`; the page only draws them:

- **(1) offline and 2A–2E are Machine Health's own alerts**: offline with a last sign of life under
  `MachineHealthDashboardService::OFFLINE_ALERT_MAX_HOURS` (60, `lastContactSql()` — one definition
  for both pages), and the ACTIVE `vend_smart_alerts` rows `DetectTempTrends` keeps. Vending machines
  only, like Machine Health (a freezer's or chiller's probes mean something else).
- **APK reboot (connection issue)** (Brian, 2026-10-18: "reboot means connection issue"): the
  board's own offline auto-reboots — no HTTP to mark1 for 6 min, `Main2Activity::triggerOfflineReboot`.
  The APK counts them in `OfflineRestartCount` on every `P` heartbeat; `SyncP` books the rise since the
  stored count (`App\Support\OfflineRebootCounter` — a new install or the Clear button restamps
  `OfflineRestartCountDatetime`, which means "counted from 0") as the `offline_reboot` daily stat, under
  the vend row lock. `vend.attention.apk_restarts_per_day` (5) of them on today or yesterday flags a
  machine. **No crash group yet**: `App\Support\ApkRestartDetector` still counts every process restart
  as `apk_restart` (each PWRON's frame counter `f` at or below the previous one's, same `apkver`), but
  that also holds crashes, power cuts and reloads, which nothing can tell apart — add an "APK crash"
  group only once a crash is detectable (e.g. the APK reporting its crash handler). The first deploy
  ran `ops-attention:backfill-offline-reboots --apply` (today + yesterday estimated from the running
  total). Before it the card read "APK keeps restarting (crash / reboot)" and 2525's 21 a day were all
  no-internet reboots.
- **Touch screen frozen**: the 306+ UI watchdog, today or yesterday — a looper stall that did NOT recover,
  `ui_no_frames`, or a day whose `ui_probe_fail` had no `ui_probe_pass`. Older builds never report it. The
  APK sends `looper_recovered` seconds after a stall that clears by itself; since 2026-10-25 the ingest
  counts it as `ui_looper_recovered` and the rule nets stalls − recoveries over the two days (Brian: "turn
  off the alarm once situation is recovered" — 2809 was flagged all day for an 8 s GPU stall that cleared
  in 15 s). A stall with no recovery — still stuck, or ended in a reboot — stays flagged. `no_frames` has
  no recovery event, so each one counts.
- **No sales**: last sale older than `vend.attention.no_sales_hours` (48), every machine kind; a
  machine that never sold is not flagged.

The section counts the SAME machines as the cards: `VendController::applyCustomerIndexRequestDefaults()`
(visited, Include unbound?, status by role, operator group, `indexType`) and
`customerIndexFilteredQuery()` are shared by the page, the cards, the Grouped? seed and this endpoint —
add a population default there, never in one caller. Every flagged machine is listed as "code - site" with
its reason, no Show / more click (Brian, 2026-10-18).

**The flagged machines' full grid rows load by themselves** (Brian, 2026-10-18: "show the complete
customerindex result entries"). Once the section has loaded, `CustomerIndex.vue` fetches the rows as an
Inertia partial reload of `vends` only (`codes`, `numberPerPage=All`, `preserveUrl`; `indexCustomer`
skips `initialStats` when `codes` is set, so the cards stay as they are). It loads only the
`ATTENTION_AUTO_ROWS` (60) most urgent first: a full row costs ~80 KB raw and ~70 ms of server time
(prod 2026-10-18: 44 rows = 3.8 MB raw / 434 KB gzip, ~3 s). The other rows load when their category
or line is opened. Each row's "#" cell carries its reason tags. A category's count ("7 show entries")
or a machine line narrows the loaded rows client-side with no request; the alert lookup
(`fetchActiveAlerts`) skips a subset of the ids it already fetched. A lone code gets a trailing comma
so `VendCode::whereSearch` matches it exactly. Search replaces all of this with the normal grid.
Regression coverage: `tests/Feature/OpsDashboardCriticalAttentionTest.php` (including the
partial-reload contract).

**"Show Alert/Error" button** (Brian, 2026-10-19: "if operator want to focus in alert/error machines,
click this button (instead of filter)"). Beside Operations; it searches with the page's other filters
kept plus `alerts_only=true`, and lists only the machines with at least one red badge in the Error /
Machine Status / Payment Device columns or a Needs attention reason. `App\Services\OpsDashboard\MachineAlerts`
is the one rule, and each reason mirrors its badge's colour rule in `CustomerIndex.vue` — change the
two together: HTTP offline (past Needs attention's 60 h window, so never tagged twice), an uncleared
channel error, a 1d / 2d / 7d error rate ≥ 3%, drop sensor off (even `Sensor`), a reporting modem unit
offline, bill / coin acceptor `Stat` 1, coin float ≤ 3000, and the three idle payment rails
(`PaymentRailIdle`). Left out: "Dispensing Door: Open" (156 of 469 active machines read open,
2026-10-19 — the door flag is not usable), MQTT Offline (grey, not red), the refund trend. Active or
testing machines only. The population is `customerIndexFilteredQuery()` (Needs attention's), not
Grouped?'s clusters. The `machineAlerts` prop carries each machine's tags (the "#" cell) and a count
per reason; a reason chip re-searches with `alert_reason=<key>`, the counts staying over the whole
list. The button carries a red count like an unread badge: the listed total while the list is open,
otherwise `POST /vends/customers/alert-count` (`customerIndexAlertCount`, same population and gate as
Needs attention), fetched after paint and again after a Search that changes the filters. Prod 2026-10-19: 255 of 402 machines flagged, the rule ran in 268 ms; error rate ≥ 3% alone
puts 39 on the list. Regression coverage: `tests/Feature/OpsDashboardMachineAlertsTest.php`.

**Silent payment rails get a red frame** (Brian, 2026-10-17: components "long time in no function
condition, causing no transaction in either Omise, Cash or Card"). In the grid, the Card Terminal,
LCD Monitor (the QR shows on it = Omise) and Coin Float badges are framed red when the machine HAS that
rail and took no sale on it for `vend.attention.payment_idle_hours` (48). `App\Support\PaymentRailIdle`
is the one rule, emitted as `VendResource.payment_idle` (only where the grid selected the last-sale
columns). It reads only `vends.last_card_ / last_cashless_ / last_cash_vend_transaction_at`, which the TRADE
ingest keeps (payment method code 1 / a gateway method / code 0; checked 2026-10-17: under 3% of active
machines differ from their real last sale by more than 5 min). Active, non-testing machines only. Hover
says why, and whether the WHOLE machine went quiet too (then check the machine, not the device); the
frame (Coin Float: its red tag, since the badge itself opens the float history) opens the machine's
Sales Transactions in a new tab, from that rail's last sale, 7 to 31 days back. Regression coverage:
`tests/Unit/PaymentRailIdleTest.php`, `tests/Feature/OpsDashboardPaymentRailIdleTest.php`.

**Trend graphs by transaction count + Happy Hour** (Brian, 2026-10-22/23). Small four-point line graphs, L30d →
L7d → Y'day → Today, all drawn by `Components/OpsDashboard/TrendSparkline.vue` from points built in
`composables/opsTrendPoints.js`: green when the latest point (today, else yesterday) is at or above L30d, red below,
grey with nothing to compare; hover lists the four with their counts; a window with nothing breaks the line. Under
the Card Terminal badge: **Touch screen** (transactions made on the touch screen ÷ all transactions) and **Cashless**
(transactions paid any way but cash ÷ transactions with a payment method on record) — by TRANSACTION, never pieces
(Brian, 2026-10-23: a touch-screen basket holds several, which skewed the first, piece-based version); each hidden on a
machine that never used that way in 30 days. `App\Support\TransactionMix` is the one rule: a transaction = a settled
sale that sold ≥ 1 piece (Sales(qty)'s count; a failed or refunded sale is none); touch = `interface_type` 1 (TRADE
`TXN_SRC` 1) except Grab Mart (`Grab::PAYMENT_METHOD_GRABMART`, also 1 but ordered online) — keypad is 0 / blank, keypad
QR 50, remote dispense 2; cashless = `payment_methods.code` ≠ `PaymentMethod::CODE_CASH` (card, QR / e-wallets, HID,
Grab). In the first column's Happy Hour box: **L7d Non-HH %** and a **Daily HH sold qty** graph —
`App\Services\OpsDashboard\MachineHappyHourTrend`, the campaign page's rules for one machine: HH units / sales =
tagged sales (`HappyHourSales::dailyTotals`), related = every single HH sale + every tagged basket counted whole
(`dailyBasketTotals`), never below the HH part; Non-HH % = (related − HH) ÷ related in $; L30d / L7d qty = the
average over the days the machine ran Happy Hour (a non-cancelled slot started that day), Y'day / today as they are,
no point on a day without Happy Hour. Windows start at midnight: today, yesterday, today + 6, today + 29.
`SyncVendTransactionTotalsJson` (after each sale, unique per 3 min) computes them once and stores `touch_usage`,
`cashless_usage`, `happy_hour` in `vend_transaction_totals_json` and the Site's `totals_json` — vending machines only
(null otherwise; `happy_hour` null with no slot in 30 days). Indexed range scans: ≤ 40 ms for the mix, ~30 ms for Happy
Hour per machine on prod (2026-10-23), so the page adds no query. Regression coverage:
`tests/Feature/TransactionMixTest.php`, `tests/Feature/MachineHappyHourTrendTest.php`.

## Shared heartbeat: the app's health rides on the VMC's status

Brian, 2026-12-24. Apps big 336+ / small 16+ put their own health (MQTT link, unsent sales, offline restarts, update
trouble, modem) in one `App` object on the VMC's `VENDER` status and send `P` only when none was taken for 6 minutes, then
5 minutes apart. `VendDataService::recordAppHealth()` serves both roads: add a new health field there, never in the `P`
case alone. `App` is removed before `parameter_json` is saved. The 15-minute online limit relies on that pace
(`HelloPace` in the apps): never lower it below 12. MQTT's own hello stays separate. Tests: `SharedHeartbeatTest`.

## Controller not responding: online does not mean the controller is alive

Brian, 2026-11-05, machine 2351: its controller went silent for 41 hours (the board's own log: "serial silent",
thousands of port reopens) while the Android board stayed on MQTT and HTTP. The offline alert counts ANY contact, so
it saw a live machine; the freezer warmed from -21 °C to -7 °C and the stock melted. `App\Support\ControllerLink` is
the one rule. The controller's proof of life is `vends.temp_updated_at`: VENDER (every 5 min, every vending machine)
and ACBSTATUS (every ~3 min, 35 machines on 2026-11-05) both stamp it and both are relayed off the serial link, so
neither arrives while the controller is silent. After `vend.attention.controller_silent_minutes` (30) without one:
HTTP traffic still arriving = `silent` ("Controller not responding"); only MQTT left = `no_data` ("Machine data not
arriving": VENDER travels over HTTP, so a healthy controller looks the same, and the wording never blames it); nothing
left = the offline alert's job, not this one. Vending machines only.

`SyncOnlineStatus` runs it every minute with the offline alert's rising buckets (`vends.controller_silent_level`) and
emails the offline list (`is_send_offline_notification`). It clears only when the controller is heard again, so a
machine that also goes fully offline keeps its alert. A first alert within
`controller_silent_email_cooldown_minutes` (60) of the last email is logged, not emailed, because a controller that
keeps dropping out would otherwise email per drop. `OPS_ATTENTION_CONTROLLER_SILENT_EMAIL=false` stops the emails and
nothing else. Shown as Machine Health "(1B)" (alert type `controller_silent`, history popup included), the Needs
attention group of the same name (so Show Alert/Error too) and marker 1B on the temperature chart. Not caught: a
controller that talks while its compressor is dead; that is the temperature alerts' job. Regression coverage:
`tests/Feature/ControllerSilentAlertTest.php`.

## Temperature probe error (1C): a probe that read normally now sends 32767

Brian, 2026-11-07, machine 2573: its T1 probe sent the controller's error value (32767) from 3 Nov 08:08 for almost
three days, with a good reading now and then. The machine stayed online, its sales, fan and T2 kept arriving, so no
alert fired, and `SyncVendParameter` stored nothing for the frame (T2 included), so the graph went blank.
`App\Support\TempProbe` is the one rule. Per frame (`SyncVendParameter`, `SyncAcbStatus`, before the frame is saved
over the previous one), an error reading from a probe (T1 = `TEMP` / ACB `t1`, T2 = `t2`) whose previous reading was
valid starts an EPISODE (`vends.temp_probe_error_since`, `temp_probe_error_probes`). A probe never fitted reads 32767
from the start and never starts one; neither does one already in error before this shipped. The episode survives a
single good reading (`temp_probe_ok_since` marks a good run) and ends once every probe in it has read normally for
`vend.attention.temp_probe_recover_minutes` (60). Vending machines only (a freezer's Zijia host sends its own placeholder
during a link hang).

`SyncOnlineStatus` alerts with the offline alert's rising buckets (`temp_probe_error_level`), counted from the first
error, once the probe has been in error `temp_probe_error_minutes` (30) and is in error right now, and only while the
controller is heard (a silent controller is 1B's, a dead machine the offline alert's). Emails the offline list, a
cooldown like 1B's (`temp_probe_error_email_cooldown_minutes`), `OPS_ATTENTION_TEMP_PROBE_ERROR_EMAIL=false` stops the
emails only. Shown as Machine Health "(1C)" (alert type `temp_probe_error`, history popup), the Needs attention group of
the same name and marker 1C on the temperature chart. While T1 is in error, T2-T4 rows are still stored and
`vends.temp` keeps the last good T1. The chart draws any stretch with no readings as a grey dashed line, so a gap never
reads as real data. Regression coverage: `tests/Feature/TempProbeErrorAlertTest.php`.

## External modem reset: only when the board is cut off and its modem is up

Brian, 2026-11-07 (`CONTROLLER_SILENCE_AUDIT_2026-11-07.md`). Machines with an Air724 "square module" 4G modem
(`modem_types.is_resetable`) can be sent `RESET` over the modem's own MQTT topic (`CX<imei tail>`). The 2025 rule in
`SyncOnlineStatus` sent it every minute once `vends.last_updated_at` was 5 minutes old. A board's HTTP itself comes
about every 5 minutes, so one late packet started a loop: reset, link down, still no HTTP, reset again each minute,
the app's 6-minute offline reboot. Each loop was a 20–30 minute gap, which 1B reported as "Controller not responding".
52 of the 55 such machines did it every day.
`App\Support\ModemReset` is the rule now:
- the board must have had no HTTP **and** no MQTT for `vend.modem_reset.offline_minutes` (10). An MQTT session that
  is up runs through the same modem, so the modem works;
- the modem itself must have been heard (`modem_units.last_updated_at`) within `modem_contact_minutes` (15), since
  the RESET can only reach it over its own link;
- at most one reset per `cooldown_minutes` (30) per machine (`Cache::add`);
- QoS 0, so a broker never queues RESETs and replays them on reconnect;
- each reset is a `vend_logs` row, event `modem_reset`.

`MODEM_RESET_ENABLED=false` stops every reset. Unit 65 stays excluded. Regression coverage:
`tests/Feature/ModemResetTest.php`.

## Fan detection: the board decides, a person can only reset

Brian, 2026-10-19. `vends.is_fan_enabled` ("Fan speed signal") is no longer chosen on Setting/Edit:
`App\Support\FanSignal` is the one rule. A fan is RUNNING only above `FanSignal::RUNNING_MIN` (1000 —
real fans read ~3,600–5,400; fan-less inputs read 0 or 200–800 noise). A machine HAS a fan from the
first running reading, stamped once in `vends.fan_detected_at` (the readings in `vend_fans` are kept only
~14 days), set by the parameter ingest (`SyncVendParameter::createVendFan`) with
`check:vend-fan-enabled` (04:10) as backstop. It never goes back to "no fan" by itself — a fan that later
reads 0 is a broken fan, which 2A exists for. New machines start with no fan (column default 0); before,
every machine started Yes and fan-less boards raised 2A for months (2256: 240 days). Setting/Edit shows
Detected (since …) / Not detected and, with `update machine-settings`, **Reset fan detection**
(`POST /vends/{id}/fan-detection/reset`) for a board or fan change; `VendController::update` no longer
writes the column, so no save can set it. **Machine Health 2A** (`DetectTempTrends`, via
`FanSignal::offSince`) judges only REPORTED readings: off = readings still arriving but none running for
`OFF_AFTER_MINUTES` (40), from the last running one (or the 8 h lookback); no readings at all is a
connection gap, never "fan off" (2627 / 2527 alarmed on that before). The 2026-10-19 move ran
`fan:backfill-detection --apply` (dry run without `--apply`): detected = a running reading kept or in the
last parameters, else no fan — sys: 565 machines to no fan (26 active: the three false 2A alarms
2003 / 4730 / 2031 cleared, plus fan-less vending boards, freezers, chillers, benches), 365 stamped; lsh: 3
to no fan (2003, 2006, 2007), 15 stamped. The system's own changes leave no `user_logs` row (it records
only a person's web actions); a Reset does. Right after, the only active 2A on sys was 2301, whose ~400
signal never reads as running. Regression coverage: `tests/Feature/FanAutoDetectTest.php`.

## APK OTA: nudges and the updater's own report

`ota:nudge-stale` sends OTA_CHECK (`App\Services\OtaCheckNudge`) to online,
active machines behind the latest published build on their channel. Two runs
(`App\Console\Kernel`):

- **01:00–07:00, every 30 min**: every stale machine (installs land while idle).
- **07:30–23:30, every 30 min, `--unreachable`** (2026-10-04): only stale
  machines whose own OTA poll has not reached `/ota/manifest` for
  `ota.nightly_nudge.unreachable_after_hours` (12) — `apk_checked_in_at` NULL or
  older. These are the Air724 square-module + VoicePing boards: their ≤306
  updater gives a poll 30 s and a new connection there takes ~20 s+, so almost
  every poll times out (field logs 2026-09-27, bench repro 2026-10-04). Each
  nudge is another chance; a board that reaches 307 retries by itself
  (`apk/mark1-apk/UNRELEASED_V307.md`). Off switches: `OTA_NIGHTLY_NUDGE`,
  `OTA_DAYTIME_NUDGE`.

**OTA over MQTT (big-board 309+, 2026-10-05).** When a board's HTTPS manifest
poll fails 3 times in a row (Air724 + VoicePing on the CMI-HK route never
completes it while MQTT stays up), it sends `OTAREQ` and mark1 answers on
`CM<code>` with `OTAMANIFEST` — `ServeOtaManifestOverMqtt`, built by
`App\Services\Ota\OtaManifestService`, the SAME service `GET /ota/manifest`
uses (check-in included). After 2 failed HTTPS downloads the board pulls the
APK as `OTACHUNK` → `OTACHUNKDATA` 48 KB pieces (`ServeOtaChunkOverMqtt`),
served only for the channel's live release at the exact version + sha, from a
verified local copy (`OtaApkCache`, `storage/app/ota-cache`). Both jobs run on
`low` (never in front of a payment), are rate-limited per vend, and the frames
are never stored in `vend_data`. Change the manifest rules in
`OtaManifestService`, never in one transport. Regression coverage:
`tests/Feature/OtaOverMqttTest.php`.

Big-board 307+ also reports on every `P` heartbeat what the updater and the
square module see, stored on `vends` by `RecordVendOtaModem` (low queue):
`ota_fail_streak` (OtaFail, 0 = last poll fine), `ota_last_error` (OtaErr,
NULL once a poll succeeds), `modem_firmware` (ModemFw), `modem_pdp` (ModemPdp,
"IPV4V6/redone"). NULL = a build that does not report or no square module. A
per-vend cache fingerprint queues a write only when a value changed, and the job
writes only the columns that differ, so `ota_modem_changed_at` is "last
changed", not "last heard". Regression coverage: `tests/Feature/VendOtaModemTest.php`,
`tests/Feature/OtaNudgeStaleTest.php`.

## Vending menu refresh: every visible change tells the machines

A vending APK re-reads its names list (`/thumbnails`) only when told to
(TYPESYNCAPICHANNELSLOTLIST, the "Push Products Info to Machine" frame) — on
APK 209 not even on reboot. So a product added to a channel of a mapping the
machine was already on showed a photo and price with no name (4730,
2026-10-07). `App\Jobs\Vend\PushMappingMenuSync` now sends that frame,
debounced per mapping (10 s), to every active or testing **vending** machine on
the mapping; smart freezers keep their own immediate `SmartFreezerCatalogPush`,
chillers have no APK. Triggers: every planogram write in
`ProductMappingController` (via `nudgeBoundMachines()`, and Save), and in
`ProductController` a change to a column the machine shows
(`ProductController::MENU_COLUMNS`), its tags, photo or translated names → every
mapping carrying the product; a selling price added or deleted → only machines
on server price. A new write path that changes what a machine shows calls
`PushMappingMenuSync::schedule()` / `scheduleForProduct()`. Regression coverage:
`tests/Feature/MappingMenuAutoPushTest.php`.

**Edits outside a UI Setting or a mapping reach the machines too** (Brian, 2026-10-30: "when there's a setting
change, it will push to the APK" - never wait for a restart). `App\Support\MachineRefreshTriggers` (model events,
registered beside `OptionCacheBuster`) is the one list of WHICH edit tells WHICH machines; the pushes are the existing
debounced jobs:
- a campaign saved → every UI Setting it is bound to (`PushApkSettingSync`; `/parameters` carries `campaigns[]`);
- a label (tag) renamed or deleted → the menu of every mapping holding a product with it, plus every UI Setting whose
  campaign item names it;
- a category renamed or deleted → the menu of every mapping holding a product in it;
- a Grab binding created / deleted / switched on-off / moved, or a Grab store's status changed → that machine re-reads
  `/parameters` (`isGrabEnabled`) through `App\Jobs\Vend\PushVendSettingsSync` (per machine, only one `/parameters`
  answers for: a UI Setting bound, or the Happy Hour bear).
Label and category renames are words only: `PushMappingMenuSync`'s `textOnly` sends a 315+ big board the `HAPPYHOUR`
frame (it re-reads the same `/thumbnails` JSON, no photo downloads) and older boards the full menu frame. A new edit
that changes what a machine shows goes in that class. Still NOT pushed: mqtt-config admin edits (boards read them at
boot), anything on a small board (its app reads no settings or menu frame), and Setting/Edit's per-machine
"Parameters" page, which writes `vends.settings_parameter_json` - a column `/parameters` never reads. Regression
coverage: `tests/Feature/MachineRefreshTriggersTest.php`.

## Nightly stock count: a lost night is estimated, never re-run

`save:today-stock-count` (23:59) snapshots every machine's live `vend_channels` into
`stock_counts` / `stock_count_items` (the "Stock Count Dashboard"; unrelated to ops-job
`stock_checks`). Because it reads LIVE stock, **never run `save:stock-count <past date>`**:
it stamps today's stock on that date. A night that lost its items is estimated with
`stock-count:reconstruct-day <date>` (preview, `--backtest`, `--apply`; only fills headers
with no items, `qty_warehouse` NULL). The CMS warehouse list is fetched once per run
(`StockCountWarehouseQty`), and a CMS outage costs only `qty_warehouse` (NULL = unknown,
not 0), never the machine qty. 2026-09-21 is the one reconstructed day:
`STOCK_COUNT_RECONSTRUCTION_2026-09-21.md`.

## Ops job stops: four kinds of row, one registry

An ops job (a driver-day) carries four row types: `ops_job_items` (machine
top-up), `ops_job_tasks` (non-machine stop), `service_notices` (repair) and
`stock_checks` (count). The last two are 2026-09-19 (plans:
`SERVICE_NOTICE_PLAN_2026-09-19.md`, `STOCK_CHECK_PLAN_2026-09-19.md`).

- **`App\Support\OpsJobStopRegistry` is the only writer of a stop's place in the
  visiting order.** Renumber / sequence / the Route page send `{type, id}`; add
  the next row type to `TYPES` there (and to `RemoveEmptyOpsJob`, which must
  treat a job holding ANY stop as non-empty — every stop cascade-deletes with
  its job). Never grow another `if type === …` at a call site.
- **Never put a repair or a count on `ops_job_items`.** That table feeds stock-in,
  freeze, tally, cms sync, the pick list and ops performance.
- **"Stock Count" in the UI is `stock_checks` in code.** `stock_counts` /
  `stock_count_items` / "Daily Stock Count" are the nightly machine-reported
  valuation snapshot — unrelated; the two never read or write each other.
- **A stop's machine need not share the job's operator** — operator-1 jobs carry
  sibling operators' machines (~16% of items, prod 2026-09). The rule is
  `ManagesOpsJobStops::vendVisibleToViewer()`; the tenancy boundary of a stop is
  its JOB's operator (`ScopesOpsJobToViewer`), on every route.
- **Stock Count sync is per machine kind** (`App\Services\StockCheck\Sync\*`,
  bound in `AppServiceProvider`). It applies the variance, never the counted
  figure. mark1 cannot set a VMC's qty, and a CityBox chiller is refused — read
  the class docblocks before changing either. A new machine kind that owns its
  stock differently is one more `StockCheckSyncTarget`.
- A channel the system shows as empty is never drawn (Brian: a spot check cannot
  validate a sold-out channel) — `StockCheckSampler::eligible`.
- `Eloquent\Collection::only()` / `keys()` speak MODEL ids. The sampler draws by
  position and calls `toBase()` first; a random draw over real query results
  came back empty without it (`StockCheckSamplerTest`).

Regression coverage: `tests/Feature/ServiceNoticeTest.php`,
`tests/Feature/StockCheckTest.php`, `tests/Feature/OpsJobStopsTest.php`,
`tests/Unit/StockCheckSamplerTest.php`.

---

# Laravel Boost guidelines

Curated by Laravel maintainers for this application. Follow closely.

**This app: Laravel 12.7 / PHP 8, Inertia 2 + Vue 3, Tailwind, Horizon,
Passport, Spatie Permission, Telescope, Clockwork, MQTT client.** Check the
installed version before applying an example from other Laravel docs — Boost
examples from another major version do not transfer.

## Grab (GrabMart): the store is the merchant, and Grab is told less, not more

Plan, evidence and the as-built table: `GRAB_REVAMP_PLAN_2026-10-29.md` (Phase 0 + 1 on 2026-10-29; Phases 2–5
open). Every credential on prod is `mart.partner_api`. Config: `config/grab.php`.

- **A Grab call is resolved by merchantID, never by machine code first.** `DeliveryPlatformService::resolveMappingVend()`
  is the one lookup for the menu pull and the order submit: the SELLING row of that merchant (ref number, else
  `platform_ref_id`); `partnerMerchantID` only breaks a tie. Grab keeps the
  partnerMerchantID a store was ACTIVATED with, so a store moved to another machine keeps sending the old code
  (4-C7CCRTEJJYUJR6 sent 2114 for months while bound to 2401 — every menu pull and order failed).
- **"Selling" is one rule: `DeliveryProductMappingVend::isSelling()` / `scopeSelling()`** — binding open
  (`end_date` NULL), on (`is_active`), AND its ref number not Inactive (Brian, 2026-10-29: Inactive on the Delivery
  Platform Ref Numbers page alone switches a store off — ops set it there, and until then it changed only the
  pickers, so GoWell 2870 kept selling on a closed listing). The menu pull, orders, every notify, the daily sync
  and `grab:menu-diff` read it; a row with no ref number linked is judged by its binding. An open row whose ref is
  Inactive counts as paused: Grab gets the paused 4xx, and the pause re-assert keeps the store closed on Grab
  (2871: ref Inactive, Grab still listing it). Never filter `is_active` alone for "sells on Grab" again.
- **Store ↔ machine bindings have one writer: `GrabStoreService`** (Grab Stores page `/grab-stores`, DEPLOYED
  2026-10-30 `e5273f2866`). A merchantID moves between machines over time. A `delivery_product_mapping_vend` row
  is ONE period (`start_date` → `end_date`, `bound_by` / `unbound_by` / `unbind_reason`), never edited in place.
  - Move = close + open at the same instant.
  - At most one open binding per store and per machine, checked under a lock. There is no DB unique index until
    the 4-C7CDNZDXKEBJPE / 2658 leftover is closed from the page.
  - Every bind, unbind, pause, resume and switch-off is a `delivery_platform_store_events` row (`user_id` null =
    system). The old Product Mapping Bind / Unbind / Pause / Pause All and Ref Number create / edit call the
    service: never `DeliveryProductMappingVend::create()` or set `end_date` / `is_active` by hand.
  - Unbind pauses the store on Grab and bind reopens it.
  - Inactive / Active tells Grab at once.
  - A template with an open binding cannot be deleted.
  - "Pause until" is reopened by `grab:resume-due-pauses` (every 5 min).
  - HIPL staff see every operator's stores (DCVIC / KMY / ARK / KEA / NF are outside OperatorScope's group), and
    other users only their own.
  - **Edit** (`editStore`) changes merchantID (asked of Grab unless ticked), operator and remarks. The operator picks
    the Grab account, so it changes only while the store is on no machine.
  - **On Grab now** (`GET /grab-stores/{id}/menu`) shows `buildMenu()` line by line with each slot and why Grab
    cannot sell it. It is built with no signed-in user, so the viewer's product / machine limits never drop a line.
  - Grab Platform ID and Machines left the menu 2026-10-30; their pages and controllers were deleted 2026-11-01 and
    their old addresses redirect to `/grab-stores`.
- **A machine leaving its Site stops its Grab store** (Brian, 2026-11-19; `App\Services\Grab\GrabSiteGuard`, run from
  a `Vend` `updated` listener in `AppServiceProvider` on any `customer_id` change, never fails the save). Grab lists the
  store at the Site it was set up at (the binding's `customer_id`), so unbinding the machine from that Site or moving it
  to another one PAUSES each selling open binding of the machine on Grab — reason "Machine 2338 moved from Site … to …",
  event data `site_change` {from, to}. It resumes on its own only when the machine is back at that Site, or that Site is
  updated to where the machine is (Update on Grab → Done, or the GrabMerchant check seeing the new postal code), and
  only if this rule's pause is the binding's latest pause/resume (a person's pause always stays). A binding with no Site
  on record takes the one the machine just left. Raw `DB::table('vends')` updates bypass it, like every listener.
- **Operation Dashboard Grab badge: green sells, red does not** (Brian, 2026-11-19; `App\Support\Grab\GrabStoreHealth`, the
  ONE rule for the badge and the "Grab Store" filter, request `grab_store_state` = `problem` / `selling` / `none`, in
  `HasFilter`). Red = an open binding that is paused, whose store is Inactive, whose machine is on no Site, or whose
  machine is at another Site than the binding's `customer_id`. Rows get `grab_stores` from the MACHINE
  (`VendController::attachGrabStores`, one query per page), so an unbound machine shows its store too; hover lists the
  reasons, click opens Grab Stores. `problemSql()` and `forVends()` must agree; `GrabSiteGuardTest` pins it. Regression
  coverage: `tests/Feature/GrabSiteGuardTest.php`, `tests/Feature/OpsDashboardGrabBadgeTest.php`.
- **Every failed exchange with Grab is kept 30 days** (Brian, 2026-10-30; Grab → **Grab Logs** → Errors
  `/grab-logs/errors` (was `/grab-errors`, which still redirects), a count on each Grab Stores row, the details in the store's History). The ONE writer is
  `App\Support\Grab\GrabApiErrorRecorder` (`delivery_platform_api_errors`, never throws):
  - **Outgoing:** any call to a `*.grab.com` host answered ≥ 400 or not at all. It is caught from Laravel's HTTP
    client events in `AppServiceProvider`, so a new Grab call is covered with no work. The account comes from the
    hidden Context the `Grab` model sets. Pausing a store Grab already has closed (409) is not an error.
  - **Incoming:** any Grab callback we answer ≥ 400, crash included, caught by `grab.callback-errors`, the
    outermost middleware on the Grab routes.
  - **Missed orders:** `grab:missed-orders` (03:30, yesterday; `--days` / `--store`) compares Grab's
    `GET /partner/v1/orders` per store that was on a machine that day with ours. Each order we never stored is
    kept once (`order_missed`).
  - **Never stored:** OAuth request bodies, any key named like a secret or token, and the customer (`receiver`).
  - **Retention:** `grab:prune-api-errors` (03:45).
  - **Who sees what:** client users see only their own stores' errors; HIPL also sees errors tied to no store.
  - **Updates for unknown orders:** an order update for an order we never stored answers 404, never 500. In
    2026-10 it crashed 96 times on machine 4754, whose orders had been refused while Grab reopened it.
- **Grab is the ONLY source for promotions; ConnectVend keeps no campaign of its own** (Brian, 2026-10-31: "single
  source of truth … from Grab API only"). Delivery Platform → **Grab Promotions** `/grab-promotions` is one page: the
  list is what Grab runs, and New / Edit / End on it call Grab. The old Grab Campaign pages
  (`DeliveryPlatformCampaignController`, `Pages/DeliveryPlatformCampaign/*`) are gone; `/delivery-platform-campaigns`
  redirects. Their tables (`delivery_platform_campaigns`, `_items`, `_item_vends`) stay as history and are never
  written; nothing new reads them except the leftover check below.
  - **The list** is the mirror: `grab:mirror-campaigns` (at :05, :15 …, never in the pause re-assert's minute)
    through `App\Services\GrabCampaignMirror` reads `GET /partner/v1/campaigns` (ongoing + upcoming, ≤ 100 each)
    per Active / bound store into `delivery_platform_live_campaigns`, plus one `delivery_platform_campaign_reads` row
    per store. A campaign a good read no longer lists gets `gone_at` (pruned after 30 days); a failed read changes
    no row. The page groups rows by maker + Grab account + name + discount + conditions + quotas, so one promotion
    on 48 stores is one row (`GrabPromotionController::group`).
  - **Writes** go through `App\Services\GrabPromotionService`, one queued `SendGrabPromotion` per store
    (POST / PUT / DELETE `/partner/v1/campaigns`), sent ONCE (`tries = 1`, claimed pending → sending): a lost answer
    may already be a campaign on Grab, and Grab refuses the same items in two campaigns. The store is re-read right
    after each send. While a send to a campaign is open, Edit / End on it are refused.
  - **The send log** `delivery_platform_campaign_sends` (GrabPromotionService its only writer) records who asked
    what, the exact body and Grab's answer. It is the page's "Sent to Grab in the last 24 hours" box and how a row
    reads "Made in ConnectVend" (a successful create carrying that Grab id, `DeliveryPlatformLiveCampaign::createSend`).
    It is never read as what is live.
  - **The form** picks stores (machine · site · merchant ID) and one of 8 deals that need nothing picked
    (`GrabPromotionController::DEALS`; Brian 2026-11-01: no SKU picking). An item deal takes every item on each
    store's menu at send time (`GrabPromotionService::menuItemIds`: "P" ids on the machine menu, template item ids
    otherwise). Amounts are validated as cents and sent to Grab in dollars, times in UTC.
  - **Leftover** = a campaign the OLD pages made (`delivery_platform_campaign_item_vends.platform_ref_id`) that they
    believe ended (inactive, past its end, or on a closed binding) while Grab still runs it — the failed-DELETE case
    behind "same item in two campaigns". End it from the page.
  - **A store leaving its machine** ends the promotions ConnectVend made on it (and leftovers), found in the mirror
    (`GrabPromotionService::endForStore`, from `GrabStoreService::afterClose`); merchant-app and Grab-team ones stay.
  - Never decide what runs from ConnectVend's rows; read the mirror. Regression coverage:
    `tests/Feature/GrabPromotionsPageTest.php`, `tests/Feature/GrabPromotionsMirrorTest.php`.
- **The order webhook answers fast and is idempotent.** One writer per orderID (cache lock); a repeat answers
  200 with the stored order; a Grab edit (`featureFlags.isMexEditOrder`) is kept in `request_history_json` +
  `is_edited` for a person, never re-allocated blind. Grab calls (mark ready, cancel) run in
  `ProcessDeliveryPlatformOrder`, never in the webhook — Grab allows 10 s and re-sends what it did not see
  answered. A store mark1 does not sell, or an item it does not list, is a JSON **4xx**, never a 5xx (a 5xx is
  retried and dies silently).
- **Stock held for Grab is read from open orders** (`DeliveryProductMappingService::heldQtyByChannel`: allocated,
  not cancelled, not dispensed, within `ORDER_EXPIRED_HOURS`, status not in `STATUSES_NOT_HOLDING_STOCK`).
  `delivery_product_mapping_vend_channels.order_qty` is a legacy counter that double-counted; nothing reads it.
- **Grab tokens are renewed before they lapse** (2026-11-01). A token lasts 7 days; nothing renewed one on a
  schedule, so quiet or paused accounts lapsed and every call was refused (DCVIC from 2026-10-29 19:40, LEA
  2026-10-31). `grab:renew-tokens` (hourly at :48, `App\Services\Grab\GrabTokenKeeper`) renews production
  accounts within 24 h of `external_oauth_tokens.expired_at`, which now holds the real expiry (it held Grab's
  `expires_in` seconds, read as 0000-00-00); a failed renewal waits 6 h. A call answered 401 — menu notify, store
  status, the promotions mirror — renews once and asks again (`GrabTokenKeeper::retryOnUnauthorized`).
- **A notify Grab refuses is handled, not dropped.** 409 "sync menu too frequently, retry after N seconds" puts the
  notify back after N + 15 s (up to 3 times); a store Grab answered 403 "merchant not be integrated yet" in the last
  day is not notified (ARK 4-C73WV2JKAFCABE on 2804). The nightly `grab:sync-all-menu` sends one store every
  `grab.daily_sync_spacing_seconds` (3), not all at 00:00 (429 for 13–16 stores a night).
- **Tell Grab to re-pull only when the menu changed.** Every path goes through
  `NotifyDeliveryPlatformUpdateMenu::debounced()` (one delayed job per store, skipped when the built menu equals
  `last_menu_json`, `startTime` ignored, keys sorted); only the daily `grab:sync-all-menu` forces. Paused or
  ended stores are never notified. Never `dispatchSync` a notify again: it ran before the channel sync and sent
  ~750 full syncs a day. Stock / price changes belong in Grab's Update Menu Record / Batch (Phase 2).
- **Menu prices are stored cents** (`getRawOriginal('amount')`), integers on the wire; never `round($dollars * 100)`.
- **Grab Menu Sync: every change sent to Grab is followed to Grab's own SUCCESS** (Brian, 2026-11-21: "one tab which
  will record every action and whether it is fully synced … the details on each of the machines"; "should self check
  if Grab already has the price rule"). That night two company-rule saves drew 429 "too many requests" for 30 and 16 of
  63 stores, nothing asked again, and Grab's prices ended up mixed. Page Grab → **Grab Logs** → Menu Sync `/grab-logs/menu-sync` (one menu entry with an Errors tab, Brian 2026-11-21; `/grab-logs` opens the first tab the user may see, the old `/grab-menu-sync` redirects with its filters; the page's own `/grab-menu-sync/*` calls are unchanged)
  (permission `read delivery-platform-product-mappings`; Ask again / Check now need `update`), plus the **On Grab**
  column on Menu & Prices' store list (each store's latest row, polled every 15 s while one moves).
  `App\Services\Grab\Menu\GrabMenuSyncTracker` (container singleton) is the ONLY writer of `grab_menu_syncs` (one
  row per change: who, operator, kind, summary in words) and `grab_menu_sync_stores` (one per store it reached):
  - **A writer wraps its change in `record()`**; every `NotifyDeliveryPlatformUpdateMenu::debounced()` inside it adds the
    store, and asks of one change are spaced `grab.daily_sync_spacing_seconds` (3 s) apart. Nested `record()` calls
    ride on the outer one. Wrapped today: company rule, product sub-category / typed price, fill from templates,
    Product → Edit (`productChanged`), store own rule / back to company / typed price, menu switch, Grab Stores
    add / put on / move, the nightly `grab:sync-all-menu`. A NEW path that notifies Grab after a price or menu change
    wraps itself the same way, or its change reaches Grab unlogged.
  - **Statuses**: waiting → sent (Grab took the ask) → pulled (Grab's GET /merchant/menu, recorded on EVERY pull by
    `UpdateDeliveryMenuJson`) → synced (Grab's menu sync webhook SUCCESS, `ProcessGrabMenuWebhook`). turned_away =
    refused, asked again at `retry_at`; failed = given up / Grab's job FAILED; skipped = store not selling. A notify
    job reports for EVERY open row of its store, so a change that rode along on another job is followed too.
  - **Retries**: 409 as before (Grab's wait + 15 s, 3 times); **429, 5xx or no answer: 1, 2, 4, 8, 15 min (+ ≤30 s),
    5 times** (`MAX_BUSY_RETRIES`). Before 2026-11-21 a 429 was dropped.
  - **`grab:check-menu-sync`** (every 10 min at :07): sent > 20 min with no pull → asked again (twice, then failed);
    pulled > 20 min with no SUCCESS → synced ("confirmation never came"); a waiting row idle 30 min → queued again,
    and failed once it is 3 h old (its job keeps throwing before Grab, e.g. no token) or its store link is gone.
    Then each selling Grab store's prices + items on Grab (`last_menu_json`, stock ignored) are compared with
    `buildMenu()` now; a store that differs on TWO checks in a row (a planogram change is on its way through its own
    unlogged notify for a few minutes), or whose last row failed, is sent again, forced, under one "System check" row,
    at most once an hour — once a DAY for a store whose last row failed (GFSBPOS-800-085 has failed nightly on "subCategories
    shouldn't be empty" since 11-11; hourly would ask Grab 24 times a day for nothing); matching stores get `last_checked_at`. 403-refused stores are left out.
  - Kept 90 days (`grab:prune-menu-syncs`, 03:50). Coverage: `tests/Feature/GrabMenuSyncTest.php`.
  - **When each part last changed on Grab** (Brian, 2026-11-21: nobody can open a store's live menu on Grab). Each pull
    stamps the store link (`delivery_product_mapping_vend`): `grab_menu_pulled_at`, and when what Grab took changed
    from the copy before it, `grab_prices_changed_at` (`prices()`) and `grab_items_changed_at` (`listing()`: the
    categories without price, stock, availability or the selling-time date, KEYS SORTED — `last_menu_json` is a MySQL
    JSON column, which reorders keys, so an unsorted compare reads every pull as a change). Plain table updates. Menu &
    Prices' store list shows them, the rule's set time (own rule or company rule), the store's Grab name + address and
    its Grab orders over L30d / L7d / yesterday / today. Tracking began 2026-11-21, so older stores read "no change seen yet".
- **A store's Grab name and address: website read, or typed by a person** (Brian, 2026-11-21). No Grab API gives
  them. `App\Services\Grab\GrabStoreProfiles` is the one writer of `delivery_platform_ref_numbers.grab_*`: the
  GrabMerchant website read (`POST /grab-stores/grab-profiles`, the desktop scheduled task `grab-store-address-check`,
  every 3 days since 2026-11-21) or Grab Stores → Edit (`typed()`: `grab_profile_source` = typed +
  `grab_profile_user_id`, same postal-code check and Site-changed follow-up as a read). The next website read replaces a
  typed one; `grabProfilesCheckedAt` counts website reads only. Coverage: `tests/Feature/GrabStoreProfilesTest.php`.
- **Grab Menu & Prices: the machine is the menu** (Brian, 2026-11-01: "use back the original product mapping from
  the machine … disable the remover of any SKU"; page `/grab-menu`, plan §10). A store whose ref has
  `menu_from_machine_at` set lists every product on its machine's active slots — one Grab item per product, id
  **"P" + products.id** (`GrabMenuItemId`), stock summed over its slots less units on open orders
  (`GrabMachineMenu::heldQtyByVendChannel`, by `vend_channel_id`). No SKU is added or removed by hand and there are no
  per-store exclusions; a planogram change reaches Grab with the machine's next channel report.
  - **Price = the store's rule** (Brian, 2026-11-10: "the user able to set the different price rule for some
    stores"): its own (`grab_store_price_rules`, with a note why) else its operator's company rule
    (`grab_menu_settings`, one per operator; HIPL staff set any operator's). `GrabPriceRuleResolver` is the ONE
    place that decides it; every price goes through a `GrabPriceRule` value object (mode, tier, multiplier, step,
    scope) and `GrabPriceList`, all from `GrabMachineMenu::lines()` — so the menu Grab pulls, order intake,
    promotions and the page's preview agree. `rp` = the chosen RP tier's `selling_prices` amount; `rp_multiplier` =
    that × `multiplier_bp`/10000, ALWAYS rounded UP to `round_up_cents` (10¢ or $1) in integers
    (`GrabPriceRule::multiply`); `custom` = typed prices: the company's in `grab_menu_products.custom_amount`, a
    store's own in `grab_store_custom_prices`. Store rules are written only by `GrabStorePriceRuleService` (store
    event `price_rule`; notifies only that store, and only once it is on the machine menu). The page's store panel
    shows Grab-today vs after for a saved or draft rule (`GrabStorePreview` + `GrabMenuChange`, matched by product
    from `last_menu_json`); nothing switches without a review modal (no `window.confirm`). Coverage:
    `tests/Feature/GrabStorePriceRuleTest.php`. A product with no price under the rule, or no Grab sub-category
    (`grab_menu_products.sub_category_json`), is not listed — never sold at $0. The Grab category is the operator's
    `category_json`, always AVAILABLE.
  - **"Each store's Site RP" = rp_type 0** (Brian, 2026-11-21: "allow user to set each RP with multiplier" — RP3 is
    already dearer, so RP3 × 1.25 was too high). The tier is then each store's machine's Site tier
    (`customers.selling_price_type`, the same column the machine sells by), and an `rp_multiplier` rule carries one
    multiplier per tier (`tier_multipliers_json`, bp, on both rule tables; `multiplier_bp` = RP2's). A product with no
    price on the Site's tier, or a machine on no Site, is priced at RP2 × RP2's multiplier, so it stays on Grab
    (Brian's choice). `GrabPriceRule::tierFor` / `multiplierFor` and `GrabPriceList` (given the store's
    `siteTier`) are the rule; a rule naming one tier (1–5) is unchanged and ignores the Site. Before this every
    store was priced from ONE tier whatever its Site's (prod 2026-11-21: HIPL's 63 Grab stores = 46 RP2, 13 RP3,
    4 RP4 sites). Coverage: `tests/Feature/GrabSiteTierPriceRuleTest.php`.
  - **Writers:** `GrabMenuService` (company rule, products; notifies the operator's machine-menu stores),
    `GrabStorePriceRuleService` (store rules) and
    `GrabStoreService::setMenuSource` (switch a store, event `menu_source`). Product → Edit RP / name changes call
    `GrabMenuService::productChanged`.
  - **Putting a store on a machine = one window, no template** (Brian, 2026-11-11: "straight away … the product
    mapping from that machine … prompt the user to finish … then save"; the old Product Mapping tab is to be retired).
    Add store / Put on machine / Move on Grab Stores show `GrabStoreSetup::preview` (the machine's products priced
    under the company rule or a draft own rule, `GrabMachineMenu::linesFor`) and ask there for what is missing — a
    Grab sub-category, a typed price — and the price rule (company, or the store's own RP tier × multiplier). Save
    applies it (`GrabStoreSetup::apply`) then binds; every new store starts on the machine menu and a store still on
    a template switches when moved or put on a machine again (`GrabStoreService::willUseMachineMenu`: only a store
    someone put back on its old menu stays). The link still carries a template (DB column NOT NULL):
    `defaultTemplateFor()`, the operator's most-used, which Grab never sees. Coverage:
    `tests/Feature/GrabStoreSetupTest.php`, `tests/Feature/GrabNewStoreMachineMenuTest.php`.
  - **Orders** for "P" items are allocated to the slots holding the product, most stock first, only when they hold
    enough together (`DeliveryPlatformService::createMachineMenuOrderItems`); the order line and slot lines carry no
    template ids (`order_item_vend_channels.delivery_product_mapping_vend_channel_id` is nullable), and the drop reads
    the order line's product. Bare numeric ids still go the template way, so orders in flight survive a switch.
  - A template whose open stores are all on the machine menu is read-only (`DeliveryProductMapping::followsMachines`);
    the bridge sync never switches a machine-menu store off for an empty template. Stores still on a template are
    untouched. Coverage: `tests/Feature/GrabMachineMenuTest.php`.
- **Asking Grab to change a store (Update on Grab, Brian 2026-11-11): HIPL stores only.** Grab takes no NEW request by
  email (help@grab.com answers only on a CRM thread; every past relocation went there, never to the Unilever AM), so
  Grab Stores prepares it: one store = GrabMerchant app (Store → Address, a go-live date, 9:00 that day, 2 address
  changes a month), several = Grab's Help Centre form (copy-ready English text + link, `GrabStoreChangeRequests::HELP_CENTRE_URL`).
  "I've sent it" records store event `grab_change_requested` (kind, route, address, go-live), "Done" `grab_change_done`;
  the row shows the open request. No table, no email sent. The other operators change their stores themselves in the
  app. **An open Grab link's Site is its machine's CURRENT Site** (`DeliveryProductMappingVend::currentSite`; Brian
  2026-11-11): a machine moved in Setting/Edit (Unbind Machine & Site → Save Site) keeps its Grab store, so Grab Stores,
  Promotions and Menu & Prices show where it is now, the window fills in that address, and `siteChangedFrom()` flags the
  Site the link was set up at ("Site changed (was …)", plus a banner in Setting/Edit) until an address request is marked
  Done, which records the new Site on the link. Ended links keep their own Site for history. Coverage:
  `tests/Feature/GrabStoreChangeRequestTest.php`.
- **Grab ends any pause after 24 h.** `delivery:sync-store-pause --apply --only-if-open` runs every 10 min
  (`GRAB_PAUSE_REASSERT`) over open rows that are paused or whose ref number is Inactive, asks Grab's store status
  and re-pauses only a store Grab reopened; a merchant selling on another row is never paused. Calls are spaced `GRAB_STORE_API_SPACING_MS` (300; Grab allows 5 a second for the
  store endpoints, and the first prod run's burst drew 429s); a 429 stops the run; a store Grab answers 403 or 401 for
  (DCVIC's 11, paused since 2025-12-29 — Grab no longer lets us act for them; 401 since 2026-10-29 21:00) is skipped
  for 24 h with one warning, not an ERROR every run.
- **Webhook auth**: `VerifyGrabWebhook` (`grab.webhook`) checks the Passport client-credentials token Grab sends
  (clients `GRAB_WEBHOOK_CLIENT_IDS`, 3 and 4 on prod). `GRAB_WEBHOOK_AUTH` = `log` until the log shows no
  "Grab webhook auth would refuse" for real Grab traffic, then `enforce`. `auth:api` cannot do this (the token has no user).
- **Deleting a campaign or campaign item ends it on Grab first** (`DeliveryPlatformCampaignService::terminateOnPlatform`).
- Read-only checks: `grab:health [--days=]`, `grab:menu-diff [--details]`. Pruning `delivery_platform_menu_records`:
  `grab:prune-menu-records`, scheduled only when `GRAB_MENU_RECORDS_KEEP_DAYS` is set.

Regression coverage: `tests/Feature/GrabOrderWebhookTest.php` (built from a real prod Mart order,
`tests/Support/Grab`), `tests/Feature/GrabMenuTest.php`, `tests/Feature/GrabWebhookAuthTest.php`,
`tests/Feature/GrabCampaignAndUpkeepTest.php`, `tests/Feature/GrabInactiveRefNumberTest.php`,
`tests/Feature/SyncDeliveryStorePauseTest.php`, `tests/Feature/GrabStoresTest.php`,
`tests/Feature/GrabApiErrorsTest.php`, `tests/Feature/GrabMachineMenuTest.php`.

## Code style

- Follow existing conventions in the application.
- Use Laravel conventions and established patterns.
- Use PHP 8.x features where appropriate.
- **Run Laravel Pint before considering PHP code complete.**
- Prefer clear, maintainable code over clever abstractions.

## Laravel

- Use built-in functionality whenever possible.
- Prefer Eloquent models and relationships over hand-written SQL.
- Form Requests for validation.
- Policies and gates for authorization — and see the permissions section above:
  permission *definitions* only ever change in `RolePermissionSyncSeeder`.
- Middleware for cross-cutting request concerns.
- Use the service container and dependency injection.
- Named routes and route model binding.
- Config files over hard-coded environment-specific values.

## Database

- Eloquent relationships over manual joins where practical.
- Migrations for all schema changes.
- Define appropriate indexes and foreign keys.
- Factories and seeders for test data.
- **Avoid N+1** — eager load relationships.

## Controllers

Keep them lightweight. Complex business logic goes to `app/Services`,
`app/Jobs`, or an action class — the app already has `Services/`, `Jobs/`,
`Observers/`, `Contracts/`, `ValueObjects/`; use them rather than inventing a
new layer. Form Requests for validation, route model binding, appropriate
Laravel responses.

## Models

Eloquent relationship methods; casts for appropriate attributes;
accessors/mutators where they improve readability; scopes for reusable query
constraints; factories for test setup.

## Validation

Prefer Laravel's validation facilities. Form Request classes for complex
request validation. Meaningful rules and messages.

## Testing

- Every new feature gets appropriate tests.
- Every bug fix gets a regression test where practical.
- Prefer Pest if Pest is installed.
- Run the smallest relevant test set first; the full suite when appropriate.

## Frontend

Inertia + Vue 3 with Tailwind is the stack — follow it. Reuse existing
components before creating new ones. Do not introduce another frontend
framework without a clear reason.

## Environment

- Never hard-code secrets. Never expose `.env` values to users.
- Read config through `config()`, not `env()`, outside config files.
- Do not modify `.env` unless explicitly required.

## Documentation

Use Laravel Boost's documentation tools when Laravel-specific information is
needed, and check installed package versions before applying examples.

---

# Performance

Optimise for performance as a default, not an afterthought — but with evidence.
Telescope and Clockwork are installed; use them rather than guessing.

The DB is large: `vend_transactions` ~4.8M rows, `gp_metrics` ~2.4M,
`vend_temps` ~12M, `stock_count_items` ~2M. Full-table scans are not free here.

- Read `data_dictionary()` on the `sys-happyice` MCP before writing reporting
  queries — it documents which tables are pre-aggregated (`gp_metrics`,
  `fact_*`, `customer_period_summaries`) versus raw truth, and the canonical
  metric definitions. Improvised SQL will not tally with the dashboards.
- Prefer the pre-aggregates for dashboard/trend work; reserve
  `vend_transactions` for genuinely transaction-level questions.
- Avoid `vend_records` for financial accuracy — legacy, drifts, never
  reconciled.
- Chunk or queue heavy work (Horizon is installed); do not block a request.
- **Never correlate an EXISTS on two columns with an OR.** MySQL cannot use an
  index for `WHERE a = outer.x OR b = outer.y` inside a correlated subquery — it
  re-scans the whole inner table per outer row. Write one EXISTS per key and OR
  them (`EXISTS(A OR B)` ≡ `EXISTS(A) OR EXISTS(B)`, and `NOT EXISTS(A OR B)` ≡
  `NOT EXISTS(A) AND NOT EXISTS(B)`). The Auto-Refunded filter did this over
  refund_tickets' two link keys and simply never returned on a five-day card
  filter (`VendTransaction::scopeApplyRefundedFilter`, fixed 2026-09-09).

# Production database

`sys-happyice` MCP is read-only against live production. Use it to confirm
schema and real values before writing migrations or queries — do not infer
schema from model files alone.


## Omise webhooks are verified against Omise, not trusted

`POST /api/v1/payment-gateway-status/omise` is unauthenticated and Omise does
not sign events, so `App\Services\Payment\WebhookVerifier` re-reads the charge
with the merchant's secret key (`GET /charges/{id}`) and compares status,
amount (minor units per operator currency) and `metadata.order_id` before an
APPROVE dispenses or a REFUND marks a sale refunded (audit M3-01, 2026-09-15).
Mode is `config('payment.webhook_verification')`:

- `log` (config default) — the webhook is processed exactly as before; the
  verdict is written by `VerifyPaymentWebhook` on the `low` queue. Grep
  `payment.webhook.verify` in `storage/logs/laravel.log`; a `mismatch` line is
  a webhook that `enforce` would have refused. Live day one: 9/9 `verified`,
  139–218 ms per check.
- `enforce` (**prod since 2026-09-15 22:09**, `.env` `PAYMENT_WEBHOOK_VERIFICATION=enforce`) — inline; MISMATCH is refused with HTTP 200 (so Omise does not
  retry) and no state change; UNVERIFIABLE (Omise API down/slow, 8 s timeout)
  is allowed through with a warning, because refusing would stop every QR sale
  during an Omise outage and an attacker cannot cause that condition.
- `off` — the pre-2026-09-15 behaviour. Never ship it.

Enforce was switched on after 114/114 log-mode verdicts came back `verified`
(126–294 ms) and the first inline verdicts dispensed normally. To fall back,
set the env to `log` (never `off`). Fiuu verifies its own
signature in `PaymentController`; Midtrans is unused. Regression coverage:
`tests/Feature/PaymentWebhookVerificationTest.php`.
