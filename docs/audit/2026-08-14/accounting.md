# Audit Domain: accounting

> **Snapshot historis — 2026-08-14.** Baris PASS dan status HTTP di bawah
> adalah hasil run audit, bukan kondisi kini. Baseline source/runtime terukur:
> `docs/TEST_AUDIT_LOG.md` §Ground Truth Snapshot Source.

| # | Test | Input | Expected | Actual | Status |
|---|---|---|---|---|---|
| 1 | 5.1 COA list | GET /accounting/chart-of-accounts | status < 500 | status=200 | PASS |
| 2 | 5.2 Journal create form | GET /accounting/journal-entries/create | status < 500 | status=200 | PASS |
| 3 | 5.3 Journals browse | GET /accounting/journals | status < 500 | status=200 | PASS |
| 4 | 5.4 Period close page | GET /accounting/period-close | status < 500 | status=200 | PASS |
| 5 | 5.5 Tax estimate | GET /accounting/tax-estimate | status < 500 | status=200 | PASS |
| 6 | 5.6 Reports hub (10) | GET /accounting/reports/{10 reports} | all 2xx/3xx | trial-balance=200, balance-sheet=200, income-statement=200, general-ledger=200, cash-flow=200, equity-change=200, calk=200, journals=200, financial-health=200, annual-pack=200 | PASS |
| 7 | 5.7 Assets list | GET /accounting/assets | dialihkan ke `/accounting/reports` (Catatan #10b) | status=302 | PASS |
| 8 | 5.1 COA list | GET /accounting/chart-of-accounts | status < 500 | status=200 | PASS |
| 9 | 5.2 Journal create form | GET /accounting/journal-entries/create | status < 500 | status=200 | PASS |
| 10 | 5.3 Journals browse | GET /accounting/journals | status < 500 | status=200 | PASS |
| 11 | 5.4 Period close page | GET /accounting/period-close | status < 500 | status=200 | PASS |
| 12 | 5.5 Tax estimate | GET /accounting/tax-estimate | status < 500 | status=200 | PASS |
| 13 | 5.6 Reports hub (10) | GET /accounting/reports/{10 reports} | all 2xx/3xx | trial-balance=200, balance-sheet=200, income-statement=200, general-ledger=200, cash-flow=200, equity-change=200, calk=200, journals=200, financial-health=200, annual-pack=200 | PASS |
| 14 | 5.7 Assets list | GET /accounting/assets | status < 500 | status=200 | PASS |
| 15 | 5.1 COA list | GET /accounting/chart-of-accounts | status < 500 | status=200 | PASS |
| 16 | 5.2 Journal create form | GET /accounting/journal-entries/create | status < 500 | status=200 | PASS |
| 17 | 5.3 Journals browse | GET /accounting/journals | status < 500 | status=200 | PASS |
| 18 | 5.4 Period close page | GET /accounting/period-close | status < 500 | status=200 | PASS |
| 19 | 5.5 Tax estimate | GET /accounting/tax-estimate | status < 500 | status=200 | PASS |
| 20 | 5.6 Reports hub (10) | GET /accounting/reports/{10 reports} | all 2xx/3xx | trial-balance=200, balance-sheet=200, income-statement=200, general-ledger=200, cash-flow=200, equity-change=200, calk=200, journals=200, financial-health=200, annual-pack=200 | PASS |
| 21 | 5.7 Assets list | GET /accounting/assets | status < 500 | status=200 | PASS |
| 22 | 5.1 COA list | GET /accounting/chart-of-accounts | status < 500 | status=200 | PASS |
| 23 | 5.2 Journal create form | GET /accounting/journal-entries/create | status < 500 | status=200 | PASS |
| 24 | 5.3 Journals browse | GET /accounting/journals | status < 500 | status=200 | PASS |
| 25 | 5.4 Period close page | GET /accounting/period-close | status < 500 | status=200 | PASS |
| 26 | 5.5 Tax estimate | GET /accounting/tax-estimate | status < 500 | status=200 | PASS |
| 27 | 5.6 Reports hub (10) | GET /accounting/reports/{10 reports} | all 2xx/3xx | trial-balance=200, balance-sheet=200, income-statement=200, general-ledger=200, cash-flow=200, equity-change=200, calk=200, journals=200, financial-health=200, annual-pack=200 | PASS |
| 28 | 5.7 Assets list | GET /accounting/assets | status < 500 | status=200 | PASS |
| 29 | 5.1 COA list | GET /accounting/chart-of-accounts | status < 500 | status=200 | PASS |
| 30 | 5.2 Journal create form | GET /accounting/journal-entries/create | status < 500 | status=200 | PASS |
| 31 | 5.3 Journals browse | GET /accounting/journals | status < 500 | status=200 | PASS |
| 32 | 5.4 Period close page | GET /accounting/period-close | status < 500 | status=200 | PASS |
| 33 | 5.5 Tax estimate | GET /accounting/tax-estimate | status < 500 | status=200 | PASS |
| 34 | 5.6 Reports hub (10) | GET /accounting/reports/{10 reports} | all 2xx/3xx | trial-balance=200, balance-sheet=200, income-statement=200, general-ledger=200, cash-flow=200, equity-change=200, calk=200, journals=200, financial-health=200, annual-pack=200 | PASS |
| 35 | 5.7 Assets list | GET /accounting/assets | status < 500 | status=200 | PASS |
