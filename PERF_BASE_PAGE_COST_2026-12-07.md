# What every Inertia page costs before its own data (SG, 2026-12-07)

Question: AI Recognition felt laggy, but its own work was ~300 ms. Why does every page cost ~0.45 s at the origin?

**Short answer.** A page pays four shared costs before and after its own work:

1. The framework boots without config, route or event caches: about 20–40 ms, paid by every request (API included).
2. The web middleware runs.
3. The shared Inertia props are built: 50–105 ms for an admin or supervisor, 20–45 ms for a driver or technician.
4. The visit is logged.

Together that is ~200–250 ms for an admin. The rest of the 0.45 s is each page's own controller. Also, `/operators` is
not a clean baseline: its controller loads every operator's machines and Sites (~220–280 ms in the probe).

The two biggest shared items are cheap to fix:

- **Deploy without `php artisan optimize`**: a Forge script change.
- **`auth.permissions`**: it built ~330 Permission models on every page to send their names. Fixed on branch
  `perf/base-page-cost`.

## How it was measured (read-only)

- **nginx `rt=`**: the full 2026-12-06 log on `forge@167.172.70.186`, status 2xx/302, routes with ≥ 30 hits.
- **One request through the real HTTP kernel**: `public/index.php`'s path, run from `/tmp`, with these limits:
  - every DB write inside a transaction that was rolled back;
  - session = array, queue = null, so nothing was written to disk or Redis;
  - opcache on via a private file cache to stand in for PHP-FPM's.
  - Marks: app booted → route matched → controller returned → Inertia rendered → response. Each shared closure was
    wrapped to time it and count its queries.
  - Users: 2 (superadmin), 6 (supervisor), 12 (driver), 7 (technician), all operator 1.
- **Tinker probes** (`--execute … </dev/null`) for single pieces.
- **FPM's own opcache status**, read through its socket.
- **The caching gain**: `config:cache`, `route:cache` and `event:cache` written to a private `/tmp` dir
  (`APP_CONFIG_CACHE` / `APP_ROUTES_CACHE` / `APP_EVENTS_CACHE`). `bootstrap/cache` was never touched, and every probe
  file was deleted afterwards.
- **Caveat**: the harness's file-based opcache makes boot look roughly twice what FPM's shared memory gives. Read its
  absolute boot numbers as an upper bound. The differences between runs, the per-prop times and the SQL times are real.

## Where the time goes

### nginx, origin time (p50 / p90, 2026-12-06)

| Request | n | p50 | p90 | What it shows |
|---|---:|---:|---:|---|
| `POST /api/v1/vend-data` | 623,047 | 0.054 | 0.070 | PHP-FPM + framework boot + a small API action: the floor |
| `GET /api/v1/payment-merchants/SG/omise` | 13,372 | 0.064 | 0.089 | the same floor |
| `GET /dashboard/monthly-sales-popup` (web, signed in, JSON) | 442 | 0.071 | 0.107 | web stack, no Inertia render |
| `GET /login` (guest Inertia page) | 32 | 0.081 | 0.094 | Inertia render, no signed-in props |
| `POST /visitor-history/ping` (web, signed in) | 674 | 0.101 | 0.144 | web middleware ≈ +45 ms over the API floor |
| `GET /ai-recognition` | 51 | 0.402 | 0.574 | |
| `GET /vends/transactions` | 33 | 0.515 | 0.794 | |
| `GET /vends/customers` | 108 | 1.204 | 1.963 | |
| `GET /ops-jobs/{id}/edit` | 54 | 1.480 | 1.749 | |

### One admin page, stage by stage (harness, superadmin, X-Inertia visit)

| Stage | `/operators` | `/ai-recognition` | `/ops-jobs` | Driver, 403 page | Notes |
|---|---:|---:|---:|---:|---|
| Boot (no caches) | 103–117 | 107–113 | 95–110 | 98–113 | FPM: below 54 ms (the whole API request) |
| Boot → route matched | 17–25 | 24–26 | 15–17 | 17–20 | 872 routes built and matched each request |
| Middleware + controller | 225–277 | 84–93 | 209–252 | 52–68 | the controller's share depends on the page |
| Inertia render | 178–183 | 97–119 | 158–223 | — | shared closures + the page's own closures + JSON |
| ↳ shared closures | 92–105 | 58–73 | 52–78 | — | table below |
| After render | 12–21 | 9–19 | 7–11 | — | visit log writes, session, cookies |
| Queries / SQL ms | 29 / 149–184 | 37 / 73–112 | 38 / 190–253 | 7 / 8–28 | |

### Shared props, timed inside the real render

Times are in ms. "Driver" covers user 12 (driver) and user 7 (technician).

| Prop | Admin / supervisor | Driver | Queries | Why |
|---|---:|---:|---:|---|
| `noteBadges` | 24–67 | 5–12 | 6–7 | `refund_tickets` count is a full table scan (EXPLAIN `type ALL`, 3,252 rows, 4.5 MB): 7.5–11.6 ms. `information_schema` "table exists?" on every page: 2.8 ms (the "once per process" static lasts one FPM request). `user_page_views` read twice (once here, once for mentions). |
| `auth.permissions` | 16–31 | 3.6–16 | 1 | `roles->first()->permissions->pluck('name')` builds ~330 Permission models. The same names by a plain query: 5 ms (tinker: 26–46 ms vs 5–6 ms). |
| `noteMentionBadges` | 5–15 | 7–11 | 3 | the LIKE prefilter keeps the REGEXP cheap |
| `operatorFilterOptions` | 2.6–5.5 | 2.2–3.1 | 1 | ~40 operators |
| `auth.productRestricted` | 1.4–4.8 | 1.4–4.8 | 1 | |
| `share()` eager body (every web request, JSON included) | 8–12 | 10–12 | 5 | `hasRole`, `isDriver`, operator logo, Setting (cached) |
| `i18n` | 0.3 | 0.3 | 0 | cached |
| `@routes` Ziggy (full HTML loads only) | 2–3 | 2–3 | 0 | 39 KB inline |

