# Cash Back — mark1 setting and back end (plan, 2026-12-08)

Status: **mark1 side BUILT 2026-12-08, not committed or deployed** (worktree `mark1-wt-cashback`, branch
`feature/cash-back` from `c6393d1ff4`; `tests/Feature/CashBackTest.php` 11 tests / 151 assertions, related suites 81 /
861, unit 218, all passing). Gate `CASH_BACK_MIN_VENDING_APK` defaults to 999, so no board sees it after a deploy. APK
side not built: the screens are the bench 888 walk on 2031 (11 pages, "Given back" added 2026-12-08).
"As built" differences from the plan below are listed in section 7. Asked by Brian 2026-12-08: "at the back end we are able to set whether it shows
8%, percentage or the absolute amount?" — today we cannot: mark1 has no Cash Back anything (no table, no setting, no
API; searched `origin/main` `51a94d95ad` and every `mark1-wt-*`). The board's 8% and 5 days are bench constants in
`apk/mark1-apk-wt-331b/.../nextvisit/CashBackPreview.java`. Screens are settled on bench 888 (2031); see that repo's
`UNRELEASED_V331.md`, "Cash Back" sections, for every rule agreed so far.

Built on the Buy1More pattern (`prepaid_voucher_campaigns` / `prepaid_vouchers`, `PrepaidVoucherProgram`,
`PrepaidVoucherIssuer`, `PrepaidVoucherRedeemer`, `Api\V1\PrepaidVoucherMachineController`), so drivers, ops and
reports see one way of doing next-visit money.

## 1. The setting (one per operator)

New table `cash_back_campaigns` (one row per operator, like `prepaid_voucher_campaigns`):

| Column | Meaning | Default |
|---|---|---|
| `operator_id` (unique), `name` | whose program | — |
| `is_active` | customers earn Cash Back | off |
| `is_redeem_enabled` | codes can be used (kept on after earning stops, so issued codes still work) | on |
| `reward_type` | `percent` or `fixed` | `percent` |
| `percent` | 1–50, used when `percent` | 8 |
| `fixed_cents` | e.g. 100 = $1.00 per paid order, used when `fixed` | 100 |
| `max_cents` | cap for `percent` (blank = no cap) | blank |
| `min_spend_cents` | an order must have paid at least this to earn (blank = any) | blank |
| `expiry_days` | days a code lasts (1–60) | 5 |
| `wait_minutes` | a code works only this long after its sale (the "buy twice in a row" rule) | 10 |
| `excluded_vend_ids` | machines that never offer it | none |
| `created_by`, `updated_by`, timestamps | audit | — |

Money in integer cents everywhere. As with Buy1More, an HIPL row covers the HIPL operator group, and a code is spent on
any machine of its owner's group. **One program per operator:** saving Cash Back as active is refused while that
operator's Buy1More campaign is active, and the other way round (Brian 2026-12-08: the two never run together).
Prod today: Buy1More is ON for **HI SG** (campaign 2, 30%, 5 days, 1 active voucher) and **Testing** (campaign 1, bench
2031), so Cash Back on HI SG means switching Buy1More off there first (its issued vouchers keep working).

**Screen:** Machine Management → "Cash Back", its own menu entry beside "Next-visit Voucher". Permission
`cash-backs` (read, update) added as one tuple in `RolePermissionSyncSeeder` (then the seeder is run on LSH and IDN
too, which nothing does on deploy). Every label wrapped in `t()` with Chinese and Bahasa wording. A settings card — On/Off, **Reward: Percent / Fixed amount** (radio), the
value, cap, minimum spend, days, wait — with a live line under it: "A $20.00 purchase earns $1.60" (or "earns $1.00").
Below it the list of codes (machine, code, earned, amount, status, used on, used where) with Void and Extend, as
Buy1More has.

