# Audit Domain: lending

> **Snapshot historis — 2026-08-14.** Hasil PASS, status HTTP, dan form state
> di bawah adalah run audit saat itu, bukan kondisi kini. Baseline
> source/runtime terukur: `docs/TEST_AUDIT_LOG.md` §Ground Truth Snapshot Source.

| # | Test | Input | Expected | Actual | Status |
|---|---|---|---|---|---|
| 1 | 4.1 Loans tabs | GET /lending/loans?tab={5} | all status 2xx/3xx | proposal=200, verifikasi=200, waiting=200, aktif=200, lunas=200 | PASS |
| 2 | 4.2 Loans create form | GET /lending/loans/create | status < 500, form visible | status=200 | PASS |
| 3 | 4.3 Lending portfolio | GET /lending/reports/portfolio | status < 500 | status=200 | PASS |
| 4 | 4.4 Lending lpp-desa | GET /lending/reports/lpp-desa | status < 500 | status=200 | PASS |
| 5 | 4.5 Lending kolek-desa | GET /lending/reports/kolek-desa | status < 500 | status=200 | PASS |
| 6 | 4.6 Lending CKPN | GET /lending/reports/cadangan-penghapusan | status < 500 | status=200 | PASS |
| 7 | 4.1 Loans tabs | GET /lending/loans?tab={5} | all status 2xx/3xx | proposal=200, verifikasi=200, waiting=200, aktif=200, lunas=200 | PASS |
| 8 | 4.2 Loans create form | GET /lending/loans/create | status < 500, form visible | status=200 | PASS |
| 9 | 4.3 Lending portfolio | GET /lending/reports/portfolio | status < 500 | status=200 | PASS |
| 10 | 4.4 Lending lpp-desa | GET /lending/reports/lpp-desa | status < 500 | status=200 | PASS |
| 11 | 4.5 Lending kolek-desa | GET /lending/reports/kolek-desa | status < 500 | status=200 | PASS |
| 12 | 4.6 Lending CKPN | GET /lending/reports/cadangan-penghapusan | status < 500 | status=200 | PASS |
| 13 | 4.1 Loans tabs | GET /lending/loans?tab={5} | all status 2xx/3xx | proposal=200, verifikasi=200, waiting=200, aktif=200, lunas=200 | PASS |
| 14 | 4.2 Loans create form | GET /lending/loans/create | status < 500, form visible | status=200 | PASS |
| 15 | 4.3 Lending portfolio | GET /lending/reports/portfolio | status < 500 | status=200 | PASS |
| 16 | 4.4 Lending lpp-desa | GET /lending/reports/lpp-desa | status < 500 | status=200 | PASS |
| 17 | 4.5 Lending kolek-desa | GET /lending/reports/kolek-desa | status < 500 | status=200 | PASS |
| 18 | 4.6 Lending CKPN | GET /lending/reports/cadangan-penghapusan | status < 500 | status=200 | PASS |
| 19 | 4.1 Loans tabs | GET /lending/loans?tab={5} | all status 2xx/3xx | proposal=200, verifikasi=200, waiting=200, aktif=200, lunas=200 | PASS |
| 20 | 4.2 Loans create form | GET /lending/loans/create | status < 500, form visible | status=200 | PASS |
| 21 | 4.3 Lending portfolio | GET /lending/reports/portfolio | status < 500 | status=200 | PASS |
| 22 | 4.4 Lending lpp-desa | GET /lending/reports/lpp-desa | status < 500 | status=200 | PASS |
| 23 | 4.5 Lending kolek-desa | GET /lending/reports/kolek-desa | status < 500 | status=200 | PASS |
| 24 | 4.6 Lending CKPN | GET /lending/reports/cadangan-penghapusan | status < 500 | status=200 | PASS |
| 25 | 4.1 Loans tabs | GET /lending/loans?tab={5} | all status 2xx/3xx | proposal=200, verifikasi=200, waiting=200, aktif=200, lunas=200 | PASS |
| 26 | 4.2 Loans create form | GET /lending/loans/create | status < 500, form visible | status=200 | PASS |
| 27 | 4.3 Lending portfolio | GET /lending/reports/portfolio | status < 500 | status=200 | PASS |
| 28 | 4.4 Lending lpp-desa | GET /lending/reports/lpp-desa | status < 500 | status=200 | PASS |
| 29 | 4.5 Lending kolek-desa | GET /lending/reports/kolek-desa | status < 500 | status=200 | PASS |
| 30 | 4.6 Lending CKPN | GET /lending/reports/cadangan-penghapusan | status < 500 | status=200 | PASS |
