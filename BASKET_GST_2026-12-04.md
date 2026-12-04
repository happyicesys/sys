# Basket sales stored with GST in revenue (2026-12-04)

Branch `fix/basket-gst`. Fix for new sales only; **no backfill has been run**. All production reads were SELECT only.

## Cause

- `VendTransactionService::processMapping` set the GST rate only from the single resolved product's operator. A basket header
  has no single product, so the rate stayed 0: `revenue = amount`.
- `applyTradeToPreCreatedRow` then wrote that 0 over the correct rate a QR pre-create had stored. SG Nov 2026: all 2,241
  QR baskets whose TRADE landed read 0; the only basket rows still at 9 % with no product are the 32 still waiting for a TRADE.
- The other 17 baskets at 9 % are freezer baskets that kept one product (AI-corrected).
- Prices are GST-inclusive: the lines add up to the amount paid on 6,399 of 6,547 baskets (none is lines + 9 %), and 658 of 729
  line prices (HIPL, 20-26 Nov) equal what a single sale of that channel paid the same day; none equals it less 9 %.

## Rule now

A basket, or a single sale whose product is unknown, takes the rate of the selling operator (Site's operator, else the
machine's). A TRADE filling a pre-created row uses the operator stored on that row. A single sale with a product is unchanged
(product's operator). 0 % operators stay at 0.

| Example, 10.90 basket | Before | After |
|---|---|---|
| Vending or freezer, 9 % operator | rate 0, revenue 10.90 | rate 9, revenue 10.00 |
| QR, after its TRADE | rate 0, revenue 10.90 | rate 9, revenue 10.00 |
| 0 % operator (ARK, KMY, XO) | rate 0, revenue 10.90 | unchanged |
| Single 5.45, product of a 9 % operator | rate 9, revenue 5.00 | unchanged |

## November 2026, whole system (vend_records), stored → with the fix applied

| System | Sales incl. GST | Revenue | Gross profit | Change |
|---|---|---|---|---|
| SG ($) | 275,602.65 | 257,687.32 → 253,281.68 | 153,781.34 → 149,375.70 | 4,405.64 |
| LSH ($) | 7,352.00 | 6,935.21 → 6,742.36 | 3,919.01 → 3,726.16 | 192.85 |
| IDN (Rp) | 164,944,043.00 | 163,592,153.82 → 163,431,087.86 | 139,782,653.82 → 139,621,587.86 | 161,065.96 |

SG Nov by operator, revenue stored → correct: HIPL 38,637.60 → 35,445.95; HIMD 7,241.40 → 6,643.51; UL-ST 6,871.50 → 6,303.87;
HI-SCF 578.40 → 530.63; HIESG 8.50 → 7.80. Unchanged at 0 %: ARK, KMY, CB, XO.

## What changes on screen (new sales only, unless backfilled)

Amounts, quantities and cash received do not move. Lower by the GST on baskets:
- Sales Transactions: GST rate, revenue, GP of a basket; its CSV "Sales (before GST)".
- `vend_records` (StoreVendsRecord): Dashboard Performance revenue / GP, Machine Snapshot style reports.
- `gp_metrics` (header revenue spread over the lines; line 114's own expression is dead code): GP reports by machine, product,
  category, location type and their Excel files, Sales Performance by product, Ops Performance gross margin, daily facts.
- Site Summary gross earning and location earning; Operation Dashboard L30d gross earning and the figures built on it
  (`SyncVendTransactionTotalsJson`). Location fees / profit share do NOT change: they use sales and the operator's rate.
- Freezer customer invoice of a basket: now shows its 9 % GST lines (it showed none).
- T05 charges and partial refunds recompute revenue from the stored rate, so they follow.
- NOT affected: Happy Hour figures, Txn Revenue & Settlement, sales amounts.

## Overlap: `fix/vpr-understates` (session "Fix product-level sales")

No file in common except CLAUDE.md. It spreads the header's `revenue` over the lines, so it reads whatever rate is stored:
deploy this one first or together, and if history is backfilled do that BEFORE `vpr:rebuild`, else rebuild twice. Until it ships,
`vend_product_records` counts basket revenue at list price with GST, whatever this fix does.

## Affected history (settled, not refunded, operator rate now above 0)

Uses each operator's rate TODAY. The 5 rows of Dec 2023 were sold under 8 %. Gross profit falls by the same figure.

### SG ($)

| Month | Baskets | Revenue stored | Revenue correct | Overstated |
|---|---|---|---|---|
| 2023-12 | 5 | 53.48 | 49.07 | 4.41 |
| 2024-01 | 78 | 1,703.45 | 1,562.86 | 140.59 |
| 2024-02 | 162 | 3,225.90 | 2,959.59 | 266.31 |
| 2024-03 | 148 | 3,141.80 | 2,882.42 | 259.38 |
| 2024-04 | 222 | 4,768.60 | 4,374.92 | 393.68 |
| 2024-05 | 162 | 3,295.00 | 3,023.01 | 271.99 |
| 2024-06 | 136 | 2,886.41 | 2,648.05 | 238.36 |
| 2024-07 | 175 | 3,947.37 | 3,621.42 | 325.95 |
| 2024-08 | 238 | 4,447.88 | 4,080.43 | 367.45 |
| 2024-09 | 550 | 6,766.60 | 6,207.74 | 558.86 |
| 2024-10 | 1,261 | 11,857.31 | 10,875.97 | 981.34 |
| 2024-11 | 1,256 | 11,494.60 | 10,544.92 | 949.68 |
| 2024-12 | 3,663 | 35,465.08 | 32,535.57 | 2,929.51 |
| 2025-01 | 3,451 | 33,067.88 | 30,336.50 | 2,731.38 |
| 2025-02 | 3,080 | 29,470.36 | 27,035.68 | 2,434.68 |
| 2025-03 | 3,211 | 30,049.46 | 27,566.93 | 2,482.53 |
| 2025-04 | 3,611 | 32,024.46 | 29,379.26 | 2,645.20 |
| 2025-05 | 4,198 | 38,101.11 | 34,954.05 | 3,147.06 |
| 2025-06 | 3,900 | 35,773.53 | 32,819.11 | 2,954.42 |
| 2025-07 | 3,885 | 35,408.55 | 32,484.70 | 2,923.85 |
| 2025-08 | 4,289 | 37,941.83 | 34,810.05 | 3,131.78 |
| 2025-09 | 3,621 | 30,263.29 | 27,765.54 | 2,497.75 |
| 2025-10 | 4,034 | 32,334.77 | 29,667.08 | 2,667.69 |
| 2025-11 | 3,907 | 32,306.05 | 29,638.44 | 2,667.61 |
| 2025-12 | 3,951 | 33,948.64 | 31,145.05 | 2,803.59 |
| 2026-01 | 5,135 | 40,799.11 | 37,432.02 | 3,367.09 |
| 2026-02 | 5,546 | 45,290.50 | 41,552.96 | 3,737.54 |
| 2026-03 | 5,488 | 42,700.80 | 39,176.96 | 3,523.84 |
| 2026-04 | 5,780 | 45,526.80 | 41,769.90 | 3,756.90 |
| 2026-05 | 6,255 | 51,181.10 | 46,957.29 | 4,223.81 |
| 2026-06 | 6,315 | 53,168.18 | 48,778.83 | 4,389.35 |
| 2026-07 | 7,516 | 63,750.90 | 58,489.49 | 5,261.41 |
| 2026-08 | 8,832 | 74,056.95 | 67,947.15 | 6,109.80 |
| 2026-09 | 7,108 | 54,275.50 | 49,798.38 | 4,477.12 |
| 2026-10 | 7,090 | 56,152.59 | 51,518.00 | 4,634.59 |
| 2026-11 | 6,307 | 53,337.40 | 48,931.76 | 4,405.64 |
| 2026-12 | 605 | 5,084.40 | 4,664.63 | 419.77 |
| **Total** | 125,171 | 1,079,067.64 | 989,985.73 | **89,081.91** |

### LSH ($)

| Month | Baskets | Revenue stored | Revenue correct | Overstated |
|---|---|---|---|---|
| 2026-02 | 252 | 1,558.10 | 1,429.64 | 128.46 |
| 2026-03 | 502 | 3,408.20 | 3,127.42 | 280.78 |
| 2026-04 | 520 | 3,109.80 | 2,853.57 | 256.23 |
| 2026-05 | 513 | 3,098.60 | 2,843.35 | 255.25 |
| 2026-06 | 461 | 2,799.50 | 2,568.81 | 230.69 |
| 2026-07 | 582 | 3,503.60 | 3,214.99 | 288.61 |
| 2026-08 | 573 | 3,654.30 | 3,352.08 | 302.22 |
| 2026-09 | 514 | 3,129.50 | 2,870.50 | 259.00 |
| 2026-10 | 427 | 2,479.70 | 2,274.39 | 205.31 |
| 2026-11 | 373 | 2,331.20 | 2,138.35 | 192.85 |
| 2026-12 | 25 | 126.30 | 115.83 | 10.47 |
| **Total** | 4,742 | 29,198.80 | 26,788.93 | **2,409.87** |

### IDN (Rp)

| Month | Baskets | Revenue stored | Revenue correct | Overstated |
|---|---|---|---|---|
| 2024-05 | 1 | 7.00 | 6.97 | 0.03 |
| 2024-07 | 2 | 8.00 | 7.20 | 0.80 |
| 2024-08 | 288 | 17,043,650.00 | 16,209,873.52 | 833,776.48 |
| 2024-09 | 555 | 29,586,750.00 | 28,422,872.22 | 1,163,877.78 |
| 2024-10 | 588 | 27,337,454.00 | 26,322,874.46 | 1,014,579.54 |
| 2024-11 | 570 | 25,946,233.00 | 24,955,655.68 | 990,577.32 |
| 2024-12 | 712 | 30,589,770.00 | 29,606,747.68 | 983,022.32 |
| 2025-01 | 855 | 31,769,200.00 | 31,421,630.18 | 347,569.82 |
| 2025-02 | 1,017 | 40,553,966.00 | 40,206,245.28 | 347,720.72 |
| 2025-03 | 516 | 32,741,954.00 | 32,464,359.27 | 277,594.73 |
| 2025-04 | 388 | 27,609,059.00 | 27,339,569.17 | 269,489.83 |
| 2025-05 | 2,264 | 34,304,589.00 | 33,656,259.69 | 648,329.31 |
| 2025-06 | 431 | 32,945,350.00 | 32,200,217.65 | 745,132.35 |
| 2025-07 | 451 | 31,347,500.00 | 30,949,125.89 | 398,374.11 |
| 2025-08 | 431 | 29,812,717.00 | 29,505,165.36 | 307,551.64 |
| 2025-09 | 594 | 40,795,065.00 | 40,507,082.23 | 287,982.77 |
| 2025-10 | 620 | 42,278,360.00 | 41,885,221.75 | 393,138.25 |
| 2025-11 | 643 | 39,979,150.00 | 39,577,797.57 | 401,352.43 |
| 2025-12 | 939 | 63,566,545.00 | 63,108,900.11 | 457,644.89 |
| 2026-01 | 874 | 58,833,100.00 | 58,394,307.14 | 438,792.86 |
| 2026-02 | 705 | 48,141,700.00 | 47,804,468.74 | 337,231.26 |
| 2026-03 | 860 | 60,459,850.00 | 59,969,243.41 | 490,606.59 |
| 2026-04 | 664 | 46,368,384.00 | 45,896,677.94 | 471,706.06 |
| 2026-05 | 726 | 49,123,400.00 | 48,799,620.09 | 323,779.91 |
| 2026-06 | 632 | 44,151,400.00 | 43,782,798.85 | 368,601.15 |
| 2026-07 | 577 | 39,184,850.00 | 38,918,497.66 | 266,352.34 |
| 2026-08 | 633 | 42,749,200.00 | 42,414,372.24 | 334,827.76 |
| 2026-09 | 459 | 32,010,150.00 | 31,797,348.01 | 212,801.99 |
| 2026-10 | 498 | 35,646,550.00 | 35,309,964.58 | 336,585.42 |
| 2026-11 | 412 | 27,277,437.00 | 27,116,371.04 | 161,065.96 |
| 2026-12 | 28 | 1,970,663.00 | 1,929,854.28 | 40,808.72 |
| **Total** | 18,933 | 1,064,124,011.00 | 1,050,473,135.86 | **13,650,875.14** |

IDN's rates need a look by Brian before any backfill: ID001 (Happy Ice Indonesia) is set to 0.5 %, ID102 to 11 %, and ID001's
own singles in Nov are split between 0.5 % (829) and 0 % (1,383, products of another operator or none).

## For Brian

1. Push? (push = deploy to SG, LSH, IDN; restart the MQTT subscriber / Horizon as usual.)
2. Backfill? If yes: from which month, and SG + LSH only or IDN too. Locked Site Summary months stay frozen either way.
   A backfill updates rate, revenue, GP, margin on the headers, then rebuilds vend_records, gp_metrics and totals for those days.

## Seen, not changed

- A single sale with a product takes the PRODUCT's operator's rate: SL (0 %) sold 35 HIPL products at 9 % in Nov ($56.00); IDN
  ID103 (0 %) sold 284 at 0.5 %, ID003 41. The selling operator's rate would be 0 there.
- Operator relation hides inactive operators: a machine selling under an inactive operator falls back to 0.
- `SyncVendTransactionTotalsJson` adds TODAY's basket gross profit from the header, which carries no cost (items carry it);
  yesterday and older come from vend_records, which subtracts it.
- CityBox order headers use the first product's operator (`CityboxOrderProjector:213`); CB is 0 % today, so no difference.
