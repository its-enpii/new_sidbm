# Audit Domain: profile-settings

> **Snapshot historis — 2026-08-14.** Hasil PASS dan status HTTP di bawah
> adalah run audit saat itu, bukan kondisi kini. Baseline source/runtime
> terukur: `docs/TEST_AUDIT_LOG.md` §Ground Truth Snapshot Source.

| # | Test | Input | Expected | Actual | Status |
|---|---|---|---|---|---|
| 1 | 8.1 Profile edit | GET /profile | status < 500 | status=200 | PASS |
| 2 | 8.2 Settings | GET /settings | status < 500 | status=200 | PASS |
| 3 | 8.1 Profile edit | GET /profile | status < 500 | status=200 | PASS |
| 4 | 8.2 Settings | GET /settings | status < 500 | status=200 | PASS |
| 5 | 8.1 Profile edit | GET /profile | status < 500 | status=200 | PASS |
| 6 | 8.2 Settings | GET /settings | status < 500 | status=200 | PASS |
| 7 | 8.1 Profile edit | GET /profile | status < 500 | status=200 | PASS |
| 8 | 8.2 Settings | GET /settings | status < 500 | status=200 | PASS |
| 9 | 8.1 Profile edit | GET /profile | status < 500 | status=200 | PASS |
| 10 | 8.2 Settings | GET /settings | status < 500 | status=200 | PASS |
