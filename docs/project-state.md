# Project State

> This file is the hand-off state for humans and AI coding agents. Keep it current.

## Last Updated

2026-12-30 (see "Update 2026-12-30" at the end)

## Current Phase

Phase 8 complete. Phase 9 (multi-provider generalization) is **partially started**: the
provider contracts and canonical DTOs were extracted from the working ESB implementation
on 2026-09-10 under ADR-019, which amends ADR-017's gate for that step only. Everything
in Phase 9 that needs a second provider's actual contract remains unbuilt and gated —
no second provider is named. Remaining work needs real infrastructure or business
decisions — see `TODO.md`.

## Current Objective

Prepare the foundation and documentation for an ERP Gateway & Middleware application
that functions as a multi-provider integration hub (ADR-016, ADR-017). The ERP ESB is
the first connected provider and the current implementation focus; the architecture is
recorded so a second provider, when contracted, is integrated as an adapter against the
canonical model rather than bolted onto ESB-specific code.

## Architecture Status

- [x] Laravel selected as the main application
- [x] React selected for frontend
- [x] React will live inside Laravel
- [x] Inertia.js selected
- [x] TypeScript selected
- [x] Vite selected
- [x] Tailwind CSS selected
- [x] shadcn/ui selected
- [x] PostgreSQL selected
- [x] Redis selected
- [x] ESB API contract imported/documented
- [x] Multi-provider integration concept recorded (ADR-016, ADR-017) — ESB is the
      reference provider; generic infrastructure (`integration_providers`,
      `sync_transactions`, adapter contracts, canonical DTOs) intentionally not yet built
      pending a real second provider
- [ ] ESB credentials, environment, and auth mechanism confirmed with ESB team
- [ ] Authentication flow finalized against ESB
- [ ] Initial database schema finalized
- [x] Deployment topology finalized — Docker Compose on one VPS behind Nginx Proxy
      Manager (ADR-033, 2026-11-19); first image build not yet run
- [x] Laravel 13 + Inertia 3 + React 19 + TypeScript scaffolded
- [x] Tailwind 4 + shadcn/ui in place
- [x] Formatting, linting, static analysis, and CI configured
- [x] Roles, permissions, policies, and an immutable audit log implemented
- [x] ESB integration foundation implemented (config, envelope, error classification,
      token manager, HTTP client, retry, redaction, integration logs)
- [ ] Role set confirmed with the business

## Completed

Adopted mandatory TDD workflow and base-class conventions (ADR-015).
ADR-018 (2026-09-10) supersedes ADR-013: ESB connections are editable records with
credentials encrypted at rest, write-only after storage, and every change audited. Built
in Phase 8 the same day.
Corrected the ADR cross-references in the 2026-09-10 documentation update, which cited
ADR-015/ADR-016 for the multi-provider concept; the correct numbers are ADR-016 and
ADR-017.
Synced docs/04, docs/02, docs/08, docs/11 with ADR-013 and actual resources/js layout.

- Architecture direction agreed
- Agent-agnostic documentation structure defined
- Initial architectural decisions recorded
- ESB API contract imported from the vendor documentation (2026-09-09):
  - ESB Core API v2.0.0 — 363 operations across 41 groups
  - ESB OMS API v2.0.0 — 38 operations across 10 groups
  - Sources: https://developers.esb.co.id/esb-core/ and https://developers.esb.co.id/esb-oms/
- ESB authentication flow, token lifetimes, response envelope, pagination, and the
  29-code error catalog documented in `docs/05-api-integration.md`
- Generated operation catalogs under `docs/esb/`, reproducible via
  `docs/esb/generate-catalog.py`
- ADR-009 (shared ESB token in Redis behind a lock) and ADR-010 (base URLs as named
  families) recorded
- Phase 1 scaffold (2026-09-09): Laravel 13.17, Inertia 3, React 19, TypeScript strict,
  Tailwind 4, shadcn/ui, Vite 8, from `laravel/react-starter-kit` `main`
- Auth features: 2FA kept; registration, email verification, password confirmation, and
  passkeys removed at scaffold time
- Test framework is PHPUnit 12 (not Pest) — 26 tests passing
- Toolchain green: `vp check`, `tsc --noEmit`, Pint, PHPStan level 7, Vite build
- CI workflow runs the suite against real PostgreSQL 16 and Redis 7 service containers
- Phase 2 (2026-09-09), built test-first: roles and permissions as typed PHP enums synced
  to the database by an idempotent seeder; `UserPolicy`; permission-gated routes and
  sidebar; `auth.role` / `auth.permissions` shared to Inertia with a `usePermissions()`
  hook; users administration page; immutable `audit_logs` (ADR-012);
  `php artisan user:assign-role` to bootstrap the first Super Admin
- ADR-011 (spatie/laravel-permission) and ADR-012 (immutable audit log) recorded
- Phase 3 (2026-09-09), built test-first: `config/esb.php` with base URLs as named
  families; `EsbEnvelope` with pagination and Asia/Jakarta timestamp conversion;
  `ErrorCode` mapping all 29 documented codes; a ten-class exception hierarchy carrying
  `EsbContext`; `TokenManager` implementing ADR-009; `EsbClient` with family-aware
  routing, timeouts, retry policy, correlation IDs, and redacted logging;
  `integration_logs`
- Phase 4 (2026-09-09), built test-first: the first ESB vertical slice —
  `GET /product/list` via `ProductClient`, `ProductMapper`, `ProductListQuery`,
  `ListProductsRequest`, a thin controller, and an Inertia page with search and paging;
  `EsbExceptionRenderer` maps normalized ESB failures onto HTTP statuses
- Documented as `[ESB-001]` in `docs/05-api-integration.md`
- Phase 5 (2026-09-09/10), built test-first: integration log viewer; activity dashboard;
  ESB connections screen with connectivity probing; endpoint catalog imported from
  `docs/esb/` into `integration_endpoints` via `php artisan esb:import-catalog`;
  `GET /health` for application, database, cache, and queue
- ADR-013 (ESB connections are configuration, not records) and ADR-014 (probes use a
  documented read, or report that none exists) recorded
- Phase 6 (2026-09-10), built test-first: per-user rate limiting on ESB-reaching routes;
  secure headers and production HTTPS enforcement;
  `php artisan app:check-production-readiness` automating the security checklist and
  wired into `composer ci:check`; `php artisan integration-logs:prune` with a
  disabled-safe retention window, scheduled daily; `docs/13-deployment.md` written
  concretely
- 272 tests passing (949 assertions, verified 2026-09-10)
- Phase 8 (2026-09-10), built test-first: editable ESB connections per ADR-018 —
  `esb_connections` table, `EsbConnection` model with credentials encrypted at rest and
  hidden from every serialization, `EsbConnectionResolver` as the single place applying
  precedence (active row, then `ESB_BASE_URL_*` override, then `config/esb.php`),
  `SaveEsbConnection` and `RevertEsbConnection` actions writing immutable audit rows and
  discarding the cached ESB token when a credential changes, `UpdateEsbConnectionRequest`
  (HTTPS-only base URL), edit/revert routes gated by `esb-connections.manage`, and a
  connections screen with an edit dialog, masked credential fields and a Source column.
  `app:check-production-readiness` now resolves the effective base URL per family, so
  neither a row nor an override can point a non-production install at the production ESB.
  `TokenManager` and `EsbClient` resolve base URLs and credentials through the resolver.
- 302 tests passing (1027 assertions, verified 2026-09-10)

## In Progress

- Nothing in code. The build is feature-complete against `TODO.md` Phases 1-8 and waiting
  on external inputs: ESB credentials, business confirmation of the role set, and
  infrastructure decisions. Phase 9 is deliberately not started (ADR-017).
- Functional requirements
- Selecting the ESB operations that are actually in scope

## Blocked

One local verification step remains:

- ~~`php artisan migrate` against PostgreSQL~~ — **done 2026-09-10.** All migrations
  applied and `db:seed` verified against the local PostgreSQL 16 on port **5433**
  (17 tables, 4 roles, 14 permissions, 401 catalog endpoints). Needs
  `CACHE_STORE=array` locally, because spatie's permission migration touches the cache
  and Redis is unavailable here.
- Queued job round-trip against Redis — still blocked. No Redis server and no Docker on
  this machine.

Neither blocked Phase 2, and neither blocks most of Phase 3: the test suite runs on
SQLite in-memory locally, and CI exercises real PostgreSQL and Redis. Local Redis does
become worth having for Phase 3, where the ADR-009 token lock is the thing under test.

Also open:

- The four roles in `docs/06-authentication-authorization.md` are implemented but **not
  yet confirmed by the business**.
- The ESB layer is fully tested against faked HTTP, but has never spoken to a real ESB.
  No credentials exist yet, and the entitled environment is unconfirmed.
- The ADR-009 lock is exercised in one process against the array cache store. The
  distributed behaviour it exists for is reasoned about, not yet exercised against Redis
  — see the Phase 3 follow-ups in `TODO.md`.

## Next Tasks

The detailed, ordered kickoff checklist is in `TODO.md`. Summary:

1. Confirm with the ESB team: entitled environment/base URL family, credentials, whether
   a static API key is available instead of the login flow, rate limits, timeout
   budgets, and whether a correlation ID header is accepted.
2. Define application roles and permissions.
3. Define initial database schema (`esb_connections` must hold multiple base URL
   families per ADR-010).
4. Scaffold Laravel + Inertia + React + TypeScript.
5. Establish coding, testing, and CI checks.
6. Implement authentication foundation.
7. Implement the ESB token manager (shared Redis cache + lock, per ADR-009).
8. Implement ESB connection/configuration foundation and the envelope/error normalizer.
9. Implement request/response logging with redaction (login and refresh response bodies
   contain tokens and must be redacted, not just headers).
10. Implement the first read-only ESB adapter end to end as a reference pattern —
    `GET /product/list` is the vendor's own tutorial endpoint and a good candidate.
11. Build initial dashboard.
12. When a second external system is contracted: generalize the existing ESB client into
  the `OutboundAdapter`/`InboundAdapter` contracts described in `docs/02-architecture.md`
  before writing the second provider's adapter, so both fit the same shape from day one.

## Update 2026-09-10 — Phase 8: editable ESB connections (ADR-018)

**Selesai**

- `database/migrations/2026_09_10_090000_create_esb_connections_table.php` — unique on
  `(family, environment)`.
- `app/Models/EsbConnection.php` — `credentials` cast `encrypted:array` and listed in
  `$hidden`, plus `hasCredential()` as the only credential-shaped thing ever shown.
- `app/Integrations/ESB/EsbConnectionResolver.php` — the single place applying
  precedence, plus `source()` and `auth()`.
- `app/Actions/EsbConnections/SaveEsbConnection.php` and `RevertEsbConnection.php` —
  audited in the same transaction; `TokenManager::forget()` on a credential change.
- `app/Http/Requests/UpdateEsbConnectionRequest.php` — HTTPS-only base URL; a blank
  credential field means "keep what is stored", never "clear it".
- `app/Http/Controllers/EsbConnections/EsbConnectionController.php` — `update` and
  `destroy`; unknown family is a 404, not a validation error.
- `app/Console/Commands/CheckProductionReadinessCommand.php` — new
  `checkEffectiveConnections()`.
- `app/Integrations/ESB/Clients/EsbClient.php`, `app/Integrations/ESB/Auth/TokenManager.php`,
  `app/Services/EsbConnectionInspector.php` — moved from `BaseUrlResolver` to
  `EsbConnectionResolver`. `BaseUrlResolver` is unchanged and still the configuration-only
  layer underneath.
- `resources/js/pages/esb-connections/index.tsx` — edit dialog, Source and Credential
  columns, revert action.
- `AuditAction::EsbConnectionUpdated` / `EsbConnectionReverted`.
- Docs: ADR-018 in `DECISIONS.md`, `docs/04`, `docs/07`, `docs/10` (the "explicitly
  required and protected" exception), `docs/13` (`APP_KEY` rotation and backups).

**Tersisa**

- `APP_KEY` rotation rehearsal against real infrastructure — the path in `docs/13` has
  never been walked.
- Rotation/retention policy for stored ESB credentials (left open by ADR-018).
- Everything already listed under Phase 6's "not claimable from this machine".

**Known issues**

- `TokenManagerTest` now needs `RefreshDatabase`, because credentials resolve through the
  effective connection. That is correct rather than incidental, but it means the ESB auth
  tests are no longer pure unit tests.
- `EsbConnectionResolver` memoizes per instance, not per request, so one ESB call may
  issue one extra `esb_connections` query. Left as is: a request-scoped singleton would
  cache a stale row across a save in the same request.

**Assumptions / TBD**

- A database row outranks `ESB_BASE_URL_*`. ADR-018 says an active row wins over
  configuration, and an override is configuration. The trap this creates — setting an
  override and seeing no effect — is answered by the Source column on the connections
  screen rather than by changing the order.
- The auth family is still whole-installation (`config('esb.auth.family')`, default
  `core`). Per-family credentials are not modelled; no vendor documentation asks for
  them.

**Checks dijalankan**

- `php artisan test` — **pass**, 302 tests, 1027 assertions.
- `npx tsc --noEmit` — pass. `npx vp check` — pass. `npm run build` — pass.
- `./vendor/bin/pint` — pass. `phpstan analyse` (level 7) — pass, needs
  `php -d memory_limit=1G` on this machine.
- `php artisan migrate` against local PostgreSQL 16 (port 5433, `CACHE_STORE=array`) —
  pass.
- `php artisan app:check-production-readiness` — pass, one warning (no local ESB token).
- Blocked: still no local Redis and no Docker, so the ADR-009 lock and the queued-job
  round-trip remain untested outside CI. Unchanged by this phase.

## Update 2026-09-10 — Seeded accounts for local sign-in

A fresh installation could not be signed in to at all. Three deliberate decisions
combined into a gap nobody owned: Fortify's registration feature was removed at scaffold
time, `DatabaseSeeder` creates no users on purpose, and `user:assign-role` only promotes
an account that already exists. The local database held zero users, so every login
attempt failed correctly and for a reason that was invisible from the login screen.

**Selesai**

- `database/seeders/DevUserSeeder.php` — one account per role
  (`superadmin@`, `itadmin@`, `operator@`, `viewer@` `maharasa.test`), password
  `password`, idempotent on the email address. Deliberately **not** called from
  `DatabaseSeeder`, so `php artisan db:seed` still creates zero accounts and
  `DatabaseSeederTest::it_creates_no_users` keeps passing. Throws in the `production`
  environment. Roles are assigned through `AssignUserRole`, so the one-role-per-user rule
  and the audit trail apply exactly as they do in the UI.
- `tests/Feature/DevUserSeederTest.php` — five tests, written before the seeder.
- `docs/06-authentication-authorization.md` — new "Seeded accounts for local and CI work"
  section, and a note that `user:assign-role` promotes rather than creates.
- Local PostgreSQL seeded and verified: four users, one role each.

**Tersisa**

- No supported way to create the **first production account**. The documented path is
  `php artisan tinker`; a `user:create` command is now a TODO under Phase 2.

**Known issues**

- Redis is still absent on this machine, and `.env` sets `CACHE_STORE=redis`. This is a
  second, independent cause of apparent login failure: authentication itself succeeds,
  but `/dashboard` is gated on `dashboard.view`, and spatie's permission lookup hits the
  cache, so the request fails with
  `Predis\Connection\Resource\Exception\StreamInitException` on
  `tcp://127.0.0.1:6379`. Any artisan command touching permissions needs
  `CACHE_STORE=array` locally, as already noted under Blocked. `.env` was deliberately
  left unchanged — running Redis or switching the local cache store is an environment
  decision, not a code one.

**Assumptions / TBD**

- The seeded email domain (`maharasa.test`) and the shared password (`password`,
  `DevUserSeeder::PASSWORD`) are development conventions, not requirements. The
  production guard is what makes a known password acceptable, so it must not be relaxed
  to make the seeder reusable elsewhere.

**Checks dijalankan**

- `php artisan test` — **pass**, 307 tests, 1040 assertions (302 before this change).
- `./vendor/bin/pint` — pass. `phpstan analyse` (level 7) — pass, needs
  `--memory-limit=1G` on this machine; the default 128M crashes the parallel worker.
- `php artisan migrate` — nothing to migrate. `php artisan db:seed --class=DevUserSeeder`
  against local PostgreSQL 16 (port 5433, `CACHE_STORE=array`) — pass.
- Not run: `npx tsc --noEmit` and `npm run build` — this change touches no frontend code.
- Blocked: unchanged — no local Redis and no Docker, so the ADR-009 lock and the
  queued-job round-trip remain untested outside CI.

## Update 2026-09-10 — Phase 9 started: provider contracts extracted (ADR-019)

Phase 9 was gated by ADR-017 until a second provider was contracted. No second provider
is named. The project owner directed that Phase 9 begin and reaffirmed it after the gate
was raised, so **ADR-019** records the deviation and amends the gate for the extraction
step only. ADR-017's status line now points at it.

Only the part grounded in real code was built. A second provider's auth model, envelope,
error catalogue, and pagination style are unknown, and inventing them would be
fabricating vendor documentation.

**Selesai**

- `app/Domain/Canonical/` — `Product` (promoted from `ProductSummary`, plus a `provider`
  key so a record carries its origin), `Pagination` (page arithmetic promoted out of
  `EsbPagination`), `ProductPage`, `ProductQuery`.
- `app/Integrations/Contracts/` — `OutboundAdapter` (`provider()` only) and
  `ProductSource` (`listProducts(ProductQuery): ProductPage`). Capability is declared by
  narrow contracts, so no provider stubs out an operation it lacks.
- `ProductClient implements ProductSource`; it now owns the translation from canonical
  filters to the vendor's parameter spelling (`name` → `productName`, `activeOnly` →
  `flagActive` as 1/0). `EsbPagination::toCanonical()` added.
- `ProductController` type-hints `ProductSource`, not `ProductClient`;
  `AppServiceProvider::register()` binds the two. Which provider answers is now one line.
- Removed: `App\Integrations\ESB\DTOs\ProductSummary`, `ProductListResult`,
  `ProductListQuery`. `ListProductsRequest` builds a canonical `ProductQuery` and gained
  `validatedFilters()` so the page keeps its existing query-string spelling.
- `resources/js/pages/products/index.tsx` — `Product` type gains `provider`.
- Tests written first: `tests/Unit/Domain/Canonical/PaginationTest.php` and
  `tests/Feature/Integrations/Contracts/ProductSourceTest.php` (11 tests).

**Tersisa** — still gated, and correctly so

- The second provider's **name and contract**. Everything below needs it.
- `InboundAdapter` — not written. No inbound flow exists to extract it from.
- `integration_providers` and `sync_transactions` tables, machine-to-machine inbound
  authentication, `routes/api.php`, `SyncOrchestrator`, per-provider queues, per-provider
  health and rate limiting, replay/dead-letter path.

**Known issues**

- `ProductSource::listProducts()` still declares `EsbException`. A provider-neutral
  exception hierarchy needs a second error model to design against; `EsbExceptionRenderer`
  maps the current hierarchy onto HTTP statuses today.
- `EsbFamily` still appears in every `EsbClient` public method. That is ESB-internal
  routing (ADR-010) and stays behind `ProductClient`, but it means `EsbClient` itself is
  not yet reusable transport for another provider. Deliberately not generalized — the
  retry, timeout, and logging machinery is the reusable part, and splitting it from
  family routing without a second caller would be speculation.

**Assumptions / TBD**

- The canonical field set is the ESB's, because the ESB is the only example.
  `bomId`/`bomName` are the likeliest fields to prove ERP-specific rather than canonical.
  Marked TBD in `app/Domain/Canonical/Product.php`.
- `ProductQuery::SORTABLE` holds the ESB's own column names, not a canonical sort
  vocabulary. A second provider will not accept them. Marked TBD in
  `app/Domain/Canonical/ProductQuery.php`.

**Checks dijalankan**

- `php artisan test` — **pass**, 318 tests, 1063 assertions (307 before this change).
- `npx tsc --noEmit` — pass. `npm run build` — pass.
- `./vendor/bin/pint` — pass. `phpstan analyse` (level 7) — pass, with
  `--memory-limit=1G`.
- Blocked: unchanged — no local Redis and no Docker, so the ADR-009 lock and the
  queued-job round-trip remain untested outside CI.

## Update 2026-09-25 — Purchase Request module, slice 1 (read-only)

The project owner started the Purchase Request module and chose a read-only first slice
(list + detail). Writes follow in later slices — see `TODO.md` § Module — Purchase
Request.

**Selesai**

- `app/Domain/Canonical/` — `PurchaseRequestSummary`, `PurchaseRequest`,
  `PurchaseRequestLine`, `PurchaseRequestPage`, `PurchaseRequestQuery`.
- `app/Integrations/Contracts/PurchaseRequestSource.php` — `listPurchaseRequests()`,
  `findPurchaseRequest()`; bound to `PurchaseRequestClient` in `AppServiceProvider`.
- `app/Integrations/ESB/Clients/PurchaseRequestClient.php` (Core family) and
  `Mappers/PurchaseRequestMapper.php`.
- `app/Http/Requests/BaseFormRequest.php` (ADR-015: second consumer arrived);
  `ListProductsRequest` now extends it. `ListPurchaseRequestsRequest` validates dates as
  `Y-m-d`, ranges, `branchIds.*` as positive ints, and limit ≤ 100.
- `PurchaseRequestController` (`index`, `show`), routes `purchase-requests.index` /
  `purchase-requests.show` under `throttle:esb` + `esb.invoke`; the document number is
  constrained by a route regex.
- Inertia pages `purchase-requests/index.tsx` (search, request-date range, paging) and
  `purchase-requests/show.tsx` (header, lines, linked documents); sidebar entry.
- Documented as `[ESB-002]` / `[ESB-003]` in `docs/05-api-integration.md`.
- Tests written first: `tests/Unit/Integrations/ESB/PurchaseRequestMapperTest.php`,
  `tests/Feature/PurchaseRequests/PurchaseRequestListTest.php`,
  `tests/Feature/PurchaseRequests/PurchaseRequestDetailTest.php` (34 tests).

**Finding — vendor documentation moved**

- `https://developers.esb.co.id/esb-core/api_data.json` now 404s. The vendor site serves
  an OpenAPI 3.0 document at `.../esb-core/openapi.json` with 963 paths (vs 363
  operations imported on 2026-09-09). `docs/esb/generate-catalog.py` can no longer run,
  and the catalog is stale. Recorded in `docs/05-api-integration.md` and `TODO.md`; the
  catalog files were not hand-edited.

**Assumptions / TBD**

- `statusID` meanings, accepted `sort` columns, and the response date format are not
  documented (vendor examples are placeholders). No status filter, no sort, dates shown
  as raw strings.
- `0` reference ids (`projectID`, `costCenterID`, ...) are read as "none" — inferred
  from the placeholder example, not stated by the vendor.
- `print` and `imageAttachments` are deliberately not carried (vendor-hosted URLs).

**Checks dijalankan**

- `php artisan test` — **pass**, 352 tests.
- `pint --test`, `phpstan analyse` — pass. `tsc --noEmit`, `vp check`, `npm run build` —
  pass.
- Not run against a real ESB — faked HTTP only, like every other slice.

## Update 2026-09-25 — Purchase Request slice 2: authorize / reject

The gateway's first ESB write. Documented as `[ESB-004]` in `docs/05-api-integration.md`.

**Selesai**

- `Permission::ApprovePurchaseRequests` (`purchase-requests.approve`) is mirrored in
  `resources/js/types/permissions.ts`. No role is granted it, so only Super Admin can
  approve, through `Gate::before`.
- Added `AuditAction::PurchaseRequestAuthorized`, `PurchaseRequestRejected`, and
  `PurchaseRequestDecisionUnconfirmed`.
- Added `EsbException::mayHaveBeenApplied()`. It returns true for timeout, connection,
  upstream, malformed, and unknown. `EsbConnectionException`'s docblock no longer claims
  that nothing was delivered.
- Added `App\Domain\Canonical\PurchaseRequestDecision` and
  `PurchaseRequestSource::decidePurchaseRequest()`, implemented by
  `PurchaseRequestClient` as a single PATCH with no body.
- Added `App\Actions\PurchaseRequests\DecidePurchaseRequest`: a per-document cache lock,
  an audit row on success, and an audit row with the correlation id on an unknown
  outcome. `DecisionAlreadyInFlight` is thrown when the lock is held.
- Added `DecidePurchaseRequestRequest` and `PurchaseRequestDecisionController`. The
  route is `POST purchase-requests/{number}/decisions`. Every outcome redirects to the
  detail page with an Inertia flash toast (success, warning, or error). A not-found
  renders 404.
- `purchase-requests/show.tsx` has Authorize/Reject buttons with a confirm dialog. The
  buttons appear only for users holding both permissions.
- Tests written first: `PurchaseRequestDecisionTest` (13 tests) and `WriteOutcomeTest`
  (10 cases).

**Assumptions / TBD**

- Which role approves is for the business to decide.
- Which statuses accept a decision is not documented. The buttons are always shown.
- Reject takes no reason. The vendor documents no body.

**Checks dijalankan**

- `php artisan test`: pass, 375 tests, 1286 assertions.
- `pint --test`: pass. `phpstan`: pass. `tsc --noEmit`: pass. `vp check`: pass.
  `npm run build`: pass.

## Update 2026-09-29 — ESB connections: active flag, visible Test result (ADR-020)

- **ADR-020** amends ADR-018: an inactive `esb_connections` row now **disables** its
  family (calls refused, no fallback to override/config). The edit form exposes an Active
  checkbox and keeps the row's auth mechanism; the table shows Active/Disabled.
- Fixed: the Test button showed nothing. The probe result was flashed to the session but
  never shared with Inertia. `HandleInertiaRequests` now shares `flash.status` and
  `flash.probe`.
- Fixed: `EsbClient` wrapped `EsbConfigurationException` as an upstream error and retried
  it. It now rethrows it unchanged.
- Local staging finding: `ESB_STATIC_TOKEN` is rejected (`EC03100001`) on
  `stg7.esb.co.id/core-stg` and `core-int`. The login credentials work on `core-stg`.
  `stg-erp.esb.co.id` answers HTTP 500 to everything. Waiting on the ESB team for a
  valid staging token.

## Update 2026-09-30 — Purchase Request slice 3 (create / update / delete) and import

The project owner asked to start slice 3 and add purchase request import. Contracts
come from the vendor's OpenAPI description. `[ESB-005]` covers create/update/delete,
`[ESB-006]` covers import, and `[ESB-007]` covers the form lookups, all in
`docs/05-api-integration.md`. The decisions are in ADR-021.

**Selesai**

- Adapter: `PurchaseRequestClient` gains `createPurchaseRequest()`,
  `updatePurchaseRequest()`, `deletePurchaseRequest()`, `importPurchaseRequests()`,
  `listBranches()`, `listRequestTemplates()`, and `listTemplateLines()`. The
  `PurchaseRequestSource` contract is extended to match.
- `EsbClient::upload()` sends multipart/form-data. It is a write, so it gets exactly one
  attempt.
- `ErrorClassifier` now carries the envelope's `errors[]` onto every `EsbException` as
  `fieldErrors` (`App\Integrations\ESB\Responses\EsbFieldError`), bounded and filtered.
- New canonical DTOs: `Branch`, `RequestTemplate`, `PurchaseRequestTemplateLine`,
  `PurchaseRequestDraft`, and `PurchaseRequestDraftLine`. `PurchaseRequestLine` gains
  `requestProcessId`.
- `PurchaseRequestMapper` gains `branchesFrom()`, `templatesFrom()`,
  `templateLinesFrom()`, and `toRequestBody()`.
- `App\Actions\Support\GuardedEsbWrite` and `WriteAlreadyInFlight` are new.
  `DecidePurchaseRequest` was refactored onto them, and `DecisionAlreadyInFlight` was
  removed. New Actions: `CreatePurchaseRequest`, `UpdatePurchaseRequest`,
  `DeletePurchaseRequest`, and `ImportPurchaseRequests`, plus `PurchaseRequestLocks` and
  `UnconfirmedWrite`.
- `Permission::ManagePurchaseRequests` (`purchase-requests.manage`) is new and mirrored
  in `permissions.ts`. No role holds it. New audit actions:
  `purchase-request.created`, `.updated`, `.deleted`, `.imported`, and
  `.write-unconfirmed`.
- Form requests: `PurchaseRequestFormQuery`, `SavePurchaseRequestRequest`, and
  `ImportPurchaseRequestsRequest`. The import request checks size, extension, and the
  file's leading bytes. `BaseFormRequest::userHoldsAll()` was added, and the base
  `Controller::toast()` was moved up.
- Controllers: `PurchaseRequestFormController` (create, store, edit, update, destroy)
  and `PurchaseRequestImportController` (create, store). The new routes sit under
  `throttle:esb` plus `can:esb.invoke` and `can:purchase-requests.manage`.
- Pages: `purchase-requests/form.tsx` (branch, then template, then quantities; edit
  mode) and `purchase-requests/import.tsx` (upload plus a row-error table). `index.tsx`
  has New and Import buttons. `show.tsx` has Edit and Delete with a confirm dialog.
- Tests were written first: `PurchaseRequestFormTest`, `PurchaseRequestWriteTest`,
  `PurchaseRequestImportTest`, and new cases in `ErrorClassifierTest`,
  `PurchaseRequestMapperTest`, and `EsbClientTest`. `PurchaseRequestDecisionTest` now
  uses the shared lock key.

**Tersisa**

- Business: which role holds `purchase-requests.manage` (and `.approve`).
- Not built: cost center and project pickers, the `qty-suggestion` helper, attachment
  upload/delete, and porting the catalog generator (the import and lookups are not in
  `docs/esb/` yet).
- Run all of the above against a real ESB. It has only been tested against
  `Http::fake()`.

**Known issues**

- `vendor/bin/pint --test` fails on `app/Http/Middleware/HandleInertiaRequests.php`, and
  `phpstan` reports two `nullsafe.neverNull` errors in
  `app/Services/EsbConnectionInspector.php`. Both come from changes that were already
  uncommitted before this session (ADR-020 work). They were left untouched here rather
  than mixed into this slice.

**Assumptions / TBD**

- Create/update dates are sent as `YYYY-MM-DD`. The vendor only says "string".
  Documented as TBD in `docs/05-api-integration.md` and
  `SavePurchaseRequestRequest::rules()`.
- `templateTypeID` is not sent to `/document-template/list`, because which id means
  "purchase request" is TBD. The template list may include other types.
- Which statuses accept update/delete is TBD, so the buttons are always shown.
- The import sheet layout is undocumented. The gateway forwards the file without parsing
  it, and the import screen tells users to use the ERP's own template.

**Checks dijalankan**

- `php artisan test`: pass, 441 tests.
- `tsc --noEmit`: pass. `vp check`: pass. `npm run build`: pass.
- `pint --test`: fails only on `HandleInertiaRequests.php` (pre-existing, see Known
  issues).
- `phpstan analyse`: fails only on `EsbConnectionInspector.php` (pre-existing).
- Not run against a real ESB. Blocked on a valid staging token (see the 2026-09-29
  entry).

## Update 2026-09-30 — ESB catalog resynced (Core now from OpenAPI)

The project owner asked for the endpoint documentation to be updated from the vendor.
ESB Core's apiDoc source has returned 404 since 2026-09-25, so the generator was ported to
OpenAPI. The full change list is "Catalog sync 2026-09-30" in
`docs/05-api-integration.md`.

**Selesai**

- `docs/esb/generate-catalog.py` reads ESB Core from `openapi.json` and ESB OMS from
  apiDoc as before. The per-operation docs link is Stoplight's `#/paths/{slug}/{method}`,
  with the slug rule transcribed from the vendor's `stoplight-elements.js`. The OMS output
  is byte-identical apart from the date, which checks the refactor.
- The catalogs were regenerated. Core has 1224 operations in 116 groups (was 363). OMS is
  unchanged at 38.
- `esb:import-catalog`: an OpenAPI row is identified as `core:{METHOD} {path}`. apiDoc
  rows keep `{product}:{Group}:{name}@{version}`. `group` now comes from the section
  heading for both formats, so it is spaced ("Master Menu"), not "Master_Menu".
- Tests were updated first: `ImportEndpointCatalogTest` (counts, OpenAPI identity, apiDoc
  identity, families) and `EndpointCatalogTest` (totals, group/method/family filters).
- Docs: `docs/05` (status table, sync findings, base URLs, refresh note), README,
  `docs/04`, `docs/07`, TODO, the `EsbFamily::Voucher` docblock, and the esb-catalog-sync
  skill.

**Findings (vendor, not fixed in code)**

- 22 old Core operations are no longer in the Core document, including Online Voucher
  (the voucher family now has no documented operations) and `/corev1/*`. None is used by
  the gateway.
- The Core intro says the envelope `code` mirrors the HTTP status and that pagination
  uses `dataCount`. Every operation example says `EC03100000` / `count`. The gateway is
  unchanged; TBD with the ESB team.
- `POST /auth/refresh-token {token}` is a new alternative to `GET /auth/refresh`. The
  gateway still uses the GET; TBD which one is intended.
- ADR-010's family table assumed the vendor spreads Core groups over several hosts. The
  new Core document declares only Core hosts. No ADR change yet; revisit when a non-Core
  family is first wired.

**Tersisa**

- After deploy, run `php artisan esb:import-catalog`. The Core codes changed format, so
  it replaces the old Core rows rather than updating them.

**Checks dijalankan**

- `php artisan test`: pass, 442 tests. `DatabaseSeederTest` now expects 1262.
- `python docs/esb/generate-catalog.py`: Core 1224, OMS 38.
- `pint --test` and `phpstan` still fail only on the earlier uncommitted files
  (`HandleInertiaRequests.php`, `EsbConnectionInspector.php`), the same as the previous
  entry.

## Update 2026-09-30 — Purchase Invoice module, slice 1

Built test-first on the Purchase Request pattern. Documented as `[ESB-008]`–`[ESB-010]`
in `docs/05-api-integration.md`, with field names transcribed from the vendor's OpenAPI
description.

**Selesai**

- Read: `GET /purchase/purchase-invoices` (list with number, supplier invoice number,
  date range, branches, and free-text filters) and
  `GET /purchase/purchase-invoices/{purchaseInvoiceNum}` (header, lines, costs, totals).
- Write: authorize / reject (`PATCH .../authorize|reject`) and delete. Each goes through
  `GuardedEsbWrite` under one per-document lock, `purchase-invoice-write:{number}`.
- `PurchaseInvoiceSource` contract bound to `PurchaseInvoiceClient` in
  `AppServiceProvider`. Canonical DTOs: `PurchaseInvoice`, `PurchaseInvoiceSummary`,
  `PurchaseInvoiceLine`, `PurchaseInvoiceCost`, `PurchaseInvoicePage`,
  `PurchaseInvoiceQuery`, `PurchaseInvoiceDecision`.
- New permissions `purchase-invoices.approve` and `purchase-invoices.manage`, mirrored in
  `resources/js/types/permissions.ts`. No role holds them, so only Super Admin can use
  them.
- New audit actions `purchase-invoice.authorized` / `.rejected` / `.deleted` /
  `.write-unconfirmed`.
- Inertia pages `purchase-invoices/index` and `purchase-invoices/show`, and a sidebar
  entry under `esb.invoke`.
- Tests: `tests/Feature/PurchaseInvoices/` (List, Detail, Decision, Delete) and
  `tests/Unit/Integrations/ESB/PurchaseInvoiceMapperTest.php`, 56 tests.

