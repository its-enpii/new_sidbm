# E2E tests (Playwright + Chromium)

> **Snapshot status 2026-12-13.** Dokumen ini menjelaskan file E2E dan command
> yang ada di workdir. Tidak ada jumlah pass dari run lama yang dianggap sebagai
> kondisi permanen.

## Stack
- `@playwright/test` is installed under `new_sidbm-node-1` (sandbox path `/usr/bin/chromium`).
- Tests target the dev stack over `http://new_sidbm-nginx-1` (docker internal network).
- Logged in as `dev` / `password` against the `local` tenant.

## One-time setup
```bash
# System Chromium (Alpine package, since the headless_shell shipped with Playwright
# has dynamic-library dependencies that the minimal node image does not provide).
docker exec new_sidbm-node-1 apk add --no-cache chromium
```

Every dev rebuild sets `public/hot`, which makes `@vite` resolve scripts to the
vite dev server (`localhost:5173`) — unreachable from inside Playwright. Make
sure `public/hot` is removed before running tests so the built manifest is used:

```bash
docker exec new_sidbm-app-1 rm public/hot
```

The local tenant must accept requests via the docker hostname. Add it to the
tenant's `metadata.domains` once:

```bash
docker exec new_sidbm-app-1 php -r '
require "/var/www/html/vendor/autoload.php";
$app = require "/var/www/html/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::connection("platform")->table("tenants")->where("code","local")->update([
    "metadata" => json_encode(["domains" => ["new_sidbm-nginx-1","localhost"]]),
]);
'
```

## Running

```bash
# from project root (host) — runs against new_sidbm-node-1's Playwright
docker exec new_sidbm-node-1 npm run e2e
```

Run the configured suite directly when the local Node environment already has
Playwright. This discovers every spec, including the two live-migration suites:

```bash
npx playwright test --reporter=list
```

Prefer a targeted spec for day-to-day checks. Do not use the whole suite as a
smoke command: `full-audit-migration-76.spec.ts` and
`scenario3_real_migration_76.spec.ts` exercise live migration paths.

Use targeted historical/feature suites only when their fixture is present:

```bash
npx playwright test tests/e2e/full-audit.spec.ts --reporter=list
npx playwright test tests/e2e/onboarding_route_refactor.spec.ts --reporter=list
npx playwright test tests/e2e/full-audit-migration-76.spec.ts --reporter=list
```

`full-audit-migration-76.spec.ts` is a live migration suite, not a smoke suite.
Do not run it without the isolated tenant/legacy fixture described in
`docs/audit/2026-08-14/migration-76.md`.

Some feature specs skip when prerequisite data (members, etc.) is missing —
seed a few via the running app first if you want their full coverage. Live
migration specs still require an isolated tenant/legacy fixture.

## Suite inventory (2026-12-13)

Playwright currently discovers 16 spec files under `tests/e2e` and 227 static
`test()` declarations:

- `all_features.spec.ts` — broad feature checks (23 tests).
- `all_interactive_crud.spec.ts` — interactive CRUD checks (6 tests).
- `complete_revolving_and_ai_tools.spec.ts` — revolving loan and AI tools (2 tests).
- `comprehensive_audit.spec.ts` — wide audit coverage (71 tests).
- `exhaustive_all_features_deep_crud.spec.ts` — deeper CRUD paths (10 tests).
- `full-audit-migration-76.spec.ts` — live GUI migration for kecamatan 76 (3 tests).
- `full-audit.spec.ts` — 2026-08-14 domain audit (49 tests).
- `human_real_audit.spec.ts` — manual-style user journey checks (15 tests).
- `live_chat_test.spec.ts` — AI assistant live chat (1 test).
- `onboarding_route_refactor.spec.ts` — moved onboarding routes (4 tests).
- `province.spec.ts` — province paths (2 tests).
- `scenario1_happy_path.spec.ts` — happy-path scenarios (25 tests).
- `scenario2_edge_cases.spec.ts` — edge-case scenarios (5 tests).
- `scenario3_real_migration_76.spec.ts` — live migration scenario (2 tests).
- `smoke.spec.ts` — key UI/component consistency paths (4 tests).
- `ultimate_full_system_features.spec.ts` — broad system checks (5 tests).

The counts above are static inventory, not run results. Execute Playwright to
get current pass/fail counts.

## Known stale references in preserved specs

The source tree has moved some routes, but historical specs are preserved as-is:

- `smoke.spec.ts`, `full-audit.spec.ts`, `comprehensive_audit.spec.ts`, and
  `exhaustive_all_features_deep_crud.spec.ts` still include the retired
  `/onboarding/import` expectation. The current route is
  `/admin/tenants/{tenant}/onboarding/import`; `onboarding_route_refactor.spec.ts`
  is the active check for that move.
- `full-audit.spec.ts` D11.2 still calls `/regional/provinces`. The current
  route is `/admin/regional/provinces`, so do not treat that historical test as
  current regional-code coverage.
- `full-audit.spec.ts` D2.4-D2.5 and `comprehensive_audit.spec.ts` still
  reference `/admin/plans`; D2.10 references `/admin/ai-assistant/personas`.
  Neither URI is present in the current production route snapshot.

## Adding new tests
- Use role-based selectors (`getByRole`) where possible.
- Avoid coupling to icon classes or backend names that ship in `name=` attributes (Inertia useForm does not forward `name` to DOM).
- Most Vue forms use lowercase placeholders built from labels (e.g. `Masukkan ${label.toLowerCase()}`); prefer `getByPlaceholder` with `label.toLowerCase()` content.