**What the customer sees never mentions the type.** The board shows only the dollar amount (2026-12-08 change: "Get 8%
back" removed), so percent and fixed look the same on screen.

## 2. Earning (the sale)

1. The board reads the campaign from `GET /api/v1/machine/cash-back` (signed `vending.signed`, like `/prepaid-voucher`)
   at start and on a nudge when the setting changes — through `MachineNudgePacer` (new light kind `cash_back`,
   weight 1), never a loop to every machine. It shows Cash Back only for a QR or card sale (cash skipped), with a paid total
   over `min_spend_cents`, on a non-excluded machine, on an APK at or above `cash_back.min_vending_apk_version`
   (default 999 until the board side ships — the same gate trick as `PREPAID_VOUCHER_MIN_VENDING_APK`).
2. Amount = `percent`: round(paid × percent / 100), then capped by `max_cents`; `fixed`: `fixed_cents`, never more than
   paid. One code per order, whatever the number of items.
3. The board makes the code (machine code + its sale time yyMMddHHmmss, as on bench) and shows it at payment, then
   puts `cb: {code, cents, cfg}` (`cfg` = the campaign's `updated_at` it used) on the order's TRADE.
4. mark1 writes the `cash_backs` row from that TRADE, once per (machine, order): code, amount, paid, rail,
   `earned_at` (from the code's last 12 digits, operator time zone), `usable_from` = earned + wait,
   `expires_at` = end of the local day N days after (Buy1More's rule; the board already prints "Use by 13 Dec" for a
   sale on 8 Dec with 5 days). The TRADE is signed and goes through the board's write-ahead outbox, so a board that
   was offline at the sale still delivers it later.
5. Amount check: mark1 recomputes with the saved campaign. If the board's figure differs (the setting changed during the
   sale), **mark1 keeps what the customer was shown** as long as it is no more than half of what was paid and no more
   than the cap; anything above that is cut to mark1's figure and logged. A code whose time is more than a day off the
   TRADE's arrival is written as voided with a log line (a board clock gone wrong).

New table `cash_backs`: `operator_id`, `cash_back_campaign_id`, `vend_id`, `order_id`, `vend_transaction_id`, `code`,
`amount_cents`, `paid_cents`, `pay_rail`, `earned_at`, `usable_from`, `expires_at`, `status`
(active | reserved | redeemed | voided | expired), `reserved_vend_id` / `reserved_token` / `reserved_until`,
`redeemed_at` / `redeemed_vend_id` / `redeemed_order_id` / `redeemed_vend_transaction_id`, `used_cents`,
`forfeited_cents`, `voided_at` / `voided_by` / `void_reason`, timestamps. Unique `code`, (`vend_id`, `order_id`) and
(`vend_id`, `earned_at`). No phone
number, so no PDPA purge job.

## 3. Redeeming (the next visit)

Same three calls as Buy1More, signed and limited per machine AND per address (every board signs with the same family
of keys):

- `POST /api/v1/machine/cash-backs/lookup {code}` → found (amount, use-by) / too soon (`usable_from`, the board says
  "works from 10:08 AM") / expired / used / not found. Any machine of the same operator can redeem.
- `POST /cash-backs/{id}/reserve` → a token held `reserve_minutes` (15); `release` when the customer backs out.
- The redemption TRADE carries `cbr: {id, token, used, lost}`; `settle` marks it redeemed with `used_cents` and
  `forfeited_cents` (a $1.60 code on a $1.00 cart: used 100, lost 60, as the board already tells the customer). An
  order that never goes through uses nothing: the hold lapses and the code stays valid until its days end.
- A $0.00 order (Cash Back covers it all) dispenses with no QR or card step and still sends its TRADE.

**A failed dispense gives the Cash Back back** (Brian 2026-12-08: "when the cashback is applied and at that moment the
channel is in error or fails to dispense, make it like they haven't spent it"):
- **Nothing dispensed** (the only item failed, or every item of a basket failed): `settle` puts the code back to
  `active` with its full amount, as if it was never used — `used_cents` / `forfeited_cents` stay empty, the hold is
  cleared, and the row records the try (`last_failed_order_id`, `restored_at`) so staff can see it happened. Its
  use-by date stays the same; if that day has already passed by the time the TRADE arrives, it runs to the end of the
  next local day so the customer gets one real chance. The money part of the order is handled as today (a QR charge is
  refunded by the usual no-dispense rule, a card sale by the NETS / T05 rules); a $0.00 order needs no refund at all.
- **Some items dispensed, some failed** (a basket): see decision 6.
- **The board tells the customer.** The failed-dispense page shows, beside the refund QR, "Your Cash Back voucher is
  back — use it again" with the same code and amount, so a customer whose $0.00 order failed is not sent to a refund
  form for money they never paid. (A new preview page on bench 888 before the real build.)
- A TRADE that never arrives already leaves the code unspent (the hold lapses after 15 minutes).
- Buy1More already does the same for a failed redemption (`PrepaidVoucherRedeemer::settle` releases its own hold), so
  this follows the same path.

The cart has one code field. The board sends codes of Cash Back shape (digits only, 13–18 long) to `cash-backs/lookup`
and everything else to the normal voucher check. mark1 refuses creating a normal voucher code of that shape (prod
2026-12-08: 0 such codes in `vouchers`, SG).

## 4. Reports

The sale row already holds what was paid after Cash Back (`vend_transactions.amount`, cents), so sales and GP stay
correct. Add three numbers per day and operator, to the Cash Back page and the daily totals: **issued $**, **used $**,
**lost $** (forfeited + expired). Outstanding = issued − used − lost − voided. Accounting can then see the liability.

## 5. Order of work

Push deploys SG, LSH and IDN at once; the gate keeps every board unaffected until step 4.

1. mark1 migration alone (the 2026-09-19 deploy-gap rule: new columns are live before the code reads them).
2. mark1 code: setting page, machine API, TRADE earn + settle, expiry job, voucher-code shape refusal, reports, tests
   (percent, fixed, cap, minimum, wait, expiry, one program per operator, mismatch rule, double TRADE, $0.00 order,
   too-many-lookups). Gate stays 999.
3. APK: replace the bench constants with the config, real dispense pages carry the Cash Back box, TRADE `cb` / `cbr`,
   lookup / reserve / release, $0.00 order path. One release with everything else pending (2026-12-03 rule).
4. Bench on 2031 with the Testing operator (percent, then fixed), then lower the gate and switch on HI SG
   (Buy1More off first).

## 6. Decisions

Brian 2026-12-08: "the others, I follow your recommendation" — 1–4 and 6 decided as recommended; 5 decided the same
day. Nothing open.

1. **Percent and fixed amount both**, per operator. Cap on percent and minimum spend are optional fields, blank by
   default (no cap, any spend).
2. **Mismatch rule** (2.5): honour what the screen showed, bounded at half of what was paid and the cap.
3. **Refunded orders:** an unused Cash Back is voided when its order is refunded in full; a partly refunded order keeps
   it; a used one is left alone.
4. ~~No new Cash Back on an order paid partly by Cash Back (no chains).~~ **Replaced 2026-12-12 (Brian):** every QR / card
   order earns, one that spent a code included, on what was paid after the code. **Happy Hour items never earn:** a single
   Happy Hour item gets no Cash Back; a basket earns on its other items (the board sends what they cost as `hh` in `CB`).
6. **A part-failed basket paid partly with Cash Back:** the same code comes back holding the failed items' share, and the
   paid share is refunded as usual ($3.20 basket, $1.60 Cash Back, one $1.60 item failed → code active again at $0.80,
   refund claim $0.80).

5. **Guessing — decided (b), Brian 2026-12-08: "Keep code, lock only".** The code stays machine code + sale time
   yyMMddHHmmss exactly as on bench 888 (no extra or random digits; it is long enough). Because it carries the year it
   never repeats, so `code` is unique. Against someone who saw a sale and tries the seconds around it:
   **5 wrong Cash Back codes on a machine lock the code field there for 10 minutes** (normal voucher codes untouched),
   on top of the per-machine and per-address lookup limit (12 a minute) and one use per code. (Option (a), two random
   digits in place of the year, was turned down.)
   **Changed 2026-12-10 (Brian: "voucher code 12 code enough (make sure is unique)", "still need to include the
   timestamp"):** the code is 12 digits, the sale's MMddHHmm + the machine's 4-digit number (its mark1 id, `machine_no`
   in the board's settings), shown "1210 1613 0812". No year and no seconds: the board moves a second sale in one minute
   to the next free minute, so (machine, minute) is unique; `code` repeats a year later and is no longer a unique key
   (migration `2026_12_10_120000`). The lock and the limits above are unchanged.

## 7. As built (2026-12-08), where it differs from the plan above

- **Machine API paths**: `GET /api/v1/vends/{code}/cash-back`, `POST /api/v1/vends/{code}/cash-backs/lookup`,
  `…/cash-backs/{id}/reserve`, `…/cash-backs/{id}/release` (signed `vending.signed`, `throttle:cash-back`). A LOCKED
  machine (5 wrong codes) answers 429 for 10 minutes (`CashBackLockout`, cache keys per machine).
- **TRADE keys are upper case**, like `PV`: `CB` = {code, cents, cfg} on an earning order, `CBR` = {id, token, used,
  lost} on a spending one; `CashBackSales::fromTrade` runs after the Buy1More hook in both ingest paths.
- **Clock check**: a code whose time is more than 24 h AHEAD of arrival, or more than 60 days old, is written voided
  (a late outbox replay of a real sale is not a clock fault).
- **Expiry needs no job**: `expires_at` is fixed at issue; "Expired" is derived on read (`displayStatus`).
- **Reports**: the page's four boxes (Given, Used, Lost - last 30 days - and Still owed), read live from `cash_backs`;
  no daily totals table yet.
- **Lookup** searches only codes earned in the last 61 days, in the machine's redeemable operator group.
- **Page**: Machine Management → Cash Back, permission `cash-backs`; settings save nudges only boards at or above the
  gate (`MachineNudgePacer` kind `cash_back`); codes list paginated 50, newest earned first, Extend / Void.