`auth.user` is 1.7 KB in the real response. The password, remember token and access token are hidden. The page's
render resolves `auth.user` before `auth.permissions` loads anything onto it.

### Server state

| Item | Found | Measured effect |
|---|---|---|
| `bootstrap/cache` | `packages.php` and `services.php` only: config, routes and events are NOT cached. The deploy still ends without `optimize` (AUDIT_2026-11-07 PERF-01). The `env()` blocker was fixed 2026-11-22, and `NoEnvOutsideConfigTest` guards it. | With all three cached (they build cleanly on current prod code), the harness showed boot 107 → 65 ms and a whole request −35 to −55 ms (driver 403 page: 172 → 137 ms). |
| FPM opcache | 128 MB (71 used), 3,817 of 16,229 keys, hit rate 99.94 %. **Interned strings 8 MB, FULL (24 bytes free, 79,491 strings)** within minutes of the 11:13 reload. | When the buffer is full, every request re-interns its strings in its own memory. The gain from fixing it is not measured. |
| CLI opcache | off | Every `artisan` run compiles ~0.7 s of PHP (harness: 723 ms cold → 108 ms with a file cache). The scheduler starts ~11 commands a minute (Forge log, 11:17), about 7 CPU-seconds a minute on a box at load 4. |
| Cache / session | `file` / `file` | Cache reads 0.05–0.8 ms. The Spatie blob is 47 KB (0.7 ms to read, 4–10 ms to build). Not worth moving for speed. |
| Dev packages | debugbar, ignition and collision are installed (no `--no-dev`). The Telescope provider loads (disabled). | Dropping all four from the package manifest saved ~3 ms of boot. This is a security item, not a speed one. |
| FPM pool | dynamic, max 20, start 2, spare 1–3 | Not measured. Old php8.1–8.3 FPM masters are idle but still running. |

LSH and IDN were not checked: this Mac's key is refused there.

## Fixes, ranked (expected saving per page for an admin unless noted)

| # | Fix | Saves | Who / where | Risk |
|---|---|---|---|---|
| 1 | **`php artisan optimize`** in the Forge deploy (config + route + event + view cache), after `composer install` and before `horizon:terminate`, on SG, LSH and IDN | ~20–40 ms on **every** request, API and boards included (harness 35–55 ms); faster CLI too | Brian, Forge | **An `.env` edit then does nothing until `php artisan config:cache` or a redeploy**: add that to CLAUDE.md the day it goes in. Seeders that read `.env` values through `env()` get null under a cached config: `OperatorPaymentGatewaySeeder` (FIUU_*) and `PayoutGroupSeeder` (REFUND_CIMB_*). Pass them on the command line or move them to config. Command-line env vars (`CLEAN=true …`) still work. |
| 2 | **`auth.permissions` as one plain query** (same rule: first role, null without a role) | 15–40 ms admin / supervisor, ~2 ms driver | branch `perf/base-page-cost` | none: same names, pinned by `SharedPropsCostTest` |
| 3 | **Badge reads**: the "table exists" answer remembered in the cache; page views read once for both badges; index `refund_tickets.created_at` (migration `2026_12_07_120000`) | ~10–15 ms (the refund count only runs for someone who has opened Refund Requests) | branch `perf/base-page-cost` | none: the index is on a 3.7k-row table |
| 4 | **`opcache.interned_strings_buffer` 8 → 32** (and `memory_consumption` 128 → 256 for headroom), FPM php.ini | not measured; the buffer is full | Brian, Forge PHP settings | none; check `interned_strings_usage` after |
| 5 | **CLI opcache with a file cache** (`opcache.enable_cli=1`, `opcache.file_cache=/home/forge/.opcache-cli`, keep `validate_timestamps=1`) | ~0.6 s of CPU per artisan run, ~6–7 CPU-s a minute: less contention at peaks, not a per-page cut | Brian, CLI php.ini | a stale cache is impossible while timestamps are validated |
| 6 | *Brian's call*: **cache each user's badge counts for 30 s**, keyed with their `last_viewed_at` stamps, so the opened page still clears at once | the remaining 15–50 ms of badges | code, not done | someone else's new note, refund or AI issue reaches the sidebar up to 30 s late |
| 7 | Visit-log writes after the response (`terminate()`), keeping the uuid instead of the row id in the session | 7–20 ms | code, not done | medium: the beacon / next-page close path changes |
| — | Not worth it for speed: Redis for cache or session; removing Telescope or debugbar (~3 ms). Do run `composer install --no-dev` for security, after checking nothing in prod code needs a dev package. | | | |

Fixes 1–3 together take an estimated 45–95 ms off a ~200–250 ms admin base, and 1 also helps every board request.
What is left after them is each page's own work. `/ops-jobs` spends 120–150 ms in one totals query
(`SUM(CASE … picked_qty * vc.amount …)`). `/operators` loads every operator's vends and customers. Those are separate,
per-page jobs.

## Security notes seen on the way

- `auth.operator` sends the operator's `bank_account_name`, `bank_account_no` and `email_recipients_json` in every page
  to every user of that operator, drivers included. It never crosses operators. Trimming it to what the layout reads is
  a small follow-up, and it is Brian's call which fields stay.
- Dev packages (debugbar, ignition) are installed on prod. They are inactive while `APP_DEBUG=false`, but they are
  surface that does not need to be there (fix: `--no-dev`, see the last row above).
