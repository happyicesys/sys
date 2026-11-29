# SIM card summary, daily graph, balance and alerts — plan (2026-11-06)

Source: Brian's WhatsApp video 2026-11-06 19:58 (the Simcard and SimCard Package pages on a phone)
plus his note: "Summary / graph on daily SIM card connected / data usage and balance, and expire /
alert on high surge and data finishing".

What he said in the video (Mandarin, paraphrased): on the SIM card page it is hard to see how many
SIMs are really in use, which ones were used yesterday or today, and how much data is left. He wants an
easy summary: used yesterday, left, the due date, the last connection. On the Package page the count
of SIMs bought vs SIMs in use does not look right. Revisit both pages so we can tell quickly which SIM
has a problem.

Status: **built 2026-11-06** on branch `feature/simcard-summary` (all four parts). Brian said "build all of it"
without answering the open questions below, so the defaults were taken: email to the HIPL alert list (no Telegram),
the thresholds as proposed, the old Starhub (ICCID) SIMs shown as "No usage data", and a package mismatch only
flagged (Needs checking), never changed by the sync. The rule lives in mark1 `CLAUDE.md` "SIM cards".

## What prod has today (checked 2026-11-06)

- `simcards.usage_*` is one snapshot per SIM, overwritten every 10 min by `simcards:sync-usage`
  (VoicePing sim-info API). It keeps **no history**, so "used yesterday", a daily graph and a surge
  cannot be computed. History has to start being recorded; there is nothing to backfill it from.
- Three packages have the API: VP-Starhub 6GB/y (225 SIMs), VP-Singtel 800MB (155), VP-Starhub 500MB
  (4). The old **Starhub (ICCID)** package has 387 SIMs, 54 on machines, and no API: no usage at all.
- **VoicePing already returns the balance.** Each package entry carries `packageName` and
  `dataBalance` (Starhub/CMI: used 2832.32 + balance 3311.66 = 6144 MB = 6 GB). mark1 reads
  `usedTotalData` and drops the rest. Singtel (`ycg_green`) returns `dataBalance: null`, so its
  balance must come from a quota we store on the package (800 MB).
- The API has **no last-connection time**. "Last connection" has to be derived: the last sync at
  which the SIM's used MB went up.
- Package labels drift from the truth. 50001's SIM sits on "VP-Starhub 500MB" in mark1, but VoicePing
  shows the 500 MB/30-day package Expired on 2026-09-25 and a 6 GB/365-day package active since
  2026-09-26 (1651 MB used, 4493 MB left).
- The Package page "Active / Total" is SIMs bound to a machine / SIMs registered. It does not show
  whether a SIM is activated at the telco (paying) or actually passing data.
- Data problems the new page should surface (prod, 2026-11-06):
  - 23 SIMs **Activated at VoicePing but on no machine in mark1**; 17 of them have used data, so
    they sit in some machine mark1 does not know about (2 are on card terminals).
  - 6 SIMs bound to **two or more machines** at once.
  - 20 SIMs Inactive (not yet activated) — the real spares.
  - SIM 89852342022429577843 (6GB/y): 1228 MB used, on no machine.
  - Machine 4183's SIM used 2832 MB of 6 GB in 2 months: runs out around March 2027 at this rate,
    six months before its expiry.
- `vend_data_usage_snapshots` holds each machine's daily cumulative mobile counter from the APK
  (360 machines). It counts Android's own mobile link only: a board on a square module / Air724 shows
  little or nothing there. Useful as a cross-check, not as the SIM's usage.

## Proposal

### 1. Record history (backend, first — every other part needs it)

- New table `simcard_usage_dailies`: `simcard_id`, `date`, `used_mb` (end-of-day cumulative),
  `balance_mb`, `delta_mb` (used that day), `package_name`, `vend_id` (machine it was on that day).
  Unique (`simcard_id`, `date`). Written by the existing 10-min sync (upsert today's row), so a day's
  row is final at midnight.
- New columns on `simcards`: `usage_balance_mb`, `usage_package_name`, `usage_last_used_at` (set when
  `used_mb` goes up). Provider DTO gains `balanceMb` and `packageName`.
- New column `telcos.quota_mb` (data per SIM per package period) for the Singtel case and as the
  "bought" size. Balance = API `dataBalance`, else `quota_mb - used`.
- A package renewal (new orderId, used resets) must not read as a negative day: delta < 0 → delta =
  new used.

### 2. SIM card page: summary on top, clearer rows

Summary cards (filtered by package/operator):

| Card | Meaning |
|---|---|
| Registered | SIMs in mark1 |
| Activated | telco says Activated (we pay for these) |
| On a machine | bound to a vend |
| Used today / yesterday | delta > 0 that day = connected |
| Silent ≥ 24 h | Activated + on a machine, no data for 24 h |
| Low balance | < 20 % left (or projected to run out before expiry) |
| Expiring ≤ 30 days | |
| Needs checking | Activated + no machine; on 2+ machines; package label ≠ telco package |

Each card filters the table below. Table columns: ICCID, machine/site, package (with a warning when
VoicePing's package name differs), status, **used yesterday / today**, used total / quota with a
balance bar, **expiry with days left**, **last used** ("3 h ago", red after 24 h), runs-out date at
the 7-day average.

Daily graph: line/bar of SIMs connected per day (delta > 0) against SIMs on machines, and total MB per
day, last 30 days. Click a SIM → its own 30-day usage bars.

### 3. SimCard Package page

Replace "Active / Total" with: Registered · Activated · On machine · Connected yesterday · Spare
(Inactive). Add quota (MB) and period to the form, and the package's total MB used yesterday.

### 4. Alerts

Daily job after midnight (and the high-surge check hourly):

- **Surge**: a SIM's day > 3× its 7-day average and > 50 MB (thresholds in config).
- **Running out**: balance < 20 %, or projected to run out before its expiry date.
- **Expiring**: ≤ 30 days.
- **Silent**: on a machine, no data 24 h while the machine is online over LAN/Wi-Fi is fine, so only
  flag when the machine itself is offline too, or uses the SIM as its only link.

Channel: an email through the existing `AlertEmailService`/`alert_email_items`, one digest per day
plus an immediate one for surges. (A Telegram bot exists only in the server watchdog, not in mark1.)

## Open questions for Brian

1. Alert recipients and channel: email digest via the existing alert emails, or Telegram?
2. Thresholds: surge ×3 and 50 MB, low balance 20 %, expiry 30 days — OK?
3. The 387 old "Starhub (ICCID)" SIMs have no usage API. Keep them out of the summary, or show them as
   "no data"?
4. Should the sync fix mark1's package when VoicePing's package differs (50001), or only flag it?
