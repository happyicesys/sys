# Smart Freezer Job Item: Driver Tasks (Stock-take & Expired/defect) — Spec v8

Owner: Daniel (HappyIce) · Date: 28 Nov 2026
Screen: ConnectVend **Daily Jobs ▸ Jobs ▸ job item edit page** (`/ops-jobs/items/{id}/edit`), e.g. item 36020 (job #2355, machine 50002).
Source document: `Smart_Freezer_Job_Workflow_v8.docx` (flowcharts and mock-ups). This file is the authority for the developer; images are layout guides only.

## 0. Scope

- Applies only to job items whose machine is a **Smart Freezer** (`vends.machine_type = 'smart_freezer'`).
- Vending machines and Smart Chillers must behave exactly as today.
- Everything not mentioned here (job creation, picking logic, Stock Actions, snapshot freeze, Verified/Flagged, stock counts, service notices) stays as today.
- Tables seen in the DB that are likely involved (hints, not instructions): `ops_job_items`, `ops_job_item_channels`, `vends` (`vend_channels_json`).

## 1. Terms

| Term | Meaning |
|---|---|
| Planner | Office user who plans the job (office / supervisor roles). Not picker, not driver. |
| System qty | The qty ConnectVend holds for that SKU/channel when the stock-take starts. |
| Counted qty | Qty the driver confirms on site (Stock-Take Qty). |
| Removed qty | Units the driver takes out as expired or defective (e.g. squeezed, damaged). |
| Count diff | Counted qty − system qty. |
| Total adjustment | Count diff − removed qty. |

## 2. Rules

### Pending stage (office / picking)

- **R1 – No photo boxes while Pending.** On a Pending Smart Freezer item, hide both "1. Before restock photo" and "2. After restock photo". The before-photo box appears once the item is Picked (as today).
- **R2 – Driver tasks column.** Add a column "Driver tasks" next to the SKU image with two checkboxes per SKU:
  - `Stock-take` — driver must count this SKU; new stock goes in first, old stock on top.
  - `Chk Expired/defect` — driver must check and remove expired (below a shelf-life threshold, to be set later) and defective items.
  - Both may be ticked on the same SKU.
- **R3 – Who/when.** Only Planner roles can tick/untick, only while the item is Pending. Pickers and drivers see the ticks read-only. Ticks belong to this job item only (not remembered for the next visit).
- **R4 – Summary.** Show a banner: "Driver tasks marked: N SKUs · Stock-take X · Chk Expired/defect Y".
- **R5 – Picking unchanged.** Ticks do not change Needed Qty, To Pick Qty, capping or the Picked action.

### On-site stage (item Picked) — sequence a–f (see `images/flow_4-2_onsite_a-f.png`)

- **R6 – a. Before photo** — unchanged: "Open Door (Restock)" stays disabled until "1. Before restock photo" is taken.
- **R7 – b. Open Door** — unchanged: door opening logged with user name.
- **R8 – Branch.** If no SKU on the item is ticked, skip c and d: the page behaves as today (go to e).
- **R9 – c. Stock-take & check stage** (only when ≥1 SKU ticked). Until d is done:
  - Show **only the ticked SKUs**, with columns: #, Image, Product, Task badges, System Qty, Stock-Take Qty, Removed (Expired/defect), Adjustment.
  - Hide Needed Qty / To Pick Qty / Stock In / Freezer Inventory columns and the Stock In button.
  - Do not show "2. After restock photo".
  - Banner text: "Step c · Stock-take & Chk Expired/defect — N SKUs marked by office. Count the stock and remove expired / defect items. Then put new stock in first, old stock on top."
- **R10 – Stock-Take Qty** (only for SKUs ticked `Stock-take`): input prefilled with system qty; driver verifies and edits if different. Integer ≥ 0. Shown as "—" for SKUs not ticked for stock-take (their counted qty = system qty).
- **R11 – Removed qty** (only for SKUs ticked `Chk Expired/defect`): dropdown that **defaults to "?" (no value)**. Driver must choose a number, 0 allowed. Max = counted qty (or system qty if not ticked for stock-take). Shown as "—" for SKUs not ticked.
- **R12 – Adjustment** column = count diff − removed, recalculated live; "—" while Removed is still "?".
- **R13 – d. Confirm stock-take** button: disabled while any Removed is "?", with message "Choose Removed qty for {SKU} (0 if none)". On confirm:
  1. Save per ticked SKU: system qty, counted qty, removed qty, count diff, total adjustment, user, timestamp.
  2. Set the SKU qty to `system qty + total adjustment` **in ConnectVend and in the freezer itself**.
  3. Record the total adjustment as **stock loss** (see R16). Nothing is returned to the warehouse.
  4. Show banner: "✓ Stock-take confirmed {time} by {user} · Total adjustment {sum} = count diff {sum} + removed expired/defect −{sum}".
- **R14 – e. Stock In stage.** After confirm (or straight after b if nothing ticked): show **all SKUs** with today's columns plus read-only `Count diff`, `Removed`, `Total adj.` for ticked SKUs ("—" otherwise). Needed Qty is recalculated from the new qty. To Pick Qty unchanged. Driver may set Stock In lower than To Pick Qty (leftover picked stock needs no special handling).
- **R15 – f. Stock In → after photo** — unchanged: press Stock In, then "2. After restock photo" prompt.

### Records

- **R16 – Stock loss record.** Every confirmed adjustment is stored so it can be reported separately as stock loss, with: job item id, machine, SKU/product, channel, reason (`COUNT_DIFF` or `EXPIRED_DEFECT`), qty, user, timestamp. One record per reason per SKU (CC-01 in the example = two records: −1 COUNT_DIFF, −2 EXPIRED_DEFECT). No report screen is needed in this change.
- **R17 – Job item display.** Count diff, Removed and Total adj. stay visible on the job item after Stock In (office review in Verified/Flagged).

## 3. Worked example (use as test case)

Machine 50002, ticks: CC-01 both, E-01 Expired/defect only, A003 Stock-take only, U-81 none.

| SKU | System qty | Counted | Removed | Count diff | Total adj. | New qty | Needed / Cap |
|---|---|---|---|---|---|---|---|
| CC-01 | 10 | 9 | 2 | −1 | −3 | 7 | 3 / 10 |
| E-01 | 8 | — (=8) | 1 | — | −1 | 7 | 1 / 8 |
| A003 | 20 | 20 | — | 0 | 0 | 20 | 8 / 28 |
| U-81 | 28 | — | — | — | — | 28 | 0 / 28 |

Banner total: −4 = count diff −1 + removed −3. Stock loss records: CC-01 COUNT_DIFF −1, CC-01 EXPIRED_DEFECT −2, E-01 EXPIRED_DEFECT −1.

## 4. Acceptance checks

1. Vending machine and Smart Chiller job items look and behave exactly as before.
2. Pending Smart Freezer item: no photo boxes; Planner can tick; picker/driver cannot.
3. Picked item with no ticks: page works as today after Open Door.
4. Picked item with ticks: before Open Door nothing changes; after it, only ticked SKUs show, Stock In hidden.
5. Confirm disabled while any "?" remains; enabled after every Removed is chosen (including 0).
6. Worked example produces exactly the numbers in section 3, in ConnectVend and in the freezer.
7. Stock loss records exist as in section 3; warehouse stock is unchanged by the adjustment.
8. Stock In can be below To Pick Qty; after Stock In the after-photo prompt appears.

## 5. Developer to confirm before coding

1. How the new qty is written into the freezer (the freezer keeps its own count). Propose the mechanism.
2. Undo behaviour: can a confirmed stock-take be corrected or undone (e.g. by a supervisor), and what does Undo Stock In / Undo Picked do to it? Propose; Daniel to approve.
3. Shelf-life threshold (xxx days) is out of scope now; leave room for a per-product setting later.