**Assumptions / TBD**

- The detail's status label is read from `printData.statusName`, because the detail
  documents no top-level `statusName`.
- Line tax amounts are not shown, because the vendor's `vat` / `vatValue` / `vatTotal`
  naming is contradictory. Only `taxName` is carried.
- Amounts are floats, display-only. The gateway never computes totals.
- Create/update were left out on purpose. See TODO "Module — Purchase Invoice".
- `PurchaseInvoiceDecision` duplicates the two-case `PurchaseRequestDecision`. Merge them
  into one approval-decision enum when a third document type needs one.

**Checks dijalankan**

- `php artisan test` — **pass**, 498 tests (1943 assertions).
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — 2 errors, both in `app/Services/EsbConnectionInspector.php`
  (`nullsafe.neverNull`, lines 60 and 94). That file was already modified before this
  slice and was not touched by it. None in the new code.
- Not run against a real ESB — faked HTTP only, like every other slice.

## Update 2026-10-01 — Sales push module: POS -> Push Sales Data V2 (ADR-022)

Built test-first. Documented as `[ESB-011]` in `docs/05-api-integration.md`. The first
inbound flow: a POS calls the gateway, and the gateway pushes to the ESB from the queue.

**Selesai**

- ESB layer: `ErrorCode::isSuccess()` accepts `EC03100000` and the FnB backend's `"200"`.
  `ErrorCode` maps the FnB backend's `400` (validation) and `401` (authentication).
  `ErrorClassifier` reads `data[]` strings into `EsbFieldError::fromMessage()`.
- Adapter: `SalesDataSink` contract bound to `SalesDataClient` (family FnB backend,
  `POST /extv1/push/sales-data`), canonical `SalesDataReceipt`.
- API: `routes/api.php` (`/api/v1/sales-data` POST + GET status), `AuthenticateApiClient`
  middleware (`api-client`), limiter `sales-push-api`, `PushSalesDataRequest`,
  `SalesPushResource`, `Api\SalesDataController`. `/api/*` skips `TrimStrings` and
  `ConvertEmptyStringsToNull` (`bootstrap/app.php`).
- Tables `api_clients` and `sales_pushes` (payload `encrypted:array`). Models `ApiClient`,
  `SalesPush`. Commands `api-client:create` / `api-client:revoke`. Config
  `config/sales_push.php`.
- Queue: `App\Jobs\PushSalesData` (bounded tries/backoff, `WithoutOverlapping` per
  `salesNum`), Actions `ReceiveSalesData`, `SendSalesPush`, `RetrySalesPush`.
- Web: `sales-pushes/index` and `sales-pushes/show` pages, "Send again" button, sidebar
  group "Sales". Permissions `sales-pushes.view` (IT Admin, Integration Operator) and
  `sales-pushes.retry` (Integration Operator), mirrored in `permissions.ts`.
- Audit actions `api-client.issued` / `.revoked`, `sales-push.retried`.
- Sidebar: `NavMain` supports collapsible groups (`NavGroup` in `types/navigation.ts`);
  purchase requests and invoices now sit under "Purchase".
- Tests: `tests/Feature/SalesPushes/` (ApiClientCommand, SalesDataApi, PushSalesDataJob,
  SalesPushViewer), `tests/Feature/Integrations/ESB/SalesDataClientTest.php`, new cases in
  `EsbEnvelopeTest` and `ErrorClassifierTest`. All failed before the implementation,
  except two job tests (401 and unconfigured family) added after `SendSalesPush` was
  written; they passed on first run.

**Tersisa**

- Run on ESB staging with the Core login credential and confirm the FnB backend accepts
  that token (vendor documents a static token). Blocked on the ESB environment, not code.
- Issue real POS tokens (`php artisan api-client:create <name>`) and run a queue worker
  in every environment that should push sales.
- Shift Data V2, a UI to manage API clients, retention/pruning for `sales_pushes`.

**Known issues**

- `WithoutOverlapping` releases a job when another push of the same `salesNum` is
  running, and each release counts against `tries`. Many rapid pushes of one `salesNum`
  can use up attempts; the push then shows `failed` and can be sent again by hand.
- `pint` also reformatted `app/Http/Middleware/HandleInertiaRequests.php` (operator
  spacing only). That file had uncommitted changes before this session.

**Assumptions / TBD**

- FnB backend accepts the Core login token — TBD, `[ESB-011]` and ADR-022 Open.
- Meaning of `result.status` other than `"00"` — TBD, `[ESB-011]`.
- Gateway validates only identity and structure; the ESB validates the rest — ADR-022.
- Retention of `sales_pushes.payload` — TBD, `docs/07-database-design.md`.

**Checks dijalankan**

- `php artisan test` — **pass**, 545 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`; none in
  new code.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-01 — Master Menu module, slice 1 (read-only, ESB Core)

Built test-first. Documented as `[ESB-012]` in `docs/05-api-integration.md`. First built
on the OMS `GET /corev1/master/get-menu` (FnB backend), then switched the same day, at
the owner's request, to ESB Core `GET /menu/browse`.

**Selesai**

- `MenuSource` contract bound to `MenuClient` (Core, `GET /menu/browse`), `MenuMapper`,
  canonical `Menu`, `MenuQuery`, `MenuPage`.
- `ListMenusRequest` (page, limit, menuName, menuCode, flagActive), `MenuController`
  (`GET /menus`), permission `esb.invoke`, throttled with the other ESB routes.
- Inertia page `menus/index`, TS type `resources/js/types/menu.ts`.
- Sidebar: new group "Master data" holding Products and Menus.
- Removed with the switch: the menu detail page and route, the OMS-only canonical DTOs
  (`MenuTemplatePrice`, `MenuPackageGroup`, `MenuPackageItem`, `MenuExtra`,
  `MenuReference`), and the `EC011200` success code. Core `/menu/browse` returns none of
  that data.
- Tests: `tests/Feature/Menus/MenuTest.php`, `tests/Unit/Integrations/ESB/MenuMapperTest.php`.
  Rewritten for Core first; they failed before the switch was implemented.

**Tersisa**

- Nothing for the list. If prices / packages / extras are needed, the OMS operation is
  the documented source (see `[ESB-012]`).

**Assumptions / TBD**

- No vendor limit cap is documented for `/menu/browse`; the gateway caps at 100.
- The browse row has no active flag; `flagActive` is a filter only.

**Checks dijalankan**

- `php artisan test` — **pass**, 554 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-01 — Master Menu (ESB OMS) added beside the Core menu list

`[ESB-013]`. At the owner's request the OMS version (removed earlier the same day) is
back as its own screen, next to the Core `/menus` list (`[ESB-012]`).

**Selesai**

- `MasterMenuSource` bound to `MasterMenuClient` (FnB backend, `GET
  /corev1/master/get-menu`), `MasterMenuMapper`, canonical `MasterMenu*` DTOs.
- `ListMasterMenusRequest`, `MasterMenuController` (`/master-menus`,
  `/master-menus/{code}`), permission `esb.invoke`, throttled with the ESB routes.
- Pages `master-menus/index` and `master-menus/show`, TS types
  `resources/js/types/master-menu.ts`, sidebar entry "Master menu" under "Master data".
- `ErrorCode::isSuccess()` accepts `EC011200` again.
- Restored from the earlier OMS implementation with every class renamed to
  `MasterMenu*` so it does not clash with the Core `Menu*` classes.
- Tests: `tests/Feature/MasterMenus/MasterMenuTest.php`,
  `tests/Unit/Integrations/ESB/MasterMenuMapperTest.php`, the `EC011200` case in
  `EsbEnvelopeTest`. Restored and run first; they failed before the classes existed.

**Assumptions / TBD**

- Same as `[ESB-013]`: active menus only, exact-code detail, code pattern, static-token
  question for the FnB backend.
- Two canonical menu shapes exist (`Menu`, `MasterMenu`) until the business picks one
  source.

**Checks dijalankan**

- `php artisan test` — **pass**, 569 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-13 — Bill of Material module, slice 1 (read-only, ESB Core)

`[ESB-014]`, built test-first on ESB Core `GET /product/bom` and
`GET /product/bom/{bomID}`.

**Selesai**

- `BillOfMaterialSource` bound to `BillOfMaterialClient` (Core),
  `BillOfMaterialMapper`, canonical `BillOfMaterial*` DTOs (summary, detail, line,
  substitute, cost, replacement, query, page).
- `ListBillsOfMaterialRequest` (page, limit, bomName, bomCode, productName,
  flagActive), `BillOfMaterialController` (`/bills-of-material`,
  `/bills-of-material/{bomId}`), permission `esb.invoke`, throttled with the ESB routes.
  Integration-log operations `bom.list`, `bom.view`.
- Pages `bills-of-material/index` and `bills-of-material/show`, TS types
  `resources/js/types/bill-of-material.ts`, sidebar entry "Bill of material" under
  "Master data".
- Tests: `tests/Feature/BillsOfMaterial/BillOfMaterialTest.php`,
  `tests/Unit/Integrations/ESB/BillOfMaterialMapperTest.php`, fixture
  `tests/Fixtures/CoreBom.php`. Written and run first; they failed before the classes
  existed.

**Tersisa**

- Writes (create / update / delete / restore), upload/export, push/pull, BOM type
  filter, location-scoped detail. See `TODO.md` "Module — Bill of Material".

**Assumptions / TBD**

- An unknown BOM id is assumed to come back as `EC03100004` (rendered 404); the vendor
  documents only 400/401/500 for the path. TBD in `[ESB-014]`.
- A successful detail without a `bomID` is treated as not found (vendor example is
  zero-valued).

**Checks dijalankan**

- `php artisan test` — **pass**, 586 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-15 — Document Template module, slice 1 (read-only, ESB Core)

`[ESB-016]`, built test-first on ESB Core `GET /document-template` and
`GET /document-template/{requestTemplateID}`.

**Selesai**

- `DocumentTemplateSource` bound to `DocumentTemplateClient` (Core),
  `DocumentTemplateMapper`, canonical `DocumentTemplate*` DTOs (summary, detail, line,
  query, page) and enum `DocumentTemplateType` (1 Purchase Request, 2 Usage Management,
  3 Item Journal).
- `ListDocumentTemplatesRequest` (page, limit, requestTemplateName,
  requestTemplateTypeID, flagActive), `DocumentTemplateController`
  (`/document-templates`, `/document-templates/{templateId}`), permission `esb.invoke`.
  Integration-log operations `document-template.list`, `document-template.view`.
- Pages `document-templates/index` and `document-templates/show`, TS types
  `resources/js/types/document-template.ts`, sidebar entry "Document templates" under
  "Master data".
- Tests: `tests/Feature/DocumentTemplates/DocumentTemplateTest.php`,
  `tests/Unit/Integrations/ESB/DocumentTemplateMapperTest.php`, fixture
  `tests/Fixtures/CoreDocumentTemplate.php`. Written and run first; they failed before
  the classes existed.

**Tersisa**

- Branch / cost-center names, branch filter, writes, upload/export, push/pull. See
  `TODO.md` "Module — Document Template".
- The Purpose module (`[ESB-015]`, uncommitted in the working tree) has no contract
  section in `docs/05-api-integration.md` yet.

**Assumptions / TBD**

- An unknown template id is assumed to come back as `EC03100004` (rendered 404).
- Line fields `mode` and `requestProcessID` are undocumented and not carried.

**Checks dijalankan**

- `php artisan test` — **pass**, 614 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-15 — Document Template module, slice 2 (create)

`[ESB-016]`, built test-first on ESB Core `POST /document-template`, with
`GET /product-detail/browse` as the product picker.

**Selesai**

- New permission `document-templates.manage` (PHP enum + `permissions.ts`); no role
  holds it, so only Super Admin can create. Audit actions `document-template.created`,
  `document-template.write-unconfirmed`.
- `DocumentTemplateSource::createDocumentTemplate()` / `browseProductDetails()`,
  canonical `DocumentTemplateDraft`, `DocumentTemplateDraftLine`, `ProductDetailOption`;
  mapper `toRequestBody`, `createdIdFrom`, `productDetailsFromRows`.
- `CreateDocumentTemplate` action on `GuardedEsbWrite` (per-person lock
  `document-template-create:{userId}`, one attempt, unconfirmed audit), lock keys in
  `DocumentTemplateLocks`.
- `DocumentTemplateFormController` (`GET /document-templates/create`,
  `POST /document-templates`), `DocumentTemplateFormQuery` (productSearch),
  `SaveDocumentTemplateRequest` (name, type, active, branchIds, lines; emoji and
  duplicate checks). ESB field errors mapped onto the form.
- Page `document-templates/create` (branches checklist, product search + add, line name
  and purpose per line); "New template" button on the list for holders of the permission.
- Tests: `tests/Feature/DocumentTemplates/DocumentTemplateCreateTest.php`, new cases in
  `DocumentTemplateMapperTest.php`. Written and run first; they failed before the code
  existed.

**Assumptions / TBD**

- The create result's id key is assumed `requestTemplateID`; without it the user lands
  on the list (never a guessed link).
- The `field` format of nested ESB validation errors is undocumented; mapped by prefix.
- Branches come from `PurchaseRequestSource::listBranches()` -- reused, not duplicated.
  If a third screen needs branches, move it to its own `BranchSource`.

**Checks dijalankan**

- `php artisan test` — **pass**, 643 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only.

## Update 2026-10-15 — Document Template spreadsheet import (ADR-023, new decision)

**New architectural decision: ADR-023** — read it before touching imports. New
dependency `openspout/openspout` ^4.

**Selesai**

- Upload → validate → sync, each started from the page by a holder of `esb.invoke` +
  `document-templates.manage`:
  - `StoreDocumentTemplateImport` (reader + parser, no ESB call) stores into
    `document_template_imports` / `_entries` / `_lines` (migration
    `2026_10_15_090000_…`).
  - `ValidateDocumentTemplateImport` (job + action, reads only) resolves branch codes,
    product code + unit, and checks the name in the ERP → `ready` / `blocked`, with
    reasons.
  - `SyncDocumentTemplateImport` (job + action) sends `ready` templates via
    `CreateDocumentTemplate` (now takes an actor id + audit context); refused →
    `failed`, unconfirmed → stops the run.
- Owner's rules: merge branches across a template's rows; Kategori = line name; a name
  already in the ERP blocks that template with the reason.
- Pages `document-template-imports/index` (upload + list) and `/show` (status per
  template, reasons, lines; refreshes every 3 s while a job runs). "Import" button on
  the document template list.
- `DocumentTemplateRules` holds the name rules for both the form and the import.
- Tests: `tests/Unit/Imports/DocumentTemplateSheetParserTest.php`,
  `tests/Feature/DocumentTemplates/DocumentTemplateImportTest.php`, fixture
  `tests/Fixtures/DocumentTemplateSheet.php` (builds real .xlsx files). Written and run
  first; they failed before the code existed.
- The real file parses as 22 templates / 178 lines with no sheet problems (checked
  locally, no ESB).

**Assumptions / TBD**

- `productCode` on `/product-detail/browse` may match partially; the code is compared
  exactly in the gateway.
- Unit names in the sheet (`JRC @ 5 LT`, `BTL @0.946 LT`, …) must equal the ERP's
  `uomName` ignoring case/spacing. Not yet seen against a real ESB.
- Retention of the import tables.
- `composer audit` reports 2 advisories in `league/commonmark` (existing dependency,
  not touched here).

**Checks dijalankan**

- `php artisan test` — **pass**, 675 tests.
- `tsc --noEmit`, `vp check`, `npm run build`, `pint` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only. Needs a queue worker in production.

## Update 2026-10-15 — Import fixed after the first run on staging

The first validate on staging failed: `GET /product-detail/browse` → `EC03100003`.

**Diperbaiki**

- `/product-detail/browse` requires `productDetailID(s)` on the real ESB (the vendor
  documents them as optional). Product lookup is now `GET /product/list` (exact code
  kept; the ESB matches partially) + `GET /product/{productID}` for the units
  (`DocumentTemplateSource::findProductsByCode()` returns `ProductUnits`). The create
  form's product picker had the same bug and uses the same lookup now.
- Inactive products are reported as such; inactive units are not offered.
- The reader returned formula text (`=VLOOKUP(…)`) instead of the saved result; it now
  reads `FormulaCell::getComputedValue()` (`DocumentTemplateSheetReaderTest`).
  **Imports uploaded before this fix stored formula text as product codes: upload the
  file again.**
- "Validation/Sync stopped" printed the reference twice.

**Dry run of the real file against staging (read only)**

- All 126 product codes are found.
- Branch codes STHO, STJAWA, STFB are not in the ERP (it has HOF, STJWB, STFMB, STCKB,
  STPVJ, STTSM, STP23, TSPVJ, TSSMB, TSTSM). Every template but one is blocked by this.
  Waiting on the owner.
- Units: 77 of 126 code+unit pairs match exactly. 36 more would match on the part
  before "@" (`PACK` → `PACK @ 0.3 KG`). That rule is **not implemented**; it waits on
  the owner. 13 differ outright (`PAIL` vs `PL @ 8 LT`, `KG` vs `PACK @ 0.25 KG`, …).

**Checks dijalankan**

- `php artisan test` — **pass**, 681 tests. `pint` pass. `phpstan` — same 2
  pre-existing errors.

## Update 2026-10-19 — Purchase Order module, slice 1 (ESB Core)

`[ESB-017]`, built test-first on the Purchase Invoice pattern. Contract transcribed from
the vendor's `openapi.json` on 2026-10-19.

**Selesai**

- Read: `GET /purchase/purchase-order` (number, order-date range, required-date range,
  branches, free-text) and `GET /purchase/purchase-order/{purchaseNum}` (header, lines,
  linked goods receipts and purchase invoices, the ERP's `access` flags).
- Write: authorize, reject (with the reason the vendor marks as required), and delete,
  each through `GuardedEsbWrite` under one lock, `purchase-order-write:{number}`.
- `PurchaseOrderSource` bound to `PurchaseOrderClient` in `AppServiceProvider`;
  `PurchaseOrderMapper`; canonical `PurchaseOrder`, `PurchaseOrderSummary`,
  `PurchaseOrderLine`, `PurchaseOrderLinkedDocument`, `PurchaseOrderPage`,
  `PurchaseOrderQuery`, `PurchaseOrderDecision`.
- `ListPurchaseOrdersRequest`, `DecidePurchaseOrderRequest` (reason required for reject,
  max 500), `PurchaseOrderController` (index, show, destroy),
  `PurchaseOrderDecisionController`; routes `purchase-orders.*` under the ESB group.
- New permissions `purchase-orders.approve` and `purchase-orders.manage` (PHP enum +
  `permissions.ts`); no role holds them, so only Super Admin. Audit actions
  `purchase-order.authorized` / `.rejected` (with the reason) / `.deleted` /
  `.write-unconfirmed`.
- Pages `purchase-orders/index` and `purchase-orders/show` (reject dialog with a reason
  field; Delete hidden only when the ERP says `canDelete: false`; invoice numbers link to
  the purchase invoice page), TS types `resources/js/types/purchase-order.ts`, sidebar
  entry "Purchase orders" under "Purchase".
- Tests: `tests/Feature/PurchaseOrders/` (List, Detail, Decision, Delete),
  `tests/Unit/Integrations/ESB/PurchaseOrderMapperTest.php`, fixture
  `tests/Fixtures/CorePurchaseOrder.php` — 61 tests. Written and run first: 58 failed
  before the code existed (the 3 path-escape tests passed already, as a missing route is
  a 404 too).
- Docs: `[ESB-017]` in `docs/05`, permissions in `docs/06`, "Module — Purchase Order" in
  `TODO.md`.

**Tersisa**

- See `TODO.md` "Module — Purchase Order": roles for the two permissions, close/unclose,
  status filter (`GET /common/status`), create/update, print/email, uploads.
- Refactor, deliberately not mixed into this change: merge the three decision enums.

**Assumptions / TBD**

- Unknown `purchaseNum` assumed to answer `EC03100004` (rendered 404), as for invoices.
- Reject reason cap of 500 is the gateway's own; the vendor documents none.
- `purchaseRequestNums` carried as one string (separator undocumented).
- Line tax figures (`vat`/`vatValue`/`dppValue`) not shown, as for invoices.

**Checks dijalankan**

- `php artisan test` — **pass**, 748 tests (3514 assertions).
- `tsc --noEmit`, `vp check`, `npm run build`, `pint --test` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`; none
  in new code.
- Not run against a real ESB — faked HTTP only. Not checked in a browser.

## Update 2026-10-19 — Simple Purchase module, slice 1 (ESB Core)

`[ESB-018]`, built test-first on the Purchase Order pattern from the same day.

**Selesai**

- Read: `GET /purchase/simple-purchase` (number, supplier invoice number, date range,
  single `branchID`, free-text) and `GET /purchase/simple-purchase/{cashPurchaseNum}`
  (header, lines, costs, payments).
- Write: authorize, reject (required reason), delete — `GuardedEsbWrite`, lock
  `simple-purchase-write:{number}`.
- `SimplePurchaseSource` bound to `SimplePurchaseClient`; `SimplePurchaseMapper`;
  canonical `SimplePurchase`, `SimplePurchaseSummary`, `SimplePurchaseLine`,
  `SimplePurchaseCost`, `SimplePurchasePayment`, `SimplePurchasePage`,
  `SimplePurchaseQuery`, `SimplePurchaseDecision`.
- `ListSimplePurchasesRequest`, `DecideSimplePurchaseRequest`,
  `SimplePurchaseController`, `SimplePurchaseDecisionController`, routes
  `simple-purchases.*`. Actions `DecideSimplePurchase`, `DeleteSimplePurchase`,
  `SimplePurchaseLocks`, `UnconfirmedWrite`.
- Permissions `simple-purchases.approve` / `.manage` (enum + `permissions.ts`, no role);
  audit actions `simple-purchase.authorized` / `.rejected` / `.deleted` /
  `.write-unconfirmed`.
- Pages `simple-purchases/index` and `/show`, TS types
  `resources/js/types/simple-purchase.ts`, sidebar entry "Simple purchases".
- Tests: `tests/Feature/SimplePurchases/` (List, Detail, Decision, Delete),
  `tests/Unit/Integrations/ESB/SimplePurchaseMapperTest.php`, fixture
  `tests/Fixtures/CoreSimplePurchase.php` — 59 tests; 56 failed before the code existed
  (3 path-escape tests already 404).
- Docs: `[ESB-018]` in `docs/05`, `docs/06`, `TODO.md` "Module — Simple Purchase".

**Tersisa**

- `validate` pre-check, branch/status filters, create/update, uploads — see TODO.
- Duplication with the Purchase Order slice is now real (decision actions, controllers,
  page controls). Extraction recorded as one refactor in TODO, not mixed in here.

**Assumptions / TBD**

