<?php

namespace Database\Seeders;

use DB;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * THE SINGLE SOURCE OF TRUTH FOR ROLES AND PERMISSIONS.
 * =====================================================
 * Every permission the app checks, and every role that holds it, is declared in
 * the $permissionsData table below. To change access, amend that table - do not
 * write a new one-off seeder and do not seed permissions from a migration. Both
 * of those get silently undone the next time this runs, because this rebuilds
 * the whole set from scratch.
 *
 * 2026-08-10: the historical one-off seeders are RETIRED as no-ops for exactly
 * that reason — ProdOwnerPermissionsSeeder (would strip prod_owner back to its
 * old 12 grants) and DashboardPerformanceLitePermissionSeeder (would revoke
 * 'read/export dashboard-performance' the 2026-08-09 sheet sync grants). The
 * older PermissionSeeder / ExportPermissionSeeder / CustomerPermissionSeeder /
 * ObserverRoleSeeder era predates this seeder and is equally superseded.
 *
 *     php artisan db:seed --class=RolePermissionSyncSeeder
 *
 * HOW TO AMEND
 *   - new permission : add a tuple  ['thing', ['read','export'], ['role', ...]]
 *   - grant to a role: add the role name to that tuple's third array
 *   - new role       : just name it - roles are created automatically (below)
 *   - revoke         : remove the role from the tuple. Removing a tuple deletes
 *                      the permission itself, so anything still checking it
 *                      starts 403ing. Grep first.
 *
 * SAFETY PROPERTIES (relied on - keep them true)
 *   - ATOMIC, in the DB *and* in Spatie's cache. The unbind / delete / rebuild
 *     all happen in ONE transaction (delete(), not truncate(): TRUNCATE is DDL,
 *     implicitly commits, and would dissolve the transaction around it) AND the
 *     registrar is pointed at a process-local 'array' store for the duration.
 *     Both halves are needed: the cache is what actually decides access, it is
 *     not transactional, and Permission::create() publishes the map it reads.
 *     Restoring the real store and flushing it happens in a finally block, so a
 *     failed run cannot leave a half-built map cached for 24h.
 *   - ROLES ARE CREATED, not skipped. The old code looked a role up and skipped
 *     it when absent, which is exactly how prod_owner's grants vanished - the
 *     tuples named a role nothing had created and every grant was dropped in
 *     silence. A role that had to be created is reported on the console; if you
 *     see one you did not expect, it is a typo in a tuple.
 *   - Direct per-user grants (model_has_permissions) are DESTROYED, not skipped:
 *     that FK is ON DELETE CASCADE, and a query-builder mass delete fires no
 *     model events, so they vanish with no error and no console line. There are
 *     none today and there should stay none - grant through a role.
 *
 * Changes apply on the next page load - no logout needed. HandleInertiaRequests
 * shares permissions from a plain closure in share(), which Inertia evaluates on
 * every response. The real caveat is different: that closure reads
 * roles->first()->permissions, so a user with TWO roles only ever sees the
 * first role's permissions in the Vue sidebar.
 */
class RolePermissionSyncSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Nothing is unbound or deleted here any more - the whole rebuild is one
        // transaction at the bottom of this method, so there is no window where a
        // live user holds zero permissions. See the class docblock.
        //
        // Define permissions and link them to roles based on the data from the file
        $permissionsData = [
            [
                'mcp-tokens',
                ['read', 'manage'],
                ['superadmin', 'admin'],
            ],
            [
                'visitor-history',
                ['read'],
                // 2026-08-01: superadmin ONLY. Login sessions / IP / device / per-page
                // dwell time for every user is audit data, so it stays off the admin
                // tier. Keep 'superadmin' listed even though Gate::before already lets
                // it pass - HandleInertiaRequests shares the ROLE's permission rows, so
                // dropping it here would hide the sidebar item from superadmin too.
                ['superadmin'],
            ],
            [
                'dashboard',
                ['read', 'export'],
                // 2026-08-09 sheet sync: + prod_owner, together with the full
                // "Dashboard > Performance" grant on the tuple below (see the
                // warning there — this is a deliberate widening; the role also
                // keeps dashboard-performance-lite, so both links render).
                // Before 2026-08-09 prod_owner was deliberately NOT listed here:
                // the sheet's tick was honoured by 'dashboard-performance-lite'
                // alone and the section rendered via Authenticated.vue's
                // ['read dashboard', 'read dashboard-performance-lite'] "any of
                // these" gate. That history matters if the widening is reverted:
                // removing prod_owner here does NOT hide the section for it.
                //
                // 2026-08-10: this seeder is the ONLY place prod_owner (or any
                // role) is granted anything. ProdOwnerPermissionsSeeder and
                // DashboardPerformanceLitePermissionSeeder are retired no-ops.
                ['superadmin', 'admin', 'supervisor', 'observer', 'prod_owner', 'technician', 'operator_admin', 'operator_supervisor', 'licensee', 'hid_user'],
            ],

            [
                'dashboard',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin'],
            ],

            [
                'dashboard-performance',
                ['read', 'export'],
                // 2026-08-05 sheet sync: + prod_owner
                // 2026-08-06: - prod_owner. Performance (LITE) instead, sourced from
                // vend_product_records so figures are narrowed to their own products.
                // 2026-08-09 sheet sync: + prod_owner AGAIN, per the sheet's
                // "Dashboard > Performance" row, which ticks Prod Owner.
                // READ THIS BEFORE COPYING THE PATTERN: the full Performance page reads
                // vend_records, which has NO product dimension, so prod_owner now sees
                // WHOLE-MACHINE revenue, not just their own products. That is a widening
                // of what 2 live users can see. dashboard-performance-lite is still
                // granted, so both links appear. If the sheet meant "Performance (Lite)",
                // remove prod_owner here and add a Performance (Lite) row to the sheet.
                // 2026-09-13 (Brian): - prod_owner. Lite only; the whole-machine page
                // is closed to them. DashboardController::__construct gates the route
                // on this permission and the sidebar link hides with it.
                ['superadmin', 'admin', 'supervisor', 'observer', 'operator_admin', 'operator_supervisor', 'licensee', 'hid_user'],
            ],

            // Dashboard > Performance (Lite) — /dashboard/performance-lite.
            //
            // Its OWN permission, deliberately NOT `read dashboard-performance`.
            // The Lite page renders the SAME charts through the SAME
            // DashboardController methods, so gating it on the existing
            // permission would have handed it to all nine roles that already
            // have the full page — and still not expressed "Lite but not Full",
            // which is exactly what prod_owner needs. Same reasoning as
            // vend-customers-lite above.
            //
            // prod_owner is auto-created by this seeder like any other role
            // named in a tuple (see the Role::create block below) — no
            // prerequisite seeder needed.
            [
                'dashboard-performance-lite',
                ['read', 'export'],
                ['superadmin', 'admin', 'prod_owner'],
            ],

            [
                'dashboard-machine-health',
                ['read', 'export'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'vends',
                ['read', 'export'],
                // 2026-07-23 sheet sync v2 (struck-through cells = disabled): - driver
                // (Ops Dashboard Full-Filter Yes struck) and - operator_3pl (limited-filter
                // cell struck; round-1 addition reverted)
                // 2026-08-13 sheet: + sup_driver (Ops Dashboard Full Filter, row 5).
                // This is the one that renders the NAV LINK — Authenticated.vue
                // gates "Dashboard -> /vends/customers" on `read vends`. Without
                // it the page is reachable only by typing the URL.
                // 2026-10-26 sheet (Brian, "upskill driver to solve basic technical issues"): + driver.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver', 'franchisee', 'licensee'],
            ],

            [
                'vends',
                ['update'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin'],
            ],

            [
                'vends',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'vend-customers',
                ['read', 'export'],
                // 2026-08-09 sheet sync: - driver (Ops Dashboard Full-Filter cell struck) and
                // - operator_3pl (Limited-filter cell struck). `read vends` already
                // excluded both, so the nav link was hidden - but this permission
                // gates the ROUTE, so /vends/customers stayed reachable by URL.
                // - observer_transactions: no column in the sheet (see below).
                // 2026-08-13 sheet: + sup_driver (Ops Dashboard Full Filter, row 5).
                // This is the ROUTE gate — without it /vends/customers 403s.
                // 2026-10-26 sheet: + driver (Ops Dashboard Full Filter, red Yes).
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver', 'franchisee', 'licensee'],
            ],

            [
                'vend-contracts',
                ['read', 'export'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (both Yes
                // struck; round-1 operator_supervisor addition reverted)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'vend-customers',
                ['admin-access'],
                // 2026-08-09 sheet sync: - driver. This is the "Full filter" gate
                // (CustomerIndex.vue), and the sheet's Driver cell on Ops Dashboard
                // (Full Filter) is struck through.
                // 2026-08-13 sheet: + sup_driver. Its column says Full Filter, so
                // it gets this gate too — serial num, temp/T2 thresholds, balance
                // stock, last-visited. Drop it here alone for a limited filter.
                // 2026-10-26 sheet: + driver (Full Filter, like sup_driver).
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor'],
            ],

            // Operations > Dashboard (Lite) — /vends/customers-lite. Its OWN
            // permission, deliberately NOT `read vend-customers`.
            //
            // The page renders the SAME rows as the full Operation Dashboard
            // through the same VendController::indexCustomer, so gating it on
            // `read vend-customers` would have handed the glance view to all
            // twelve roles that already have the full page — and still not
            // reached prod_owner, which the sheet puts on Lite and nowhere near
            // the full Dashboard. A separate permission is the only way to
            // express "Lite but not Full".
            //
            // prod_owner is auto-created by this seeder like any other role
            // named in a tuple (see the Role::create block below) — no
            // prerequisite seeder needed.
            //
            // 2026-08-18: + driver. driver lost the full Dashboard in the
            // 2026-08-09 sync (`read vends` / `read vend-customers` both
            // struck) and got nothing in its place; Lite is that replacement.
            // Lite's "Grouped?" toggle is disabled on the page itself
            // (CustomerIndexLite.vue) — no permission involved.
            //
            // 2026-10-26 sheet: - driver (Dashboard Lite struck) — it has the full
            // Dashboard back, so the stand-in goes.
            [
                'vend-customers-lite',
                ['read', 'export'],
                ['superadmin', 'admin', 'prod_owner'],
            ],

            [
                'vend-machines',
                ['read', 'export'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'vend-machines',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'transactions',
                ['read', 'export'],
                // 2026-08-05 sheet sync: + prod_owner (All Transaction, LIMITED
                // filter). "Limited" == read without admin-access: Transaction.vue
                // gates ~10 filter controls on 'admin-access transactions', so
                // prod_owner must NOT appear on the admin-access tuple below.
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor', 'franchisee', 'licensee', 'hid_user', 'prod_owner'],
            ],

            [
                'transactions',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            // Sales Transactions "Show All Filters" toggle (Vend/Transaction.vue).
            // Every 'read transactions' role EXCEPT prod_owner (Brian, 2026-09-13):
            // a product owner gets the basic filter row only. Not folded into
            // admin-access - franchisee / licensee / hid_user keep the toggle.
            [
                'transactions-all-filters',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor', 'franchisee', 'licensee', 'hid_user'],
            ],

            [
                'transactions-sales',
                ['read', 'export'],
                // 2026-08-05 sheet sync: + prod_owner
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor', 'franchisee', 'licensee', 'hid_user', 'prod_owner'],

            ],

            [
                // NEW 2026-08-05. Daily Summary used to share 'read
                // transactions-sales' with All Transactions, so the two could not
                // be granted separately - but the sheet gives prod_owner All
                // Transactions and NOT Daily Summary. Role list is exactly whoever
                // holds read transactions-sales today MINUS prod_owner, so this is
                // behaviour-preserving for every existing role.
                'transactions-daily-summary',
                ['read', 'export'],
                // 2026-08-09 sheet sync: the sheet's Daily Summary row is superadmin/admin/supervisor
                // ONLY. The 2026-08-05 split copied `read transactions-sales`
                // wholesale to stay behaviour-preserving and was never reconciled to
                // that row. Removed: technician, operator_admin, operator_supervisor,
                // franchisee, licensee, hid_user, observer_transactions.
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'transactions-sales',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            // Transactions > Txn, Revenue & Settlement (Brian, 2026-09-28): the
            // sale, what the rail confirmed, and the bank-in after MDR. Money
            // and MDR per sale — finance/admin staff, same set as Card Settlement.
            [
                'transactions-revenue-settlement',
                ['read', 'export'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'transactions-payment-gateway',
                ['read', 'export'],
                // 2026-07-23 sheet sync: - operator_admin, operator_supervisor (HappyIce staff only)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'operations',
                ['read', 'export', 'create', 'update', 'delete'],
                // 2026-08-13 sheet: + sup_driver (new "Sup Driver" column) — it
                // mirrors driver everywhere and adds the Ops Dashboard on top.
                // 2026-09-08 (Brian): + picker. `read operations` renders the
                // "Daily Jobs" SECTION in Authenticated.vue; `update operations`
                // renders the item ref-ID button on OpsJob > Edit / Route (the
                // only way into /ops-jobs/items/{id}/edit, i.e. the picking
                // page) and is what CityboxOpsJobItemController accepts from a
                // non-assigned user; `delete operations` is the Cancel button on
                // the item page. First cut gave picker `read` only and the
                // picker (tai) could not open a single item. Driver parity is
                // the intent — ONLY `admin-access` (Renumber, Undo, Verify) is
                // split off below so picker does not get it.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver', 'operator_3pl', 'picker'],
            ],

            [
                'operations',
                ['admin-access'],
                // Same roles as the tuple above MINUS picker — see there.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver', 'operator_3pl'],
            ],

            [
                'ops-job-driver-tasks',
                ['update'],
                // 2026-11-29 (Daniel's spec v8, Brian): the Planner ticks Stock-take / Chk Expired/defect per
                // SKU on a Pending Smart Freezer job item, and undoes a confirmed stock-take. Office roles only:
                // pickers and drivers see the ticks read-only (the driver CONFIRMS on 'update operations').
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'operation-jobs',
                ['read', 'export', 'create', 'update', 'delete', 'admin-access'],
                // 2026-08-13 sheet: + sup_driver (Daily Jobs > Jobs, row 17).
                // 2026-09-08 (Brian): + picker — a NEW role whose whole job is
                // Daily Jobs > Jobs: it works the same OpsJob page as driver
                // (pick items, stock actions), so it holds the same
                // operation-jobs grants. Everything else stays off it:
                // no Summary (operation-job-summaries), no dashboard, no
                // resource centers. It is NOT a driver role (User::DRIVER_ROLES)
                // — a picker must see EVERY job, not only its own assigned ones,
                // and the driver-only default filters / self-only assignee
                // dropdown would get in the way. Landing page after login is
                // /ops-jobs via User::getRedirectRoute(). Regression coverage:
                // tests/Feature/PickerRoleTest.php. Add a "Picker" column to the
                // Google Sheet so the next sheet sync does not drop it.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver', 'operator_3pl', 'picker'],
            ],

            [
                // Service Notice: a repair stop inside a Daily Job (2026-09-19, Brian).
                // Whoever works the job works its notices: the ops roles minus
                // picker (a picker picks stock, it does not repair) and minus
                // operator_3pl (third-party delivery only).
                'service-notices',
                ['read', 'create', 'update'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver'],
            ],

            [
                // Deleting a notice/item (and its photos) and the Excel export are
                // office actions — supervisor and above.
                'service-notices',
                ['delete', 'export'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // "Stock Count" spot check (2026-09-19, Brian). `stock-checks`, not
                // `stock-counts`: that name is the nightly valuation report's.
                // read + update = open a count and submit the real quantities.
                'stock-checks',
                ['read', 'update'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver', 'operator_admin', 'operator_supervisor', 'operator_driver'],
            ],

            [
                // Assigning a count, RE-DRAWING its random sample, SYNCING the result
                // into the system quantity, deleting and exporting: supervisor and
                // above (Brian: "redraw by supervisor and above"). A driver who
                // could re-draw could roll until the sample suited him.
                'stock-checks',
                ['create', 'redraw', 'sync', 'delete', 'export'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'operation-job-summaries',
                ['read', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: HappyIce staff only - operator_admin/
                // operator_supervisor/operator_driver Yes struck through, operator_3pl blank
                // 2026-08-13 sheet: + sup_driver (Daily Jobs > Summary, row 18).
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver'],
            ],

            [
                'vend-settings',
                ['read', 'export', 'create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor', 'production_jb'],
            ],

            [
                'machine-view',
                ['read', 'export'],
                // 2026-09-07 sheet (Brian): - supervisor, technician (both Yes struck).
                // production_jb, operator_admin, operator_supervisor keep it.
                // This gates the /vends ROUTE (VendController::index) and the
                // sidebar link; /vends/{vend}/logs stays reachable via
                // `read vend-customers`, and Machines Settings is untouched.
                ['superadmin', 'admin', 'production_jb', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'machine-settings',
                ['read'],
                // 2026-07-23 sheet sync: - operator_admin, operator_supervisor (Machine Settings = HappyIce staff only).
                // 2026-10-26 sheet: + driver — open Setting/Edit and fix basic issues there
                // (save, restart VMC / APK, View Screen, freezer controls).
                // 2026-12-10 (Brian, EATZ's freezer 50002): + operator_admin, operator_supervisor — an operator
                // runs its smart freezer from this page, so it may OPEN it for its own machines; what it may
                // change is `operator-update` below, never `update`.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'machine-settings',
                ['update'],
                // The machine form itself (Save, mapping, Site, terminals, SIM, …): HappyIce staff + driver.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver'],
            ],

            [
                // 2026-12-10 (Brian): an operator's LIMITED edit on Setting/Edit, for its own machines only
                // (App\Support\MachineSettingsAccess): Begin Date to Modem IMEI view only, everything below it
                // (label, mapping, Site, server price, stock qty, View Screen, Sync APK Settings, the everyday freezer
                // controls in FreezerControlService::OPERATOR_OPS) theirs to change. Anyone with `update
                // machine-settings` can do all of this already. Code-side addition — add this row to the Google Sheet.
                'machine-settings',
                ['operator-update'],
                ['operator_admin', 'operator_supervisor'],
            ],

            [
                'machine-settings',
                ['admin-access'],
                // The Machines Settings list's extra filters (Site, serial no, …). 2026-10-26: + driver.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver'],
            ],

            [
                'machine-settings',
                ['export', 'create', 'delete'],
                // 2026-07-23 sheet sync: - operator_admin, operator_supervisor
                // `create` makes a new machine (and imports a CityBox chiller): not a driver's
                // job, so driver is left out here (2026-10-26).
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                // 2026-08-09 sheet sync: the sheet lists this page and ticks NO role, so
                // the permission is created and granted to nobody. Deliberately an empty
                // list rather than a deleted tuple: dropping the tuple would delete the
                // permission itself and 403 anything still checking it.
                // Consequence: the sidebar item disappears for EVERYONE including
                // superadmin - HandleInertiaRequests shares the role's permission rows, so
                // Gate::before does not put it back. Superadmin can still reach the page by
                // URL wherever route middleware defers to Gate::before. To restore, put the
                // roles back here.
                'machine-alert-parameters',
                ['read', 'export'],
                [],
            ],

            [
                // Smart Freezer remote door lock/unlock from Setting/Edit (FreezerControlController).
                // Unlocking remotely is unmetered stock access — no order, no video, no AI check —
                // so it is narrower than machine-settings. 2026-09-15 code-side addition — add this
                // row to the Google Sheet so the next sheet sync does not drop it.
                'freezer-remote-door',
                ['update'],
                ['superadmin', 'admin'],
            ],

            [
                // Smart Freezer raw SDK call from Setting/Edit (FreezerControlController::SDK_RAW_PERMISSION):
                // hands an arbitrary (bounded) action name to the Zijia host's plugin. A research
                // instrument, not an operator control. 2026-09-16 code-side addition — add this row
                // to the Google Sheet so the next sheet sync does not drop it.
                'freezer-sdk-raw',
                ['update'],
                ['superadmin'],
            ],

            [
                // APK OTA Updates (/apk-releases). Deliberately NOT sharing
                // machine-settings: uploading and publishing a binary pushes code to
                // every machine on a channel, which is a far wider blast radius than
                // editing a machine's settings. Kept to staff who own releases.
                // 2026-07-31 code-side addition — add this row to the Google Sheet so
                // the next sheet sync does not drop it.
                'apk-releases',
                ['read', 'create', 'update', 'delete'],
                ['superadmin', 'admin'],
            ],

            [
                // Machine Management → Happy Hour Campaign (2026-10-09). Sets automatic discounts on
                // machine stock. 2026-10-15 sheet sync (Brian): + supervisor, technician, matching the
                // Machine Management rows around it (UI Setting, Setting Charts).
                'happy-hour-campaigns',
                ['read', 'create', 'update', 'delete'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],
            // Next-visit vouchers (Machine Management menu): settings, void, extend. Customer numbers live here.
            [
                'prepaid-vouchers',
                ['read', 'update'],
                ['superadmin', 'admin'],
            ],
            // Cash Back (Machine Management menu, 2026-12-08): settings, void, extend.
            [
                'cash-backs',
                ['read', 'update'],
                ['superadmin', 'admin'],
            ],

            [
                // Settings → Translations (2026-10-26): change any UI wording, English or Simplified
                // Chinese, without a deploy. Everyone may pick their language; only these may reword.
                'translations',
                ['read', 'update'],
                ['superadmin', 'admin'],
            ],

            [
                'apk-settings',
                // create/update/delete: audit CORE-01 (2026-10-17). The routes had no server gate
                // at all, so these are the roles that already reached them through the sidebar —
                // nobody here loses access; everyone else (driver, picker, prod_owner…) does.
                ['read', 'export', 'create', 'update', 'delete'],
                // 2026-07-23 sheet sync: - driver (UI Setting row has no Driver)
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'vend-configs',
                ['read', 'create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'vend-prefixes',
                ['read', 'create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'cashless-terminals',
                ['read', 'create', 'update', 'delete', 'admin-access'],
                // 2026-07-23 sheet sync: - technician; v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'customers',
                ['read', 'export', 'create', 'update', 'delete'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'customers',
                ['admin-access'],
                // 2026-07-23 sheet sync: - operator_admin, operator_supervisor (Site Settlement = staff only)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'products',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'product-mappings',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // Product Management > "Warehouse Qty (via API) & Planning".
                //
                // Split read/export from the write half on 2026-09-10 so
                // prod_owner can be given the page without the write controls -
                // same shape as the 'tutorials-operators' split below.
                //
                // + technician: NOT a new grant. Technician holds 'read
                // products', which used to be the controller's only gate, so
                // /products/availability was already reachable for them (menu
                // item hidden, URL open). The sheet's Technician column says Yes
                // on this row, so the split keeps that access and now shows them
                // the menu item too. Drop technician here to close it instead.
                'product-availability',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor', 'prod_owner'],
            ],

            [
                // Export Excel is the whole sheet in one file — every SKU, every
                // figure, off the screen and into someone's laptop. prod_owner
                // reads the page and does not get that, so 'export' is its own
                // tuple rather than riding with 'read'.
                //
                // Technician is here and NOT on the write tuple below, which is
                // why this cannot simply be folded into that one: technician
                // held 'read products' and so was already exporting this sheet
                // before the 2026-09-10 split (the button was ungated in the
                // Vue), and the split must not quietly take it away.
                'product-availability',
                ['export'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // The write half: the availability toggle, the Remarks note and
                // the max ops-job pick limit. ProductController gates all three
                // on 'admin-access product-availability', which is also what
                // Vend/ProductAvailability.vue checks before rendering them.
                'product-availability',
                ['create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // The "Planning" column group on that page — To Pick Qty,
                // Needed by # of VM, Capped Qty per Channel — plus the Planning
                // Date filter that drives them. This is OUR replenishment plan,
                // derived from ops_job_item_channels; the stock balance columns
                // beside it are the supplier's business, this is not. So
                // prod_owner (2026-09-10) reads the page without it, and the
                // controller strips the figures from the payload rather than
                // only hiding the columns.
                //
                // Everyone who could see the page before keeps it, technician
                // included — this permission is new, so anything omitted here
                // is a column that silently disappears for that role.
                'product-availability-planning',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // The Remarks note on each row, its "Unread" / "@Me Mentioned"
                // filters, and the "<staff name> (date)" attribution lines under
                // Available? and Remarks. Internal coordination between ops
                // people, and it carries their names — so prod_owner is off it
                // and the controller sends neither the notes, the roster, nor
                // the unread/mention counts. Same "everyone else keeps it" rule
                // as the planning tuple above.
                'product-availability-notes',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // The Operator and "Is Available?" filters on the same page.
                // prod_owner is off it (Brian, 2026-09-13): their grid is already
                // narrowed to their own SKUs by the Product scope, so both
                // filters are noise to a supplier. Hidden only - the defaults
                // still apply. Same "everyone else keeps it" rule as above.
                'product-availability-filters',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'product-categories',
                ['read'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'product-categories',
                ['create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'product-subcategories',
                ['read'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'product-subcategories',
                ['create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'product-campaign-labels',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Product
                // Labels row struck).
                // 2026-08-09: this permission NO LONGER gates Campaign Management - see
                // the 'campaigns' tuple below. It now means exactly one thing: Product
                // Management > Product Labels (/tags?classname=Product). The old comment
                // here said the operator removal "also hides Campaign Management menu";
                // that side effect was the bug, not the intent.
                ['superadmin', 'admin', 'supervisor'],
            ],

            // Campaign Management (/campaigns) - its OWN permission, split out of
            // 'product-campaign-labels' on 2026-08-09.
            //
            // One permission cannot serve both: the sheet puts Product Labels at
            // superadmin/admin/supervisor but Campaign Management > Settings at
            // superadmin/admin/supervisor/technician/operator_admin/operator_supervisor.
            // Granting the shared permission wide would have handed Product Labels to the
            // operator roles; leaving it narrow kept the whole Campaign Management SECTION
            // hidden from the three roles that already held every 'vouchers' permission -
            // 33 live users holding grants that rendered nothing.
            //
            // NOTE the sheet lists this page twice: 'Machine Campaigns' under Product
            // Management (superadmin/admin/supervisor) and 'Settings' under Campaign
            // Management (+technician/operator_admin/operator_supervisor). There is only
            // one campaign page (CampaignController -> Pages/Campaign), so the two rows
            // contradict. Taking the Campaign Management block as authoritative: it is the
            // newer entry, and it is the one the section is named after. If that is wrong,
            // narrow the list here and delete the Campaign Management rows from the sheet.
            [
                // Every action goes to exactly the roles ticked on the sheet's
                // "Campaign Management > Settings" row. admin-access is included rather
                // than held back at the staff tier because nothing in the codebase checks
                // 'admin-access campaigns' - splitting it would encode a distinction the
                // sheet does not make and no code enforces.
                'campaigns',
                ['read', 'export', 'create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'data-settings',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (whole
                // Data Management section struck through for the operator roles)
                ['superadmin', 'admin', 'supervisor', 'technician', 'hid_user'],
            ],

            [
                'card-terminals',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'machine-stickers',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (page not in
                // sheet, but whole Data Management section is disabled for operator roles)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'location-types',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'banks',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (page not in
                // sheet, but whole Data Management section is disabled for operator roles)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'hid-cards',
                ['read', 'create', 'update', 'delete', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (both Yes
                // struck; round-1 operator_supervisor addition reverted); hid_user keeps access
                ['superadmin', 'admin', 'supervisor', 'technician', 'hid_user'],
            ],

            [
                'vend-models',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'modem-models',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            // 2026-07-23 sheet sync v2: Modem IMEI appears twice in the sheet - the
            // Machine Mgmt row adds technician read; the Data Mgmt row's operator grants
            // are struck through (disabled), so operators get nothing here.
            // Write actions stay superadmin/admin/supervisor.
            [
                'modem-imei',
                ['read'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'modem-imei',
                ['create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'keys',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'serial-numbers',
                ['read'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'serial-numbers',
                ['create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'telcos',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'simcards',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'zones',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck)
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'delivery-platforms',
                ['read', 'export'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'delivery-platform-orders',
                ['read', 'export', 'update'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'delivery-platform-orders',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'delivery-platform-vends',
                ['read', 'export', 'update'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'delivery-platform-vends',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'delivery-platform-product-mappings',
                ['read', 'export', 'create', 'update', 'delete'],
                // 2026-07-23 sheet sync v2: - operator_admin, operator_supervisor (Yes struck);
                // Delivery Campaign row is NOT struck so delivery-platform-campaigns keeps them
                // 2026-07-29: operator_admin re-granted CRUD on /delivery-product-mappings
                // (requested by brian). admin-access intentionally NOT granted - see block below.
                ['superadmin', 'admin', 'supervisor', 'operator_admin'],
            ],

            [
                'delivery-platform-product-mappings',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'delivery-platform-campaigns',
                ['read', 'export', 'create', 'update', 'delete', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // Section gate + the three report pages the sheet gives the operator
                // roles: Stock Count Dashboard, Daily Stock Count, Sales Report.
                'reports',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                // Margin reports - split off 'reports' on 2026-08-09. The sheet grades the
                // eight Report rows differently: Stock Count Dashboard / Daily Stock Count /
                // Sales Report tick operator_admin + operator_supervisor, while Machine
                // Monthly Snapshot and the four GP reports are superadmin/admin/supervisor.
                // The nav children carried NO permission field at all, so all eight
                // inherited 'read reports' and 30 operator-side users could read
                // gross-profit figures.
                //
                // Covers: /reports/snapshot, /reports/gp/vend, /reports/gp/product,
                // /reports/gp/category, /reports/gp/location-type, and
                // /reports/sales-performance/product. That last one has no sheet row; it is
                // product-grained margin data, so it is grouped here rather than left open.
                'reports-gp',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'admins',
                ['read', 'export'],
                ['superadmin', 'admin', 'operator_admin'],
            ],

            [
                'operators',
                ['create', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin'],
            ],

            [
                'operators',
                ['read', 'update'],
                // 2026-07-23 sheet sync: - operator_admin (Admin > Operators = superadmin/admin only)
                ['superadmin', 'admin'],
            ],

            [
                'users',
                ['read', 'create', 'update', 'delete', 'export'],
                ['superadmin', 'admin', 'operator_admin'],
            ],

            [
                'users',
                ['admin-access'],
                ['superadmin', 'admin', 'operator_admin'],
            ],

            [
                // 2026-08-09 sheet sync: every action goes to exactly the roles ticked on
                // the sheet's "Campaign Management > Voucher" row (+ technician).
                //
                // Reachable as of the same date: the Campaign Management section gate was
                // split off 'read product-campaign-labels' onto ['read campaigns',
                // 'read vouchers'], so holding this permission now actually renders the link.
                //
                // admin-access was previously a separate tuple granted to
                // superadmin/admin/operator_admin - i.e. a customer-side role held it while
                // supervisor, who has full CRUD, did not. Nothing checks
                // 'admin-access vouchers' anywhere in the codebase, so that inversion was
                // invisible rather than intentional. Folded in.
                'vouchers',
                ['read', 'create', 'update', 'delete', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'resource-centers',
                ['read', 'export'],
                // 2026-08-13: + sup_driver, mirroring driver.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver'],
            ],

            [
                'resource-center-operators',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            [
                'resource-center-technicians',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'technician'],
            ],

            [
                'resource-center-drivers',
                ['read', 'export', 'admin-access'],
                // 2026-08-13: + sup_driver, mirroring driver.
                ['superadmin', 'admin', 'supervisor', 'technician', 'driver', 'sup_driver'],
            ],

            [
                'tutorials',
                ['read', 'export'],
                // 2026-07-23 sheet sync: - technician, driver (staff use "Tutorial (with CMS)" / resource-centers instead)
                // 2026-08-05 sheet sync: + prod_owner (Tutorial > Management to know)
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor', 'operator_driver', 'operator_3pl', 'franchisee', 'prod_owner'],
            ],

            [
                // Split read/export from admin-access so prod_owner can be given the
                // "Management to know" section (Tutorial/Index.vue gates it on
                // 'read tutorials-operators') without the admin bits.
                'tutorials-operators',
                ['read', 'export'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor', 'prod_owner'],
            ],

            [
                'tutorials-operators',
                ['admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'tutorials-technicians',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor'],
            ],

            [
                'tutorials-drivers',
                ['read', 'export', 'admin-access'],
                ['superadmin', 'admin', 'supervisor', 'operator_admin', 'operator_supervisor', 'operator_driver', 'operator_3pl', 'franchisee'],
            ],

            // Refund Requests module. Source of truth = migration
            // 2026_06_26_100004_seed_refund_permissions.php, as amended by
            // 2026_07_03_120001_drop_approve_refunds_permission.php (removed the
            // 'approve refunds' ability, moved supervisors onto 'verify refunds') and
            // 2026_07_11_120000_grant_supervisor_full_refund_access.php (gave
            // supervisor create/update/payout for full parity with admin on the
            // Refund Requests + Refund Settlement pages, e.g. the Re-match box and the
            // settlement actions). Listed here too because this seeder truncates ALL
            // permissions and rebuilds only what it lists — without this block,
            // re-running it would delete refund access. superadmin is granted
            // explicitly so the sidebar (literal permission check) shows it.
            // supervisor now mirrors admin: read/create/update/verify/payout.
            [
                'refunds',
                ['read'],
                // 'operator' removed 2026-08-06. No such role exists (live has
                // operator_admin / operator_supervisor / operator_driver /
                // operator_3pl) and the old lookup-and-skip hid that. Now that
                // roles are auto-created, leaving it here would MANUFACTURE a role
                // named exactly 'operator' - which HasFilter.php:951 and
                // VendChannel.php:178 treat as a customer-binding BYPASS
                // (hasRole('operator') ? 'all' : $isBindedCustomer). One mis-click
                // in user admin would then hand someone every customer.
                ['superadmin', 'admin', 'supervisor'],
            ],
            [
                'refunds',
                ['create', 'update', 'payout'],
                ['superadmin', 'admin', 'supervisor'],
            ],
            [
                'refunds',
                ['verify'],
                // 'operator' removed - see the read tuple above.
                ['superadmin', 'admin', 'supervisor'],
            ],

            // GST & Reconciliation (Transactions menu, Brian 2026-12-05): the quarter's GST figures,
            // the NETS file calendar and the to-do list. HIPL staff only (the controller checks the
            // viewer's operator too). No accountant role exists yet; add one here if the accountant
            // gets a login. Uploading a file there still needs `create card-settlements`.
            [
                'bank-reconciliations',
                ['read', 'update'],
                ['superadmin', 'admin'],
            ],
            // Its Settings tab: which operators are on the return and at what GST rate. Brian only.
            [
                'accounting-settings',
                ['read', 'update'],
                ['superadmin'],
            ],

            // Card Settlement (NETS terminal reconcile): upload the acquirer's
            // daily report, match against vend_transactions, sync the stamp.
            // HappyIce finance/admin staff only — own permission set so the
            // blast radius (bulk-stamping sales) never piggybacks on refunds.
            [
                'card-settlements',
                ['read', 'create', 'update', 'delete'],
                ['superadmin', 'admin', 'supervisor'],
            ],

            // AI Recognition (Transactions menu): Smart Freezer door sessions checked by
            // Zijia's algorithm, and the verdict against the paid sale. Read-only.
            [
                'ai-recognition',
                ['read'],
                ['superadmin', 'admin', 'supervisor'],
            ],
            // Key in the final charge of a T05 card hold the AI could not decide, and Adjust Qty —
            // takes money from a customer's card. Admin, and supervisor since 2026-11-07 (Brian:
            // LiangBao manages Adjust Qty and Refund like Admin; Refund is 'verify refunds').
            [
                'ai-recognition',
                ['charge'],
                ['superadmin', 'admin', 'supervisor'],
            ],
            // Pick the Claude model of the shadow count beside Zijia (Brian, 2026-11-13): it spends API credit, so admin only.
            [
                'ai-recognition',
                ['update'],
                ['superadmin', 'admin'],
            ],

            // Operator Groups (payout groups) module. Source of truth = migration
            // 2026_07_06_120000_seed_operator_group_permissions.php. Listed here too
            // because this seeder truncates ALL permissions and rebuilds only what it
            // lists — without this block, re-running it would delete the operator-group
            // permissions and 403 the /operator-groups page for admin (superadmin still
            // sees it via Gate::before, but admin would lose access). Admin-only CRUD.
            [
                'operator-groups',
                ['read', 'manage'],
                ['superadmin', 'admin'],
            ],
        ];

        // ---- roles -------------------------------------------------------
        // Created if absent, so naming a role in a tuple is genuinely all it
        // takes. Done BEFORE the transaction: a created role is worth keeping
        // even if the rebuild below is rolled back, and it keeps the transaction
        // to just the swap.
        $namedRoles = collect($permissionsData)
            ->flatMap(fn ($data) => $data[2])
            ->unique()
            ->values();

        $createdRoles = [];
        $roleModels = [];

        foreach ($namedRoles as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

            if (! $role) {
                $role = Role::create(['name' => $roleName, 'guard_name' => 'web']);
                $createdRoles[] = $roleName;
            }

            $roleModels[$roleName] = $role;
        }

        // ---- the atomic swap ---------------------------------------------
        // Spatie's permission cache is NOT transactional, and by default it is the
        // SHARED file store. Permission::create() calls getPermission() BEFORE
        // inserting, so each of the 287 creates would publish a half-rebuilt,
        // uncommitted map to the store every live web request authorises against -
        // i.e. the DB would be atomic while the thing that actually decides access
        // was not, and concurrent users would intermittently 403 for the seconds
        // the transaction is open. Worse, a rollback would leave that garbage map
        // cached for the full 24h TTL against a database that never changed.
        //
        // So: point the registrar at a process-local 'array' store for the
        // duration. Web traffic keeps reading the OLD committed map from the file
        // store - consistent with the DB, which is also still old until commit -
        // and the restore + flush in the finally block is what publishes the new
        // state, exactly once, whether we committed or rolled back.
        $originalCacheStore = config('permission.cache.store');
        config(['permission.cache.store' => 'array']);
        app(PermissionRegistrar::class)->initializeCache();

        try {
            DB::transaction(function () use ($permissionsData, $roleModels) {
                foreach (Role::all() as $role) {
                    $role->syncPermissions([]);
                }

                // delete(), not truncate() - see the class docblock. role_has_permissions
                // is already empty at this point, so no FK juggling is needed. Both that
                // FK and model_has_permissions' are ON DELETE CASCADE.
                Permission::query()->delete();

                // Load-bearing, not decorative: a query-builder mass delete fires no
                // model events, so it does NOT flush the registrar. Without this the
                // first Permission::create() below finds the just-deleted name still in
                // the cached map and throws PermissionAlreadyExists.
                app(PermissionRegistrar::class)->forgetCachedPermissions();

                $grants = [];

                foreach ($permissionsData as $data) {
                    foreach ($data[1] as $action) {
                        $permissionName = "{$action} {$data[0]}";

                        Permission::create(['name' => $permissionName, 'guard_name' => 'web']);

                        foreach ($data[2] as $roleName) {
                            $grants[$roleName][] = $permissionName;
                        }
                    }
                }

                // Spatie resolves permission NAMES against its cached map; the rows
                // above were written inside this transaction, so the map has to be
                // dropped or syncPermissions throws PermissionDoesNotExist.
                app(PermissionRegistrar::class)->forgetCachedPermissions();

                // One sync per role rather than a givePermissionTo() per link: ~16
                // statements instead of ~1350, each of which would otherwise flush
                // the permission cache on its own.
                foreach ($grants as $roleName => $permissionNames) {
                    $roleModels[$roleName]->syncPermissions(array_unique($permissionNames));
                }
            });
        } finally {
            // finally, not just after the try: DB::transaction() re-throws after
            // rolling back, so on any failure - lock wait, dropped connection - this
            // is the only thing that stops the shared cache being left stale.
            config(['permission.cache.store' => $originalCacheStore]);
            app(PermissionRegistrar::class)->initializeCache();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        // ---- report -------------------------------------------------------
        foreach ($createdRoles as $roleName) {
            $this->command?->warn("  + created role '{$roleName}' - it did not exist. If you did not expect this, it is a typo in a tuple.");
        }

        // Every role is unbound above but only the named ones are re-granted, so a
        // role this table does not mention ends on zero. That is the intended
        // meaning of "single source of truth" - but it must never be silent.
        $orphanRoles = Role::query()
            ->whereNotIn('name', $namedRoles->all())
            ->pluck('name');

        foreach ($orphanRoles as $roleName) {
            $this->command?->warn("  ! role '{$roleName}' is not named in \$permissionsData - it now has ZERO permissions. Add it to a tuple or delete the role.");
        }

        $this->command?->info(sprintf(
            'Rebuilt %d permissions across %d roles. Changes apply on the next page load.',
            collect($permissionsData)->sum(fn ($data) => count($data[1])),
            $namedRoles->count()
        ));
    }
}
