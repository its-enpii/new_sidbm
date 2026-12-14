# Audit Domain: notifications-wa

> **Snapshot historis — 2026-08-14.** Hasil PASS dan status HTTP di bawah
> adalah run audit saat itu, bukan kondisi kini. Baseline source/runtime
> terukur: `docs/TEST_AUDIT_LOG.md` §Ground Truth Snapshot Source.

| # | Test | Input | Expected | Actual | Status |
|---|---|---|---|---|---|
| 1 | 10.1 Billing notifications | GET /notifications/billing | status < 500 | status=200 | PASS |
| 2 | 10.2 Notifications API | GET /api/notifications | status < 500 | status=200 | PASS |
| 3 | 10.3 WA instance-state | GET /wa/instance-state | status < 500 | status=200 | PASS |
| 4 | 10.1 Billing notifications | GET /notifications/billing | status < 500 | status=200 | PASS |
| 5 | 10.2 Notifications API | GET /api/notifications | status < 500 | status=200 | PASS |
| 6 | 10.3 WA instance-state | GET /wa/instance-state | status < 500 | status=200 | PASS |
| 7 | 10.1 Billing notifications | GET /notifications/billing | status < 500 | status=200 | PASS |
| 8 | 10.2 Notifications API | GET /api/notifications | status < 500 | status=200 | PASS |
| 9 | 10.3 WA instance-state | GET /wa/instance-state | status < 500 | status=200 | PASS |
| 10 | 10.1 Billing notifications | GET /notifications/billing | status < 500 | status=200 | PASS |
| 11 | 10.2 Notifications API | GET /api/notifications | status < 500 | status=200 | PASS |
| 12 | 10.3 WA instance-state | GET /wa/instance-state | status < 500 | status=200 | PASS |
| 13 | 10.1 Billing notifications | GET /notifications/billing | status < 500 | status=200 | PASS |
| 14 | 10.2 Notifications API | GET /api/notifications | status < 500 | status=200 | PASS |
| 15 | 10.3 WA instance-state | GET /wa/instance-state | status < 500 | status=200 | PASS |