- Unknown number → `EC03100004` → 404 (assumed). Reason cap 500 (gateway's own).
- Integer `dueDate`, header `coaNo` / `description` not carried (undocumented).

**Checks dijalankan**

- `php artisan test` — **pass**, 807 tests (3821 assertions).
- `tsc --noEmit`, `vp check` (after `vp fmt` on the two new pages), `npm run build`,
  `pint --test` — pass.
- `phpstan analyse` — same 2 pre-existing errors in `EsbConnectionInspector.php`.
- Not run against a real ESB — faked HTTP only. Not checked in a browser.

## Update 2026-10-19 — Approval decision enums merged (`TODO-modules.md` §1)

**Selesai**

- Added `App\Domain\Canonical\ApprovalDecision` (`authorize` / `reject`), test-first
  (`tests/Unit/Domain/Canonical/ApprovalDecisionTest.php`).
- Removed `PurchaseRequestDecision`, `PurchaseInvoiceDecision`, `PurchaseOrderDecision`,
  `SimplePurchaseDecision`. Their contracts, clients, actions, FormRequests and decision
  controllers now take `ApprovalDecision`. Enum values are unchanged, so the pages and
  routes are untouched. DTO lists of the purchase order and simple purchase entries
  in `docs/05-api-integration.md` updated. Pure rename — no behaviour change.

**Checks dijalankan**

- `php artisan test` — **pass**, 809 tests (3825 assertions); existing tests unchanged.
- `pint --test` — pass.
- `phpstan analyse --memory-limit=1G` — same 2 pre-existing errors in
  `EsbConnectionInspector.php` (default 128M limit crashes the worker).
- No frontend change, so `tsc` / `vp check` / `npm run build` not re-run.

## Update 2026-10-19 — Shared decide/delete for approvable documents (`TODO-modules.md` §1)

**Selesai**

- `App\Actions\Support\ApprovableDocument` — lock prefix + authorized / rejected /
  deleted / write-unconfirmed audit actions; `lock($number)` keeps the existing
  `<prefix>-write:<number>` keys.
- `App\Actions\Support\DocumentWrites` — `decide()` (drops the reason on authorize,
  audits it on reject) and `delete()` on top of `GuardedEsbWrite`, with the shared
  unconfirmed-write audit.
- `App\Http\Controllers\Concerns\HandlesDocumentWrites` — `decisionOutcome()` /
  `deleteOutcome()`: the toast + redirect rules, same message text as before.
- Migrated purchase order, simple purchase, purchase invoice: `Decide*` / `Delete*`
  are now thin wrappers; `<X>Document::approvable()` replaces `<X>Locks` and the
  per-module `UnconfirmedWrite` (both removed for those three modules).
- Tests written first: `tests/Feature/Actions/Support/DocumentWritesTest.php` (10),
  `tests/Feature/Http/HandlesDocumentWritesTest.php` (11, dummy controller + test
  routes, asserts exact toast text). Existing module tests unchanged and green.

**Tersisa**

- Purchase request not migrated: its unconfirmed decision audit is
  `purchase-request.decision-unconfirmed` with a `decision` key, not
  `*.write-unconfirmed` / `operation`. Unifying changes the audit trail — needs a
  decision. Its create/update/import still use `PurchaseRequests\UnconfirmedWrite`.
- Decision/delete page controls not extracted yet (UI-2 `ApprovalActions`).

**Checks dijalankan**

- `php artisan test` — **pass**, 830 tests (3877 assertions).
- `pint --test` — pass.
- `phpstan analyse --memory-limit=1G` — same 2 pre-existing errors in
  `EsbConnectionInspector.php`.
- No frontend change; `tsc` / `vp check` / `npm run build` not re-run.

## Update 2026-10-19 — Shared list types in the frontend (`TODO-modules.md` P2)

**Selesai**

- `resources/js/types/pagination.ts`: `Pagination` (mirrors
  `Pagination::jsonSerialize()`, shape locked by `PaginationTest`), `PagingFilters`
  (`page` / `limit`), `DocumentFilters` (`search` / `dateFrom` / `dateTo`). Re-exported
  from `@/types`.
- Ten list pages under `resources/js/pages/*/index.tsx` drop their local `Pagination`
  copy; their `Filters` now extend `PagingFilters` (bills-of-material,
  document-templates, menus, purposes) or `DocumentFilters` (purchase requests, orders,
  invoices, simple purchases). Module-specific fields and index signatures stay local.
- Types only — no runtime change. No frontend test runner yet (P3), so `tsc` is the
  gate.

**Commit**

- User commits manually per phase (`TODO-modules.md` §0.4). P1 and P2 are both in the
  working tree, uncommitted; suggested messages are in §0.4.

**Checks dijalankan**

- `tsc --noEmit` — pass. `vp check` — pass. `npm run build` — pass.
- PHP untouched by this phase; last `php artisan test` run 830 pass (P1).

## Update 2026-10-19 — Frontend component tests (ADR-024, `TODO-modules.md` P3)

**New decision:** ADR-024 in `DECISIONS.md`.

**Selesai**

- `vp test` (Vitest 4.1.11 bundled in vite-plus 0.3.0) configured in the `test` block
  of `vite.config.ts`: `jsdom`, `resources/js/**/*.test.{ts,tsx}`, setup
  `resources/js/test/setup.ts` (jest-dom matchers + cleanup).
- devDependencies (exact): `@testing-library/react` 16.3.3, `@testing-library/dom`
  10.4.2, `@testing-library/user-event` 14.6.7, `@testing-library/jest-dom` 6.9.1,
  `jsdom` 29.1.1. Newest that run on Node 20.19 (local) and 22 (CI).
- `npm run test:ui`; added to `composer ci:check`, so CI runs it.
- First test, written before the config: `resources/js/components/heading.test.tsx`
  failed with `document is not defined`, passed once jsdom was configured.
- Docs synced: `docs/12-testing.md` (Frontend components), `docs/03-technology-stack.md`,
  `AGENT.md` testing rules, CI workflow comment.

**Known issues**

- `npm install` with jsdom 30 failed locally (`Cannot read properties of null (reading
  'edgesOut')`, npm 10.8.2) and jsdom 30 needs Node 22 anyway — hence 29.1.1.
- `npm audit`: advisories in existing deps (`@rolldown/plugin-babel`, `concurrently`,
  `@tailwindcss/vite`, `vite-plus`), not introduced here, not fixed. Tracked in
  `TODO-modules.md` UI-0.
- A jsdom cold start takes ~20 s on this Windows machine; the suite itself is fast.

**Checks dijalankan**

- `npm run test:ui` — pass, 1 file, 2 tests.
- `tsc --noEmit`, `vp check`, `npm run build` — pass. `composer validate` — valid.
- `composer ci:check` as a whole not run locally (needs PostgreSQL/Redis per CI env).

## Update 2026-10-19 — Design foundation: formatting + theme tokens (`TODO-modules.md` P4)

**Selesai**

- `resources/js/lib/format.ts`: `formatAmount(value, sign?)` (id-ID, 2 decimals),
  `formatQuantity` (≤ 4 decimals), `formatDate` (`dd MMM yyyy`), `formatDateTime`
  (`dd MMM yyyy HH:mm`). `—` for no value. Dates: zoneless ERP value keeps its wall
  clock; zoned timestamp → Asia/Jakarta; unrecognised shape returned unchanged.
  Test-first: `resources/js/lib/format.test.ts` (14 tests, failed on missing module).
- 19 pages migrated off per-page `Intl.NumberFormat` / `toLocaleString`. Master menu and
  BOM now split prices (`formatAmount`) from quantities/weights (`formatQuantity`);
  `formatAmount` removed from `types/master-menu.ts`.
- **Visible change:** numbers follow `id-ID` (`1.234,56`) instead of the browser locale;
  ERP dates on purchase pages show `20 Mar 2026` instead of the raw string; master menu
  prices now always show two decimals.
- Theme tokens (`resources/css/app.css`): added `success` / `warning` / `info` (light +
  dark, `--color-*` in `@theme`); fixed dark `sidebar-primary-foreground` (1:1 on
  `sidebar-primary`, masked by a `text-white dark:text-black` override in `app-logo`,
  now removed) and light `muted-foreground` (0.556 → 0.54, was 4.34:1 on `muted`).
  `esb-connections` status notice uses the `success` token.
- `resources/js/test/theme-tokens.test.ts`: dark defines every light token; 15 text /
  surface pairs meet WCAG AA in both modes (written first: 9 failures, now 32 pass).
- `docs/08-frontend-guidelines.md`: tokens, type scale, spacing/radius, formatting rules.

**Tersisa / blocked (business)**

- Brand accent colour and UI language — `[!]` in `TODO-modules.md` UI-1.
- Hard-coded palette colours left in starter-kit pages (auth, `input-error`,
  `delete-user`) → UI-6.

**Checks dijalankan**

- `npm run test:ui` — pass, 3 files, 48 tests.
- `tsc --noEmit`, `vp check`, `npm run build` — pass.
- PHP untouched; `php artisan test` not re-run (last: 830 pass, P1).
- Not checked in a browser.

## Update 2026-10-19 — Shared UI components (`TODO-modules.md` P5 / UI-2)

**Selesai** (each test-first; RED = missing module, then green)

- Components in `resources/js/components/`: `PageHeader`, `FilterBar`,
  `DateRangeField`, `DataTable`, `ListPagination`, `StatusBadge`, `DetailSummary` /
  `DetailFields` / `DetailField` (`detail-fields.tsx`), `ApprovalActions`,
  `UnconfirmedWriteNotice`, `FormActions`.
- Hooks in `resources/js/hooks/`: `useListQuery` (drops empty values, trims, keeps 0;
  paging keeps filters; reset), `useUnsavedChangesWarning` (confirm on GET visits and
  `beforeunload`; never blocks the form's own submit).
- Reference migration: `pages/purchase-orders/index.tsx` and `show.tsx` rebuilt on
  them (+ `index.test.tsx`, which caught a real bug — a removed chip / reset left the
  old value in its field because of `preserveState`; fixed). Props unchanged:
  `tests/Feature/PurchaseOrders` 49 pass.
- `resources/js/test/setup.ts` mocks Inertia's `<Head>` (needs a running app) so pages
  render in tests.
- `docs/08-frontend-guidelines.md`: table of the shared building blocks.

**Visible changes on purchase orders:** coloured status badges; date filters behind
"More filters"; active-filter chips with reset; whole row clickable; summary card
(supplier, dates, total) above the fields; lines table header sticks while scrolling.

**Tersisa**

- Tabs for `DetailLayout` need `@radix-ui/react-tabs`; combobox / popover date picker
  need `cmdk` + `@radix-ui/react-popover` — both need an ADR (combobox planned in P6).
- `UnconfirmedWriteNotice` is not wired: `HandlesDocumentWrites` only flashes a text
  toast; a banner needs structured flash data (operation, number, correlation id).
- PR / PI / SP and older pages still use hand-rolled versions → UI-6.

**Assumptions / TBD**

- `StatusBadge` tones are keyword guesses; the ERP status vocabulary is undocumented
  (only `New`, `Authorized` seen). Unknown → neutral; text always the ERP's.

**Checks dijalankan**

- `npm run test:ui` — pass, 16 files, 132 tests.
- `tsc --noEmit`, `vp check`, `npm run build` — pass.
- `php artisan test tests/Feature/PurchaseOrders` — pass, 49 tests.
- Not checked in a browser.

## Update 2026-10-19 — Shared lookups + POST reads (`TODO-modules.md` P6, ADR-025, `[ESB-019]`)

**New decision:** ADR-025 in `DECISIONS.md` — `EsbClient::postRead()` gives a POST the
vendor documents as a read the GET retry policy. Opt-in per operation; never inferred.

**Selesai** (test-first; RED = missing method / class / route)

- `EsbClient::postRead()` + `send(..., read: true)`. `EsbClientTest` +5 tests (POST
  with body, retried after a connection failure, gives up after 3, no retry on
  validation, logged as POST). No adapter uses it yet. `docs/05` retry table updated.
- `[ESB-019]` in `docs/05-api-integration.md`, transcribed from the vendor's
  `openapi.json` (downloaded 2026-10-19). `LookupSource` → `LookupClient`
  (`LookupMapper`), DTOs `LookupKind`, `LookupQuery`, `LookupOption`, `LookupPage`.
  Kinds: branches, suppliers, locations, coa-accounts (ESB-paged), cash-bank-accounts,
  statuses, transfer-products (ESB-paged, branch required). Bound in
  `AppServiceProvider`.
- `GET /lookups/{kind}` (`lookups.show`, JSON) inside `throttle:esb`; `LookupRequest`
  (esb.invoke, search ≤ 100, page ≤ 1000, branchId required for transfer products);
  unknown kind → 404 by enum binding; ESB failure → JSON via `EsbExceptionRenderer`.
- Tests: `LookupMapperTest` (8), `LookupPageTest` (4), `tests/Feature/Lookups/LookupTest`
  (13), fixture `tests/Fixtures/CoreLookup.php`.
- Frontend: `lib/lookups.ts` (`fetchLookup`, gateway message on failure),
  `components/combobox.tsx` (own WAI-ARIA combobox, no dependency → no ADR),
  `components/lookup-combobox.tsx` (aborts superseded requests). Tests: 4 + 12 + 2.
  No page uses the pickers yet; first consumers are the P7+ modules.

**Assumptions / TBD**

- Multi-value query format undocumented → no array parameter is sent; locations and
  cash/bank accounts are filtered by the row's `branchID` in the gateway.
- Whole lists (branch, supplier, location, cash-bank, status) are fetched in full on
  every picker call; no cache yet.
- COA search: leading digit → `coaNo`, else `description` (vendor has no combined
  search). `/common/status` is global; per-document mapping `TBD`.

**Tersisa**

- Product picker for purchase documents (no browse endpoint chosen).
- Moving the purchase request form's branch list onto `LookupSource`.

**Checks dijalankan**

- `php artisan test` — **pass**, 860 tests (3957 assertions).
- `pint --test` — pass. `phpstan analyse --memory-limit=1G` — same 2 pre-existing
  errors in `EsbConnectionInspector.php`.
- `npm run test:ui` — pass, 19 files, 150 tests. `tsc`, `vp check`, `npm run build` —
  pass.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-19 — Master data S1: units, product categories, sub-categories, supplier categories (`TODO-modules.md` P7)

**Selesai** (test-first; RED = missing classes/routes, then missing Inertia pages)

- `[ESB-020]`–`[ESB-023]` in `docs/05-api-integration.md`, from the vendor's
  `openapi.json`. Per module: `<X>Source` contract, `<X>Client`, `<X>Mapper`,
  canonical `<X>Summary` / `<X>` / `<X>Page` / `<X>Query`, `List<X>Request`,
  controller, routes, pages `resources/js/pages/<x>/index|show.tsx`, sidebar entry
  (Master data group). X = UnitOfMeasure (`/units`), ProductCategory
  (`/product-categories`), ProductSubCategory (`/product-sub-categories`),
  SupplierCategory (`/supplier-categories`). All read-only, `esb.invoke`.
- Shared pieces (ADR-015 — five read-only master lists now share the shape):
  `App\Http\Requests\ListReferenceDataRequest` (page, limit ≤ 100, search, flagActive),
  `App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues` (older mappers keep their
  private copies), `components/reference-data-index.tsx` /
  `reference-data-show.tsx`, `types/master-data.ts`, test base
  `tests/Feature/MasterData/ReadOnlyMasterDataTestCase.php` (access, list, filters,
  empty filters dropped, bounds, detail, 404, path-escape), fixture trait
  `tests/Fixtures/EsbEnvelope.php`.
- `LookupSource` now extends `OutboundAdapter` like every other contract.

**Assumptions / TBD**

- Unknown id → `EC03100004` → 404 (assumed, as for other Core details).
- Sub-categories: no category filter or `categoryID` documented — `[!]` in TODO §2.3.
- Category detail names its type from the vendor's legend (1–4); depreciation type ids
  have no legend and show as ids. `0` months / ids are carried as null.
- Supplier category search maps onto `supplierCategoryName` (no free-text search
  documented); the others use `indexSearch`.

**Checks dijalankan**

- `php artisan test` — **pass**, 925 tests (4397 assertions).
- `npm run test:ui` — pass, 21 files, 158 tests. `tsc`, `vp check`, `npm run build` —
  pass. `pint --test` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-19 — Master data S1, part 2 (`TODO-modules.md` P8)

**Selesai** (test-first; RED = missing classes / routes / pages)

- `[ESB-024]` Suppliers (`/suppliers`): list + detail with contacts, bank accounts and
  supplier product codes from one detail call. `SupplierMapper` keeps only the last four
  digits of an account number; a test asserts the full number never reaches the page.
- `[ESB-025]` Chart of accounts (`/coa-accounts`): `GET /accounting/coa` (all active,
  unpaginated) sorted by `orderList`, searched / level-filtered / paged (50) in the
  gateway (`CoaAccountPage::fromChart`); detail with mapping rows. Route allows
  `[0-9][0-9A-Za-z._-]{0,31}` only — tested against `export`, `index`, `tax`.
- `[ESB-026]` Product detail (`/products/{id}`): `ProductSource::findProduct()`,
  `ProductDetail` + `ProductUnit`; product names in the list now link to it.
  `ProductMapper` now uses `ReadsEsbValues` (its identical private copies removed).
- `[ESB-027]` Pricelists (`/pricelists`, `/pricelists/temp`,
  `/pricelists/temp/{number}`): active prices, proposed pricelists (status 38/2),
  proposed detail with current vs proposed price. `BranchScope` for
  `applicableBranch`. The controller requires a digit in the number
  (`/pricelist/temp/export`).
- Sidebar (Master data): Suppliers, Pricelist, Chart of accounts.

**Not built (blocked)**

- `[ESB-028]` Payment method — documented only. HTTP Basic "backend" credential (not
  ADR-009's bearer token) and a response without the ESB envelope. Needs an ADR for a
  second credential + non-envelope handling, the credential from the ESB team, and a
  staging-int host for the `pos` family. `[!]` in TODO §2.8.
- Active pricelist detail: list `ID` vs detail `pricelistID` undocumented. `[!]` §2.5.

**Assumptions / TBD**

- Supplier bank numbers masked (business decision pending). COA: active only, no parent;
  `branchID` 0 = all branches. Unknown ids → `EC03100004` → 404 everywhere (assumed).

**Checks dijalankan**

- `php artisan test` — **pass**, 981 tests (4818 assertions).
- `npm run test:ui` — pass, 21 files, 158 tests. `tsc`, `vp check`, `npm run build`,
  `pint --test` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-19 — Master data S2: state changes (`TODO-modules.md` P9a, `[ESB-029]`)

P9 was split: **P9a** S2 (this), **P9b** S3 create / update, **P9c** S4 import / export.

**Selesai** (test-first; RED = missing classes / routes / props)

- Shared: `App\Actions\Support\RecordWrites` + `MasterRecord` + `RecordOperation` +
  `RecordInUse` (one write per record, one attempt, audit, unconfirmed audit with
  correlation id); `App\Http\Controllers\Concerns\HandlesRecordWrites` (toast + redirect,
  up to three ERP `errors[]` reasons shown, delete → list, else → record);
  `components/record-actions.tsx` (+ `warnings`), `ReferenceDataShow` gains `actions`.
  Tests: `RecordWritesTest`, `HandlesRecordWritesTest`, base
  `tests/Feature/MasterData/MasterDataWriteTestCase.php` (permission, one write,
  audit, timeout not retried + unconfirmed, refusal reasons, lock, 404, route ids).
- Modules (each `<X>Writes` action + `<X>WriteController` + routes + page actions):
  units (delete / restore; `hardDelete` audited), product categories and
  sub-categories (delete / deactivate / restore), supplier categories (delete with the
  `check-delete` pre-check *outside* the lock / restore), suppliers and COA accounts
  (deactivate = vendor DELETE / restore; COA warns about sub-accounts), products
  (delete / restore).
- Temporary pricelists: authorize / reject / delete on `DocumentWrites` +
  `ApprovalActions`; decisions only for status 38. `HandlesDocumentWrites::decisionOutcome`
  takes `authorizeConsumesDocument` (authorize removes the proposal → land on the list).
- Permissions (Super Admin only): `units.manage`, `product-categories.manage`,
  `product-sub-categories.manage`, `supplier-categories.manage`, `suppliers.manage`,
  `coa.manage`, `products.manage`, `pricelists.approve`, `pricelists.manage` — PHP enum,
  `permissions.ts`, `docs/06`. New audit actions in `AuditAction`.

**Tersisa / blocked**

- Temporary-product authorize / reject (`[!]` §2.1). P9b (create / update) and P9c.

**Checks dijalankan**

- `php artisan test` — **pass**, 1108 passed, 25 skipped (operations a module does not
  offer, from the shared data provider), 5305 assertions.
- `npm run test:ui` — pass, 22 files, 169 tests. `tsc`, `vp check`, `npm run build`,
  `pint --test` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Known Unknowns / TBD

Resolved by the 2026-09-09 contract import:

- ~~Exact ESB endpoint list~~ — see `docs/esb/`
- ~~Exact ESB authentication/token lifecycle~~ — access token 1 hour, refresh token
  24 hours, single active session per credential
- ~~ESB error/status mapping~~ — 29 codes catalogued in `docs/05-api-integration.md`

Still open:

- Which base URL family and environment this project is entitled to
- Which ESB credentials this project will use, and whether a static API key is available
  instead of the login flow
- ESB rate limits and throttling behavior
- Server-side timeout budgets per operation
- Whether any ESB operations are asynchronous or eventually consistent
- Whether the ESB accepts a caller-supplied correlation/request ID header
- Idempotency support for writes (none is documented — assume writes are not idempotent)
- Whether `companyID`/`companyCode` scoping is implied by the credential
- Base URLs for the operations where the vendor declares none (four Core "Flow" pages,
  some OMS `Push_Sales_Data` and `Report` entries)
- Required ERP modules — which of the 401 operations are actually in scope
- ~~Production infrastructure topology~~ — decided 2026-11-19, ADR-033
- Retention period for integration logs

## Important Constraints

- No Livewire.
- No separate React project.
- No direct browser-to-ESB calls.
- No secrets in frontend or source code.
- Do not invent ESB contracts.
- Never log in to the ESB per request or per job — the ESB allows one active session per
  credential (ADR-009).
- Classify ESB outcomes on the `code` field, never on `message` or `status`.
- Never regenerate `docs/esb/*-endpoints.md` by hand; use the generator.
- Store timestamps in UTC; parse ESB timestamps as Asia/Jakarta on ingest.
- Write tests before implementing a module.
- A user holds exactly one role; nobody changes their own role.
- Audit rows are immutable — never add an update or delete path.
- Classify ESB responses on `code` alone; never on `message` or `status`.
- Reads may retry; writes never retry automatically (no idempotency key is documented).
- Never send an undocumented header to the ESB.
- Never pass the ESB's absolute prev/next URLs to the browser.
- Reading ERP data through the gateway requires `esb.invoke`, not a view permission.
- The endpoint catalog is read-only; it mirrors `docs/esb/`, which lives outside the
  database.
- ESB connections are editable (ADR-018). Credentials are encrypted at rest and
  write-only: never returned after storage, never logged, never in an audit row. Only
  `esb-connections.manage` may edit, and every change is audited.
- Connection precedence runs one way only: an active `esb_connections` row for the
  configured environment, then `ESB_BASE_URL_*`, then `config/esb.php`. Nothing writes
  back into config, and precedence is resolved in exactly one class
  (`EsbConnectionResolver`). Do not add a second place that applies it.
- `app:check-production-readiness` must keep resolving the **effective** base URL. Making
  it read `config/esb.php` alone would turn an `esb_connections` row into a way around
  the one check that stops a staging install writing to real ERP data.
- `/health` must never call the ESB.
- A zero retention window keeps logs; it must never be read as "delete everything".
- Never point a non-production install at the production ESB — the readiness check fails
  on this deliberately.
- Project documentation is excluded from the frontend formatter — do not re-enable it.

## Handoff Notes

When changing phase or completing a major feature, update this file with:

- completed items;
- current work;
- next tasks;
- known issues;
- relevant decisions.

## Update 2026-10-19 — Master data S3 batch 1: create / update (`TODO-modules.md` P9b, `[ESB-030]`)

P9 is now P9a (S2), **P9b** (S3 batch 1, this), P9c (S3 batch 2: supplier, COA,
product, pricelist), P9d (S4).

**Selesai** (test-first; RED = missing trait / methods / routes / pages)

- Lookups `[ESB-019]` gain `metrics`, `category-types`, `taxes` (active only, rate in
  `meta`).
- Shared: `RecordOperation::Create|Update`; `MasterRecord::createLock()` (per person);
  `RecordWrites::create()` (returns and audits the new id when the ERP gives one);
  `HandlesRecordForms::recordSaveOutcome()` (ERP field errors → form fields via a
  field map, else `form`; create → record or list, update → record; unconfirmed →
  warning with reference). Frontend `components/record-form.tsx` (`RecordForm`,
  `RecordFormField`, unsaved-changes warning); `RecordActions` gains `editUrl`;
  `ReferenceDataIndex` gains `actions` ("New …" button). Test setup stubs
  `ResizeObserver` for Radix Checkbox.
- Modules: units (metric + tax pickers), product sub-categories, supplier categories
  (create returns the id), product categories (type + seven COA pickers, every field
  sent). Each: `<X>Draft`, mapper `requestFrom()`, contract + client create/update,
  `Save<X>Request`, `<X>FormController`, routes, `pages/<module>/form.tsx`.
- Tests: `tests/Feature/MasterData/MasterDataFormTestCase.php` (permission, empty
  create page, edit prefill, 404, one POST/PUT with the vendor body + audit, invalid
  input never sent, ERP field errors on the form, timed-out create not retried +
  unconfirmed audit) + one per module; `HandlesRecordFormsTest`; `RecordWritesTest`
  additions; page tests per form.

**Tersisa / TBD**

- `TBD`: unit update without `refTaxID` — clears the reference or not; sub-category
  `PUT` without `flagActive` — resets it or not. P9c, P9d.

**Checks dijalankan**

- `php artisan test` — **pass**, 1163 passed, 25 skipped.
- `npm run test:ui` — pass, 27 files, 183 tests. `vp check`, `npm run build`,
  `pint` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-19 — Master data S3 batch 2 (`TODO-modules.md` P9c, `[ESB-031]`)

**Selesai** (test-first; RED = missing kinds / routes / classes / pages)

- Lookups: `product-categories` (inactive dropped), `product-sub-categories`, `units`,
  `currencies`, `product-details` (paged, searched by name upstream).
- Shared: `App\Actions\Support\CreatedRecord` (id + `pendingApproval`); `RecordWrites`
  audits `pending_approval`; `HandlesRecordForms` toasts "waiting for approval" and lands
  on the list; `RecordOperation::Move`.
- Products: `ProductDraft` / `ProductUnitDraft`, `ProductMapper::requestFrom()` (carries
  over BOM, CoreTax id, custom fields, unit menu / cubication from the current
  product) and `createdFrom()` (`isTemp`); `ProductDetail` gains `coretaxCodeId`,
  `customFields`, `ProductUnit` gains `menuId`, `cubication`. `SaveProductRequest`
  (exactly one base unit, unique units), `ProductFormController` (reads first; a unit id
  must be the product's own), `pages/products/form.tsx`, "New product" / "Edit".
- Pricelists: `PricelistDraft(+Line)`, `PricelistWrites` (lock shared with
  `TempPricelistDocument`), `SavePricelistRequest`, `PricelistFormController`,
  `pages/pricelists/form.tsx` (supplier, currency, dates, branches or all, price lines);
  `TempPricelist.currencyId`, `BranchScope.ids`. Create → proposals list.
- COA: `PATCH /coa-accounts/{coaNo}/move` → `PATCH /accounting/coa/reorder`;
  `components/move-actions.tsx` on the COA detail.

**Tersisa / blocked**

- `[!]` Supplier create / update (greeting, payment method, masked banks), COA create /
  update (numbering, parent, currency id), active-pricelist edit (id ambiguity).
- `TBD`: product `pushToGoApp`; "exactly one base unit" is an assumption. P9d (S4).

**Checks dijalankan**

- `php artisan test` — **pass**, 1197 passed, 25 skipped.
- `npm run test:ui` — pass, 30 files, 191 tests. `vp check`, `tsc`, `npm run build`,
  `pint` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-19 — Master data S4 (`TODO-modules.md` P9d, `[ESB-032]`)

**Selesai** (test-first; RED = missing methods / routes / pages / modules)

- `EsbClient::upload(..., method:)` and `uploadFiles()` (several files, one field, one
  attempt).
- Imports: `MasterDataImport` enum (9 kinds: label, extensions, queued),
  `MasterDataImportSource` / `MasterDataImportClient`, `ImportMasterData` (lock
  `master-data-import:{kind}:{user}`, audit with SHA-256 and COA counts),
  `ImportMasterDataRequest` (permission per kind), `MasterDataImportController`,
  `pages/imports/create.tsx`, `components/import-links.tsx` on the lists. The Excel checks
  were extracted to `Http\Requests\Concerns\ValidatesExcelUpload` (second consumer, ADR-015);
  the purchase request import uses it unchanged.
- Pricelist helper prices: `PricelistSource::lastPrices()` / `purchasePrices()`,
  `PurchasePrice`, JSON `GET /pricelists/last-prices` and `/pricelists/purchase-history`,
  `lib/pricelist-prices.ts`, an "Active price" column and `PurchaseHistoryDialog` in the
  pricelist form.
- Supplier attachments: `Supplier.attachmentCount`, `SupplierWrites::attach()` /
  `deleteAttachments()` (supplier write lock, `RecordOperation::Attach|Detach`),
  `AttachSupplierFilesRequest`, `SupplierAttachmentController`,
  `components/attachment-actions.tsx` on the detail.

**Tersisa / blocked**

- `[!]` Every ERP export (file URL in the ERP's storage; proxy vs gateway-made export
  needs an ADR and ESB answers). Attachment files are counted only, for the same reason.
- `TBD`: where users get the ERP import templates; attachment type / size limits.

**Checks dijalankan**

- `php artisan test` — **pass**, 1235 passed, 25 skipped.
- `npm run test:ui` — pass, 34 files, 204 tests. `vp check`, `tsc`, `npm run build`,
  `pint` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-20 — Inventory S1 (`TODO-modules.md` P10, `[ESB-033]`, ADR-026)

**Selesai** (test-first; RED = missing classes / routes / pages)

- ADR-026: one canonical shape for the five inventory documents. `InventoryKind` (label,
  documented statuses, branch filter, free-text search), `InventoryDocumentSummary`,
  `InventoryDocument` (+ `withOutstanding()`, `withStockUsed()`), `InventoryLine`,
  `InventoryParty`, `InventoryLinkedDocument`, `InventoryDocumentQuery` / `Page`.
- `InventoryDocumentSource` / `InventoryDocumentClient` / `InventoryDocumentMapper` (field
  names per kind). Extra reads: goods delivery outstanding qty (only with a reference),
  goods receipt and simple transfer stock check; their failure leaves the field empty.
- `ListInventoryDocumentsRequest`, `InventoryDocumentController` (kind as route default;
  number must contain a digit), routes `/{kind}` and `/{kind}/{number}` for
  goods-transfer-requests, goods-deliveries, goods-receipts, item-journals,
  simple-transfers. Pages `inventory/index.tsx` (search by number or free text, status,
  branch, date range) and `inventory/show.tsx` (only the quantity columns the lines
  have, stock-used warning, linked documents); `lib/inventory.ts`; "Inventory" sidebar
  group.
- Tests: `InventoryDocumentMapperTest`, `tests/Feature/Inventory/InventoryDocumentTestCase.php`
  + one per kind, page tests; fixture `tests/Fixtures/CoreInventory.php`.
- `phpunit.xml` sets `memory_limit=1G`: the whole suite crashed ("Premature end of PHP
  process") at the 128M default in one process; Unit and Feature passed separately.

**Tersisa / blocked**

- Not read: GTR `POST /detail` (S3), item journal approval flow, receipt expirations /
  assets, delivery multi-address. `[!]` refNum validity for delivery / receipt creates.
  Next: P11 (Inventory S2–S4).

**Checks dijalankan**

- `php artisan test` — **pass**, 1287 passed, 25 skipped.
- `npm run test:ui` — pass, 36 files, 210 tests. `vp check`, `tsc`, `npm run build`,
  `pint` — pass. `phpstan` — same 2 pre-existing errors.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-20 — Inventory S2–S4 (`TODO-modules.md` P11, `[ESB-034]`–`[ESB-036]`)

**Selesai** (test-first; RED = missing routes / permissions / classes / pages)

- S2 `[ESB-034]`: authorize / reject / delete for all five inventory documents, finish /
  reopen for goods transfer requests. `App\Actions\Inventory\{DecideInventoryDocument,
  DeleteInventoryDocument, CompleteGoodsTransferRequest, InventoryDocuments}`,
  `DocumentWrites::transition()` (+ audited detail), `InventoryDocumentWriteController`,
  `DecideInventoryDocumentRequest`, `HandlesDocumentWrites::transitionOutcome()`.
  Ten permissions `<kind>.approve` / `.manage` (+ `App\Authorization\InventoryPermissions`,
  `permissions.ts`), Super Admin only; audit actions per document. Detail reads
  `canEdit` / `canDelete` (transfer requests). UI: `ApprovalActions` (optional reject
  reason), new `ConfirmAction`; transfer request buttons follow documented statuses.
- S3 `[ESB-035]`: create / edit transfer requests, item journals, simple transfers.
  `InventoryDraft` / `InventoryDraftLine` / `InventoryCarryOver` (on `InventoryDocument`),
  `InventoryLine::purposeId`, `InventoryKind::editable()`, client bodies per kind,
  `InventoryDocumentForms` (GuardedEsbWrite; create lock per person + kind),
  `SaveInventoryDocumentRequest`, `InventoryDocumentFormController` (HandlesRecordForms;
  edit refused for asset documents / `canEdit: false`). Lookup `purposes` (`GET /purpose`).
  Page `inventory/form.tsx`; New / Edit links. Create routes registered before the detail
  routes (`/{kind}/create`).
- S4 `[ESB-036]`: attachments (`InventoryAttachments`, `AttachInventoryFilesRequest`,
  `InventoryAttachmentController`, `Requests\Concerns\ForwardsAttachments` now shared with
  supplier attachments; `AttachmentActions` gained optional delete, accept list and a
  blocked reason). Simple transfer import = `MasterDataImport::SimpleTransfers` on the
  shared import screen.

**Tersisa / blocked**

- `[!]` (vendor): goods delivery / goods receipt create-from-reference (refNum validity,
  expirations, assets, multi-address), receipt asset images; `existing` field format of
  attachment uploads; number in GTR / ST create responses. Questions in
  `TODO-modules.md` §9. Next: P12 (Finance: Disbursement).

**Assumptions / TBD**

- Finish / reopen need `goods-transfer-requests.manage` (`[ESB-034]`, docs/06).
- Uploads with an "existing" list (GD, IJ, ST) are allowed only while there are no
  attachments; the GTR upload is taken to add (`[ESB-036]`).
- New transfer requests send `transferDetailAssets: []` and `categoryTypeID: 1`; item
  journal attachment types PDF/JPEG/PNG; 5 MB per file except simple transfers (2 MB).
- An S1 test changed on purpose: `GET /{kind}/create` is now the form (403 without
  `.manage`) for the three editable kinds, still never an ESB read.

**Checks dijalankan**

- `php artisan test` — **pass**, 1462 passed, 26 skipped (25 before + the item journal "no assets" case).
- `npm run test:ui` — pass, 38 files, 236 tests. `vp check`, `tsc --noEmit`, `npm run build`,
  `pint` — pass. `phpstan` — same 2 pre-existing errors in `app/Services/EsbConnectionInspector.php`
  (file untouched).
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-20 — Finance: Disbursement S1–S4 (`TODO-modules.md` P12, `[ESB-037]`–`[ESB-040]`)

**Selesai** (test-first; RED = missing classes / routes / permissions, then missing pages)

- S1 `[ESB-037]`: `DisbursementSource` / `DisbursementClient` / `DisbursementMapper`,
  `Domain\Canonical\Disbursement*` (summary, detail, line, linked document, query, page,
  payment method). `DisbursementController` + `ListDisbursementsRequest`; pages
  `disbursements/{index,show}.tsx`. The bank account number is masked in the adapter:
  `mask()` moved from `SupplierMapper` into `ReadsEsbValues` (two consumers now); the whole
  number lives only in `DisbursementCarryOver`, which is never serialized.
- S2 `[ESB-038]`: `Actions\Disbursements\{Disbursements, DecideDisbursement,
  DeleteDisbursement}` on `DocumentWrites`, `DisbursementWriteController`,
  `DecideDisbursementRequest` (optional reason, 500 max). Permissions
  `disbursements.approve` / `.manage` (Super Admin only), audit actions `disbursement.*`.
- S3 `[ESB-039]`: `DisbursementDraft(Line)`, `DisbursementForms` (GuardedEsbWrite; create lock
  per person), `SaveDisbursementRequest` (cash vs credit rules), `DisbursementFormController`
  (HandlesRecordForms). Edit and update first read the document, then `PUT .../validate`;
  a refusal or no answer lands on the detail with a warning, no update sent. Page
  `disbursements/form.tsx`.
- S4 `[ESB-040]`: `DisbursementAttachments` + `AttachDisbursementFilesRequest` +
  `DisbursementAttachmentController` (attach only while there are none);
  `MasterDataImport::Disbursements` on the shared import screen;
  `DisbursementFormLinesController` + `ReadDisbursementFormRequest`: the ERP's Excel form is
  read and its lines flashed back (`disbursementLines`) into the form — no lock, no audit.
- Sidebar group "Finance".

**Tersisa / blocked**

- `[!]` vendor/business: export (same as `[ESB-032]`), cost center / project pickers (no
  lookup), bank details on a new disbursement, segregation of duties (creator ≠ approver),
  whether create returns `disbursementNum` (example `{}`).

**Assumptions / TBD**

- `isOverDue` sent as the string `true`, only when filtering overdue (`[ESB-037]`).
- Decide offered for New / Waiting For Approval, delete for the four documented statuses;
  edit offered always and decided by the ERP's validate (`[ESB-038]`, `[ESB-039]`).
- Line amounts may be negative (vendor gives no sign rule); attachments 2 MB each, 5 files.

## Update 2026-10-20 — Accounting S1 (`TODO-modules.md` P13, `[ESB-041]`–`[ESB-043]`)

**Selesai** (test-first; RED = missing classes / routes, then missing pages)

- General journal `[ESB-041]`: `GeneralJournalSource` / `GeneralJournalClient`,
  `GeneralJournalController` (`ListGeneralJournalsRequest`, `ListJournalLinesRequest`),
  pages `general-journals/{index,show}.tsx`. Detail = the vendor's paged lines (50 per page).
- General ledger `[ESB-042]`: `GeneralLedgerSource` / `GeneralLedgerClient` via `postRead()`
  (ADR-025), `GeneralLedgerController` (entries + summary; the ERP's validation refusal is
  shown on the page as `error`), `ListLedgerEntriesRequest`, `ListLedgerSummaryRequest`,
  `Requests\Accounting\Concerns\ValidatesLedgerPeriod`. `LedgerEntryPage::fromLedger()` pages
  the vendor's unpaged list. Pages `general-ledger/{index,summary}.tsx`.
- Memorial journal `[ESB-043]`: `MemorialJournalSource` / `MemorialJournalClient`,
  `MemorialJournalController`, `ListMemorialJournalsRequest`, pages
  `memorial-journals/{index,show}.tsx`.
- Shared: `JournalMapper`, canonical `JournalLine`, component `JournalLinesTable`. Sidebar
  group "Accounting".

**Tersisa / blocked**

- `[!]` vendor: array query format (branch / account / cost center / project filters of the
  general journal), memorial journal `/access` parameter name; exports.
- Business: general ledger export (gateway CSV vs ERP report export).
- Next: P14 (Memorial Journal S2–S4).

**Assumptions / TBD**

- Ledger period required with the account, at most 366 days (gateway bound) (`[ESB-042]`).
- No balance shown: the vendor gives no opening balance.
- 0 on the other side of a journal line is shown as "—" (display only).

**Checks dijalankan (P12 + P13)**

- `php artisan test` — **pass**, 1544 passed, 26 skipped (unchanged skips); 1570 tests, 8374 assertions.
- `npm run test:ui` — pass, 44 files, 257 tests. `vp check`, `tsc --noEmit`, `npm run build`,
  `pint --test` — pass. `phpstan` — the same 2 pre-existing errors in
  `app/Services/EsbConnectionInspector.php` (file untouched).
- Frontend page tests were written alongside the pages rather than strictly before them;
  the backend followed RED → GREEN.
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-20 — Memorial Journal S2–S4 (`TODO-modules.md` P14, `[ESB-044]`–`[ESB-046]`)

**Selesai** (test-first; RED = missing permissions / routes, then the missing form page)

- S2 `[ESB-044]`: `Actions\MemorialJournals\{MemorialJournals, DecideMemorialJournal,
  DeleteMemorialJournal}` on `DocumentWrites` (lock `memorial-journal-write:{number}`),
  `MemorialJournalWriteController`, `DecideMemorialJournalRequest`. Permissions
  `memorial-journals.approve` / `.manage` (Super Admin only), audit actions
  `memorial-journal.*`.
- S3 `[ESB-045]`: `MemorialJournalDraft` / `MemorialJournalDraftLine` /
  `MemorialJournalCarryOver` (each line's cost center + project by line id, never
  serialized), `MemorialJournalSource::createJournal()` / `updateJournal()`,
  `MemorialJournalForms` (create lock `memorial-journal-create:{userId}`),
  `SaveMemorialJournalRequest`, `MemorialJournalFormController`, page
  `memorial-journals/form.tsx` (totals + "differ by" hint, no block). `JournalLine` gained
  `currencyId`.
- S4 `[ESB-046]`: `attachImage()` (multipart `file`), `MemorialJournalAttachments`,
  `AttachMemorialJournalImageRequest`, `MemorialJournalAttachmentController`
  (`POST /memorial-journals/{number}/images`). `ForwardsAttachments::attachment()` (single
  `file`); `AttachmentActions` gained `single`.
- Show page: Edit / Authorize / Reject / Delete / image upload by permission and status;
  index: "New memorial journal".

**Tersisa / blocked**

- `[!]` vendor: `form-upload` / `upload` (documented as a JSON row body, no file field;
  `typeID` undocumented), export (as `[ESB-032]`), cost center / project pickers (no lookup).
- Next: P15 (POS: Menu Category, Promotion).

**Assumptions / TBD**

- A line with both debit and credit is refused by the gateway (vendor silent) (`[ESB-045]`).
- Rate > 0 (vendor "min 0"), at most 500 lines (gateway bound).
- Reject reason required by the page only while Waiting For Approval; the server leaves it
  to the ERP (`[ESB-044]`).
- `asset-images` adds rather than replaces; jpg/jpeg/png, 2 MB, one per call (`[ESB-046]`).

**Checks dijalankan (P14)**

- `php artisan test` — **pass**, 1578 passed, 26 skipped (unchanged skips); 1604 tests, 8607
  assertions. (The JSON reporter says "passed"; the shell exit code was 1, as in P12/P13 —
  not investigated.)
- `npm run test:ui` — pass, 45 files, 267 tests. `vp check`, `tsc --noEmit`, `npm run build`,
  `pint --test` — pass. `phpstan` — the same 2 pre-existing errors in
  `app/Services/EsbConnectionInspector.php` (file untouched).
- Not run against a real ESB; not checked in a browser.

## Update 2026-10-20 — POS: Menu Category + Promotion (`TODO-modules.md` P15, `[ESB-047]`–`[ESB-050]`, ADR-027)

Working tree note: P14 was not yet committed when P15 started, so both phases' changes are
in the working tree together.

**Selesai** (test-first; RED = missing permissions / routes / classes, then missing pages)

- Infrastructure: `ErrorClassifier` reads OMS field errors -- `EC0110`'s JSON object in
  `message` (or the plain sentence, kept without a field) and `data` keyed by field
  (`EsbFieldError::forField()`, `ErrorCode::OMS_VALIDATION`). ADR-027:
  `EsbClient::getBareList()` accepts an opted-in GET whose documented success is a bare
  JSON array. `EsbClient` body docblocks allow a list (OMS array bodies).
- Menu category `[ESB-047]`/`[ESB-048]`: `MenuCategorySource` / `MenuCategoryClient`
  (`findCategory()` reads the hinted page, then the others, `MAX_PAGES` 20),
  `MenuCategoryMapper`, canonical `MenuCategory*`, `MenuCategoryWrites` (RecordWrites),
  `ListMenuCategoriesRequest`, `SaveMenuCategoryRequest`, `MenuCategoryController`,
  `MenuCategoryFormController` (refuses an update that drops a current detail or names
  another category's), pages `menu-categories/{index,show,form}.tsx`.
- Promotion `[ESB-049]`/`[ESB-050]`: `PromotionSource` / `PromotionClient`, `PromotionMapper`,
  canonical `Promotion`, `PromotionPage` (gateway paging), `PromotionQuery`, `PromotionType`
  (fields + rules per type), `PromotionDraft`, `PromotionWrites`, `ListPromotionsRequest`,
  `CreatePromotionRequest`, `PromotionController`, `PromotionFormController`, pages
  `promotions/{index,form}.tsx`.
- Lookups: `menu-categories`, `menu-category-details`, `pos-menus` (FnB backend, paged by
  the ESB, searched per page in the gateway). Component `LookupChips` (multi-pick).
- Permissions `menu-categories.manage`, `promotions.manage` (Super Admin only); audit
  `menu-category.*`, `promotion.*`. Sidebar group "POS".

**Tersisa / blocked**

- `[!]` business: menu source (Core vs OMS) before Menu S3 (§6.2); Notes (§6.4) not built.
- `[!]` vendor: promotion update / deactivate; menu category fields absent from the list
  (ESO aliases, image, theme option); lookups for ESB Order payment methods, visit
  purposes, employee groups.
- Next: P16 (UI-3 navigation + UI-4 dashboard).

**Assumptions / TBD**

- Promotion booleans sent as "Yes"/"No", `applyTo` as its label, `visitPurposeID` as
  integers (`[ESB-050]`).
- Menu category update omits fields the list does not return; a detail cannot be
  removed from the gateway (`[ESB-048]`).
- Promotion list's 401 (`code: 0`) is classified as unknown, not authentication
  (ADR-027).
- `CreatePromotionRequest` is one FormRequest choosing rules per type from
  `PromotionType`, not five classes as TODO §6.5 first suggested.

**Checks dijalankan (P15)**

- `php artisan test` — **pass**, 1625 passed, 26 skipped (unchanged skips); 1651 tests, 8964
  assertions. (JSON reporter "passed"; shell exit code 1, as in P12–P14 — not
  investigated.)
- `npm run test:ui` — pass, 48 files, 277 tests. `vp check`, `tsc --noEmit`, `npm run build`,
  `pint --test` — pass. `phpstan` — only the 2 pre-existing errors in
  `app/Services/EsbConnectionInspector.php` (4 new ones found during P15 were fixed).
- Frontend page tests were written just before their pages (they failed on the missing
  module), not run RED separately against a stub.
- Not run against a real ESB / OMS; not checked in a browser.


## Update 2026-10-21 — UI-3 navigation + UI-4 dashboard (`TODO-modules.md` P16)

**Selesai**

- Menu in one place: `resources/js/lib/navigation.ts` (`mainNavigation`,
  `visibleNavigation`, `flattenNavigation`, `documentTargets`), used by the sidebar, the
  command palette and the breadcrumbs. New "System" group (integration logs, endpoint
  catalog, ESB connections, users); every group has an icon.
- Sidebar groups (`nav-main.tsx`) remember open / closed in `localStorage`
  (`nav-groups`, wrapped in try/catch) and always open when the current page — including
  a detail / edit page — lives inside them.
- Command palette (`components/command-palette.tsx`): Ctrl+K / ⌘K or the header button;
  jumps to any page the person may open, or opens a typed document number in each module
  that reads by number (12 targets, `esb.invoke`). Only one-segment numbers with a digit
  (`[A-Za-z0-9][A-Za-z0-9._-]*`) are put in a URL. Built on the existing Radix Dialog with
  its own combobox/listbox — no new dependency, no ADR.
- Breadcrumbs (`lib/breadcrumbs.ts`, wired in `app-sidebar-header.tsx`): derived from the
  URL and the menu for every page inside it (module → number → New / Edit / Import;
  `temp` → "Proposed prices"). The static `.layout = { breadcrumbs }` blocks on 52 pages
  were removed (now dead). Pages outside the menu keep their own (settings) or set them
  with `setLayoutProps` (`imports/create.tsx`, trail from its `listUrl`).
- Dashboard: deferred `pendingApprovals` prop (`App\Services\PendingApprovals`,
  `Inertia::defer`, group `approvals`): one 1-row read per module with the documented
  status 38 filter — disbursements, memorial journals, item journals, proposed prices —
  only for modules the person approves and only with `esb.invoke`; a failing read gives
  `count: null` ("Unknown"). `IntegrationMetrics::byFamily()` adds `lastOutcome` /
  `lastCallAt` per family ("ESB connection status" card). Shortcuts card (New purchase
  request / GTR / disbursement / memorial journal, integration logs, ESB connections),
  gated by permission. Cards are `<section aria-labelledby>` regions.
- Test setup: `matchMedia` stub in `resources/js/test/setup.ts` (sidebar in tests).

**Tersisa**

- Purchasing documents (PR/PO/PI/SP), GTR/GD/GR/ST are not in "Waiting for approval":
  their lists take no status filter or document no waiting status (`[!]` vendor, §9
  `/common/status/mapping`).
- No grafik on the dashboard (none needed yet; use the `dataviz` skill when added).
- Next: P17 (UI-5 responsive/a11y + UI-6 migration of old pages).

**Known issues**

- `phpstan` — still only the 2 pre-existing errors in
  `app/Services/EsbConnectionInspector.php` (untouched).
- A detail page's crumb shows the raw path segment, so id-routed pages (units, products,
  categories) show the numeric id, not the name.

**Assumptions / TBD**

- "Waiting for approval" = status 38 only; New (1) documents that can also be authorized
  are not counted.
- Command palette does not check a number exists; the module's page answers 404.

**Checks dijalankan (P16)**

- `php artisan test` — pass, 1631 passed, 26 skipped (1657 tests, 9103 assertions).
- `npm run test:ui` — pass, 53 files, 307 tests. `vp check`, `tsc --noEmit`,
  `npm run build`, `pint --test` — pass. `phpstan` — 2 pre-existing errors only.
- RED run first for all new PHP and UI tests (failed on missing props / modules).
- Not checked in a browser; pending-approval counts not run against a real ESB.

## Update 2026-10-21 — UI-5 responsive / accessibility + UI-6 page migration (`TODO-modules.md` P17)

**Selesai**

- `DataTable`: below 640px each row is a card (header `max-sm:sr-only`, cells show
  `data-label` from the header or the new column `label`, explicit table roles).
- Touch targets (`pointer-coarse:`): `Button` sizes ≥ 44px, `Input` 44px tall,
  `ChipRemoveButton` (new, used by `FilterBar` and `LookupChips`) widens its hit area with a
  pseudo-element.
- `Heading` takes `level`; `PageHeader` renders `h1`. Global focus outline (`--foreground`,
  not the light `--ring`, which is under 3:1 on white) for links / `[tabindex]` in
  `resources/css/app.css`. Icon buttons in `app-header.tsx` named; Users role select named
  per row.
- Starter-kit palette colours replaced by tokens (`input-error`, `delete-user`, auth status
  messages → `text-success`, `user-info`, `nav-footer`, `appearance-tabs`, `app-header`,
  `auth-split-layout`).
- `resources/js/test/accessibility-audit.test.tsx`: whole-frontend checks (icon buttons
  named, every app page has `PageHeader`/`RecordForm`/`ReferenceData*`, no raw palette
  colours outside `components/ui`, touch target classes).
- Shared: `hooks/use-filter-form.ts` (fields from the applied filters, chips, remove,
  reset, `keep`), `components/select-filter-field.tsx` + `active-status-field.tsx`,
  `lib/pagination.ts` (`fromPaginator` for Laravel paginators).
- UI-6 list pages rebuilt on PageHeader / FilterBar / DataTable / ListPagination /
  StatusBadge: purchase requests, purchase invoices, simple purchases, products, menus,
  master menus, bills of material, purposes, document templates, document template imports,
  sales pushes, integration logs, endpoints, users. Show / form / import pages of these
  modules, `esb-connections` and `dashboard` moved to `PageHeader`
  (`pages/shared-list-pages.test.tsx` pins the list pages).
- Test setup: jsdom stubs for `hasPointerCapture` / `scrollIntoView` (Radix Select).

**Tersisa**

- Show pages of PR / PI / SP keep their page-local decision and delete controls (not
  `ApprovalActions`); their line tables are still `ui/table` (no card layout).
- `DetailLayout` tabs and the structured unconfirmed-write banner (UI-2 `[~]`) unchanged.
- Not checked in a real browser, on a touch device or with a screen reader.

**Known issues**

- `phpstan` — still only the 2 pre-existing errors in `app/Services/EsbConnectionInspector.php`.

**Assumptions / TBD**

- Visible changes accepted as "no behaviour change": secondary filters moved behind "More
  filters" with chips; list rows click through to the detail; `Active`/`Inactive` and ERP
  statuses coloured by `StatusBadge`. Gateway-owned states (sales push, log outcome) keep
  their own `Badge` variants.

**Checks dijalankan (P17)**

- `php artisan test` — pass, 1631 passed, 26 skipped (1657 tests, 9103 assertions).
- `npm run test:ui` — pass, 60 files, 346 tests. `vp check`, `tsc --noEmit`,
  `npm run build`, `pint --test` — pass. `phpstan` — 2 pre-existing errors only.
- RED first for the new component / hook / audit / page tests.

## Update 2026-10-22 — Unblocked leftovers: unconfirmed-write banner, menu extras, npm audit (`TODO-modules.md` P18)

**Selesai**

- Checklist tidy in `TODO-modules.md`: §1 "UI-1 dan UI-2 dulu" and §2.7 `coa.manage`
  ticked (both already true in code); a merged §9 line split.
- `UnconfirmedWriteNotice` wired. `HandlesDocumentWrites::flashUnconfirmedWrite()` flashes
  `unconfirmedWrite` (`action`, `reference`) instead of a warning toast when an unconfirmed
  decision / transition / upload lands on the detail page;
  `components/unconfirmed-write-banner.tsx` renders it in both app layouts (dismissible,
  reappears for a newer reference). Unconfirmed delete and consuming authorize (temp
  pricelist) still toast — they land on the list. Module feature tests now assert
  `inertia.flash_data.unconfirmedWrite.reference`.
- Menu extras read-only: `GET /master-menus/extras` (`MasterMenuController::extras`,
  `pages/master-menus/extras.tsx`, nav "Menu extras" under POS). Flattens the extras of one
  Get Menu page (`[ESB-013]`); paging and the `menuCode` filter are the menu list's.
- npm, lockfile only: `concurrently` 10.0.6 (`shell-quote` 1.12.0), `vite` 8.3.4,
  `source-map-js` 1.2.2. Vite 8.3.5 skipped on purpose (published that day; used
  `npm update vite --before=2026-10-09`).

**Tersisa**

- `tinypool` critical advisory via `vite-plus` 0.3.0 — fix needs `vite-plus` 1.x (major,
  ADR-024 revision). `@babel/core` 8.0.0-rc.4 (low) via `@rolldown/plugin-babel`.
- Purchase Request decisions still use a toast for unconfirmed writes (not migrated to
  `DocumentWrites`; audit-shape decision pending, `TODO-modules.md` §1).
- `DetailLayout` tabs (needs `@radix-ui/react-tabs` ADR). Playwright smoke test (optional).

**Known issues**

- Blocked (local environment): npm 10.8.2 (Node 20.19) crashes with
  `Cannot read properties of null (reading 'edgesOut')` in arborist `#loadPeerSet` on
  `npm install <pkg>` and `npm audit fix`; `npm update` works. Upgrading local Node to 22
  is the expected fix — not done (developer machine).
- `phpstan` — pre-existing errors only (see P17 entry).

**Assumptions / TBD**

- Banner wording is the component's ("check the status below"), so it is only flashed for
  redirects to a detail page.
- Menu extras page is paged by menu, not by extra: there is no extra endpoint (`[!]` in
  `TODO-modules.md` §6.3).

**Checks dijalankan (P18)**

- RED first: `HandlesDocumentWritesTest` (3 new, 1 changed), `MasterMenuExtrasTest`,
  `unconfirmed-write-banner.test.tsx`, `master-menus/extras.test.tsx`.
- `npm run test:ui` — pass, 62 files, 353 tests (after the vite 8.3.4 update).
  `vp check`, `tsc --noEmit`, `npm run build` — pass.
- `php artisan test` — pass, 1639 passed, 26 skipped (1665 tests, 9160 assertions). `pint --test` — pass. `phpstan` — 2 pre-existing errors only (`EsbConnectionInspector.php`).

## Update 2026-10-22 — vite-plus 1.1.0 on Node 22 (ADR-028), Radix Tabs + `DetailTabs` (ADR-029) (`TODO-modules.md` P19)

**Selesai**

- New ADRs: **ADR-028** (vite-plus 1.1.0, `vite` aliased to
  `@voidzero-dev/vite-plus-core@1.1.0` as direct dependency and in `overrides`, `vitest`
  overridden to 5.0.3, Node `^22.18` minimum; amends ADR-024) and **ADR-029**
  (`@radix-ui/react-tabs` ^1.1.22 for detail page sections).
- Local Node is 22.23.4 / npm 10.9.9 (developer upgrade). `tinypool` 2.2.0, `oxfmt`
  0.72.0, `@babel/core` 8.0.7: npm audit critical / high / low are gone.
- `components/ui/tabs.tsx`, `components/detail-tabs.tsx` (`DetailTabs`: named tab list,
  optional count per tab). `pages/master-menus/show.tsx`: General above, Prices / Package /
  Extras / Related menus as tabs. Same for `bills-of-material/show` (Materials / Other
  costs / Replacements) and `suppliers/show` (Contacts / Bank accounts / Supplier product
  codes).
- `jsdom` 30.1.2 and `@testing-library/jest-dom` 7.0.1 (exact pins; noted in ADR-028).
- Lockfile: only `vite`, `vite-plus`, `@radix-ui/react-tabs` (+ its six exact-pinned
  internals) and transitive fixes changed among direct deps; normalized by npm 10.9.

**Tersisa**

- 5 moderate advisories: Vitest < 5.0.5 servers misapply `server.fs.deny` (UI / browser
  mode only — not used). Fix is vite-plus 1.3.0; raise it after 2026-10-30.
- Document detail pages (PO, inventory, …) stay without tabs: one line table each.

**Known issues**

- Fixed in this phase: `config/inertia.php` hard-coded SSR on, so a local
  `bootstrap/ssr/` (from `npm run build:ssr`) made every Inertia render POST to the SSR
  server inside PHPUnit (62 failures). Now `env('INERTIA_SSR_ENABLED', true)`, `false` in
  `phpunit.xml`, pinned by `tests/Feature/Hardening/InertiaSsrInTestsTest.php`.
- npm 10.9 still crashes (`edgesOut`, arborist `#loadPeerSet`) when an install must
  re-resolve the vite-plus peer set; ADR-028 records the `npx npm@11.21.0 … --before=`
  workaround. Plain `npm install` on the committed lockfile works (CI path).
- `phpstan` — pre-existing errors only.

**Assumptions / TBD**

- Two-week minimum age for new toolchain releases (why 1.1.0, not 1.3.0; tabs 1.1.22, not
  1.2.x) — recorded in ADR-028 / ADR-029.
- The selected tab is not kept in the URL (ADR-029).

**Checks dijalankan (P19)**

- RED first: `detail-tabs.test.tsx`, `pages/master-menus/show.test.tsx`,
  `pages/bills-of-material/show.test.tsx`, `pages/suppliers/show.test.tsx`,
  `InertiaSsrInTestsTest`.
- `npm run test:ui` — pass, 66 files, 369 tests (Vitest 5.0.3, jsdom 30.1.2). `vp check`, `tsc --noEmit`,
  `npm run build`, `npm run build:ssr` — pass. `npm install` (npm 10.9.9) on the final
  lockfile — pass, tree unchanged. `npm audit` — 5 moderate, 0 critical/high/low.
- `php artisan test` — pass, 1641 passed, 26 skipped (1667 tests, 9163 assertions). `pint --test` — pass. `phpstan` — 2 pre-existing errors only.

## Update 2026-10-22 — Business decisions + purchase request on `DocumentWrites` (`TODO-modules.md` P20)

**Selesai**

- Business answers to `TODO-modules.md` §9 recorded (2026-10-22): menus Core + OMS in one
  module (tabs), every export as gateway CSV, supplier bank account shown in full,
  `.approve` / `.manage` Super Admin only, GTR finish/reopen `.manage`, maker may
  authorize, Notes not needed, UI English, neutral palette. The blocked `[!]` items they
  unblock became `[ ]` tasks.
- ESB questions for the vendor: `docs/esb/open-questions.md` (priority A/B/C).
- `PurchaseRequests\PurchaseRequestDocument::approvable()`; `DecidePurchaseRequest` and
  `DeletePurchaseRequest` go through `DocumentWrites` (lock key unchanged,
  `purchase-request-write:{number}`). `PurchaseRequestLocks::document()` delegates to it.
- Audit: an unconfirmed authorize/reject is now `purchase-request.write-unconfirmed` with
  `operation`; `AuditAction::PurchaseRequestDecisionUnconfirmed` removed. Old rows keep
  `purchase-request.decision-unconfirmed` / `decision` (noted on the enum case and in
  docs/05, docs/06).
- Controllers use `HandlesDocumentWrites` (`decisionOutcome`, `deleteOutcome`): an
  unconfirmed decision shows the banner, not a toast.
- `pages/purchase-requests/show.tsx` uses `ApprovalActions` (no reject reason — the ESB
  takes none).

**Tersisa**

- PI / SP detail pages still have local approval controls.
- Tasks from the decisions: menu module merge (ADR first), gateway CSV export (ADR),
  unmask bank accounts (supplier, disbursement), English UI string sweep.

**Known issues**

- `app:check-production-readiness` fails locally: an `esb_connections` row points the
  `core` connection at production ESB while `APP_ENV=local`. Environment, not code.
- `phpstan` — 2 pre-existing errors only (`EsbConnectionInspector`).

**Checks dijalankan (P20)**

- RED first: `PurchaseRequestDecisionTest` (2 unconfirmed tests), `pages/purchase-requests/show.test.tsx`.
- `vp check`, `tsc --noEmit`, `npm run test:ui` — pass, 67 files, 374 tests.
- `php artisan test` — pass, 1641 passed, 26 skipped. `pint` — pass.

## Update 2026-10-22 — Unblocked work: P21–P25 (`TODO-modules.md` P21–P25, ADR-030, ADR-031)

**Selesai**

- P21: supplier and disbursement bank account numbers shown in full (business decision):
  `SupplierBankAccount::$accountNumber`, `Disbursement::$bankAccountNumber`; masking removed
  from `ReadsEsbValues` (`accountNumber()`). The integration log stores no bodies.
- P22: purchase invoice and simple purchase detail pages use `ApprovalActions` (SP reject
  reason required, max 500; PI none). Page tests added.
- P23: UI string sweep — nothing to change (already English; `StatusBadge` Indonesian
  keywords match ERP status text on purpose).
- P24 (ADR-030): one menu list `/menus?source=core|oms`; `ListMenusRequest` validates per
  source; `/master-menus` → 301 to the OMS tab; OMS detail / extras keep their URLs and the
  detail names its own breadcrumb; nav entry "Master menu" removed;
  `pages/master-menus/index.tsx` deleted.
- P25 (ADR-031): CSV exports built by the gateway for 12 lists — `GET /<list>/export`
  (`ListExportController`, `App\Exports\CsvExport` / `ListColumns` / `PagedQuery`), audit
  `list.exported`, `ExportCsvButton` on each list page. Reads every page before writing,
  stops on the row count, max 5,000 rows; ledger and COA read once.
- OMS create/update menu checked against the vendor's `api_data.json`: body documented,
  but required fields cannot be read back from `get-menu` → stays `[!]`; questions added
  to `docs/esb/open-questions.md` (5.1, 5.1a).

**Tersisa**

- Everything else open in `TODO-modules.md` waits for ESB (`docs/esb/open-questions.md`)
  or is optional (Playwright smoke test, dashboard chart, manual device / screen-reader
  checks).
- vite-plus 1.3.0 after 2026-10-30 (moderate advisory).

**Known issues**

- Local `app:check-production-readiness` fails: an `esb_connections` row points `core` at
  production ESB with `APP_ENV=local`. Environment, not code.
- `phpstan` — 2 pre-existing errors only (`EsbConnectionInspector`).

**Assumptions / TBD**

- Disbursement bank account = the payee supplier's account, so the supplier decision
  applies to it too.
- Exports use the gateway's canonical fields, not the ERP's Excel layout; not re-importable.

**Checks dijalankan (P21–P25)**

- RED first for each phase (mapper/feature tests P21; page tests P22; `MenuTest` /
  `MasterMenuTest` / `menus/index.test.tsx` P24; `CsvExportTest`, `ListExportTest`,
  `export-csv-button.test.tsx`, `list-exports.test.tsx` P25). Four older tests that pinned
  "no /export route" were updated for ADR-031.
- `php artisan test` — pass, 1670 passed, 26 skipped (1696). `vp test` — pass, 72 files,
  399 tests. `vp check`, `tsc --noEmit`, `pint --test` — pass. `phpstan` — 2 pre-existing.

## Update 2026-11-10 — Closing recaps from sync-api Maharasa: design only (ADR-032)

**Selesai (documentation only, no code)**

- Reviewed the sender's documents: `docs/spesifikasi-penerima-kirim-closing.md` and
  `docs/usulan-kontrak-kirim-closing.md` (revision 2).
- Recorded the owner's decisions as **ADR-032**:
  - The gateway holds each recap first.
  - The operator prepares and sends one Push Sales transaction (`totalSold`) per recap.
  - Waste, adjustment and compensation become one item journal per purpose. Their lines
    are raw materials, from a BOM the operator picks per menu, expanded one level.
  - A revision deletes the earlier item journals in the ESB, then creates new ones.
  - Outlet, menu and purpose are mapped in the gateway. `pos_only` items are keyed by
    `productCode`.
- Drafted the reply to the sender, `docs/balasan-kontrak-kirim-closing.md`, which asks
  for contract revision 3:
  - prices, taxes and payment;
  - two distinct `409` reasons;
  - answers to questions about double counting, colorplate price and clearing a recap.

**P26 done (TDD), same day:** the receiving side is built.
- `POST /api/v1/closing-totals` → `ClosingTotalsController`, `ReceiveClosingTotalsRequest`,
  `ReceiveClosingRecap` / `ClosingReceipt`.
- Tables `closing_submissions`, `closing_recaps`, `closing_recap_items`.
- API client scopes: an `api_clients.scopes` column, `api-client:create --scope`,
  `api-client:<scope>` middleware.
- A `closing-totals-api` limiter, whose `429` carries `Retry-After`.
- Tests: `tests/Feature/ClosingRecaps/ClosingTotalsApiTest.php` (30) and
  `ApiClientCommandTest` (+4).
- Full suite: 1706 passed, 26 skipped. Pint passes. PHPStan shows only the 2 findings
  that were already there.

**Next (TDD, one phase at a time; P27–P29 in `TODO-modules.md`)**

1. ~~The receiving endpoint and the holding tables.~~ Done (P26).
2. ~~The recap screen, plus the outlet, menu/BOM and purpose mapping screens.~~ Done
   (P27, see below).
3. ~~Item journal preparation and send.~~ Done (P28, see below), with **TBD
   assumptions**. Still to do on staging: read real BOMs to confirm the quantity basis,
   and try deleting an authorized item journal.
4. ~~Push Sales preparation.~~ Done (P29, see below), against **our own revision 3
   proposal**, which the sender has not confirmed.

**Open:** see ADR-032 **Open**.

**P27 done (TDD), same day:** the recap and mapping screens.
- `/closing-recaps` (list, detail) uses `ClosingRecapController`. Readiness comes from
  `ClosingMappingSet::missingFor()`, which loads every mapping once.
- `/closing-mappings/{outlets,items,purposes}` uses `ClosingMappingController` and the
  `SaveClosingMapping` action. Audit actions: `closing-mapping.saved` / `.deleted`.
- Tables: `closing_outlet_mappings`, `closing_item_mappings`, `closing_purpose_mappings`.
- Permissions: `closing-recaps.view` (IT Admin, Integration Operator) and
  `closing-mappings.manage` (Integration Operator).
- A new lookup, `bills-of-material` (`GET /product/bom`, active, searched by name), for
  the BOM picker.
- Pages: `closing-recaps/{index,show}` and `closing-mappings/{outlets,items,purposes}`,
  with sidebar entries under Sales.
- Picker labels (branch, location, menu, BOM, purpose) are stored as the browser sent
  them, for display only. P28 must read the ERP again before writing anything.
- Tests: `ClosingRecapScreenTest` (9), `ClosingMappingTest` (16), `LookupTest` (+1), and
  `pages/closing-recaps/closing.test.tsx` (8).
- Checks:
  - PHP suite: 1731 passed, 26 skipped. `vp test`: 73 files, 408 tests pass.
  - `vp check` and `tsc` pass. Pint passes. PHPStan shows only the 2 findings that were
    already there.

**P28 done (TDD for the backend), same day:** item journals from closing recaps.
- `PrepareClosingItemJournals`:
  - It needs every mapping and no journal with an unknown outcome.
  - It reads each BOM from the ERP and expands one level, one journal per kind.
  - It sums lines per product detail, keeps a breakdown of the BOM as read, and
    supersedes unsent drafts.
  - It refuses a version that already has a journal in the ERP.
- `SendClosingItemJournals`, one send per recap at a time:
  - It first deletes the journals of earlier versions. An unknown delete is checked with
    a GET. A refused or unknown delete stops before anything is created.
  - It then creates each prepared or failed journal with one attempt. A refusal is
    `failed`; an unknown outcome is `unconfirmed` and blocks the recap.
- `ResolveClosingItemJournal`: the operator settles an unknown create or delete after
  checking the ERP.
- Routes `closing-recaps.prepare`, `closing-recaps.send` and
  `closing-item-journals.resolve` need `throttle:esb`, `esb.invoke` and
  `closing-recaps.process`.
- New: table `closing_item_journals`, recap statuses `prepared` / `sent` / `attention` /
  `revised`, and `App\Support\Decimal`.
- UI: an "Item journals" section on the recap detail (`components/closing-item-journals.tsx`)
  with Prepare, Send to ERP and Settle.
- **TBD assumptions** (ADR-032 Open):
  - A BOM line `qty` is per one menu unit, in the stock unit
    (`PrepareClosingItemJournals::perUnit()`).
  - Quantities are rounded to 4 decimals.
  - Whether the ERP deletes an authorized journal is unknown.
- Tests: `ClosingItemJournalTest` (17); the closing page tests, now 13. The page tests
  were written after the component, not before.
- Checks:
  - PHP suite: 1748 passed, 26 skipped. `vp test`: 73 files, 413 tests pass.
  - `vp check` and `tsc` pass. Pint passes. PHPStan shows only the 2 findings that were
    already there.

**P29 done (TDD for the backend), same day:** Push Sales from closing recaps, built
against **our own contract revision 3 proposal** (TBD, not yet confirmed by sync-api).
- Receiving: optional `sales`, `payments` and `items[].prices`.
  - Sales and payments must come together.
  - With sales data, every item sold has price lines that add up to `totalSold`.
  - Revision 2 recaps are still accepted.
- `PrepareClosingSalesPush` builds one Push Sales V2 body per recap.
  - `salesNum` is `CL` + branch code + `YYYYMMDD`. Each price line becomes one menu line.
  - The sender's totals and payments are forwarded as given.
  - It needs only the outlet and menu mappings, and supersedes an unsent draft.
- `SendClosingSalesPush` hands the body to `sales_pushes` with no API client and
  queues `PushSalesData` (ADR-022). A revision is pushed again under the same `salesNum`.
- New: table `closing_sales_pushes`, JSON columns `closing_recaps.sales` / `payments`
  and `closing_recap_items.prices`, routes `closing-recaps.sales.prepare` / `.send`,
  audit actions `closing-sales.prepared` / `.sent`, and a "Sales" section
  (`components/closing-sales-push.tsx`).
- **TBD constants** on `PrepareClosingSalesPush`: time `23:59:59`, `createdBy`
  `CLOSING`, `statusID` 8 / 13, `billNum` = `salesNum`.
- Tests: `ClosingSalesPushTest` (13), `ClosingTotalsApiTest` (+6), and the closing page
  tests (now 16; the page tests were written after the component).
- Checks:
  - PHP suite: 1766 passed, 26 skipped. `vp test`: 73 files, 416 tests pass.
  - `vp check` and `tsc` pass. Pint passes. PHPStan shows only the 2 findings that were
    already there.

## Update 2026-11-17 — P30: closing contract revision 3 as sync-api proposed it (ADR-032)

**Selesai** (TDD: backend tests run red first, then made green)
- Receiving (`ReceiveClosingTotalsRequest`, `ReceiveClosingRecap`): `sales` is a list,
  one element per `visitPurposeName` (unique after `UPPER(TRIM())`), each with its own
  `payments` (present, may be `[]`). Every `items[].prices[]` names a visit purpose
  that is in `sales`. `items` and `sales` may be empty (an emptied recap). Only
  `paymentMethod`, `paymentAmount`, `fullPaymentAmount` and `notes` are kept; `coaNo`
  and `merchantDiscountRate` from the sender are dropped.
- Migration `2026_11_17_090000_move_closing_payments_into_sales`: drops
  `closing_recaps.payments`; adds `closing_sales_pushes.visit_purpose_name` / `slot`;
  creates `closing_payment_mappings`.
- `PrepareClosingSalesPush` builds one Push Sales body per visit purpose. `salesNum` =
  `CL` + branch + `YYMMDD` + slot digit (fixed per recap and purpose; max 9). Menu lines
  are filtered by `prices[].visitPurposeName`. `coaNo` / MDR come from the payment
  mapping. `SendClosingSalesPush` queues every prepared draft of the current version.
- `ClosingMappingSet::salesMissingFor()`: outlet, item menus, `sales-payments` (sync-api
  sent no payments yet), `payment-method` (no ERP account). Item journals ignore these.
- Payment method mapping: `ClosingPaymentMapping`, `SaveClosingPaymentMappingRequest`,
  routes `closing-mappings.payments` / `.update` / `.destroy`, page
  `closing-mappings/payments.tsx` (COA picker + MDR), nav link.
- Recap detail: `sales.purposes`, `sales.missing`, `sales.drafts[]`, `sales.dropped`
  (purposes sent before, gone from the current version). Shared `closing-gap-list.tsx`.
- Item journals: a prepared version with no journals of its own still sends and only
  deletes the earlier ones (`ClosingRecap::hasJournalsToClear()`). Before, an emptied
  revision could never remove them.
- ADR-032 updated (Decision, Consequences, Open); note added to
  `docs/spesifikasi-penerima-kirim-closing.md`; `TODO-modules.md` P30.

**Tersisa**
- A reply to sync-api answering their open points (status letter §3): empty recap and
  `sales: []` are now accepted; `coaNo` / MDR are mapped in the gateway. The
  `visitPurposeName` list, the `OtherIncome` field, `paymentAmount` vs
  `fullPaymentAmount`, and cashier rounding need business/ESB answers.
- Endpoint URL and token for sync-api's test environment.

**Known issues**
- A visit purpose sent to the ESB and gone from a later revision stays there: Push Sales
  has no delete. The screen only warns (`sales.dropped`).

**Assumptions / TBD**
- Push Sales refuses a transaction without payments, so sales wait for payments —
  `ClosingMappingSet::salesMissingFor()`, ADR-032 Open.
- `SALEMODE n` visit purpose names from sync-api are forwarded as given until the
  official list exists.

**Checks dijalankan**
- `php artisan test`: 1808 tests, 1782 passed, the rest skipped.
- `vp test`: 73 files, 422 tests pass. The 9 new closing page tests were shown failing
  against the P29 sales component and an empty payments page, then pass. Two more cover
  removing a payment mapping and showing server validation errors.
- `vp check` pass (after `--fix` formatting), `tsc --noEmit` pass, Pint pass,
  `npm run build` pass.
- PHPStan: 0 errors. The 2 earlier findings in `app/Services/EsbConnectionInspector.php`
  (redundant `?->` before `??`) are fixed; `EsbConnection*` tests pass.
- Not run: `php artisan migrate` on the local PostgreSQL. Every ADR-032 migration
  (`2026_11_10_0900*`, `2026_11_17_090000`) is still pending there.

## Update 2026-11-17 — P31: Branch (ESB Core, read-only) + Visit Purpose (gateway master)

**Selesai**
- Branch S1 `[ESB-051]`: `BranchSource` / `BranchClient` / `BranchMapper`, canonical
  `BranchSummary` / `BranchDetail` / `BranchPage` / `BranchQuery` (the existing
  `Domain\Canonical\Branch` for the PR picker is untouched). List reads `GET /branch`
  whole (`flagIncludeNotActive=1`, or `flagActive` when filtered) and searches name/code
  and pages in the gateway; detail `GET /branch/{id}` without image URLs. Routes
  `branches.index` / `branches.show` (`esb.invoke`), pages `branches/index|show.tsx`,
  nav Master data → Branches.
- Visit Purpose `[ESB-052]` as a gateway master (user decision 2026-11-17: the ESB list
  needs the POS backend Basic-auth credential, like `[ESB-028]`). Table
  `visit_purposes` (migration `2026_11_17_100000`), `VisitPurpose` model (key =
  `ClosingRecap::purposeKey`), `SaveVisitPurpose` action with audit
  `visit-purpose.saved` / `.deleted`, `VisitPurposeController`, routes
  `visit-purposes.*` (see `closing-recaps.view`, change `closing-mappings.manage`), page
  `visit-purposes/index.tsx` (recaps per purpose + names from recaps not registered),
  nav POS → Visit purposes.
- Docs: `docs/05-api-integration.md` `[ESB-051]` / `[ESB-052]`, `TODO-modules.md` §2.11,
  §2.12, P31, `docs/esb/open-questions.md` §5 + Branch.

**Tersisa / TBD**
- `POST /api/v1/closing-totals` does not yet check `visitPurposeName` against the list:
  a business decision (it changes the sync-api contract).
- Branch: `/branch/list` row shape, `flagActive=0` semantics, names for type / brand /
  timezone ids — asked in `open-questions.md`.
- Not run: `php artisan migrate` locally (`2026_11_17_100000` pending with the others).

**Checks dijalankan**
- New tests shown failing first (missing routes/classes), then pass: `BranchTest` (10),
  `BranchMapperTest` (6), `VisitPurposeTest` (9), navigation test (1).
- `php artisan test`: 1833 tests, 1807 passed, the rest skipped, 0 failures.
- `vp test`: 423 pass. `vp check` pass (after `--fix`), `tsc --noEmit` pass, Pint pass,
  PHPStan 0 errors, `npm run build` pass.

## Update 2026-11-19 — Docker Compose deployment on the VPS (ADR-033, `TODO-deploy.md`)

**Selesai**
- Owner decisions recorded as **ADR-033**: Docker Compose on one VPS, images built on
  the VPS; existing PostgreSQL container `maharasa-postgres` on network
  `posgresql_default`; new Redis in this compose; TLS at the existing Nginx Proxy
  Manager, domain `esbgate.maharasa.id`; `ESB_ENV=production` (no staging); **only two
  containers** (a six-container first draft was turned down for container count).
- `Dockerfile` (target `app`: PHP 8.4 FPM + nginx + supervisor; the first VPS build
  on 8.3 failed — `composer.lock` has Symfony 8.1, PHP >= 8.4.1), `docker-compose.yml`
  (`app`, `redis`), `docker/supervisord.conf` (nginx, php-fpm, `queue:work`,
  `schedule:work`), `docker/entrypoint.sh` (caches, readiness check, `migrate --force`,
  then supervisord; artisan as `www-data`), `docker/php/`, `docker/nginx/default.conf`,
  `.dockerignore` (keeps `docs/esb/` for the seeder), `.env.production.example`.
- Trade-off recorded in ADR-033: a redeploy is downtime and waits up to ~31 minutes
  for a running import; `app` must never be scaled; manual artisan needs
  `docker compose exec -u www-data`.
- `bootstrap/app.php`: `trustProxies(at: '*')` for `X-Forwarded-For` and
  `X-Forwarded-Proto` only (Host not trusted). Test
  `tests/Feature/Hardening/TrustedProxiesTest.php`. The Docker nginx forwards only the
  right-most `X-Forwarded-For` entry, because Symfony reads the left-most.
- Production env sets `REDIS_QUEUE_RETRY_AFTER=1860`: the default 90 s is shorter than
  the 1800 s document template import jobs.
- `docs/13-deployment.md`: new "Docker Compose deployment" section, requirements table,
  env list, TBD list.

**Tersisa / TBD**
- The image build has never run (no Docker on the development machine). First build
  on the VPS: `TODO-deploy.md` §2.7, §5, §6.
- NPM network name (`PROXY_NETWORK`), DB user/database creation, ESB production
  credential, `APP_KEY` backup, backup schedule (`TODO-deploy.md` §0, §4, §7).

**Checks dijalankan**
- `TrustedProxiesTest` shown failing first (4 red; then the Host test red on its own),
  then passing.
- `composer ci:check`: `vp check` pass (after `--fix` reformatted
  `docker-compose.yml`; parsed YAML identical), `tsc --noEmit` pass, `vp test` 423
  pass. **`app:check-production-readiness` FAILS locally**: the local database has an
  `esb_connections` row pointing `core` at the production ESB
  (`https://services.esb.co.id/core`) while `APP_ENV=local`. Data not changed — the
  owner decides.
- Remaining `@test` steps run by hand: Pint pass, PHPStan 0 errors, `php artisan
  test` 1837 tests, 1811 passed, 26 skipped, 0 failures — but PHPUnit exits **1**
  on a pre-existing warning: `MasterDataImportTest::kinds` data sets pass 5 arguments
  to `it_needs_the_modules_own_manage_permission` (4 parameters), since `812ccbf`.
  CI fails on it until fixed.

## Update 2026-11-19 — P32: PR Outstanding report (ADR-034, `[ESB-053]`)

**Selesai**
- `GET /pr-outstanding` (menu Purchase → "PR outstanding", `esb.invoke`) and
  `GET /pr-outstanding/export` (CSV, ADR-031). Four stages: not ordered (request
  monitoring), not received / partially received (open PO lines), not as requested
  (received in full, ≠ `requestQty`); age and overdue days; stage tabs with counts.
- New: `RequestMonitoringSource` / `RequestMonitoringClient` / `RequestMonitoringMapper`,
  `Actions\PurchaseRequests\BuildOutstandingRequestReport` (+ `TooManyOrdersForReport`),
  canonical `UnorderedRequest*`, `Outstanding*`, `OutstandingRequestController`,
  `ListOutstandingRequestsRequest`, page `purchase-requests/outstanding.tsx`.
- Changed: `PurchaseOrderLine` carries `fullyReceived` (`fullReceipt`);
  `PurchaseOrderQuery` takes `statusId` and `purchaseRequestNumber`. Received quantity
  comes from the orders' goods receipts (`InventoryDocumentSource`): a staging run
  showed the PO's `detailQty` equals `convertionQty`, not what was received.
- Earlier in the same session (already committed as `0791f20`): GR/GD lists keep the
  vendor's "Pending" (33) rows without a number.

**Tersisa**
- ESB confirmation of `docs/esb/open-questions.md` §6 (see TBD below).
- Not built: supplier / category filters, ageing buckets beyond the overdue count.

**Known issues**
- Slow: the busiest staging branch over 30 days took ~29 s (≈50 orders, sequential ESB
  calls), close to PHP's 30 s default. Options for the owner: lower `MAX_ORDERS`,
  require a branch, skip the receipts' stock check, or build the report in a job.
- `requestQty` can be in another unit than the order (`qty` 300 / `requestQty` 9000
  seen): "not as requested" may then flag a unit difference.

**Assumptions / TBD**
- `sumQty` = quantity not yet ordered — `UnorderedRequestItem` docblock.
- `requestProcessID` 3 = Transfer (left out) — `UnorderedRequestItem::TRANSFER_PROCESS`.
- Open PO statuses 3, 4 — `BuildOutstandingRequestReport::OPEN_ORDER_STATUSES`.
- Receipts New (1) / Rejected (2) not counted — `UNCOUNTED_RECEIPT_STATUSES`.

**Checks dijalankan**
- TDD: mapper, action, feature and page tests shown red first, then green.
- `php artisan test`: 1862 tests, 1836 passed, 26 skipped, 0 failures (PHPUnit still
  exits 1 on the pre-existing `MasterDataImportTest::kinds` warning). Pint pass.
  PHPStan (`--memory-limit=2G`) 0 errors.
- Live read-only run on ESB staging: without a branch, 30 days → refused (114 open
  orders); branch 1 → 259 items in ~29 s; branch 9 → 121 items in ~15 s.
- `vp test` 74 files / 428 tests pass; `tsc --noEmit` pass; `vp check` pass on the
  changed files; `npm run build` pass (feature tests read `public/build/manifest.json`).
- 2026-11-20 fix: clicking a stage tab gave a 500 — the cached report held objects,
  and `config/cache.php` sets `serializable_classes => false`, so a cache hit came back
  as `__PHP_Incomplete_Class`. The report is now cached as plain arrays
  (`OutstandingRequestItem::fromArray`), under a new key prefix `pr-outstanding:v2:` so
  old entries are never read. The unit test's cache now serializes like the real stores.
- Environment note: Vitest must run from `D:\...` (upper-case drive); from `d:\...` it
  loads modules twice and every suite fails with "failed to find the current suite".

## Update 2026-12-04 — P33: Production → Simple Manufacturing (`[ESB-054]`–`[ESB-057]`)

**Selesai**
- New menu group **Production** → "Simple manufacturing" (`/simple-manufacturing`), ESB
  Core `/production/simple-manufacturing`, standalone module on the Memorial Journal
  pattern:
  - S1: `SimpleManufacturingSource` / `SimpleManufacturingClient` /
    `SimpleManufacturingMapper`, canonical `SimpleManufacturing{,Summary,Item,Page,Query}`,
    `Production\SimpleManufacturingController`, `ListSimpleManufacturingRequest`; detail
    reads the stock check (failure → no warning).
  - S2: `Actions\SimpleManufacturing\{SimpleManufacturings, DecideSimpleManufacturing,
    DeleteSimpleManufacturing}` on `DocumentWrites` (lock `simple-manufacturing-write:{num}`),
    `SimpleManufacturingWriteController`, `DecideSimpleManufacturingRequest` (no reason:
    the vendor's reject takes none).
  - S3: `SimpleManufacturingForms` (GuardedEsbWrite), `SaveSimpleManufacturingRequest`,
    `SimpleManufacturingFormController`, `SimpleManufacturingDraft{,Item}`,
    `SimpleManufacturingType` (1/2), `SimpleManufacturingCosting` (standard/actual). All
    four vendor variants (standard / actual × assembly / disassembly), user decision
    2026-12-04 "build both"; form default from `config('esb.simple_manufacturing.costing')`
    (`ESB_SIMPLE_MANUFACTURING_COSTING`, default `standard`).
  - S4: `MasterDataImport::SimpleManufacturing` → `POST /production/simple-manufacturing/upload`
    on the shared import screen.
- Permissions `simple-manufacturing.approve` / `.manage` (Super Admin only), audit actions
  `simple-manufacturing.{authorized,rejected,deleted,created,updated,write-unconfirmed}`.
- Pages `resources/js/pages/simple-manufacturing/{index,show,form}.tsx` + tests, types
  `resources/js/types/production.ts`, nav group + command-palette target.
- Docs: `[ESB-054]`–`[ESB-057]` in `docs/05-api-integration.md`, `TODO-modules.md` §6A.1 +
  P33 row + commit message, `docs/esb/open-questions.md` §7.

**Tersisa**
- ESB answers to `docs/esb/open-questions.md` §7.
- Not built: dashboard pending-approval tile.
- Added later the same day: list branch filter (branch picker; chip named from a row)
  and CSV export `GET /simple-manufacturing/export` (`ListExportController::simpleManufacturing`,
  `ListColumns::simpleManufacturing`).

**Known issues**
- None found. Not tried against staging: which costing variant the company accepts is
  unknown; the ERP refuses the wrong one with its own message.

**Assumptions / TBD**
- Number shape `[A-Za-z0-9_-]` (vendor example `SM202212310001 - 4`) —
  `SimpleManufacturingController::NUMBER` and the routes.
- One detail per create — `SimpleManufacturingClient::createEntry`.
- Notes go to `additionalInfo` (standard assembly create, every update) / `notes` (other
  creates) — `SimpleManufacturingClient::createDetail`.
- BOM picker not filtered by type (BOM `bomTypeID` meaning differs) — ERP judges.

**Checks dijalankan**
- TDD: mapper, feature (S1/S2/S3/import) and page tests shown red first, then green.
- `php artisan test`: 1912 tests, 1886 passed, 26 skipped, 0 failures. Pint pass, PHPStan 0
  errors.
- `vp test` 76 files / 441 tests pass; `tsc --noEmit` pass; `vp check` pass;
  `npm run build` pass.

## Update 2026-12-04 — P34: Sales → Simple Sales (`[ESB-058]`–`[ESB-061]`)

**Selesai**
- New item "Simple sales" (`/simple-sales`) first in the existing **Sales** menu group,
  ESB Core `/sales/simple-product-sales`, on the Simple Manufacturing pattern:
  - S1: `SimpleSaleSource` / `SimpleSaleClient` / `SimpleSaleMapper`, canonical
    `SimpleSale{,Summary,Line,Cost,Vat,Page,Query,Type,Payment}`,
    `Sales\SimpleSaleController`, `ListSimpleSalesRequest`; CSV export
    `GET /simple-sales/export` (`ListExportController::simpleSales`, `ListColumns::simpleSales`).
  - S2: `Actions\SimpleSales\{SimpleSales, DecideSimpleSale, DeleteSimpleSale}` on
    `DocumentWrites` (lock `simple-sale-write:{num}`), `SimpleSaleWriteController`,
    `DecideSimpleSaleRequest` (no reason).
  - S3: `SimpleSaleForms` (GuardedEsbWrite), `SaveSimpleSaleRequest`,
    `SimpleSaleFormController`, `SimpleSaleDraft{,Line,Cost}`. No totals/taxes sent (only
    `taxID`); update reads the sale first and sends back its `simpleProductSalesVat`.
  - S4: `MasterDataImport::SimpleSales` → `POST /sales/simple-product-sales/upload`.
- New lookups `customers` (`GET /customer`, paged), `customer-branches`
  (`GET /customer/list/branch`, needs `customerId` — new `LookupQuery::$customerId`,
  `LookupKind::requiresCustomer()`, `LookupCombobox` prop `customerId`) and
  `sales-representatives` (`GET /sales-representative/list`).
- Permissions `simple-sales.approve` / `.manage` (Super Admin only), audit actions
  `simple-sale.{authorized,rejected,deleted,created,updated,write-unconfirmed}`.
- Pages `resources/js/pages/simple-sales/{index,show,form}.tsx` + tests, types
  `resources/js/types/sales.ts`, nav item + command-palette target.
- Docs: `[ESB-058]`–`[ESB-061]` (+ `[ESB-019]` kinds) in `docs/05-api-integration.md`,
  `docs/06` permissions, `TODO-modules.md` §6B.1 + P34 row + commit message,
  `docs/esb/open-questions.md` §8.

**Tersisa**
- ESB answers to `docs/esb/open-questions.md` §8 (business/vendor, not local).
- Not built: asset images, `/validate` pre-check, editing VAT facility (e-Faktur) data,
  vendor export-csv/xlsx/xml, dashboard tile.

**Known issues**
- None found. Not tried against staging (no writes were sent to ESB).

**Assumptions / TBD**
- ERP computes line totals / VAT / sale total when `total`, `vatTotal` are absent —
  `SimpleSaleClient::body()`.
- `paymentID` 1 = cash, 2 = credit (from the customer master) — `SimpleSalePayment`.
- Delete offered on every status (ERP judges) — `pages/simple-sales/show.tsx`.
- On update, empty texts sent as `""`; empty customer branch / sales rep omitted —
  `SimpleSaleClient::body()`.
- Gateway bounds (200 rows, discount % ≤ 100, due ≤ 999 days, text lengths) —
  `SaveSimpleSaleRequest`.

**Checks dijalankan**
- TDD: mapper, feature (S1/S2/S3/lookups/import/export) tests shown red first, then green.
- `php artisan test`: 1962 tests, 1936 passed, 26 skipped, 0 failures. Pint pass, PHPStan 0
  errors.
- `vp test` 78 files / 462 tests pass; `tsc --noEmit` pass; `vp check` pass;
  `npm run build` pass.

## Update 2026-12-04 — P35: Finance plan, Receipt & Intercash (`[ESB-062]`–`[ESB-069]`)

**Selesai** (dokumen saja, tanpa kode)
- Kontrak ESB Core `/receipt` (9 operasi) dan `/intercash` (9 operasi) dibaca dari
  `openapi.json` vendor dan dicatat sebagai `[ESB-062]`–`[ESB-069]` di
  `docs/05-api-integration.md` (bagian "Finance — Receipt and Intercash (planned, P35)").
- Keputusan user: Cash Received = `/receipt`; Intercash full CRUD; Cash Payment ditunda.
- Keputusan P35: Receipt (header + baris akun, cash/credit) dan Intercash (satu transfer
  akun → akun) berbeda bentuk → dua modul terpisah, tanpa bentuk kanonik bersama, tanpa ADR.
- `TODO-modules.md` §4.0–§4.4 + baris P35–P40 + pesan commit P35;
  `docs/esb/open-questions.md` §9.1–§9.10.

**Tersisa**
- P36–P40 (S1 → S4) untuk Receipt dan Intercash.
- Konfirmasi user: menu Cash Received = Receipt dengan payment Cash (`paymentID = 1`)
  terkunci, menu Receipt = semua (usulan).
- Jawaban ESB §9 (status yang boleh edit/hapus, update mengosongkan field, attachment
  `existing`, biaya lain & kurs intercash).

**Known issues**
- Detail receipt vendor tidak mengirim `statusName` / `branchName` (list mengirim) —
  ditangani di mapper P36.

**Checks dijalankan**
- Tidak ada (perubahan dokumen saja). Kontrak belum dicoba di staging.

## Update 2026-12-04 — P36: Finance S1 — Receipts, Cash received, Intercash (`[ESB-062]`, `[ESB-066]`)

**Selesai**
- Keputusan user: menu Cash received = list Receipt dengan `paymentID = 1` terkunci; menu
  Receipts = semua receipt.
- Receipts (`/receipts`) + Cash received (`/cash-received`), ESB Core `/receipt`:
  `ReceiptSource` / `ReceiptClient` / `ReceiptMapper`, canonical
  `Receipt{,Summary,Line,Page,Query,Payment}`, `Finance\ReceiptController`,
  `Finance\ListReceiptsRequest` (`cashOnly()` = route `cash-received.*` → paymentID 1, tanpa
  echo filter payment). Detail `/receipts/{number}`: nomor dari URL (vendor tidak
  mengirim), nama status dari `ReceiptQuery::STATUSES`, nama branch lewat
  `LookupSource` (`branches`) sebagai prop `branchNames` — gagal → kosong, halaman tetap.
- Intercash (`/intercash`), ESB Core `/intercash`: `IntercashSource` / `IntercashClient` /
  `IntercashMapper`, canonical `Intercash` (extends `IntercashSummary`), `IntercashPage`,
  `IntercashQuery`, `Finance\IntercashController`, `Finance\ListIntercashRequest`.
- CSV export: `receipts.export`, `cash-received.export`, `intercash.export`
  (`ListExportController`, `ListColumns::receipts()` / `intercash()`).
- Frontend: `pages/receipts/{index,show}.tsx`, `pages/intercash/{index,show}.tsx`,
  `types/finance.ts`, komponen `attachment-links.tsx`, navigasi Finance (Cash received,
  Receipts, Intercash, Disbursements) + target command palette.
- Docs: `[ESB-062]` / `[ESB-066]` di `docs/05-api-integration.md`, `TODO-modules.md` §4.0
  / §4.2 / §4.3 + baris P36 + pesan commit.

**Tersisa**
- P37 (authorize/reject/delete + permission `receipts.*` / `intercash.*`), P38–P40.
- Jawaban ESB `docs/esb/open-questions.md` §9.

**Known issues**
- Tidak ada. Belum dicoba ke staging (hanya baca; tidak ada write ke ESB).

**Assumptions / TBD**
- Branch nonaktif di detail receipt tampil "Branch #id" (lookup hanya branch aktif) —
  `ReceiptController::branchNames()`.
- Filter branch/customer di list receipt dinamai dari baris pertama (baris vendor tidak
  membawa id) — `pages/receipts/index.tsx`.

**Checks dijalankan**
- TDD: mapper, feature (Receipt, Cash received, Intercash, export) dan test halaman /
  navigasi ditulis dulu dan terlihat merah, lalu hijau.
- `php artisan test`: 1997 tests, 1971 passed, 26 skipped, 0 failures. Pint pass, PHPStan 0
  errors.
- `vp test` 80 files / 478 tests pass; `tsc --noEmit` pass; `vp check` pass;
  `npm run build` pass.

## Update 2026-12-04 — P37: Finance S2 — authorize / reject / delete (`[ESB-063]`, `[ESB-067]`)

**Selesai**
- Receipts (berlaku juga dari Cash received): `Actions\Receipts\{Receipts, DecideReceipt,
  DeleteReceipt}` di `DocumentWrites` (lock `receipt-write:{num}`),
  `Finance\ReceiptWriteController`, `Finance\DecideReceiptRequest` (alasan reject opsional,
  ≤ 500). `ReceiptSource::decideReceipt()` / `deleteReceipt()`.
- Intercash: `Actions\Intercash\{IntercashTransfers, DecideIntercash, DeleteIntercash}`
  (lock `intercash-write:{num}`), `Finance\IntercashWriteController`,
  `Finance\DecideIntercashRequest` (tanpa alasan). `IntercashSource::decideTransfer()` /
  `deleteTransfer()`.
- Route `POST /receipts/{number}/decisions`, `DELETE /receipts/{number}`,
  `POST /intercash/{number}/decisions`, `DELETE /intercash/{number}`.
- Permission `receipts.approve` / `.manage`, `intercash.approve` / `.manage` (Super Admin
  saja), audit `receipt.*` / `intercash.*` (authorized, rejected, deleted,
  write-unconfirmed).
- UI: `ApprovalActions` di detail receipt (keputusan di New / Waiting For Approval, alasan
  opsional) dan intercash (keputusan di New, tanpa alasan); delete di semua status.
- Docs: `[ESB-063]` / `[ESB-067]` di docs/05, docs/06 permission, `TODO-modules.md` §4.2 /
  §4.3 + baris P37 + pesan commit.

**Tersisa**
- P38 (create/update Receipt), P39 (create/update Intercash), P40 (import, lampiran).
- Jawaban ESB §9.1 / §9.7 (status yang boleh dihapus / diputuskan).

**Known issues**
- Tidak ada. Belum dicoba ke staging (tidak ada write ke ESB).

**Assumptions / TBD**
- Delete ditawarkan di semua status (ERP yang menilai) — `pages/receipts/show.tsx`,
  `pages/intercash/show.tsx`.
- Batas alasan reject 500 karakter (gateway, vendor tidak mendokumentasikan) —
  `DecideReceiptRequest::REASON_MAX`.

**Checks dijalankan**
- TDD: test feature write + test halaman ditulis dulu dan terlihat merah (22 PHP, 5 UI),
  lalu hijau.
- `php artisan test`: 2019 tests, 1993 passed, 26 skipped, 0 failures.
- Pint pass, PHPStan 0 errors; `vp test` 80 files / 483 tests pass; `tsc --noEmit` pass;
  `vp check` pass; `npm run build` pass.

## Update 2026-12-04 — P38: Finance S3 — create / edit Receipt (`[ESB-064]`)

**Selesai**
- `Actions\Receipts\ReceiptForms` (GuardedEsbWrite: create lock `receipt-create:{user}`,
  update `receipt-write:{num}`), `Domain\Canonical\{ReceiptDraft, ReceiptDraftLine}`,
  `ReceiptSource::createReceipt()` / `updateReceipt()` (body cash/credit sesuai aturan
  "must not be set" vendor; update mengirim `""` untuk teks kosong),
  `Finance\ReceiptFormController`, `Finance\SaveReceiptRequest`.
- Route `GET /receipts/create`, `GET /cash-received/create`, `POST /receipts`,
  `GET /receipts/{number}/edit`, `PUT /receipts/{number}`.
- Audit `receipt.created` / `.updated` (payment, customer id, jumlah baris — tanpa nominal).
- UI: `pages/receipts/form.tsx` (payment terkunci Cash dari Cash received), tombol
  "New receipt" / "New cash receipt" di list, "Edit" di detail (status New).
- Docs: `[ESB-064]` di docs/05, `TODO-modules.md` §4.2 + baris P38 + pesan commit.

**Tersisa**
- P39 (create/update Intercash), P40 (import Receipt, lampiran Receipt/Intercash, tile).
- Jawaban ESB §9.1, §9.3, §9.4.

**Known issues**
- Tidak ada. Belum dicoba ke staging.

**Assumptions / TBD**
- Amount baris wajib > 0 (aturan gateway) — `SaveReceiptRequest`.
- Edit hanya ditawarkan di status New — `pages/receipts/show.tsx`.
- Update mengirim `additionalInfo` / `reference` (credit) `""` untuk mengosongkan —
  `ReceiptClient::body()`.

**Checks dijalankan**
- TDD: `ReceiptFormTest` (14) + test halaman ditulis dulu dan terlihat merah, lalu hijau.
- `php artisan test`: 2033 tests, 2007 passed, 26 skipped, 0 failures.
- Pint pass, PHPStan 0 errors; `vp test` 81 files / 490 tests pass; `tsc --noEmit` pass;
  `vp check` pass; `npm run build` pass.

## Update 2026-12-04 — P39: Finance S3 — create / edit Intercash (`[ESB-068]`)

**Selesai**
- `Actions\Intercash\IntercashForms` (GuardedEsbWrite: create lock
  `intercash-create:{user}`, update `intercash-write:{num}`),
  `Domain\Canonical\IntercashDraft`, `IntercashSource::createTransfer()` /
  `updateTransfer()`, `Finance\IntercashFormController`, `Finance\SaveIntercashRequest`.
- Route `GET /intercash/create`, `POST /intercash`, `GET /intercash/{number}/edit`,
  `PUT /intercash/{number}`.
- Audit `intercash.created` / `.updated` (branch & akun kedua sisi — tanpa nominal).
- UI: `pages/intercash/form.tsx` (bagian From / To), tombol "New transfer" di list,
  "Edit" di detail (status New).
- Docs: `[ESB-068]` di docs/05, docs/06, `TODO-modules.md` §4.3 + baris P39 + pesan commit.

**Tersisa**
- P40 (import Excel Receipt, lampiran Receipt / Intercash, tile dashboard Finance).
- Jawaban ESB §9.8, §9.9.

**Known issues**
- Tidak ada. Belum dicoba ke staging.

**Assumptions / TBD**
- Update tanpa biaya lain mengirim `otherExpenses: 0` tanpa akun —
  `IntercashClient::body()`.
- Akun asal ≠ tujuan, rate & amount > 0, biaya lain bersama akunnya (aturan gateway) —
  `SaveIntercashRequest`.

**Checks dijalankan**
- TDD: `IntercashFormTest` (13) + test halaman ditulis dulu dan terlihat merah, lalu hijau.
- `php artisan test`: 2046 tests, 2020 passed, 26 skipped, 0 failures.
- Pint pass, PHPStan 0 errors; `vp test` 82 files / 494 tests pass; `tsc --noEmit` pass;
  `vp check` pass; `npm run build` pass.

## Update 2026-12-04 — P40: Finance S4 — import, lampiran, dashboard (`[ESB-065]`, `[ESB-069]`)

**Selesai**
- Import Excel Receipt: `MasterDataImport::Receipts` → `POST /receipt/import` (layar import
  bersama, `/imports/receipts`, permission `receipts.manage`); link "Import" di menu
  Receipts.
- Lampiran Receipt: `Actions\Receipts\ReceiptAttachments`,
  `Finance\ReceiptAttachmentController`, `Finance\AttachReceiptFilesRequest`,
  `ReceiptSource::attachFiles()` (POST). Hanya saat belum ada lampiran; tidak ada hapus.
- Lampiran Intercash: `Actions\Intercash\IntercashAttachments` (attach / delete),
  `Finance\IntercashAttachmentController`, `Finance\AttachIntercashFilesRequest`,
  `IntercashSource::attachFiles()` (PATCH) / `deleteAttachments()` (DELETE semua).
- Audit `receipt.attachments-uploaded`, `intercash.attachments-uploaded` / `-deleted`.
- Dashboard: `PendingApprovals` menghitung receipt status 38 (`receipts.approve`).
- UI: `AttachmentActions` + daftar tautan (`AttachmentLinks` tanpa judul) di detail
  Receipt & Intercash.
- Docs: `[ESB-065]` / `[ESB-069]` di docs/05, docs/06, `TODO-modules.md` §4.2 / §4.3 +
  baris P40 + pesan commit. Modul Finance (P35–P40) selesai; Cash Payment ditunda.

**Tersisa**
- Jawaban ESB `docs/esb/open-questions.md` §9 (format `existing`, template import, status,
  biaya lain intercash).
- Cash Payment (ditunda keputusan user).

**Known issues**
- Tidak ada. Belum dicoba ke staging.

**Assumptions / TBD**
- Lampiran hanya dikirim saat dokumen belum punya lampiran (format `existing` belum
  jelas) — `ReceiptAttachmentController`, `IntercashAttachmentController`.
- Jenis file lampiran intercash memakai daftar receipt (vendor tidak menyebut) —
  `AttachIntercashFilesRequest::EXTENSIONS`.

**Checks dijalankan**
- TDD: test lampiran, import, dashboard, dan halaman ditulis dulu dan terlihat merah,
  lalu hijau.
- `php artisan test`: 2062 tests, 2036 passed, 26 skipped, 0 failures.
- Pint pass, PHPStan 0 errors; `vp test` 82 files / 497 tests pass; `tsc --noEmit` pass;
  `vp check` pass; `npm run build` pass.

## Update 2026-12-07 — Sinkronisasi transaksi DB 1 → DB 2, Fase 1: koneksi ESB bernama (ADR-035)

**Selesai**
- Desain: `docs/usulan-sinkronisasi-antar-koneksi-esb.md` (revisi 2: tarik → tampung di
  PostgreSQL → validasi → dorong). Rencana: `TODO-sync-transaksi.md`. Keputusan:
  ADR-035 (mengamandemen ADR-009 dan ADR-018).
- Migrasi `2026_12_07_090000_add_connection_to_esb_connections_and_integration_logs`:
  `esb_connections.connection` (default `default`, unique
  `(connection, family, environment)`) dan `integration_logs.connection`.
- `EsbConnectionName` (slug), `EsbConnectionResolver::forConnection()` /
  `connection()` / `isDefault()` / `connectionNames()`. Koneksi bernama hanya membaca
  barisnya sendiri, tanpa fallback ke override, `config/esb.php`, atau kredensial
  `default`.
- `TokenManager`: cache per koneksi (`default` tetap `esb:token:{env}`).
- `EsbContext->connection`; `EsbClient` mencatat koneksi di `integration_logs`.
- `EsbAdapters::for($name)` → `EsbConnectionScope` (resolver + token + client +
  `make(Source::class)`, menolak kelas yang tidak menerima `EsbClient $client`).
- Layar ESB Connections: `?connection=`, field `connection` pada update/delete/probe,
  tombol "New connection", "Use the default connection's host". `SaveEsbConnection` /
  `RevertEsbConnection` per koneksi; audit mencatat `connection`.
- `app:check-production-readiness` mengecek semua koneksi.
- Test baru: `tests/Feature/Integrations/ESB/NamedEsbConnectionTest.php` (23),
  `tests/Feature/EsbConnections/NamedEsbConnectionManagementTest.php` (17).
- Docs: `docs/05-api-integration.md` (Named connections), `docs/07-database-design.md`.

**Tersisa**
- Fase 0 `TODO-sync-transaksi.md`: jawaban bisnis/ESB (B1, B2, B4, B5, T1, T6, …).
  Blocked karena **keputusan bisnis/vendor**, bukan lingkungan.
- Fase 2 (tabel tampung + Tarik) bisa dimulai tanpa jawaban di atas. Fase 3 butuh B1,
  Fase 4 butuh T6.
- `docs/04-functional-requirements.md` belum punya modul "Sinkronisasi Transaksi".
- Viewer integration log belum menampilkan/memfilter kolom `connection`.

**Known issues**
- Tidak ada test komponen untuk halaman `esb-connections/index.tsx` (halaman ini memang
  belum punya test sebelumnya).
- Belum dicoba ke staging dengan token kedua sungguhan.

**Assumptions / TBD**
- Koneksi bernama butuh baris `core` dengan kredensial (`esb.auth.family`); keluarga
  lain perlu baris sendiri. Asumsi A1 (host sama) hanya memengaruhi UI "Use the default
  connection's host".

**Checks dijalankan**
- TDD: 40 test baru ditulis dulu dan terlihat merah (37 gagal; 3 regresi `default`
  lolos sejak awal), lalu hijau.
- Full suite setelah Fase 1: 2102 test, 2076 pass, 0 gagal (26 skipped). `tsc`,
  `npm run build`, `vp test` pass.

## Update 2026-12-07 — Sinkronisasi transaksi, Fase 2: tabel tampung + Tarik (Purchase Request)

**Selesai**
- Migrasi `2026_12_07_100000_create_sync_tables`: `sync_runs`, `sync_documents`
  (unik per tipe + pasangan koneksi + nomor sumber), `sync_document_events`
  (append-only). Didokumentasikan di `docs/07-database-design.md`.
- `app/Sync/`: `SyncDocumentType`, `SyncDocumentStatus`, `SyncRunStatus`, `SyncStep`,
  kontrak `SyncableDocument`, `SyncPullFilter`, `SyncListPage`/`SyncListItem`,
  registry `SyncDocumentTypes`, dan `Types/PurchaseRequestSync` (hash hanya dari field
  yang akan dikirim; stok, saran, nomor PO/transfer terkait tidak ikut).
- `App\Actions\TransactionSync\PullSyncDocuments` + job `App\Jobs\PullSyncDocuments`
  (`tries=1`): batas 500 dokumen per run, salinan yang belum dikirim diganti bila
  sumber berubah, salinan yang sudah dikirim jadi `changed_at_source` (salinan lama
  disimpan, versi baru di event), `sending`/`unconfirmed` tidak diubah. Error ESB
  menghentikan run dengan alasan.
- Permission `transaction-sync.view` / `transaction-sync.run` (Super Admin), audit
  `transaction-sync.pull-requested`.
- Halaman `/transaction-sync` (form Tarik, filter status, daftar, riwayat run, polling
  3 detik selama run berjalan) dan `/transaction-sync/documents/{id}` (detail read-only
  + riwayat). Menu "Transaction sync".
- Test: `tests/Feature/TransactionSync/PullSyncDocumentsTest.php` (17),
  `TransactionSyncPageTest.php` (11), `resources/js/pages/transaction-sync/index.test.tsx` (5),
  fixture `tests/Fixtures/CorePurchaseRequest.php`.

**Tersisa**
- Pemilih cabang di form Tarik (backend sudah menerima `branch_ids`).
- B3 (filter status dokumen sumber) ditunda ke Fase 3: mapping `statusId` PR belum
  terdokumentasi, jadi semua status ditarik dan status sumber disimpan.
- Fase 3 (validasi ke target) butuh jawaban B1; Fase 4 (kirim) butuh T6.

**Known issues**
- Belum dicoba ke staging dengan dua token sungguhan.
- Retensi `payload` (data keuangan) belum diputuskan (Usulan §9 B9).

**Assumptions / TBD**
- Satu run per tipe + pasangan koneksi, dijaga di controller (`lockForUpdate`), bukan
  constraint DB.
- Daftar PR memakai endpoint list + detail per nomor; batas 500 dokumen per run
  (`PullSyncDocuments::MAX_DOCUMENTS`) — TBD bila volume nyata lebih besar.

**Checks dijalankan**
- TDD: test Fase 2 ditulis dulu dan terlihat merah, lalu hijau.
- PHPStan, Pint, `vp check`, `tsc`, `npm run build` — pass.
- Full suite: `php artisan test` 2130 test, 2104 pass, 0 gagal (26 skipped);
  `vp test` 502 test pass (setelah `navigation.test.ts` ditambah "Transaction sync"
  di grup System); `npm run build` pass.

## Update 2026-12-07 — Sinkronisasi transaksi, Fase 3: validasi + pratinjau (Purchase Request)

**Selesai**
- Keputusan bisnis: **B1 = cocokkan lewat kode**, **B3 = semua status** (dicatat di
  ADR-035 "Decided since", `TODO-sync-transaksi.md` Fase 0).
- `App\Sync\ReferenceResolver`: cabang via kode, request template via nama di cabang
  tujuan, baris via kode produk + satuan + nama request process di template tujuan
  (memberi `productDetailId`/`requestProcessId` DB 2). Hanya GET, ke kedua koneksi.
- `SyncableDocument::resolve()` + `PurchaseRequestSync::resolve()` → `SyncResolution`
  (draft `PurchaseRequestDraft` dalam ID DB 2 + penanda `[SYNC <sumber>: <nomor>]` di
  notes, atau semua alasan blokir).
- Migrasi `2026_12_07_110000_add_validation_to_sync_tables`: `sync_reference_map`,
  `sync_documents.validated_hash`. Model `SyncReferenceMapping`.
- `App\Actions\TransactionSync\ValidateSyncDocuments` + job; otomatis setelah tarik yang
  `finished`; route `transaction-sync.validate` (opsi `refresh_mapping`), audit
  `transaction-sync.validate-requested`.
- `StartSyncRun`: satu run per tipe + pasangan koneksi (cache lock atomik + cek dalam
  transaksi), dipakai pull, validate, dan job pull.
- UI: tombol "Validate again" / "Reload mapping and validate", run validasi di riwayat,
  detail dokumen menampilkan "What <target> will receive".
- Test: `ValidateSyncDocumentsTest.php` (29), `TransactionSyncPageTest.php` (+6 → 17),
  `index.test.tsx` (+2 → 7). `PullSyncDocumentsTest` disesuaikan dengan signature job.

**Tersisa**
- Fase 4 (kirim ke DB 2) butuh T6 (hak create token 2) dan B4 (draft/approve).
- Pemilih cabang di form tarik (dari Fase 2).
- Uji coba di staging dengan token kedua sungguhan.

**Known issues**
- Cost center / project belum bisa dicocokkan (tidak ada adapter; ADR-019 butuh contoh
  respons nyata) → dokumen yang mengisinya `blocked`.
- Dokumen tanpa request template `blocked`: `requestProcessId` DB 2 hanya didapat dari
  template.
- Pemetaan cabang/template yang tersimpan bisa basi bila DB 2 mengubah master; operator
  memakai "Reload mapping and validate".

**Assumptions / TBD**
- Nama request process ("Purchase", "Transfer", …) sama di kedua database — dipakai
  untuk mencocokkan baris (`PurchaseRequestSync::resolveLines`).
- Batas notes 1000 karakter mengikuti form gateway (`SavePurchaseRequestRequest`); ESB
  tidak mendokumentasikan batasnya (TBD).

**Checks dijalankan**
- TDD: test validasi (28 merah), test halaman (7 merah), test UI (2 merah) → hijau.
- `php artisan test`: 2165 test, 2139 pass, 0 gagal (26 skipped).
- `vp test`: 504 pass. `vp check`, `tsc`, PHPStan (seluruh proyek), Pint — pass.
- `npm run build` — pass.

## Update 2026-12-07 — Sinkronisasi transaksi, Fase 4: kirim ke DB 2 (Purchase Request)

**Selesai**
- Keputusan: **B4 = ikuti status DB 1**, **T6 dikonfirmasi** (ADR-035 "Decided since").
- `SyncableDocument::create()` / `authorize()` / `isAuthorizedAtSource()`;
  `PurchaseRequestSync` (status sumber `Authorized` = authorized, TBD).
- `App\Actions\TransactionSync\PushSyncDocuments` (+ `PushStopped`) dan job
  `App\Jobs\PushSyncDocuments`: `sending` di-commit sebelum create, tanpa retry,
  `synced` / `failed` / `unconfirmed` sesuai ADR-021; authorize setelah create (B4).
- `SyncDocument::markUnconfirmed()`; command `transaction-sync:settle-stale` (dijadwalkan
  tiap 15 menit di `routes/console.php`).
- Route `transaction-sync.push`, `transaction-sync.mark-sent`,
  `transaction-sync.mark-not-sent`; request `MarkSyncDocumentSentRequest`.
- Audit: `transaction-sync.push-requested`, `.document-sent`, `.document-approved`,
  `.document-unconfirmed`, `.document-marked`.
- UI: tombol "Send ready documents" + konfirmasi (target + environment); halaman dokumen:
  "Settle this send" untuk `unconfirmed`, label event baru.
- `GuardedEsbWrite::run` mendokumentasikan `@throws EsbConfigurationException`.
- Test: `PushSyncDocumentsTest.php` (18), `TransactionSyncPageTest.php` (+9 → 26),
  `index.test.tsx` (+1 → 8), `show.test.tsx` (3, baru).

**Tersisa**
- **Uji coba di staging** dengan token DB 2 sungguhan (1 dokumen, 10, satu periode).
  Blocked oleh lingkungan: tidak ada akses staging dari sesi ini.
- T4 (cari dokumen di DB 2 lewat penanda notes), ulang authorize dari layar,
  pemilih cabang di form tarik, Fase 5 (jenis transaksi berikutnya), Fase 6.

**Known issues**
- `approve_failed` / `approve_unconfirmed` tidak dicoba lagi otomatis (dijaga
  `last_error`); diselesaikan langsung di DB 2.
- Cost center / project dan PR tanpa template tetap `blocked` (Fase 3).

**Assumptions / TBD**
- "Authorized di sumber" = nama status `Authorized`
  (`PurchaseRequestSync::AUTHORIZED_STATUS_NAMES`); status lanjutan (setelah PO) belum
  ikut — dokumen tetap draft di DB 2 (sisi aman).
- Dokumen yang `sending` > 60 menit dianggap `unconfirmed`
  (`SettleStaleSyncSendsCommand::STALE_AFTER_MINUTES`), di atas timeout job 30 menit.

**Checks dijalankan**
- TDD: test push (17 merah), halaman (9 merah), UI (3 merah) → hijau. Satu test
  tambahan (target tidak dikonfigurasi) hijau sejak awal: mengunci perilaku yang ada.
- `php artisan test`: 2192 test, 2166 pass, 0 gagal (26 skipped).
- `vp test`: 508 pass. `vp check`, `tsc`, PHPStan (seluruh proyek), Pint — pass.
- `npm run build` — pass.

## Update 2026-12-07 — Sinkronisasi transaksi, Fase 5.1: Memorial Journal

**Selesai**
- Keputusan: **B2 = Memorial Journal** sebagai jenis kedua (ADR-035 "Decided since").
- `SyncDocumentType::MemorialJournal` (`memorial-journal`) + `filtersByBranch()`;
  `App\Sync\Types\MemorialJournalSync` terdaftar di `SyncDocumentTypes`.
- `ReferenceResolver::currency()` (cocok lewat sign, diingat di `sync_reference_map`
  sebagai `currency`) dan `ReferenceResolver::account()` (`coaNo` harus akun aktif di
  target; dicek sekali per run).
- `PullTransactionsRequest`: tarik Memorial Journal tidak bisa difilter cabang
  (error `branch_ids`).
- Tarik, validasi, kirim, authorize (B4) memakai alur Fase 2–4 tanpa perubahan.
- Test: `MemorialJournalSyncTest.php` (17).

**Tersisa**
- **Uji coba di staging** untuk Memorial Journal (dan PR) dengan token DB 2.
- Jenis berikutnya di Fase 5 (B2 belum menentukan urutan setelah Memorial Journal).

**Known issues**
- Baris dengan cost center/project di-block (belum ada adapter pencocokan).
- Keseimbangan debit/kredit tidak dicek gateway; jurnal yang tidak seimbang akan
  `failed` saat dikirim dengan pesan ESB.

**Assumptions / TBD**
- Currency dicocokkan lewat `currencySign` (B1 "lewat kode"); nama boleh berbeda.
- Akun CoA dianggap global; `branchID` akun di DB 2 tidak dicek
  (`ReferenceResolver::account()`).
- "Authorized di sumber" = nama status `Authorized`
  (`MemorialJournalSync::AUTHORIZED_STATUS_NAMES`).

**Checks dijalankan**
- TDD: `MemorialJournalSyncTest` 17 merah → hijau.
- `php artisan test`: 2209 test, 2183 pass, 0 gagal (26 skipped).
- PHPStan (seluruh proyek), Pint — pass. UI tidak berubah (jenis dokumen dikirim dari
  server), jadi `vp test`/build tidak dijalankan ulang.

## Update 2026-12-07 — Sinkronisasi transaksi, Fase 5.1: Disbursement

**Selesai**
- Keputusan: **B2** — Disbursement sebagai jenis ketiga (ADR-035 "Decided since").
- `SyncDocumentType::Disbursement` (`disbursement`); `App\Sync\Types\DisbursementSync`
  terdaftar di `SyncDocumentTypes`.
- `ReferenceResolver::supplier()` (cocok lewat kode, diingat sebagai `supplier`);
  pencocokan currency dan supplier memakai satu helper `listed()`.
- `DisbursementSource::createDisbursement()` menerima `DisbursementCarryOver` opsional
  (data bank); form gateway tidak berubah.
- Tarik: satu cabang → filter `branchID` di ESB; beberapa cabang → disaring di gateway.
- Test: `DisbursementSyncTest.php` (17).

**Tersisa**
- **Uji coba di staging** untuk Disbursement, Memorial Journal dan PR.
- Jenis berikutnya di Fase 5 (Goods Transfer Request, Item Journal, Simple Transfer).

**Known issues**
- Disbursement dengan cost center/project di-block (belum ada adapter pencocokan).
- `supplierBankID` sumber tidak dikirim (endpoint create tidak memakainya); data bank
  dikirim sebagai teks.

**Assumptions / TBD**
- Supplier dicocokkan lewat `supplierCode`; supplier tanpa kode di DB 1 di-block.
- `cashBankCoaNo` hanya dicek ada dan aktif, tidak dicek benar-benar akun kas/bank.

**Checks dijalankan**
- TDD: `DisbursementSyncTest` 17 merah → hijau; `MemorialJournalSyncTest` tetap hijau.
- PHPStan (seluruh proyek), Pint — pass.
- `php artisan test`: 2226 test, 2200 pass, 0 gagal (26 skipped) — termasuk test form
  Disbursement yang memakai `createDisbursement()`.

## Update 2026-12-08 — Sinkronisasi transaksi: pemilih cabang di form tarik

**Selesai**
- `TransactionSyncController::index` punya prop Inertia `optional` `sourceBranches`
  (`{connection, branches[{id,name,code}], error}`). Prop ini hanya dihitung lewat partial
  reload dengan `?branches_from=<koneksi>`: membaca `GET /branch?flagActive=1` di koneksi
  itu (`EsbAdapters::for()` + `PurchaseRequestSource::listBranches()`, sama dengan yang
  dipakai `ReferenceResolver`), diurutkan menurut nama. Kunjungan biasa tetap tidak
  memanggil ESB.
- Koneksi tidak dikenal / tidak dikonfigurasi → `error`, tanpa panggilan ESB. Error ESB →
  `safeMessage()` (dengan reference), bukan exception. User tanpa
  `transaction-sync.run` → `null`.
- `SyncDocumentTypes::options()` menyertakan `filtersByBranch`.
- UI (`transaction-sync/index`): `BranchPicker` di form tarik ("All branches" →
  "Choose branches" → daftar checkbox + cari nama/kode + Clear). Pilihan dikirim sebagai
  `branch_ids`. Ganti koneksi sumber mengosongkan pilihan; jenis tanpa filter cabang
  (Memorial Journal) menampilkan penjelasan, bukan pemilih. Riwayat run menyebut jumlah
  cabang yang dipilih.

**Tersisa**
- Uji coba di staging (semua jenis) — tidak berubah.

**Checks dijalankan**
- TDD: `TransactionSyncPageTest` 6 merah → hijau (32 total); `index.test.tsx` 6 merah →
  hijau (14 total).
- `tsc`, `vp check`, Pint, PHPStan (seluruh proyek) — pass.
- `npm run build` — pass.
- PHPUnit (tanpa peringkas `laravel/pao`): Unit 336 pass; Feature 1896 pass,
  26 skipped, 0 gagal — termasuk 6 test baru.
- Exit code 1 pada `php artisan test` (sejak sebelum sesi ini, padahal 0 test gagal)
  ternyata **PHPUnit warning**: `MasterDataImportTest::it_needs_the_modules_own_manage_permission`
  menerima 4 argumen dari data provider `kinds()` yang memberi 5. Diperbaiki (parameter
  `$landing` ditambahkan). Catatan untuk agent: `laravel/pao` meringkas output PHPUnit jadi
  JSON dan menyembunyikan warning; jalankan dengan `env -u CLAUDECODE -u CLAUDE_CODE -u AI_AGENT`
  untuk melihat output asli.

## Update 2026-12-08 — Master Data: Customer Pricelist (`[ESB-070]`, P41)

**Selesai**
- Modul baru Master data → Customer pricelist, ESB Core `/customer-pricelist`
  (kontrak di `docs/05-api-integration.md` `[ESB-070]`, rencana `TODO-modules.md` §2.13 / P41).
- Backend: `CustomerPricelistSource` / `CustomerPricelistClient` / `CustomerPricelistMapper`,
  DTO `CustomerPricelist*` di `Domain\Canonical`, `Actions\CustomerPricelists\CustomerPricelistWrites`
  (lock `customer-pricelist-write:{id}`), controller `CustomerPricelists\*`, form request list + save.
- Route `customer-pricelists.*` (index, show, create, store, edit, update, destroy, export);
  import kind `customer-pricelists` (`POST /customer-pricelist/import`); lookup
  `customer-pricelist-products` (`/product/browse-customer-pricelist`, field unit `uom`).
- Permission baru `customer-pricelists.manage` (belum dipegang role mana pun); audit
  `customer-pricelist.created` / `.updated` / `.deleted` / `.write-unconfirmed`.
- Frontend: `pages/customer-pricelists/{index,show,form}.tsx`, entri sidebar, tipe TS,
  permission union, export CSV.

**Tersisa**
- Uji coba di staging (create multi-produk, edit, delete, import).
- `/check`, `/export` vendor, `/pull`, `/push` sengaja tidak dibangun.
- Customer Category Pricelist (`/customer-category-pricelist`) belum diminta.
- Memberi role `customer-pricelists.manage` — keputusan bisnis.

**Known issues**
- Halaman detail menampilkan Status "—": vendor tidak punya flag aktif untuk baris ini
  (komponen `ReferenceDataShow` bersama selalu menampilkan baris Status).

**Assumptions / TBD**
- Detail vendor tidak membawa id → id diambil dari path; detail tanpa `productDetailID` = 404
  (`CustomerPricelistMapper::fromDetail`).
- Harga wajib dan maks. 4 desimal, `expireDate >= priceDate` (vendor tidak menyebut) —
  `SaveCustomerPricelistRequest`.
- `sort` tidak dikirim (hanya `priceDate` / `price` yang terdokumentasi).
- `[!]` ESB: perilaku create untuk baris yang sudah ada.

**Checks dijalankan**
- TDD: test baru merah dulu (route/kelas belum ada) → hijau.
- `php artisan test`: 2287 test, 2251 pass, 0 gagal, 36 skipped (10 skip baru = kasus
  deactivate/restore `MasterDataWriteTestCase` yang tidak ditawarkan modul ini).
- PHPStan (seluruh proyek), Pint — pass. `tsc`, `vp check` (file yang diubah), `npm run build` — pass.
- `vp test`: `customer-pricelists/form.test.tsx` + `list-exports.test.tsx` — 16 pass.


## Update 2026-12-08 — Sinkronisasi transaksi, Fase 5.1: Goods Transfer Request + docs/04

**Selesai**
- `SyncDocumentType::GoodsTransferRequest` (`goods-transfer-request`);
  `App\Sync\Types\GoodsTransferRequestSync` terdaftar di `SyncDocumentTypes`. Urutan
  mengikuti `TODO-sync-transaksi.md` (B2 belum menentukan jenis setelah Disbursement).
- `ReferenceResolver`:
  - `location()`: lokasi lewat nama di antara lokasi cabang tujuan yang sudah dicocokkan,
    diingat sebagai `location`;
  - `productDetail()`: produk lewat kode persis + satuan (`/product/list?productCode=` +
    `/product/{id}`, aturan sama dengan import template), dibaca sekali per run, tidak
    diingat;
  - `sentDocument()`: nomor DB 2 dokumen yang sudah dikirim sync ini (dipakai GTR untuk
    PR asalnya; siap dipakai rantai Fase 5.2).
- `InventoryDocumentSource::createDocument()` menerima `InventoryCarryOver` opsional
  (nomor PR di DB 2). Form gateway tidak berubah.
- Tarik: satu cabang → `originBranchID` di ESB; beberapa cabang → baris list (yang hanya
  membawa nama cabang asal) dicocokkan dengan daftar cabang sumber.
- Docs: `docs/04-functional-requirements.md` §7 "Transaction Sync" (modul provider jadi
  §8), ADR-035 "Decided since" (GTR), `docs/05` [ESB-035], `docs/07`
  (`sync_reference_map.reference_type`). `TODO-sync-transaksi.md`: catatan ADR-035 yang
  basi dibetulkan, checklist uji staging ditulis di Fase 4.
- Test: `tests/Feature/TransactionSync/GoodsTransferRequestSyncTest.php` (19).

**Tersisa**
- **Uji coba di staging** semua jenis (checklist di `TODO-sync-transaksi.md` Fase 4).
  Blocked oleh lingkungan: sesi agent tidak punya akses staging.
- Fase 5.1 berikutnya: Item Journal, Simple Transfer.

**Known issues**
- GTR aset, cost center, project → `blocked`.
- Respons create GTR hanya terdokumentasi sebagai "a map of strings". Bila ESB tidak
  mengembalikan `transferNum`, dokumen jadi `unconfirmed` dan run berhenti. Cek di
  staging.
- Tarik beberapa cabang memakai total list tanpa filter untuk batas 500 dokumen (sama
  dengan Disbursement). Bisa berhenti lebih cepat dari perlu.

**Assumptions / TBD**
- "Authorized di sumber" untuk GTR = `Authorized`, `Delivering`, `Finished`.
- Nama cabang sumber unik dalam satu database (dipakai untuk filter beberapa cabang).
- Nama lokasi sama di kedua database (lokasi tidak punya kode).

**Checks dijalankan**
- TDD: `GoodsTransferRequestSyncTest` 19 merah → hijau.
- `php artisan test`: 2306 test, 2270 pass, 0 gagal, 36 skipped.
- PHPStan (seluruh proyek), Pint — pass. UI tidak berubah (jenis dokumen dikirim dari
  server), jadi `vp test`/build tidak dijalankan ulang.


## Update 2026-12-08 (2) — Sinkronisasi transaksi, Fase 5.1: Item Journal + Simple Transfer

**Selesai**
- `SyncDocumentType::ItemJournal` (`item-journal`) dan `::SimpleTransfer`
  (`simple-transfer`); `App\Sync\Types\ItemJournalSync` dan `SimpleTransferSync` terdaftar
  di `SyncDocumentTypes`. Fase 5.1 selesai (semua jenis tercentang).
- Helper bersama ketiga jenis inventory dipindah ke trait
  `App\Sync\Types\Concerns\ReadsInventoryPayload`; `GoodsTransferRequestSync` memakainya
  (perilaku sama, test GTR tetap hijau).
- `ReferenceResolver`:
  - `purpose()`: purpose lewat nama (tidak punya kode), diingat sebagai `purpose`;
  - `sourceProductCode()`: baris IJ/ST tidak membawa kode produk, jadi kodenya dibaca dari
    sumber: `GET /product/{productID}` bila baris menyebut produk (IJ), selain itu
    `GET /product/browse-transfer?branchID=` cabang asal (ST). Dibaca sekali per run.
- `DocumentTemplateSource::findProduct(int)` (null bila tidak ditemukan).
  `InventoryLine` kini membawa `productId` (dari `productID` ESB).
- IJ: tarik per cabang (`branchID`), qty boleh negatif, HPP ikut, tanggal masa depan
  di-block, request template tidak dibawa. Authorize bila sumber `Authorized` /
  `Waiting For Approval` / `Approved`.
- ST: list tanpa filter cabang → cabang tiap baris dari nama cabang asal; lokasi asal &
  tujuan lewat nama di cabang DB 2 masing-masing; produk sama di dua baris diizinkan;
  aset / cost center / project di-block. Authorize hanya bila `Authorized`.
- Docs: ADR-035 "Decided since", `docs/04` §7 (tabel per jenis), `docs/05` [ESB-035],
  `docs/07` (`reference_type` + `purpose`), `TODO-sync-transaksi.md` 5.1.
- `DECISIONS.md` dan `TODO-sync-transaksi.md` dikembalikan ke LF (sesi sebelumnya tidak
  sengaja menulis CRLF).
- **Perbaikan tarik:** `PullSyncDocuments` dulu berhenti di halaman pertama yang tidak
  berisi dokumen yang dicari. Untuk ST per cabang (dan GTR beberapa cabang) itu bisa
  melewatkan dokumen di halaman berikutnya. Sekarang lanjut selama ESB bilang masih ada
  halaman, dibatasi `MAX_DOCUMENTS / PAGE_SIZE + 1` halaman. Test:
  `a_pull_for_a_branch_reads_on_past_a_page_that_holds_none_of_its_transfers`.
- Test: `ItemJournalSyncTest` (16), `SimpleTransferSyncTest` (13).

**Tersisa**
- **Uji coba di staging** semua jenis (checklist `TODO-sync-transaksi.md` Fase 4, langkah 7
  kini menyebut hal khusus IJ/ST). Blocked karena **lingkungan**: sesi agent tidak punya
  akses staging; dijalankan user.
- Pertanyaan vendor (blocked karena **vendor**, `docs/esb/open-questions.md` 3.3): key
  nomor dokumen di respons create GTR/ST.
- Belum di-commit (user commit per fase): GTR, IJ, ST, perbaikan tarik, dan docs.
- Fase 5.2 (Goods Delivery / Goods Receipt, dokumen turunan) dan Fase 6.

**Known issues**
- Respons create ST (seperti GTR) hanya "a map of strings": tanpa `simpleTransferNum`
  → `unconfirmed`, run berhenti. Cek di staging dengan 1 dokumen.
- Produk ST yang tidak muncul di browse-transfer cabang asal (mis. sudah nonaktif) →
  baris di-block "its code is not known".
- Tarik IJ beberapa cabang: satu request per cabang per halaman; total = jumlah total
  per cabang.

**Assumptions / TBD**
- Detail IJ/ST memang tidak membawa `productCode` (mengikuti fixture dari dokumentasi
  vendor). Bila ternyata ada, kode baris dipakai langsung tanpa baca sumber.
- Nama purpose sama di kedua database.
- Request template IJ sengaja tidak dibawa (belum diketahui sama dengan template PR).

**Checks dijalankan**
- TDD: 29 test baru merah → hijau; `tests/Feature/TransactionSync` 177 pass.
- `php artisan test`: 2334 test, 2298 pass, 0 gagal, 36 skipped.
- PHPStan (seluruh proyek), Pint — pass.

## Update 2026-12-08 (3) — Sinkronisasi transaksi: hasil uji staging (tarik + validasi) dan PR tanpa template header

**Hasil uji staging** (dijalankan user lewat Claude in Chrome, hanya tarik dan validasi.
Tidak ada kirim; integration log hanya berisi GET). Sumber `default`, tujuan `db_prod`,
1–7 Des 2026:

| Jenis | Cabang | Ditarik | Hasil validasi |
|---|---|---|---|
| Purchase Request | Central Kitchen | 3 | 3 blocked: cabang STCKB tidak ada di db_prod; tanpa template header |
| Memorial Journal | (semua, dari baris) | 1 | 1 blocked: cabang STP23 tidak ada. 7 cabang lain di baris cocok lewat kode |
| Disbursement | HEAD OFFICE | 0 | belum teruji, tidak ada data |
| Goods Transfer Request | Central Kitchen | 19 | 19 blocked: STCKB (19), STP23 (3) |
| Item Journal | Central Kitchen | 1 | 1 blocked: STCKB. Produk (kode dibaca dari sumber) dan purpose "Waste" cocok |
| Simple Transfer | Central Kitchen | 0 | belum teruji, tidak ada data |

- Tidak ada "Pull stopped" atau error ESB.
- Asumsi IJ terbukti: baris IJ memang tanpa `productCode`, dan kodenya berhasil dibaca dari
  `GET /product/{productID}` sumber.

**Selesai**
- PR tanpa template header (temuan staging): `PurchaseRequestLine::$requestTemplateId`
  (dari `requestTemplateID` baris, dikirim ESB sebagai string). `PurchaseRequestSync`
  mencocokkan tiap baris lewat template barisnya, atau template header bila baris tidak
  punya. Satu template sumber dicocokkan sekali, dan kegagalannya jadi satu alasan.
  Produk + process yang sama dari dua template diblokir sebagai duplikat. Draft tanpa
  template header mengirim `requestTemplateID` null (spec: wajib hanya bila
  `isTemplate`).
- Fingerprint PR: template baris masuk hanya bila berbeda dari template header. Akibatnya
  hash salinan lama tetap sama (yang sudah terkirim tidak berubah jadi
  `changed_at_source`), sedangkan PR tanpa template header otomatis ditarik ulang dengan
  template barisnya.
- Test (`ValidateSyncDocumentsTest`): 6 test baru.
- Docs: ADR-035 B1, `docs/04` §7 baris PR, `TODO-sync-transaksi.md` Fase 3.

**Tersisa**
- **Master data db_prod** (blocked karena **keputusan bisnis**, bukan kode): cabang kode
  **STCKB** (Central Kitchen) dan **STP23** (Sushi Tei Paskal 23) belum ada atau belum
  aktif di db_prod. Setelah dibuat, jalankan "Reload mapping and validate".
- **Pastikan target**: kedua koneksi memakai `https://services.esb.co.id/core`, dan aplikasi
  menulis "Environment: production". User menyebut db_prod sebagai staging. Ini harus
  dipastikan sebelum kirim apa pun.
- Tarik ulang PR Central Kitchen. Pastikan baris membawa `requestTemplateID`; kalau tidak,
  muncul alasan "it has no request template" per baris.
- Uji Disbursement dan Simple Transfer di cabang atau periode yang ada datanya.
- Kirim (1 dokumen, lalu 10) setelah dua poin pertama selesai.

**Known issues**
- PR baru yang dibuat gateway di target tidak menyimpan template per baris (create ESB
  tidak menerima template per baris). Lines tetap memakai `requestProcessId` target yang
  benar.

**Assumptions / TBD**
- Baris PR staging tanpa template header membawa `requestTemplateID` (spec ESB +
  fixture). Belum terlihat langsung, karena payload yang tersimpan saat uji belum
  menyimpan field itu.

**Checks dijalankan**
- TDD: 6 test baru merah → hijau. `tests/Feature/TransactionSync` 183 pass;
  `tests/Feature/PurchaseRequests` + `tests/Unit` 435 pass.
- PHPStan, Pint: pass.
- `php artisan test` (penuh): 2341 test, 2305 pass, 0 gagal, 36 skipped.


## Update 2026-12-08 (4) — Sinkronisasi transaksi, Fase 5.2: Goods Delivery + Goods Receipt

**Selesai**
- `SyncDocumentType::GoodsDelivery` (`goods-delivery`) dan `::GoodsReceipt`
  (`goods-receipt`), terdaftar di `SyncDocumentTypes`. Kelas: `GoodsDeliverySync` dan
  `GoodsReceiptSync`, keduanya memakai trait bersama
  `App\Sync\Types\Concerns\RaisedFromReference` (tarik per cabang, fetch, fingerprint,
  resolve, create, authorize).
- Adapter create (slice S3, sebelumnya belum ada):
  - `InventoryDocumentClient::createDocument` untuk GD/GR memanggil `POST …/{refNum}`.
    `{refNum}` diambil dari `InventoryCarryOver::$referenceNumber`.
  - Body sesuai spec ESB (`docs/05` [ESB-035]).
  - `updateDocument` kini menolak jenis yang tidak `editable()`.
- Perubahan DTO dan mapper:
  - `InventoryCarryOver`: tambah `referenceNumber`, `hasMultiAddress`, `hasExpiries`.
  - Mapper mengisinya untuk GD/GR, beserta cost center, project, dan aset.
  - `InventoryDraftLine`: tambah `notes` dan `productId`.
- `ReferenceResolver::targetProductOf()`: product id target untuk product detail yang
  sudah cocok (dibutuhkan baris GR).
- Rantai (Usulan §6.8):
  - GD menunjuk `target_number` GTR yang sudah terkirim. GR menunjuk `target_number` GD
    yang sudah terkirim.
  - Selama dokumen asal belum terkirim, dokumen turunan `blocked` dengan alasan "send it
    first".
  - GD selain dari Transfer Request di-block. GR dari Purchase Order di-block sampai
    Fase 5.3.
- Di-block (belum dibawa): aset, kedaluwarsa (expiry batch), multi-address, cost center,
  project.
- Test: `GoodsDeliverySyncTest` (10) dan `GoodsReceiptSyncTest` (8). Empat assertion
  draft lama (GTR/IJ/ST) disesuaikan dengan dua field baris baru.
- Docs: ADR-035 (bullet GD/GR dan Open), `docs/04` §7, `docs/05` [ESB-035],
  `docs/esb/open-questions.md` 3.1/3.2, `TODO-sync-transaksi.md` 5.2.

**Tersisa**
- Uji staging rantai GTR → GD → GR. Blocked karena **master data / keputusan bisnis**:
  cabang STCKB/STP23 belum ada di db_prod, jadi GTR belum bisa dikirim. Lihat juga
  entri (3).
- Kedaluwarsa per baris belum dibawa. Blocked karena **vendor**: open-questions 3.1/3.2.
- Fase 5.3 (PO, PI, Simple Purchase), Fase 6.

**Known issues**
- Respons create GR didokumentasikan "goodsReceiptNum left empty on create". Kalau di
  staging memang kosong, setiap kirim GR akan berakhir `unconfirmed` dan run berhenti,
  jadi perlu cara lain untuk menemukan nomornya (mis. cari penanda `[SYNC …]` di list
  GR).
- Kirim per jenis: operator harus menjalankan run GTR dulu, lalu validasi ulang GD, dan
  seterusnya. Belum ada kirim berantai otomatis.

**Assumptions / TBD**
- GR dengan `transType` selain "Purchase Order" dianggap penerimaan GD, dan `refNum`-nya
  nomor GD. Ditandai TBD di docblock `GoodsReceiptSync` dan open-questions 3.2.
- Status authorize: GD `Authorized`/`Finished`; GR `Authorized`/`Received`/`Finished`/
  `Invoice`/`Closed`. `Released` (GD) dan `Receiving` (GR) dibiarkan draft.

**Checks dijalankan**
- TDD: 18 test baru merah → hijau. `tests/Feature/TransactionSync` 201 pass.
  `tests/Feature/Inventory` + `tests/Unit` + `tests/Feature/ClosingRecaps` 657 pass,
  1 skipped.
- PHPStan, Pint: pass.
- `php artisan test` (penuh): 2359 test, 2323 pass, 0 gagal, 36 skipped.

## Update 2026-12-08 (5) — Sinkronisasi transaksi, Fase 5.3: Purchase Order

**Selesai**
- Adapter create PO ([ESB-071]), hanya untuk sinkronisasi; tidak ada form gateway:
  - `PurchaseOrderSource::createPurchaseOrder(PurchaseOrderDraft)` dan
    `PurchaseOrderClient`;
  - DTO baru `PurchaseOrderDraft` dan `PurchaseOrderDraftLine`;
  - nomor dari respons divalidasi seperti PR.
- Mapper detail PO kini menyimpan:
  - header: `costCenterId`, `projectId`, `supplierBranchId`, `importDocument`;
  - per baris: `vat`, `vatValue`, `dppValue`, `productId`.
- `SyncDocumentType::PurchaseOrder` (`purchase-order`) dan `PurchaseOrderSync`:
  - tarik per periode dan cabang (`branchIDs`);
  - cabang dan supplier lewat kode, currency lewat sign, produk lewat kode + satuan;
  - harga, diskon, PPN, DPP, foot note, due day, dan flag impor disalin;
  - PR asal (string `purchaseRequestNums`, bisa lebih dari satu) harus sudah terkirim,
    lalu nomor target-nya dikirim;
  - cost center, project, dan cabang supplier di-block; PIC supplier tidak dibawa;
  - authorize bila `Authorized`/`Finished`/`Closed` (TBD).
- `GoodsReceiptSync`: GR dengan `transType` "Purchase Order" kini menunggu PO terkirim,
  lalu menunjuk nomor PO target. Rantai PR → PO → GR lengkap.
- Test:
  - `PurchaseOrderSyncTest` (10) dan `PurchaseOrderMapperTest` (+1);
  - test GR dari PO diganti;
  - dua test halaman yang memakai `purchase-order` sebagai tipe tak dikenal kini memakai
    `purchase-invoice`;
  - fake `PurchaseOrderSource` di `BuildOutstandingRequestReportTest` ditambah method
    create.
- Docs: `docs/05` [ESB-071], ADR-035 (bullet PO; bullet GD/GR dikoreksi), `docs/04` §7,
  `docs/esb/open-questions.md` 3.2a, `TODO-sync-transaksi.md` 5.3 (nomor ESB berikutnya
  `[ESB-072]`).

**Tersisa**
- Fase 5.3: Purchase Invoice (asal GR/PO) dan Simple Purchase. Setelah itu Fase 6.
- Update PO (`PUT`) belum dibuat. Perubahan setelah kirim tetap ditangani lewat
  `changed_at_source`, seperti tipe lain.
- Uji staging rantai PR → PO → GR. Blocked karena master data (lihat entri 3).

**Known issues**
- Semantik `vat` detail PO (tarif atau flag) belum pasti. Gateway mengirim 1 bila `vat`
  atau `vatValue` > 0. Apakah ERP menghitung ulang PPN/DPP belum diketahui
  (open-questions 3.2a).

**Assumptions / TBD**
- Status PO terotorisasi: `Finished`/`Closed` dianggap terjadi setelah authorize.
- `purchaseRequestNums` detail dipisah dengan koma, titik koma, atau spasi.

**Checks dijalankan**
- TDD: test PO, GR-dari-PO, dan mapper merah → hijau.
- `tests/Feature/TransactionSync`, `tests/Unit`, `tests/Feature/PurchaseOrders`,
  `tests/Feature/PurchaseRequests`: 696 pass.
- PHPStan, Pint: pass.
- `php artisan test` (penuh): 2370 test, 2334 pass, 0 gagal, 36 skipped.

## Update 2026-12-08 (6) — Sinkronisasi transaksi, Fase 5.3: Purchase Invoice

**Selesai**
- Adapter create PI ([ESB-072]), hanya untuk sinkronisasi; tidak ada form gateway:
  - `PurchaseInvoiceSource::createPurchaseInvoice(PurchaseInvoiceDraft)` dan
    `PurchaseInvoiceClient`;
  - DTO baru `PurchaseInvoiceDraft`, `PurchaseInvoiceDraftLine`,
    `PurchaseInvoiceDraftCost`;
  - nomor dari respons divalidasi seperti PO.
- Mapper detail PI kini menyimpan:
  - header: `hasUnverifiedDetails`;
  - per baris: `qtyGoods`, `taxId`, `taxRate`, `vat`, `vatValue`, `vatTotal`,
    `dppValue`, `luxuryItem`, `poPrice`, `poDiscount`, `costCenterId`, `projectId`.
    Angka pajak tidak ditampilkan di layar.
- `SyncDocumentType::PurchaseInvoice` (`purchase-invoice`) dan `PurchaseInvoiceSync`:
  - tarik per periode dan cabang (`branchIDs`); create tidak membawa cabang;
  - supplier lewat kode, currency lewat sign, produk lewat kode + satuan, akun biaya
    harus aktif di DB 2;
  - tiap baris menunjuk GR yang sudah terkirim, atau PO bila `refNum` = nomor PO baris;
    nomor target-nya dikirim sebagai `refNum`;
  - harga, diskon, angka pajak, dan total header disalin nama ke nama;
  - cost center, project, dan `unverifiedDetails` di-block (pajak tambahan `taxID`
    awalnya di-block; sejak entri (7) dicocokkan lewat nama + tarif);
  - authorize bila `Authorized`/`Paid`/`Closed` (TBD).
- Test: `PurchaseInvoiceSyncTest` (11), `PurchaseInvoiceMapperTest` (+3). Dua test
  halaman yang memakai `purchase-invoice` sebagai tipe tak dikenal kini memakai
  `sales-invoice`.
- Docs: `docs/05` [ESB-072], ADR-035 (bullet PI), `docs/04` §7,
  `docs/esb/open-questions.md` 3.2b, `TODO-sync-transaksi.md` 5.3 (nomor ESB berikutnya
  `[ESB-073]`).

**Tersisa**
- Fase 5.3: Simple Purchase. Setelah itu Fase 6.
- Update PI (`PUT`) belum dibuat.
- Uji staging rantai PR → PO → GR → PI. Blocked karena master data (lihat entri 3).

**Known issues**
- Pemetaan `vatValue`/`vatTotal` antara detail dan create belum pasti (spec create
  menukar nama kolom). Gateway menyalin nama ke nama (open-questions 3.2b).

**Assumptions / TBD**
- Baris PI yang `refNum`-nya sama dengan `purchaseNumber` dianggap ditagih langsung
  dari PO.
- Status PI terotorisasi: `Authorized`/`Paid`/`Closed`.
- Total header (`referenceTotal`, `costTotal`, `invoiceTotal`) dikirim apa adanya.

**Checks dijalankan**
- TDD: 13 test PI (sync + mapper) merah → hijau.
- `tests/Feature/TransactionSync`, `tests/Unit`, `tests/Feature/PurchaseInvoices`:
  613 pass.
- PHPStan, Pint: pass.
- `php artisan test` (penuh): 2384 test, 2348 pass, 0 gagal, 36 skipped.

## Update 2026-12-08 (7) — Sinkronisasi transaksi, Fase 5.3: Simple Purchase (Fase 5.3 selesai)

**Selesai**
- Adapter create Simple Purchase ([ESB-073]), hanya untuk sinkronisasi; tidak ada form:
  - `SimplePurchaseSource::createSimplePurchase(SimplePurchaseDraft)` dan
    `SimplePurchaseClient`;
  - DTO baru `SimplePurchaseDraft`, `SimplePurchaseDraftLine`,
    `SimplePurchaseDraftCost`;
  - selalu `flagDraft` 1 (nilai 0 dari vendor berarti langsung authorize);
  - `mode` 1 bila ada baris, 2 bila hanya biaya.
- Mapper detail SP kini menyimpan `locationId`, `paymentId`, `cashAccountNumber` (header
  `coaNo`), `dueDays` (integer `dueDate`), `costCenterId`, `projectId`,
  `hasExpirations`, dan per baris `taxId`, `taxRate`, `vat`, `vatValue`, `dppValue`,
  `luxuryItem`, `pricelistPrice`. Tidak ditampilkan di layar.
- `ReferenceResolver::tax()` (baru): pajak dicocokkan lewat nama + tarif dari
  `/tax/list`, harus tepat satu; diingat di `sync_reference_mappings` (tipe `tax`).
  Dipakai SP dan PI (pajak tambahan PI tidak lagi di-block).
- `SyncDocumentType::SimplePurchase` (`simple-purchase`) dan `SimplePurchaseSync`:
  - tarik per cabang (list hanya menerima satu `branchID`);
  - cabang lewat kode, lokasi lewat nama di cabang DB 2, supplier lewat kode, currency
    lewat sign, produk lewat kode + satuan (tidak boleh dobel), pajak lewat nama + tarif;
  - tunai: akun kas wajib dan harus aktif di DB 2; kredit: tanpa akun, term hari dan
    jatuh tempo disalin; metode bayar lain di-block;
  - akun biaya harus aktif; catatan baris/biaya maks. 200 karakter;
  - cost center, project, dan kedaluwarsa di-block; PIC supplier dan pembayaran tidak
    dibawa;
  - authorize bila `Authorized`/`Paid`/`Closed` (TBD).
- Test: `SimplePurchaseSyncTest` (13), `SimplePurchaseMapperTest` (+2),
  `PurchaseInvoiceSyncTest` (+1: pajak tambahan dicocokkan).
- Docs: `docs/05` [ESB-073] (+ catatan pajak di [ESB-072]), ADR-035 (bullet SP, bullet
  PI dikoreksi), `docs/04` §7, `docs/esb/open-questions.md` 3.2c,
  `TODO-sync-transaksi.md` 5.3 (selesai; nomor ESB berikutnya `[ESB-074]`).

**Tersisa**
- Fase 6 (operasional rutin).
- Update PO/PI/SP (`PUT`) belum dibuat; perubahan setelah kirim tetap lewat
  `changed_at_source`.
- Uji staging tipe Fase 5.3. Blocked karena master data (lihat entri 3).

**Known issues**
- `mode` SP diturunkan dari ada/tidaknya baris (detail tidak mengembalikannya).
- Arti `vat` vs `vatValue` di SP belum pasti; disalin nama ke nama (open-questions 3.2c).

**Assumptions / TBD**
- Pajak dengan nama + tarif sama dianggap pajak yang sama di DB 2.
- Status SP terotorisasi: `Authorized`/`Paid`/`Closed`.

**Checks dijalankan**
- TDD: test SP (sync + mapper) dan test PI pajak merah → hijau.
- `tests/Feature/TransactionSync`, `tests/Unit`, `tests/Feature/SimplePurchases`,
  `tests/Feature/PurchaseInvoices`: 678 pass.
- PHPStan, Pint: pass.

## Update 2026-12-08 (8) — Master data sync: keputusan dan rencana (ADR-036, belum ada kode)

**Selesai**
- Keputusan owner untuk sinkronisasi master data DB 1 → DB 2 dicatat di **ADR-036**:
  - modul awal: Supplier Category, Supplier, Pricelist, Customer, Customer Pricelist;
    modul berikutnya ditentukan owner kemudian;
  - **operator memilih Create atau Update** per data, setelah melihat data sumber,
    data DB 2 yang cocok, dan field yang berubah; gateway tidak pernah memilih;
  - semua data disalin (kontak, rekening bank, kode produk supplier);
  - pricelist di-authorize otomatis setelah dibuat;
  - push/pull bawaan ESB tidak dipakai: tidak mencakup supplier, dan relasi
    parent–child akan hilang (nantinya hanya `db_prod`).
- Rencana kerja: `TODO-master-sync.md` (Fase M0–M5). Kontrak terpisah
  `SyncableMaster` + tabel `sync_master_records`; tidak mencampur `sync_documents`.

**Tersisa**
- Fase M1 (fondasi) belum dimulai.
- Supplier create/update terblokir open-questions 2.8 (`greetingID`, rekening bank saat
  `PATCH`). Customer belum punya client write.
- Kunci pricelist / customer pricelist masih asumsi; cek di staging.

**Assumptions / TBD**
- Kunci: kategori supplier = nama; supplier/customer = kode; pricelist = supplier +
  produk + satuan + currency; customer pricelist = customer + produk + satuan + currency.

**Checks dijalankan**
- Hanya dokumentasi; tidak ada kode yang berubah.

## Update 2026-12-09 — Master sync Fase M1–M3 + Supplier Category (ADR-036)

**Selesai**
- Fondasi (M1): tabel `sync_master_runs`, `sync_master_records`,
  `sync_master_record_events`; enum di `app/Sync/Masters/`; kontrak `SyncableMaster` +
  registry `SyncMasterTypes`; `StartMasterSyncRun`; permission `master-sync.view|run`
  (Super Admin); lima audit action `master-sync.*`.
- Tarik + bandingkan (M2): `App\Actions\MasterSync\PullSyncMasters` dan
  `CompareSyncMasters` (+ job dengan nama sama). Hanya membaca.
- Kirim (M3): `SendSyncMaster`, sinkron per data. Operator memilih Create/Update;
  perbandingan diulang tepat sebelum write dan ditolak bila berbeda dari yang dilihat
  operator. Tanpa retry; `unconfirmed` diselesaikan dengan "I have checked db2" lalu
  dibandingkan ulang.
- Halaman `/master-sync` (daftar per jenis, filter per hasil, riwayat run) dan
  `/master-sync/records/{id}` (sumber vs db2 berdampingan, field yang berubah,
  penjelasan + peringatan tiap aksi, konfirmasi). Sidebar "Master sync" (System).
- Modul pertama: **Supplier Category** (`SupplierCategoryMaster`).
- ADR-036 "Decided since" dan `TODO-master-sync.md` M1–M4 diperbarui.

**Tersisa**
- Modul Pricelist, Customer Pricelist, Customer; Supplier masih `[!]` (open-questions
  2.8).
- Kirim beberapa data sekaligus; test komponen `master-sync/index`.
- Uji di staging (M5).

**Assumptions / TBD**
- Filter nama di `GET /supplier/category/list` tidak dipakai (tidak terdokumentasi
  cocok persis); list db2 dibaca utuh, maks. 5.000 kategori.
- Create kategori yang dijawab tanpa `supplierCategoryID` → `unconfirmed`.

**Checks dijalankan**
- TDD: `SupplierCategoryMasterSyncTest` (16) dan `MasterSyncPageTest` (10) merah → hijau;
  `show.test.tsx` (4).
- PHPStan, Pint, `tsc --noEmit`, `vp check`, `npm run build`: pass.

## Update 2026-12-09 (2) — Master sync Customer Pricelist (ADR-036)

**Selesai**
- `App\Sync\Masters\Types\CustomerPricelistMaster` + `SyncMasterType::CustomerPricelist`
  ("Customer price"). Kunci: nama customer + kode produk + satuan + currency + tanggal
  harga; update mengubah harga dan tanggal kedaluwarsa.
- `ReferenceResolver::customerNamed()` (list customer db2 per halaman, dibaca sekali) dan
  `currencyNamed()` (nama atau sign).
- `PullSyncMasters`: kunci ganda di sumber → baris pertama dipakai, sisanya dihitung
  `duplicate` (counts run punya kunci baru `duplicate`).
- ADR-036 "Decided since" dan `TODO-master-sync.md` M4 diperbarui.

**Assumptions / TBD (cek di staging)**
- ERP menerima beberapa baris customer + produk + currency dengan tanggal harga berbeda.
- `currencyName` di list customer pricelist berisi nama atau sign (keduanya dicocokkan).
- Create dijawab tanpa id → list db2 dibaca ulang; tidak tepat satu baris → `unconfirmed`.

**Checks dijalankan**
- TDD: `CustomerPricelistMasterSyncTest` (10) + 1 test di `MasterSyncPageTest` merah → hijau;
  seluruh `tests/Feature/MasterSync` (37) hijau.
- PHPStan, Pint: pass. Suite penuh: 2437 test, 2401 lulus, 36 skipped, 0 gagal.

## Update 2026-12-09 (3) — Master data Customer + master sync Customer ([ESB-074], ADR-036)

**Selesai**
- Modul Master data → **Customers**: daftar, detail (kontak, cabang customer, rekening
  bank, alamat pajak), create / edit, delete (didahului `validation-before-delete`) /
  restore. Client `CustomerClient` + `CustomerMapper`, action `CustomerWrites`,
  controller `Customers\*`, halaman `customers/{index,show,form}`, sidebar "Customers".
- Permission `customers.manage` (belum dipegang role); audit `customer.*`.
- Lookup `customer-categories` (`GET /customer/category?flagActive=1`).
- Greeting kontak: config `esb.customer_greetings` (`ESB_CUSTOMER_GREETINGS="1:Bapak,2:Ibu"`),
  `App\Support\CustomerGreetings`. Keputusan owner 2026-12-09.
- Master sync **Customer** (`CustomerMaster`); `ReferenceResolver::customerCategory()`
  (nama) dan `salesRepresentative()` (kode).
- Diperbaiki sekalian (sisa fase M1–M3): `navigation.test.ts` belum memuat "Master sync";
  `master-sync/show.tsx` memakai warna palet mentah → token `bg-warning/10`.

**Perlu dari owner**
- Isi `ESB_CUSTOMER_GREETINGS` di `.env` dengan ID greeting yang benar dari ERP. Tanpa
  itu form customer tidak bisa disimpan (ada peringatan di form).

**Assumptions / TBD** — `docs/esb/open-questions.md` 2.9
- ID greeting sama di semua company; PUT dengan field kosong tidak dikirim; tepat satu
  kontak default; hasil create `result.customerID`.

**Checks dijalankan**
- TDD: `CustomerTest`, `CustomerFormTest`, `CustomerWriteTest`, `CustomerMasterSyncTest`,
  baris baru di `LookupTest`, `customers/form.test.tsx` merah → hijau.
- PHPStan, Pint, `tsc --noEmit`, `vp check`, `vp test` (528), `npm run build`: pass.
- Suite PHP penuh: 2487 test, 2446 lulus, 41 skipped, 0 gagal.

## Update 2026-12-09 (4) — Master sync Customer: email kontak ditolak ERP

**Masalah (dilaporkan owner):** "Update in db_prod" gagal dengan
`CustomerRequest.PicCustomer[0].Email: failed to validate email`. ESB memvalidasi email
setiap PIC lebih ketat dari RFC (spasi, tanpa titik domain, beberapa alamat ditolak),
dan gateway mengirim email db1 apa adanya.

**Perbaikan**
- `CustomerMapper`: email dan HP kontak di-trim saat dibaca.
- `CustomerMaster::resolve()`: email kontak sumber yang tidak lolos
  `FILTER_VALIDATE_EMAIL` → `blocked` dengan alasan per kontak ("Correct it in default,
  then pull again").
- `CustomerMaster::update()`: kontak yang hanya ada di db2 (ikut dikirim ulang) dengan
  email yang ditolak ERP → tidak dikirim, outcome `Stopped`, status dikembalikan.
- Form Master data Customer: aturan `email:filter` (sama dengan pemeriksaan di atas).
- Record yang sudah `failed` di environment owner: jalankan **Pull and compare** lagi;
  alasan block-nya akan tampil.

**Checks:** `CustomerMasterSyncTest` (+2), `CustomerFormTest` (+2 kasus) merah → hijau;
`tests/Feature/MasterSync` + `tests/Feature/Customers` hijau; PHPStan, Pint pass.

## Update 2026-12-09 (5) — Master sync Pricelist (supplier price) ([ESB-075], ADR-036)

**Keputusan owner:** update pricelist = edit pricelist aktif lewat `PUT /pricelist/{id}`.

**Selesai**
- `App\Sync\Masters\Types\PricelistMaster` + `SyncMasterType::Pricelist` ("Supplier price").
  Kunci: kode supplier + kode produk + satuan + sign currency + tanggal harga; kode dan sign
  dibaca dari lookup tiap sisi (nama bisa beda antar DB). Cabang spesifik dicocokkan lewat
  kode; tanpa expire date → `blocked`.
- Create: `POST /pricelist` → proposal baru dicari (daftar waiting dibaca sebelum & sesudah)
  → **authorize otomatis**. Tidak ketemu / lebih dari satu / authorize gagal → `unconfirmed`
  dengan nomor proposal; proposal tidak dihapus.
- Update: `GET /pricelist/{id}` dulu untuk memastikan id itu harga yang sama (open-questions
  2.4), lalu `PUT /pricelist/{id}`. Beda → tidak dikirim (`Stopped`).
- `PricelistSource::findPrice()` / `updatePrice()`, `PricelistEntry::$currencyId`.
- `SendSyncMaster`: tipe master bisa menghentikan kirim sebelum write
  (`SyncMasterNotWritten`) atau melaporkan write yang hasilnya tidak pasti
  (`SyncMasterWriteUnconfirmed`).
- Penjelasan aksi Create untuk Pricelist menyebut proposal + authorize otomatis.
- Docs: `[ESB-075]`, ADR-036 "Decided since", open-questions 2.4, `TODO-master-sync.md`.

**Assumptions / TBD (cek di staging)**
- `ID` di list pricelist = `pricelistID` untuk GET/PUT (dijaga pemeriksaan sebelum PUT).
- `POST /pricelist` selalu menjadi proposal status 38 (Waiting For Approval).
- `PUT /pricelist/{id}` tidak membuat proposal baru dan tidak mengubah nomor pricelist.

**Tersisa (master sync)**
- Supplier `[!]` (open-questions 2.8); kirim beberapa data sekaligus; test komponen
  `master-sync/index`; M5 (uji staging, docs/04).

**Checks:** TDD — `PricelistMasterSyncTest` (12), `MasterSyncPageTest` (+1),
`PricelistMapperTest` (+2) merah → hijau; `tests/Feature/MasterSync` (59) hijau; Pint,
PHPStan pass. Suite PHP penuh: 2504 test, 2463 lulus, 41 skipped, 0 gagal. Tidak ada
perubahan frontend (jenis master baru datang dari server).

## Update 2026-12-09 (6) — Master sync: kirim massal, test halaman index, docs/04

**Selesai**
- Kirim beberapa data sekaligus: centang di daftar `/master-sync` → "Create N in db2"
  (hanya hasil `new`) atau "Update N in db2" (hanya `different`), dialog konfirmasi
  menyebut environment dan daftar data. `POST /master-sync/send-many`
  (`SendManyMasterRecordsRequest`, maks 50, satu jenis + pasangan koneksi) →
  `SendSyncMaster::handleMany()`: satu run `send`, tiap data dibandingkan ulang dengan
  `compared_hash` dari daftar; ditolak → `failed` dan lanjut; `unconfirmed`/terhenti/busy
  → berhenti, sisanya `not_sent`. Toast merangkum hasilnya.
- Daftar mengirim `comparedHash` dan `environment`.
- Test komponen `master-sync/index.test.tsx` (6).
- `docs/04` bagian 7b Master Data Sync; ADR-036 "Decided since" (bulk send);
  `TODO-master-sync.md` M2/M3/M5.

**Tersisa (master sync)**
- Supplier `[!]` (open-questions 2.8); `sync_reference_map` ikut modul Supplier.
- M5: uji tiap modul di staging.

**Checks:** TDD — `MasterSyncBulkSendTest` (7), `index.test.tsx` (4 baru merah → hijau),
`MasterSyncPageTest` (+3 asersi); `tests/Feature/MasterSync` 66 hijau; Pint, PHPStan,
`tsc --noEmit`, `vp check`, `vp test` (534), `npm run build`: pass. Suite PHP penuh:
2511 test, 2470 lulus, 41 skipped, 0 gagal (run pertama 1 gagal tanpa rincian, run ulang
bersih — kemungkinan test yang flaky; belum diidentifikasi).

## Update 2026-12-09 (7) — Master sync Supplier ([ESB-076], ADR-036)

**Keputusan owner (open-questions 2.8):** greetingID kontak disalin apa adanya; paymentID
tidak disalin (create kosong, update memakai milik db2); update mengirim daftar rekening
lengkap (sumber + yang hanya ada di db2).

**Selesai**
- `App\Sync\Masters\Types\SupplierMaster` + `SyncMasterType::Supplier`. Kunci kode/nama;
  detail sumber per supplier; kategori lewat nama; COA hutang & uang muka harus aktif;
  kode produk supplier → kode produk sumber (`product-detail/browse` lewat nama) → product
  detail db2 lewat kode + satuan. Update: baris sumber membawa ID baris db2 (kontak lewat
  nama, rekening lewat nomor, kode produk lewat product detail) + baris yang hanya ada di
  db2; kontak db2 bukan default lagi bila sumber punya default.
- `SupplierSource::createSupplier()` / `updateSupplier()` (`POST /supplier`,
  `PATCH /supplier/{id}`), `SupplierDraft`, `SupplierMapper::requestFrom()`;
  `SupplierContact::$greetingId`, `SupplierProduct::$rowId`.
- `ReferenceResolver::supplierCategoryNamed()` dan `sourceProductDetailCode()`.
- Penjelasan aksi Supplier menyebut nasib metode bayar.
- Docs: `[ESB-076]`, ADR-036, open-questions 2.8, `docs/04` 7b, `TODO-master-sync.md`.

**Assumptions / TBD (cek di staging)**
- ID greeting sama antar company; `bankID` di detail = ID baris rekening.
- `POST /supplier` tidak mengembalikan id (list db2 dibaca ulang).
- Lampiran supplier tidak disalin.

**Tersisa (master sync):** M5 uji staging semua modul.

**Diputuskan (2026-12-10):** item M3 "data DB 2 yang dibuat master sync dicatat di
`sync_reference_map`" ditutup sebagai **tidak diperlukan**. Resolver transaksi menemukan
supplier buatan master sync lewat kode dan mengingatnya sendiri. Kalau master sync ikut
menulis ke peta, pencocokan nama (untuk supplier tanpa kode) akan masuk ke sync transaksi,
padahal B1 = match by code. Catatan terpisah (belum jadi item): baris peta tidak pernah
dicek ulang, jadi kalau entitas di DB 2 dibuat ulang dengan ID baru, barisnya harus dihapus
manual (atau pakai opsi `refresh_mapping` saat validasi).

**Checks:** TDD — `SupplierMasterSyncTest` (8), `MasterSyncPageTest` (+1) merah → hijau;
`tests/Feature/MasterSync` 75 hijau; `tests/Feature/Suppliers` + unit ESB hijau; Pint,
PHPStan pass. Suite PHP penuh: 2520 test, 2479 lulus, 41 skipped, 0 gagal. Tidak ada
perubahan frontend.

## Update 2026-12-10 (1) — Master sync: email placeholder ERP `_@_._` tidak lagi di-block

**Masalah (dilaporkan owner):** supplier dengan kontak "Admin" di-block:
`Contact "Admin": email "_@_._" is not an address the ERP accepts.` Nilai `_@_._` adalah
isi bawaan ERP untuk kontak tanpa email (GET mengembalikannya; aplikasi ERP tidak mewajibkan
email). Owner memutuskan nilai ini dikirim kembali apa adanya.

**Perbaikan**
- `App\Sync\Masters\ContactEmail::accepted()` (baru) menggantikan `acceptedEmail()` yang
  dulu terduplikasi di `CustomerMaster` dan `SupplierMaster`; `_@_._` (`ERP_NO_EMAIL`)
  diterima, selain itu tetap `FILTER_VALIDATE_EMAIL`.
- Berlaku untuk block saat compare dan untuk kontak yang hanya ada di db2 saat Update.

**Belum terverifikasi (staging):** apakah POST/PATCH ESB menerima `_@_._` (validator email
ESB menolak `budi@`). Kalau ditolak, record jadi `failed` dengan pesan ESB; tidak ada yang
tertulis.
- Form Master data Customer ikut menerima `_@_._`: `SaveCustomerRequest` memakai
  `ContactEmail::accepted()` (menggantikan `email:filter`), dan input email di
  `customers/form.tsx` jadi `type="text" inputMode="email"` karena browser menolak `_@_._`
  pada `type="email"`.

**Checks:** TDD — `SupplierMasterSyncTest` (+1), `CustomerMasterSyncTest` (+2), `CustomerFormTest` (+1),
`customers/form.test.tsx` (+1) merah → hijau;
`--filter "MasterSync|Customer"` 159 lulus, 15 skipped; PHPStan, Pint pass.

## Update 2026-12-10 (2) — `_@_._` dikirim sebagai "tanpa email"

**Masalah (dilaporkan owner):** Update customer ke db_prod gagal:
`CustomerRequest.PicCustomer[0].Email: failed to validate email` — ESB menolak `_@_._`
saat ditulis (risiko yang dicatat di Update (1)).

**Perbaikan**
- `ContactEmail` pindah ke `App\Integrations\ESB\ContactEmail` (perilaku ERP, dipakai
  mapper). Baru: `forRequest()` mengubah `_@_._` jadi tanpa email.
- `CustomerMapper::requestFrom()` dan `SupplierMapper::requestFrom()` memakainya: kontak
  dengan `_@_._` dikirim tanpa field `email`, sehingga ERP mengisi `_@_._` sendiri seperti
  aplikasinya. Payload, draft dan perbandingan tetap memakai `_@_._` apa adanya.
- Berlaku juga untuk form Master data Customer.

**Belum terverifikasi (staging):** ERP memang mengisi `_@_._` untuk kontak tanpa email
(kalau tidak, compare berikutnya akan menampilkan perbedaan email kontak itu).

**Checks:** TDD — 3 test placeholder diubah (body tanpa `email`) merah → hijau;
`--filter "MasterSync|Customer|Supplier"` 253 lulus, 25 skipped; Pint pass.

## Update 2026-12-14 (1) — Master sync Supplier: create menyalin `paymentID` 1/2

**Masalah:** create supplier ke db_prod ditolak ESB: "SupplierRequest.PaymentID: PaymentID
data is not found". Create sebelumnya sengaja tidak mengirim `paymentID` (keputusan
2026-12-09), padahal spec menulis "Payment method ID. Must exist." dan db_prod mewajibkannya.

**Keputusan owner (2026-12-14):** create menyalin `paymentID` sumber bila 1 (cash) / 2
(credit); kosong/0/nilai lain → `blocked` dengan alasan. Update tetap memakai milik db2.
Dasar: `paymentID` supplier dianggap id cash/credit ESB Core yang sama dengan customer &
transaksi (contoh spec mengirim 2), bukan payment method POS [ESB-028]. Belum dikonfirmasi
vendor (open-questions 2.8).

- `SupplierMaster`: `paymentMethodId` ikut draft & fingerprint (perubahan payment di sumber
  = data berubah saat pull; record yang ada akan "repulled" sekali), block reason di `resolve()`.
- Docs: `05-api-integration.md` [ESB-076], `open-questions.md` 2.8, `TODO-master-sync.md`.

**Checks:** TDD — `SupplierMasterSyncTest` (+4: draft/POST membawa paymentID, block untuk
null/0/7, perubahan payment = repulled) merah → hijau; `tests/Feature/MasterSync` 82 lulus;
PHPStan, Pint pass.

**Tindak lanjut di db_prod:** record supplier yang `failed` → "Pull and compare" lagi, lalu
Create ulang.

## Update 2026-12-14 (2) — Master sync Supplier: payment ikut compare & update

**Keputusan owner (2026-12-14):** `paymentMethodId` masuk field yang dibandingkan
("Payment (1 cash, 2 credit)"), dan Update mengirim `paymentID` sumber (bukan milik db2),
sama seperti Customer. Menggantikan "update memakai milik db2" dari Update 2026-12-14 (1).

- `SupplierMaster`: `FIELDS` + `paymentMethodId`; `draftOf()` membaca payment dari draft
  (create & update). Supplier yang payment-nya beda dengan db tujuan akan tampil
  `different` setelah compare berikutnya.
- Komentar `SupplierMapper` yang masih bilang nomor rekening dipotong 4 digit dibetulkan
  (nomor disimpan utuh).

**Checks:** TDD — `SupplierMasterSyncTest` (compare memuat payment 1 → 2; update mengirim
`paymentID` 2) merah → hijau; `tests/Feature/MasterSync` 82 lulus; PHPStan, Pint pass.
- `CustomerMasterSyncTest` (+1 test, +4 assert): draft membawa `paymentId`, beda payment
  db2 (1) vs sumber (2) tampil sebagai difference, POST & PUT mengirim `paymentID` sumber.
  Perilaku sudah ada (test penjaga regresi); diverifikasi gagal bila payment dihapus dari
  `FIELDS`/`draftOf()`. `tests/Feature/MasterSync` 83 lulus.

## Update 2026-12-14 (3) — Log payload penolakan validasi ESB (ADR-037)

**Latar**: sync master Customer Pricelist gagal dengan "The ERP service rejected this
request as invalid (reference: fb1e1c5a-…)". ESB menjawab `EC03100003` dengan `errors[]`
kosong, sehingga tidak ada keterangan field mana yang ditolak.

**Selesai**
- `EsbClient`: bila panggilan berakhir `EsbValidationException`, tulis warning
  `ESB validation refusal payload` ke log aplikasi (bukan `integration_logs`) dengan
  `correlation_id` sama + `request_query`, `request_body`, `request_files` (nama saja),
  `response_body`. Key rahasia → `[redacted]` di semua kedalaman, isi file tidak pernah
  dilog, body > 16 KiB dipotong `[truncated]`. Toggle `ESB_LOG_VALIDATION_PAYLOADS`
  (`esb.logging.validation_payloads`, default on). ADR-037; docs/11 & docs/05 diperbarui.
- `EsbClientTest` +7 test (5 merah → hijau; 2 penjaga: kegagalan lain & flag off tidak
  log). PHPStan: 1 temuan lama (`assertNotNull` baris 498, bukan dari perubahan ini).

**Berikutnya**
- Ulangi sync customer pricelist di server, lalu cari reference baru di log untuk melihat
  body yang ditolak ESB.

## Update 2026-12-14 (4) — Harga bulat dikirim sebagai integer (customer pricelist & pricelist)

**Temuan (dari log ADR-037, production)**: `customer-pricelist.create` ditolak
`EC03100003` "invalid JSON syntax please check your payload". Body kita mengirim
`"price":19000.0` (float dari master sync, `json_encode` menulis `.0`); field lain normal.

**Selesai**
- `PricelistDraftLine` menyimpan harga bulat sebagai `int` (pecahan tetap float), jadi
  body ESB berisi `"price":19000`. Berlaku untuk customer pricelist & pricelist supplier,
  dari form maupun master sync. docs/05 [ESB-070] dicatat.
- Test: `CustomerPricelistMapperTest` +2, `PricelistMapperTest` +1 (merah → hijau);
  filter `Pricelist` 112 lulus; Pint, PHPStan pass.

**Berikutnya**
- Deploy, ulangi sync customer pricelist. Kalau harga pecahan (mis. 12500.5) juga ditolak,
  berarti ESB hanya menerima integer — perlu keputusan owner.

## Update 2026-12-14 (5) — Master sync Pricelist: supplier tanpa kode dicocokkan lewat nama (ADR-038)

**Latar**: production blocked "Supplier "AROMA JAYA" has no code at default, so it cannot
be matched in db_prod." Owner memilih fallback nama khusus master sync pricelist.

**Selesai**
- `ReferenceResolver::supplierByCodeOrName()`: supplier sumber aktif tanpa kode → satu
  supplier aktif db tujuan dengan nama sama (abaikan huruf besar/kecil & spasi); 0 / >1 →
  blocked dengan alasan. Tidak disimpan ke `sync_reference_map`; `supplier()` (sync
  transaksi) tetap B1 = kode.
- `PricelistMaster`: pakai method itu; harga db tujuan juga diindeks lewat nama supplier;
  draft hasil cocok-nama tanpa `supplierCode` sehingga create menemukan harganya.
- `PricelistMasterSyncTest` +4 (merah → hijau, pesan production tereproduksi).
  `MasterSync|TransactionSync` 323 lulus; Pint pass; PHPStan: 6 temuan lama di test
  (baris 144–168, 567), bukan dari perubahan ini.

## Update 2026-12-14 (6) — Koreksi: penolakan "invalid JSON syntax" BUKAN karena 19000.0

Setelah deploy, production tetap menolak `customer-pricelist.create` (`"price":19000`) dan
juga `pricelist.create` dengan pesan sama. Body cocok persis dengan skema OpenAPI vendor
(diunduh ulang 2026-12-14). Dugaan Update (4) salah; komentar & docs/05 dikoreksi, harga
bulat tetap dikirim sebagai int (tidak berbahaya). Penyebab belum diketahui — dicatat di
`docs/esb/open-questions.md`. Langkah berikutnya: tangkap payload yang dikirim web ESB
Core sendiri saat membuat customer pricelist / pricelist, lalu bandingkan.

## Update 2026-12-14 (7) — Katalog ESB di-regenerate (vendor 2026-12-14)

**Selesai**
- `docs/esb/generate-catalog.py` dijalankan ulang dari sumber vendor yang diunduh
  2026-12-14. Core 1224 → **1232**, OMS 38 → **40** (total 1272). Tidak ada versi operasi
  yang berubah; endpoint pricelist / customer pricelist tidak berubah (hanya judul picker).
- Core **+12**: `GET /inventory/stock-list/details/export`,
  `GET /inventory/stock-opname/latest-stock-date`,
  `GET /purchase/purchase-request/{purchaseRequestNum}/authorize-preview`,
  `GET /purchase/simple-purchase/pricelist-prices`,
  `PATCH /inventory/stock-opname/{stockOpnameNum}/reject`,
  `POST /inventory/stock-opname/booked-qty`, `POST /inventory/stock-opname/live-stock-qty`,
  `POST /purchase/purchase-request/create-preview`,
  `POST /report/pos-settlement-report/{detail,detail/export,summary,summary/export}`.
- Core **−4**: `GET /purchase/purchasing-dashboard/comparison`,
  `GET /report/pos-settlement-report{,/export,/summarize}` (diganti versi POST di atas).
  Tidak satu pun dipakai gateway.
- OMS **+2**: `GET /extv1/master/voucher`, `POST /extv1/master/branch`.
- Vendor mengganti semua nama grup Core jadi "Induk › Anak" (mis. `Master Product` →
  `Master - Product › Product`) dan banyak judul operasi. Grup hanya dipakai sebagai nilai
  filter dari data, jadi tidak ada kode aplikasi yang bergantung.
- Test disesuaikan: `ImportEndpointCatalogTest`, `EndpointCatalogTest` (126 grup: "Report"
  Core kini "Report › Report", tidak lagi bentrok dengan OMS), `DatabaseSeederTest`;
  README. `EndpointCatalog` 18 + `DatabaseSeederTest` 4 lulus.

**Berikutnya**
- Jalankan `php artisan esb:import-catalog` di server setelah deploy agar halaman katalog
  ikut terbarui.

## Update 2026-12-14 — Handoff sesi (pricelist sync production, log validasi, katalog)

Ringkasan sesi; rinciannya di Update 2026-12-14 (3)–(7) di atas.

**Selesai**
- Di-commit owner (`189b0d7`, `0c86827`):
  - Log payload penolakan validasi ESB (ADR-037): `EsbClient` menulis warning
    `ESB validation refusal payload` (body request/respons, redaksi rahasia, tanpa isi
    file, maks 16 KiB) ke log aplikasi; toggle `ESB_LOG_VALIDATION_PAYLOADS`.
  - Master sync Pricelist: supplier sumber tanpa kode dicocokkan lewat nama (ADR-038,
    `ReferenceResolver::supplierByCodeOrName()`, indeks nama di `PricelistMaster`).
  - `PricelistDraftLine`: harga bulat dikirim sebagai int.
- **Belum di-commit** (working tree):
  - Katalog ESB di-regenerate (Core 1232, OMS 40; grup Core kini "Induk › Anak"),
    test katalog/seeder, README.
  - Koreksi komentar/docs bahwa `19000.0` BUKAN penyebab penolakan pricelist
    (`PricelistDraftLine`, `CustomerPricelistMapperTest`, docs/05 [ESB-070]),
    `docs/esb/open-questions.md`, TODO.md (Blocked).
- Dicek, tidak perlu diubah: customer pricelist sudah mencocokkan customer lewat nama.

**Tersisa**
- Penyebab penolakan create pricelist di production (lihat Known issues).
- Setelah deploy: `php artisan esb:import-catalog` di server; Compare ulang pricelist
  AROMA JAYA untuk memastikan fallback nama bekerja di data nyata.
- Putuskan apakah `ESB_LOG_VALIDATION_PAYLOADS` tetap on di production (ADR-037 Open:
  akses & retensi log).

**Known issues**
- `POST /customer-pricelist` dan `POST /pricelist` ditolak production `EC03100003`
  "invalid JSON syntax please check your payload" (`errors: null`), padahal body sesuai
  skema OpenAPI vendor (dicek dengan spec yang diunduh 2026-12-14). Create harga di master
  sync Customer Pricelist & Pricelist tidak bisa jalan. Belum diperbaiki karena
  penyebabnya belum diketahui; satu dugaan (format harga) sudah terbukti salah. Dugaan
  berikutnya, BELUM terbukti: field tanggal (`priceDate`/`expireDate`) — dua endpoint ini
  satu-satunya write yang gagal dan satu-satunya yang membawa tanggal. Jangan deploy
  tebakan lain tanpa bukti. Blocked oleh vendor/data: perlu payload dari web ESB Core
  (DevTools) atau jawaban tim ESB — TODO.md "Blocked — needs answers from the ESB team".
- PHPStan, temuan lama di test (bukan dari sesi ini): `EsbClientTest` baris 498
  (`assertNotNull`), `PricelistMasterSyncTest` baris 144–168 dan 567 (tipe array query /
  shape `$lookups`).

**Assumptions / TBD**
- Nama supplier unik per database ERP (dasar fallback nama ADR-038; `supplierName*`
  unique di create vendor) — ADR-038 Consequences.
- Redaksi log berdasar nama key (`EsbClient::SECRET_KEY_PATTERN`) — ADR-037 Consequences.
- Penyebab penolakan pricelist — TBD di `docs/05-api-integration.md` [ESB-070] dan
  `docs/esb/open-questions.md`.

**Checks dijalankan**
- `php artisan test` (full, setelah log ADR-037) — pass: 2537 test, 2496 lulus, 41 skipped.
- Setelah perubahan berikutnya (tidak full): `--filter='MasterSync|TransactionSync'` 323
  lulus; `--filter=Pricelist` 112 lulus; `--filter=PricelistMapperTest` 16 lulus;
  `--filter=EndpointCatalog` 18 lulus; `--filter=DatabaseSeederTest` 4 lulus.
- Pint — pass untuk file yang diubah. PHPStan — pass untuk kode baru; temuan lama di atas.
- `python docs/esb/generate-catalog.py` — Core 1232, OMS 40.
- Tidak dijalankan: full suite setelah regenerate katalog dan koreksi docs; `npm run build`
  (tidak ada perubahan frontend). `php artisan test --parallel` tidak tersedia (paratest
  tidak terpasang).

## Update 2026-12-15 — Pricelist expireDate RFC3339 (penyebab "invalid JSON syntax")

**Selesai**
- Penyebab penolakan create pricelist ditemukan dari request payload web ESB Core
  (`POST /pricelist`): `{"priceDate":"2026-12-15","expireDate":"2026-12-15T00:00:00Z",…}`.
  `expireDate` adalah Go `time.Time` (RFC3339), `priceDate` string tanggal biasa — spec
  vendor menulis keduanya `YYYY-MM-DD`.
- Trait baru `App\Integrations\ESB\Mappers\Concerns\WritesEsbDates::rfc3339Date()`
  (`YYYY-MM-DD` → `YYYY-MM-DDT00:00:00Z`, nilai lain tidak diubah).
- `PricelistMapper::requestFrom()` (POST /pricelist, PUT /pricelist/temp/{num}) dan
  `CustomerPricelistMapper::createRequestFrom()` (POST /customer-pricelist) mengirim
  `expireDate` RFC3339. Update (`priceRequestFrom`, `updateRequestFrom`) TIDAK diubah.
- Test (TDD): `PricelistMapperTest` +1, ekspektasi body diubah di
  `CustomerPricelistMapperTest`, `CustomerPricelistFormTest`, `PricelistFormTest`,
  `CustomerPricelistMasterSyncTest`, `PricelistMasterSyncTest`.
- Docs: `docs/05-api-integration.md` (body pricelist, [ESB-070]),
  `docs/esb/open-questions.md`, TODO.md.

**Tersisa**
- Deploy, lalu jalankan ulang sync Pricelist & Customer Pricelist di production.

**Known issues**
- Penolakan "invalid JSON syntax" pada create pricelist — diperbaiki, belum diverifikasi
  di production.

**Assumptions / TBD**
- Customer pricelist create memakai format yang sama — diinferensi dari pricelist
  (penolakan identik), TBD di `CustomerPricelistMapper::createRequestFrom()` docblock dan
  docs/05 [ESB-070].
- Update pricelist/customer pricelist masih mengirim tanggal biasa; ubah hanya kalau
  production menolaknya dengan cara yang sama.

**Checks dijalankan**
- `php artisan test --filter=Pricelist` — pass (117 test, 107 lulus, 10 skipped).
- Pint — pass (file yang diubah). PHPStan `app/Integrations/ESB/Mappers` — pass.
- Full suite tidak dijalankan ulang (±17 menit).

## Update 2026-12-15 (2) — Customer pricelist create: priceDate juga RFC3339

**Selesai**
- Production masih menolak `POST /customer-pricelist` setelah deploy `d36c02a` (record 361,
  reference `e87502e2-3dc7-450d-9285-166b82c85172`). Atas permintaan owner,
  `CustomerPricelistMapper::createRequestFrom()` kini mengirim `priceDate` juga sebagai
  RFC3339 (`2026-10-01T00:00:00Z`). Supplier pricelist tidak diubah (web ESB Core mengirim
  `priceDate` tanggal biasa di sana).
- Test diubah dulu (TDD): `CustomerPricelistMapperTest`, `CustomerPricelistFormTest`,
  `CustomerPricelistMasterSyncTest`.

**Known issues**
- Log `ESB validation refusal payload` tidak muncul di production sejak 2026-12-15 — belum
  diketahui kenapa (nama file log/`LOG_LEVEL`/izin tulis belum dicek di server).

**Assumptions / TBD**
- Format tanggal customer pricelist masih tebakan, belum dikonfirmasi payload web ESB Core.

**Checks dijalankan**
- `php artisan test --filter=CustomerPricelist` — pass (55 test, 45 lulus, 10 skipped).
- Pint, PHPStan (`CustomerPricelistMapper`) — pass.

## Update 2026-12-15 (3) — Pricelist (supplier): priceDate juga RFC3339

**Selesai**
- Atas permintaan owner, `PricelistMapper::requestFrom()` (POST /pricelist,
  PUT /pricelist/temp/{num}) kini mengirim `priceDate` juga RFC3339, sama dengan customer
  pricelist. `priceRequestFrom()` (PUT /pricelist/{id}) tidak diubah.
- Test diubah dulu (TDD): `PricelistMapperTest`, `PricelistFormTest`, `PricelistMasterSyncTest`.

**Assumptions / TBD**
- Web ESB Core terlihat mengirim `priceDate` tanggal biasa untuk POST /pricelist; RFC3339
  di sini keputusan owner, belum terbukti diterima production. Kalau ditolak, kembalikan
  `priceDate` ke tanggal biasa (satu baris di `requestFrom()`).

**Checks dijalankan**
- `php artisan test --filter=Pricelist` — pass (117 test, 107 lulus, 10 skipped).
- Pint, PHPStan (`app/Integrations/ESB/Mappers`) — pass.

## Update 2026-12-15 (4) — Pricelist (supplier): priceDate kembali YYYY-MM-DD

**Selesai**
- Production menolak `priceDate` RFC3339 (Update (3)) dengan
  `PricelistRequest.PriceDate: priceDate does not implement 'YYYY-MM-DD' date format`.
  Error per field ini juga membuktikan body sudah ter-decode, jadi `expireDate` RFC3339
  diterima. `PricelistMapper::requestFrom()` kembali mengirim `priceDate` tanggal biasa,
  persis payload web ESB Core.
- Test (TDD): `PricelistMapperTest` (sudah mengharapkan tanggal biasa di `a37b05a`),
  `PricelistFormTest`.

**Assumptions / TBD**
- Customer pricelist create masih mengirim `priceDate` RFC3339 (Update (2)). Kalau
  production menolaknya dengan pesan `...PriceDate: priceDate does not implement
  'YYYY-MM-DD'...`, kembalikan ke tanggal biasa seperti supplier.

**Checks dijalankan**
- `php artisan test --filter=Pricelist` — pass (117 test, 107 lulus, 10 skipped).
- Pint, PHPStan (`app/Integrations/ESB/Mappers`) — pass.

## Update 2026-12-16 — Master sync: Document Template; analisis PR "no request template"

**Selesai**
- Modul master sync ke-6: **Document Template** (`SyncMasterType::DocumentTemplate`,
  `App\Sync\Masters\Types\DocumentTemplateMaster`), dipilih owner 2026-12-16. Detail di
  `TODO-master-sync.md` M4. Kunci = nama template; cabang/produk/purpose/supplier/currency
  dicocokkan lewat `ReferenceResolver`; `requestProcessID` dan `mode` disalin; cost center
  → blocked. Update mempertahankan apa pun yang hanya ada di db2.
- Adapter [ESB-016] diperluas: `DocumentTemplateSource::updateDocumentTemplate()` (PUT),
  detail kini membaca `supplierID`, `currencyID`, `destinationBranchID`, dan per baris
  `productID`, `requestProcessID`, `mode`; draft membawa field opsional itu (layar create
  tidak mengirimnya, body create layar tidak berubah).
- Penjelasan aksi Update di `master-sync/show` menyebut bahwa cabang/produk/cost center
  yang hanya ada di db2 tetap ada.

**Analisis: PR blocked "The document has no request template. Lines can only be matched
in db_prod through a template."**
- Alasan ini muncul bila header PR tidak punya `requestTemplateID` **dan tidak satu baris
  pun** membawa `requestTemplateID` (`PurchaseRequestSync::resolve()`).
- Mapper sudah benar: spec vendor (`openapi.json`, diunduh 2026-12-16) memang menaruh
  `requestTemplateID` (string) di `purchaseRequestDetails[]`, dan pull selalu membaca ulang
  detail. Jadi PR itu di sumber **dibuat tanpa template** (header 0, baris "" / "0") —
  kemungkinan lewat import atau tambah item manual di ESB.
- Ini bukan karena template belum ada di db_prod (alasan itu berbunyi `Request template
  "...": db_prod has no active template with this name...`). Master sync Document Template
  menyelesaikan kasus yang itu, bukan kasus ini.
- Belum diperbaiki di kode: butuh keputusan owner (lihat Next).

**Next**
- Owner memilih untuk PR tanpa template: (a) tetap blocked (perilaku sekarang); atau
  (b) cocokkan baris tanpa template lewat product code + satuan + `requestProcessID`
  langsung (enum 0–3 yang sama di semua company, seperti di master sync template) dan
  kirim PR tanpa template ke db_prod. (b) perlu dicek dulu apakah ESB menerima PR tanpa
  template dengan `requestProcessID` dari baris.
- Cek satu PR yang blocked di sumber (GET `/purchase/purchase-request/{num}`) untuk
  memastikan `requestTemplateID` baris memang "" / "0".
- Staging master sync template: key id di result create, PUT tanpa `supplierID`,
  baris dengan nama kosong.

**Known issues**
- `MasterSyncController::describeAction()` untuk Supplier masih menulis "payment method is
  not copied / never copied", padahal sejak 2026-12-14 payment 1/2 disalin dan
  dibandingkan. Teks dikunci oleh `MasterSyncPageTest`; tidak diubah di sesi ini.

**Assumptions / TBD**
- Nama template unik di ERP (dasar kunci; ADR-023 import juga mengandalkannya).
- `requestTemplateDetailName` kosong dikirim sebagai "" (ERP sumber menyimpannya kosong).
- PUT mengganti baris berdasarkan `productDetailID` (vendor: `ID` baris response-only).

**Checks dijalankan**
- `php artisan test` — passed (2562 test, 2521 lulus, 41 skipped).
- `DocumentTemplateMasterSyncTest` (14), `DocumentTemplateMapperTest` (+2),
  `MasterSyncPageTest` (+1): RED dulu, lalu GREEN.
- Pint, PHPStan — pass. Frontend tidak berubah (daftar jenis dari
  `SyncMasterTypes::options()`), jadi tsc/vite tidak dijalankan.

## Update 2026-12-16 (2) — PR tanpa template: cocokkan lewat kode + satuan (opsi b)

**Selesai**
- Owner memilih opsi (b) dari Update 2026-12-16. `PurchaseRequestSync`: alasan "The
  document has no request template..." dihapus. Baris tanpa template (header dan baris)
  dicocokkan lewat kode produk + satuan di db_prod, `requestProcessID` sumber disalin apa
  adanya. Baris dengan template tetap lewat template; keduanya boleh campur dalam satu PR
  dan berbagi cek duplikat produk + process.
- Baris tanpa template dan tanpa process → blocked ("it has neither a request template nor
  a request process"); produk/satuan yang tidak ada → blocked dengan alasan resolver.
- Docs: ADR-035 B1, `docs/04` §7 baris PR, `TODO-sync-transaksi.md` Fase 3.

**Next**
- Di production: "Reload mapping and validate" untuk PR yang tadinya blocked, lalu kirim
  **satu** PR dulu. Cek: (1) db_prod menerima PR tanpa template (spec mensyaratkan produk
  "requestable" di cabang), (2) process di db_prod sama dengan di sumber. Kalau ditolak,
  kembalikan ke blocked (satu cabang di `resolveLines()`).

**Assumptions / TBD**
- `requestProcessID` PR (1 ALL, 2 Purchase, 3 Transfer, teramati) sama di semua company.
  Spec vendor hanya menyebut enum 0–3 di skema baris template.

**Checks dijalankan**
- `ValidateSyncDocumentsTest`: 2 test lama diganti, 3 baru (RED dulu, lalu GREEN; 38 lulus).
- `php artisan test --filter='Sync|PurchaseRequest'` — 455 lulus. Pint, PHPStan — pass.

## Update 2026-12-16 (3) — Sync: unit inactive tetap dicocokkan

**Selesai**
- Temuan production: `Line 2, EC0024 (PACK @ 10 PCS): product EC0024 has no unit "PACK @ 10
  PCS" in db_prod (it has: PCS, PACK @ 10 PC)`. Unit itu ada tapi **inactive** di kedua DB
  dan masih dipakai PR/PO. Penyebab: `DocumentTemplateMapper::productDetailsFromProduct()`
  membuang unit inactive (benar untuk picker/import), dan resolver sync memakainya.
- `ProductUnits::$inactiveUnits` (baru, dari `inactiveProductDetailsFromProduct()`).
  `ReferenceResolver::productDetail()`: unit aktif dulu, lalu unit inactive bernama sama;
  pesan gagal menyebut `inactive: ...`. `targetProductOf()` ikut melihat unit inactive.
- Test (RED dulu): `ValidateSyncDocumentsTest` (+2), `DocumentTemplateMapperTest` (+1).

**Assumptions / TBD**
- ERP mungkin menolak unit inactive pada dokumen baru; itu terlihat sebagai `failed` saat
  kirim dengan pesan ESB, tanpa efek lain (write sekali, tanpa retry).

**Checks dijalankan**
- `php artisan test --filter='Sync|PurchaseRequest|DocumentTemplate|Product'` — 781 lulus,
  5 skipped. Pint, PHPStan — pass.

## Update 2026-12-16 (4) — Master sync: Unit of Measure

**Selesai**
- Modul master sync ke-7: **Unit of Measure** (`SyncMasterType::UnitOfMeasure`, value
  `unit`; `App\Sync\Masters\Types\UnitOfMeasureMaster`). Detail di `TODO-master-sync.md`
  M4. Tujuan: nama unit sama di kedua DB, karena setiap sync mencocokkan baris produk lewat
  kode + nama unit.
- Adapter: `UnitOfMeasureSource::listReferenceTaxes()` (`GET /common/reftax`), canonical
  `ReferenceTaxCode`. `ReferenceResolver::metric()` (nama) dan `referenceTaxCode()` (kode).

**Known issues**
- Form Unit (`resources/js/pages/units/form.tsx`) memilih "Tax reference" dari lookup
  `taxes` (`/tax/list`, tarif pajak) dan mengirim id-nya sebagai `refTaxID`. Menurut spec
  vendor `refTaxID` adalah id dari `/common/reftax` (kode satuan pajak, mis. KGM). Kemungkinan
  bug lama; tidak diubah di sesi ini.
- Master sync Unit hanya menyelaraskan **daftar unit**. Unit yang dipasang di produk
  (product detail) adalah bagian master Product, belum ada modul master sync-nya.

**Assumptions / TBD**
- Nama unit unik di ERP (vendor: `uomName` unique).
- Kode reference tax sama artinya di semua company (kode otoritas pajak).

**Checks dijalankan**
- `UnitOfMeasureMasterSyncTest` (12), `UnitOfMeasureMapperTest` (+1): RED dulu, lalu GREEN.
- `php artisan test --filter='MasterSync|Unit|Lookup|Sync'` — 791 lulus, 5 skipped.
  Pint, PHPStan — pass.

## Update 2026-12-16 (5) — Master sync: Branch (compare only)

**Selesai**
- Modul master sync ke-8: **Branch** (`SyncMasterType::Branch`, value `branch`;
  `App\Sync\Masters\Types\BranchMaster`). Pemicu: sync PR blocked dengan
  `Branch "Sushi Tei Paskal 23" (code STP23): db_prod has no active branch with this code.`
- ESB tidak punya endpoint create/update branch (dicek di OpenAPI vendor: hanya GET), jadi
  modul ini **hanya membandingkan**. Hasilnya `same` (branch aktif db2 dengan kode itu ada)
  atau `blocked` dengan alasan: tidak ada di db2, nonaktif di db2, atau lebih dari satu
  branch aktif dengan kode yang sama. Perbaikannya dilakukan manual di back office ESB db2,
  lalu compare ulang.
- `ReferenceResolver::targetBranchByCode()` — membaca semua branch target (aktif +
  nonaktif) agar alasan bisa membedakan "tidak ada" vs "nonaktif".

**Assumptions / TBD**
- Status branch = ada/tidaknya di `GET /branch?flagActive=1` (list tanpa filter tidak
  memuat flagActive).

**Checks dijalankan**
- `BranchMasterSyncTest` (11): RED dulu, lalu GREEN.
- `php artisan test --filter='MasterSync|Branch|Sync'` — 429 lulus. Pint, PHPStan — pass.
  Suite penuh belum dijalankan ulang. Belum dicoba ke ESB sungguhan. Belum di-commit.

## Update 2026-12-16 (6) — Filter type di Transaction sync dan Master sync

**Selesai**
- Transaction sync (`/transaction-sync`): filter **Document type** (`?type=`, pilihan
  "All types") selalu tampil, juga untuk user yang hanya boleh melihat. Mempersempit daftar
  dokumen, jumlah per status, dan daftar run. Bisa digabung dengan filter status; type tidak
  dikenal = semua type. `busy` tetap dihitung untuk semua type (sama dengan kunci di
  `StartSyncRun`), karena form pull bisa memulai type apa pun.
- Master sync (`/master-sync`): filter **Master type** selalu tampil. Sebelumnya type hanya
  bisa diganti lewat form pull, yang tidak muncul untuk user tanpa izin run. Ganti type akan
  mereset filter comparison.

**Checks dijalankan**
- `TransactionSyncPageTest` (+3), `transaction-sync/index.test.tsx` (+3),
  `master-sync/index.test.tsx` (+1): RED dulu, lalu GREEN (kecuali test `busy`, yang ditulis
  bersama perbaikannya).
- `TransactionSyncPageTest|MasterSyncPageTest` 49 lulus; UI test kedua halaman 31 lulus;
  `tsc`, `vp check`, Pint, PHPStan — pass. Build frontend belum dijalankan. Belum di-commit.

## Update 2026-12-16 (7) — Document template: supplier tanpa kode lewat nama

**Selesai**
- Pemicu: master sync Document Template blocked dengan `Supplier "ARALUZ" has no code at
  default, so it cannot be matched in db_prod.` Penyebab: `supplierCode` ARALUZ kosong di
  `default` (kode supplier tidak wajib di ERP), dan modul ini mencocokkan supplier hanya
  lewat kode.
- Keputusan owner: ADR-038 diperluas ke Document Template. `DocumentTemplateMaster` kini
  memanggil `ReferenceResolver::supplierByCodeOrName()`. Supplier tanpa kode dicocokkan
  lewat nama, hanya jika db2 punya tepat satu supplier aktif dengan nama itu. Sync
  transaksi tetap lewat kode (B1). Dicatat di ADR-038 "Decided since".

**Checks dijalankan**
- `DocumentTemplateMasterSyncTest` (+2, total 16): RED dulu (mereproduksi pesan yang
  dilaporkan), lalu GREEN.
- `--filter='MasterSync|Pricelist'` — 208 lulus, 10 skipped. Pint, PHPStan — pass. Belum
  di-commit.

## Update 2026-12-16 (8) — Document template nonaktif di sumber boleh di-sync

**Selesai**
- Pemicu: `Transfer MISC ST is inactive in default. The sync does not create or change
  inactive data.` Keputusan owner: template nonaktif dibuat di db tujuan dalam keadaan
  nonaktif.
- Marker interface baru `App\Sync\Masters\CopiesInactiveRecords`. `CompareSyncMasters`
  tidak lagi mem-block record nonaktif untuk type yang memakainya; hanya
  `DocumentTemplateMaster` yang memakainya. Create mengirim `flagActive` 0 (dari draft).
  Update memakai status aktif template db2 sendiri (`merged()`), jadi sync tetap tidak
  pernah menonaktifkan data di target. Dicatat di ADR-036 "Decided since".

**Checks dijalankan**
- `DocumentTemplateMasterSyncTest` (+2, total 18): RED dulu (pesan yang dilaporkan), lalu
  GREEN. `tests/Feature/MasterSync` 129 lulus.

## Update 2026-12-16 (9) — Sync PR: request template nonaktif di sumber → kirim tanpa template

**Selesai**
- Pemicu: `Request template #12 is no longer active for the branch at default, so it
  cannot be matched in db_prod.` `/document-template/list` hanya memberi template aktif.
- Percobaan pertama (cocokkan lewat nama, termasuk template nonaktif di db tujuan) masih
  bermasalah, jadi diganti atas keputusan owner: **kirim tanpa template**.
- `ReferenceResolver::sourceTemplateIsActive()` baru. `PurchaseRequestSync::resolve()`
  membuang template header atau baris yang tidak ada di daftar template aktif sumber.
  `templateId` di draft menjadi null, dan barisnya dicocokkan lewat kode produk + satuan,
  dengan `requestProcessId` disalin (aturan baris tanpa template). Baris yang template
  miliknya nonaktif tidak jatuh ke template header. Helper inactive-by-name dihapus.
- Daftar template sumber sekarang selalu dibaca per run (juga saat match diingat), untuk
  tahu template masih aktif atau tidak. Test "remembered" disesuaikan.
- Dicatat di ADR-035 B1.

**Checks dijalankan**
- `ValidateSyncDocumentsTest` (+3, menggantikan 4 test versi nama): RED dulu, lalu GREEN.
  `tests/Feature/TransactionSync` 247 lulus. Pint dan PHPStan bersih.

**Belum diverifikasi ke ESB**
- PR tanpa template dengan `requestProcessId` yang disalin, untuk template yang dulu nonaktif.

## Update 2026-12-21 — ADR-039: kredensial ESB per family (keputusan + rencana, belum ada kode)

**Selesai**
- Membaca aturan autentikasi langsung dari sumber vendor (OpenAPI Core dan apiDoc OMS,
  2026-12-21). Credential ditentukan oleh **host family**, tidak satu untuk semua:
  `core` = access token login; `fnb_backend` = static token dari PIC (kecuali
  `/extv1/master/branch` dan `/extv1/master/voucher` = access token); `pos` = Basic
  `backend_username:backend_password`.
- Temuan: `EsbClient::dispatch()` mengirim satu token (row `core`) ke semua family. Lima
  client `fnb_backend` (MasterMenu, MenuCategory, Promotion, SalesData, LookupClient OMS)
  menerima credential Core. Basic auth belum didukung.
- **ADR-039** ditulis (`DECISIONS.md`). Status ADR-009/010/035 diberi catatan "amended by
  ADR-039".
- Rencana TDD per fase: `TODO-esb-auth-per-family.md` (Fase 0 konfirmasi, Fase 1 model
  credential, Fase 2 TokenManager, Fase 3 EsbClient, Fase 4 layar koneksi, Fase 5
  readiness, Fase 6 staging + dokumen).
- `docs/05-api-integration.md` bagian Authentication: tabel credential per family,
  koreksi "username/password = Basic ke Core" (salah), `POST /auth/session` baru, dan
  semantik `GET /auth/refresh` yang kini jelas.

**Checks dijalankan**
- Tidak ada; hanya dokumen. Belum ada kode atau test yang berubah.

**Next**
- Mulai Fase 1 dari `TODO-esb-auth-per-family.md` (test merah dulu). Fase 1 sampai 5 tidak
  menunggu ESB karena default-nya `inherit`, sama dengan perilaku hari ini.

**Blocked / TBD**
- Static token `fnb_backend` dari PIC, backend credential `pos`, dan base URL `pos`
  staging INT. Masih belum diketahui apakah `fnb_backend` menerima token Core
  (`[ESB-011]`).

## Update 2026-12-21 (2) — ADR-039 Fase 1: model credential ESB per family

**Selesai**
- `App\Integrations\ESB\Auth\EsbAuthMechanism` (enum): `login`, `static_token`, `basic`,
  `inherit`. `valuesFor(authFamily)` mengembalikan `login|static_token` untuk Core, dan
  `inherit|static_token|basic` untuk family lain.
- `EsbConnectionResolver::auth(?EsbFamily)`:
  - Hasilnya punya key `family`, yaitu family pemilik credential.
  - Tanpa argumen berarti Core, jadi perilaku `TokenManager` tidak berubah.
  - Non-Core tanpa mekanisme sendiri atau `inherit` memakai credential Core (regresi).
  - `login` di non-Core dan `inherit` di Core menghasilkan `EsbConfigurationException`.
  - Koneksi bernama hanya memakai row-nya sendiri.
  - `authFamily()` jadi publik.
- `config/esb.php` `auth.families.{fnb_backend,pos,voucher}` dan env `ESB_AUTH_{FAMILY}_*`
  (`.env.example`).
- Migrasi `2026_12_21_090000_set_non_auth_family_esb_connections_to_inherit`: row
  non-Core menjadi `inherit` dan credential-nya (yang memang tidak pernah dipakai)
  dihapus. `down()` sengaja no-op.
- Dipindah dari Fase 4 supaya row `inherit` tetap bisa diedit:
  - validasi mekanisme per family di `UpdateEsbConnectionRequest`;
  - `basic` di `SaveEsbConnection`;
  - di inspector, default `inherit` dan prop `authMechanisms`;
  - opsi select per family di `esb-connections/index.tsx`.
- **Belum ada request ke ESB yang berubah**: `EsbClient` masih memakai credential Core
  untuk semua family sampai Fase 3.

**Checks dijalankan**
- Test baru ditulis merah dulu: `EsbAuthMechanismTest` (3), `EsbCredentialResolutionTest`
  (14), `InheritCredentialMigrationTest` (2), dan `EsbConnectionManagementTest` (+6, 1
  diubah ke `inherit`).
- `php artisan test`: 2627 test, 1 gagal karena `ViteException` (build berjalan
  bersamaan). `UnitOfMeasureWriteTest` dijalankan ulang sendiri dan lulus.
- `pint --test`, `phpstan`, `tsc --noEmit`, `vp check`, `npm run build`, dan vitest pages
  (280) lulus.

**Next**
- Fase 2 `TODO-esb-auth-per-family.md`: `TokenManager::authorize($request, $family)` dan
  `forget($family)`.

**Catatan deploy**
- Jalankan migrasi. Row non-Core yang dulu menyimpan credential (yang tidak terpakai)
  akan kehilangan credential itu, dan itu disengaja.

## Update 2026-12-21 (3) — ADR-039 Fase 2: `TokenManager` per family

**Selesai**
- `TokenManager::authorize(PendingRequest, EsbFamily)` memasang credential family:
  - `login` memakai sesi Core bersama (cache/lock ADR-009, key tidak berubah);
  - `static_token` dikirim sebagai `Bearer`;
  - `basic` dikirim lewat `withBasicAuth`;
  - `inherit` dipetakan oleh resolver ke credential Core, jadi tidak ada login kedua.
- `forget(?EsbFamily)` hanya membuang sesi Core kalau credential family itu memang
  credential Core (`auth($family)['family']`). Static token atau Basic yang ditolak tidak
  menyentuh sesi Core. Tanpa argumen, perilakunya sama seperti dulu.
- `token()` dipertahankan untuk `EsbClient` sampai Fase 3.
- Pesan `EsbConfigurationException` menyebut family dan env `ESB_AUTH_{FAMILY}_*` (atau
  nama koneksi bernama), tanpa pernah memuat token, username, atau password.
- **Request ke ESB tetap belum berubah**: `EsbClient` masih memanggil `token()`.

**Checks dijalankan**
- `TokenManagerTest` +10 test, ditulis merah dulu, total 22 lulus. `pint --test` dan
  `phpstan` lulus. Hasil `php artisan test` lengkap: lihat di bawah.

**Next**
- Fase 3: `EsbClient::dispatch()` memakai `authorize($request, $family)`, penanganan 401
  memakai `forget($family)`, lalu hapus `token()`.

## Update 2026-12-21 (4) — ADR-039 Fase 3: `EsbClient` mengirim credential per family

**Selesai**
- `EsbClient::dispatch()` sekarang memakai `TokenManager::authorize(Http::acceptJson(),
  $family)`, sehingga request ke ESB **berubah**:
  - `core` dengan `login` mendapat Bearer access token (sesi bersama, seperti dulu);
  - family `inherit` (default) mendapat token Core yang sama, tanpa login kedua;
  - family `static_token` mendapat Bearer dengan token-nya sendiri;
  - family `basic` mendapat header `Basic`.
- Penanganan `EC03100001`/401: `forget($family)` mengembalikan `bool`. Retry dengan sesi
  baru hanya kalau mekanisme efektifnya `login`. Static token atau Basic yang ditolak
  tidak di-retry, tidak login, dan tidak membuang sesi Core.
- **Perubahan perilaku:** Core dengan `static_token` yang ditolak tidak lagi di-retry
  sekali (dulu 2 request, sekarang 1).
- `TokenManager::token()` dan `auth()` tanpa argumen **dipertahankan** sebagai akses
  sesi/credential Core, menyimpang dari TODO. Tidak ada lagi kode app yang memanggil
  `token()`.
- ADR-039 status dan `docs/05-api-integration.md` (Authentication) diperbarui.
- Tidak ada yang berubah untuk deployment yang belum mengisi credential per family:
  semua family non-Core `inherit`, jadi tetap mendapat credential Core.

**Checks dijalankan**
- `EsbClientTest` +8 dan `NamedEsbConnectionTest` +1, ditulis merah dulu. Test ESB dan
  koneksi lulus 501/501. `pint --test` dan `phpstan` lulus.

**Next**
- Fase 4 sisa (pesan validasi `login` di non-Core, teks bantuan UI, mekanisme efektif di
  tabel), Fase 5 (readiness), Fase 6 (staging: static token FnB dari PIC).

## Update 2026-12-21 (5) — ADR-039 Fase 4: layar koneksi ESB per family

**Selesai**
- Validasi:
  - `login` di family non-Core ditolak dengan pesan yang menjelaskan alasannya (satu
    sesi per akun);
  - `inherit` di Core juga mendapat pesan sendiri (`mechanismRefusal()`).
- Audit `esb-connection.updated` mencatat `auth_mechanism: {from, to}`, tanpa
  credential.
- **Perbaikan:** `SaveEsbConnection` dan `RevertEsbConnection` dulu membuang sesi Core
  setiap kali credential row mana pun berubah. Sekarang hanya kalau row auth family
  (Core) yang berubah, termasuk saat `auth_mechanism`-nya berganti. Mengganti token FnB
  tidak lagi memaksa login Core.
- Inspector punya prop `effectiveAuth {mechanism, inherited, error}`. Kolom Credential
  menampilkan "Same as core: …" atau "Unusable credential setting" (alasan di tooltip).
- Form menampilkan teks bantuan per family sesuai dokumentasi vendor, dan label "Backend
  username/password" untuk `basic`.

**Checks dijalankan**
- +7 test, ditulis merah dulu (3 di antaranya sudah hijau sejak Fase 1/3 dan berfungsi
  sebagai regresi). Test koneksi dan ESB lulus 198/198.
- `pint --test`, `phpstan`, `tsc --noEmit`, `vp check`, `npm run build`, dan vitest pages
  (280) lulus.
- Suite lengkap Fase 2: 2637 test, 0 gagal. Suite lengkap Fase 3+4: sedang berjalan saat
  catatan ini ditulis.

**Next**
- Fase 5: `app:check-production-readiness` per `(connection, family)`.

## Update 2026-12-21 (6) — ADR-039 Fase 5: production readiness per family

**Selesai**
- `app:check-production-readiness`: `checkFamilyCredentials()` memeriksa setiap
  `(connection, family)` yang punya base URL di environment yang dikonfigurasi.
  - Setting yang tidak bisa dipakai (`login` di non-Core, `inherit` di Core) selalu FAIL,
    juga di luar production.
  - `static_token`/`basic`/`login` yang credential-nya kosong: FAIL di production, WARN di
    luar production. Pesannya menyebut env `ESB_AUTH_{FAMILY}_*`, atau layar koneksi
    untuk koneksi bernama.
  - Core dengan `static_token`: WARN, karena vendor hanya mendokumentasikan token login.
  - Family `inherit` dengan core lengkap lolos (regresi).
- Peringatan lama "pakai login? minta static API key" dihapus, karena bertentangan dengan
  vendor. Komentar di `TokenManager`, `config/esb.php`, `.env.example`, `docs/05`, dan
  ADR-009 Open disesuaikan.
- **Regresi Fase 3 diperbaiki.** Suite lengkap Fase 3+4 (2653 test) gagal 1:
  `GeneralLedgerTest::a_failed_read_is_retried_as_a_read`. Penyebabnya, `EC03100001`
  dengan HTTP 503 (vendor juga memakai kode ini untuk "Internal Server Error") tidak lagi
  di-retry untuk static token. Sekarang read dengan `EC03100001` + 5xx tetap mendapat
  retry normal, sementara write tidak. Dicatat di ADR-039 dan `docs/05`.

**Checks dijalankan**
- `ProductionReadinessTest` +8 dan `EsbClientTest` +2, ditulis merah dulu. Test
  Hardening/ESB/koneksi lulus 245/245. `pint --test` dan `phpstan` lulus. Frontend tidak
  berubah.
- Suite lengkap Fase 5: `php artisan test` 2663 test, 0 gagal (2622 passed, sisanya
  skipped/incomplete).

**Next**
- Fase 6 (butuh ESB): static token `fnb_backend` dari PIC, credential `pos`, dan
  verifikasi di staging.

## Update 2026-12-28 — Simple manufacturing: hapus satuan dan bulk dari list (`[ESB-055]`)

- List `/simple-manufacturing`: checkbox per baris dan "select all", "Delete selected (n)",
  dan tombol Delete per baris, untuk pemegang `esb.invoke` + `simple-manufacturing.manage`.
  Hanya status New dan Authorized yang bisa dipilih.
- Route `POST /simple-manufacturing/bulk-delete` (maks. 100 nomor). Satu DELETE ke ESB per
  nomor, masing-masing dengan lock dan audit; satu gagal tidak menghentikan sisanya.
- Logika bulk delete Disbursements dipindah ke `Actions\Support\{BulkDelete,
  BulkDeleteResult}`, `HandlesDocumentWrites::bulkDeleteOutcome()`, dan
  `components/bulk-delete-dialog.tsx`, dipakai kedua modul. Perilaku Disbursements tetap.

## Update 2026-12-29 — Pencarian picker `pos-menus` di seluruh menu OMS (ADR-044)

- Picker "ERP menu" di `/closing-mappings/items` (dan menu di form promotion) dulu mencari
  hanya di satu halaman ESB. Sekarang `LookupController` memakai
  `ListOmsMenus::searchOptions()`: seluruh daftar, cache 5 menit yang sama dengan
  `/menus?source=oms`. Tanpa teks pencarian, daftar tetap dipaging ESB.
- `ListOmsMenus` menyimpan cache sebagai array biasa (key `oms-menus:v2:*`). Sebelumnya
  objek, yang tidak bisa dibaca kembali di store `file`/`redis`
  (`serializable_classes => false`).

## Update 2026-12-30 — POS masters: menu dari POS ditambahkan ke ESB (ADR-045, `[ESB-077]`)

- Halaman `/pos-masters` (sidebar "POS masters"): menu dan produk dari closing recap
  dibandingkan dengan menu OMS menurut kode (Not in ESB / In ESB, not mapped / Several ESB
  menus / Mapped).
- Form "Add to ESB" per item (`create-menu`, sekali kirim). Kategori, pajak, dan harga per
  template dipilih operator; akun terisi dari kategori. Sukses → mapping closing item
  tersimpan otomatis.
- Permission baru `menus.manage` (Super Admin saja). **Deploy:** jalankan
  `RolePermissionSeeder`.
- Payment method dan outlet tidak bisa ditambahkan: ESB tidak punya endpoint-nya.
- **Next:** coba satu `create-menu` di staging. Update menu tetap `[!]` (open-questions 5.1a).

## Update 2026-12-30 (2) — POS masters: tab payment method, BOM untuk produk POS

- `/pos-masters/payment-methods`: payment method dari closing recap, status akun ERP per
  outlet, dan form "Add account" (akun COA + merchant discount rate). Disimpan di
  `closing_payment_mappings`, **tidak** membuat payment method di ESB (tidak ada endpoint,
  open-questions 2.7).
- Pembacaan payment method dipindah ke `ListClosingPayments`, dipakai bersama
  `/closing-mappings/payments`.
- Form tambah menu: field BOM juga untuk produk POS (dikirim ke menu ESB, tidak ke mapping).

## Update 2026-12-30 (3) — Nama ESB untuk Push Sales (ADR-046)

- Staging menolak Push Sales karena nama payment method dan visit purpose dari POS tidak
  ada di ESB. Sekarang gateway mengirim nama ESB: `closing_payment_names` dan
  `visit_purposes.esb_name`. Nama yang belum diisi menahan sales di gateway.
- Halaman baru `/pos-masters/payment-methods/esb-names` (isi semua sekaligus); form "Add
  account" juga meminta nama ESB; dialog `/visit-purposes` punya field "ESB name".
- Transaksi yang ditolak ESB bisa disiapkan dan dikirim ulang per visit purpose.
- **Deploy:** jalankan migrasi. Setelah itu semua nama kosong, jadi Prepare sales tertahan
  sampai nama ESB diisi.
- **Next:** isi nama dari ERP staging, siapkan ulang dua transaksi yang ditolak.

## Update 2026-12-30 (4) — Module Payment methods, read-only (`[ESB-028]`, ADR-047)

- `/payment-methods` (sidebar POS → Payment methods, permission `esb.invoke`): payment method
  ESB per cabang dari `POST /external/general/get-payment-method`, dengan pencarian nama,
  kode, atau tipe. Tidak ada tambah/ubah/hapus karena ESB hanya punya endpoint baca.
- `EsbClient::postReadGroups()` + `GroupsResponse` membaca respons host `pos` yang tanpa
  envelope. Tidak ada migrasi atau permission baru.
- **Belum diuji ke ESB asli.** Family `pos` butuh base URL dan username/password backend
  (Basic auth) di ESB connections; sebelum itu halaman hanya menampilkan pesan setup.
- **Next:** isi credential `pos`, coba satu cabang di staging, lalu pertimbangkan memakai
  daftar ini sebagai pilihan nama ESB di `/pos-masters/payment-methods` (ADR-046).
