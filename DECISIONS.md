# Architecture Decisions

This file records durable technical decisions. Do not reverse an accepted decision
casually — if a decision needs to change, add a new ADR that supersedes the old one and
explain why.

## ADR-001 — Single Laravel Repository with React Inside Laravel

**Status:** Accepted

**Decision**
Use one Laravel application/repository containing the React frontend under
`resources/js`, rather than separate frontend and backend projects.

**Reason**
- Single codebase
- Single deployment unit
- Shared authentication and authorization
- Simple operational model
- React provides a modern UI without requiring a separate frontend application

**Rejected**
- Separate React repository
- Next.js frontend as a separate application
- Livewire as the primary application UI

---

## ADR-002 — Use Inertia.js

**Status:** Accepted

**Decision**
Use Inertia.js as the bridge between Laravel routes/controllers and React pages.

**Reason**
- Keeps Laravel routing and server-side application conventions
- Avoids building a completely separate frontend API architecture for page delivery
- Allows React UI with Laravel backend in the same project

**Constraint**
Inertia does not replace Laravel business logic or authorization.

---

## ADR-003 — React + TypeScript

**Status:** Accepted

**Decision**
Use React with TypeScript for the application UI.

**Reason**
- Modern component model
- Strong typing
- Better maintainability for ERP-scale interfaces
- Rich ecosystem

---

## ADR-004 — PostgreSQL

**Status:** Accepted

**Decision**
Use PostgreSQL as the primary application database.

**Reason**
- Strong relational integrity
- Good support for JSON data where needed
- Mature indexing and transaction capabilities
- Suitable for enterprise application workloads

---

## ADR-005 — Redis

**Status:** Accepted

**Decision**
Use Redis for queue/cache capabilities where appropriate.

**Reason**
- Suitable for Laravel queues
- Useful for caching and short-lived coordination
- Keeps asynchronous integration work out of web requests

---

## ADR-006 — ESB Access Through Laravel Only

**Status:** Accepted

**Decision**
The browser must never call ERP ESB APIs directly. All ESB communication goes through
Laravel.

**Reason**
- Protects credentials
- Centralizes authentication/token handling
- Centralizes validation, retries, logging, monitoring, and error normalization
- Prevents coupling the browser to an external ERP contract

---

## ADR-007 — Service/Action Layer

**Status:** Accepted

**Decision**
Controllers remain thin. Business operations and ESB orchestration are implemented in
Services/Actions.

**Reason**
- Testability
- Separation of concerns
- Easier reuse
- Prevents controllers from becoming integration/business-logic containers

---

## ADR-008 — Agent-Agnostic Documentation

**Status:** Accepted

**Decision**
Use `AGENT.md` and project documentation as the shared instructions for any AI coding
agent, instead of a tool-specific file such as `CLAUDE.md`.

**Reason**
The project may switch between Claude Code, Codex, Cursor, Gemini, or other agents during
development. Documentation must remain a property of the project, not of any single tool.

---

## ADR-009 — Single Shared ESB Token, Cached in Redis Behind a Lock

**Status:** Accepted — one token per named connection since ADR-035; since ADR-039 this
is the Core login session only, and other families may use their own credential

**Context**
The ESB documentation states: "A successful API login will log you out of any existing
ESB Core session using the same credentials, vice versa." Access tokens expire after
1 hour, refresh tokens after 24 hours.

**Decision**
The gateway performs at most one ESB login per credential set. The resulting access and
refresh tokens are cached in Redis and shared by all web requests and queue workers.
Login and refresh are serialized behind a lock so only one process authenticates at a
time; others wait for the result.

**Reason**
Logging in per request or per job would make concurrent operations invalidate each
other's tokens, producing intermittent `Unauthorized` failures with no obvious cause.
The single-session constraint makes a shared, coordinated token the only workable model.

**Consequences**
- ESB credentials must be dedicated integration credentials, never a person's account —
  a human logging into ESB Core would otherwise invalidate the gateway's session.
- Redis becomes a hard dependency of the ESB integration path, not just of queueing.
- Cached tokens are invalidated immediately on `EC03100001`.

**Open**
~~If the ESB team can issue a static API key for this project, that mechanism avoids the
single-session problem entirely and should be preferred.~~ Closed by ADR-039
(2026-12-21): the vendor documents that every Core endpoint takes a Login API token, and
a static token was refused by Core on staging. Core uses login; static tokens are for
the families documented with one.

---

## ADR-010 — ESB Base URLs Modeled as Named Families

**Status:** Accepted — amended by ADR-039 (each family also has its own credential)

**Decision**
ESB base URLs are configured as a map of named families (Core, Voucher, FnB backend,
POS), each with its own per-environment host. Every endpoint group declares the family
it belongs to. There is no single `ESB_BASE_URL`.

**Reason**
The vendor documentation declares different base URLs for different endpoint groups, and
the same logical environment maps to different hosts per family — for example production
Core is `https://services.esb.co.id/core` while production FnB backend is
`https://core-api.esb.co.id`. A single base URL cannot represent the real contract.

**Rejected**
- One `ESB_BASE_URL` with per-call path prefixes — hides that these are different hosts
  with potentially different availability, credentials, and error behavior.

**Consequences**
- ESB connection configuration and the `esb_connections` model must accommodate multiple
  base URLs per environment.
- Health checks and availability metrics are per family, not global.

---

## ADR-011 — spatie/laravel-permission for Roles and Permissions

**Status:** Accepted

**Decision**
Use `spatie/laravel-permission` for the role and permission model, with
`App\Authorization\Permission` and `App\Authorization\Role` as typed enums defining
the application's abilities and role grants.

**Reason**
- Authorization is a place where subtle bugs are security bugs; the package is mature
  and widely audited.
- Permission caching, guard handling, and the pivot schema are solved problems we would
  otherwise reimplement.
- `AGENT.md` forbids unjustified dependencies — this ADR is the justification.

**Constraints we impose on top of the package**
- A user holds **exactly one** role. The package supports several; `AssignUserRole`
  enforces one so the effective permission set is readable from a single value.
- Permissions are declared as a PHP enum, not as free-form strings, and the database is
  synced from that enum by `RolePermissionSeeder`. The enum is the source of truth.
- Super Admin holds no explicit permissions. It is granted every ability by a
  `Gate::before` hook so it stays correct when permissions are added later.
- `assignRole` is excluded from that hook, so the "nobody changes their own role" rule
  holds for everyone including Super Admin.

**Note**
The four roles come from `docs/06-authentication-authorization.md` and are still
**unconfirmed by the business**. They are seeded data, so changing the set is a seeder
change — but the enum cases are referenced in code, so removing one is a code change.

---

## ADR-012 — Immutable Audit Log

**Status:** Accepted

**Decision**
Privileged changes are recorded in an `audit_logs` table whose rows cannot be updated or
deleted. The model throws on both, and there is no `updated_at` column.

**Reason**
An audit trail that can be edited is not an audit trail. Enforcing immutability in the
model means a stray `update()` in future code fails loudly rather than quietly rewriting
history.

**Consequences**
- The change and its audit entry are written in one transaction, so a privileged change
  cannot succeed without leaving a trace.
- `actor_id` is nullable and uses `nullOnDelete`: console-initiated changes have no
  authenticated actor, and deleting a user must not destroy the record of what they did.
- Metadata describes the change only. Credentials, tokens, and full payloads never go in
  it (`docs/10-security.md`).
- Retention and archival for this table are still `TBD`.

---

## ADR-013 — ESB Connections Are Configuration, Not Records

**Status:** Superseded by ADR-018

**Context**
`docs/04-functional-requirements.md` lists an "ESB Connections" module that can
"configure logical ESB connection settings", and `docs/07-database-design.md` sketches an
`esb_connections` table holding a base URL, environment, and an auth configuration
reference.

**Decision**
ESB base URLs and credentials live in `config/esb.php` and the environment. There is no
`esb_connections` table and no way to edit a connection through the UI. The screen shows
what is configured, reports which families have a documented base URL, and lets a
permitted user probe connectivity.

**Reason**
- `docs/10-security.md` is explicit that secrets belong in environment or secret
  management infrastructure, never in database plaintext. A connections table would push
  ESB credentials toward the database.
- ADR-010 already models base URLs as configuration. A second, editable source of truth
  would let the two disagree, and the failure would be traffic going somewhere nobody
  intended.
- Changing which ERP environment the gateway talks to is a deployment decision with real
  consequences. Making it a form submission puts a production/staging switch one
  mis-click away.

**Consequences**
- Changing a base URL or credential is a deployment action.
- The screen is read-only plus a probe action. `esb-connections.manage` currently grants
  nothing beyond what `esb-connections.view` does; it is kept because a future
  non-secret setting may need it.
- The `esb_connections` sketch in `docs/07-database-design.md` is superseded.

**Revisit if**
The business needs to add ESB environments at runtime without a deploy. That would need
encrypted-at-rest credential storage and a key management story, neither of which exists
today.

**Revisited 2026-09-10** — the business does need exactly that. See ADR-018, which
supersedes this decision and supplies the encryption and audit story this section says is
missing.

---

## ADR-014 — Connectivity Probes Use a Documented Read, or Report That None Exists

**Status:** Accepted

**Decision**
Each base URL family may name a documented, read-only, cheap `GET` in `esb.probes` to
stand in for a health check. Core uses `GET /product/list?limit=1`. Families with no such
endpoint are configured as `null`, and the UI reports that connectivity cannot be probed.

A probe that fails with an authorization or validation error still reports the family as
**reachable**: the ESB answered, so the host is up and the network is fine. What failed is
the gateway credential's privileges.

**Reason**
The vendor documents no health endpoint. Inventing one would mean guessing at a path,
which `AGENT.md` forbids. Showing a green light for a family we cannot actually probe
would be worse than showing nothing, because it would be believed.

Conflating "credential lacks a privilege" with "host unreachable" sends whoever is
diagnosing it to check firewalls instead of ESB user permissions.

**Consequences**
- Probe coverage is partial and honest about it.
- The Core probe requires the gateway credential to hold product-read access on the ESB.
  A probe failure there means one of two things, and the reported outcome says which.
- 2026-11-24: FnB backend probes with `GET /corev1/master/get-menu-category?page=1`
  (OMS Master Menu Category). The menu-category lookup already reads it, so the
  credential is known to hold the privilege; the endpoint takes no `limit`, so page 1
  is its smallest read. Voucher stays `null` (no documented operations on that host
  since 2026-09-30). POS stays `null`: only `POST` reads are documented there, a probe
  is a `GET`, and no adapter has yet confirmed the credential works on that host —
  allowing a `POST` probe would need its own decision.


---

## ADR-015 — Base Classes on Proven Duplication, Not Speculatively

**Status:** Accepted

**Context**
The project needs a consistent default so both AI agents and human developers reach for
the same shared building blocks (controller, request, service/action bases) instead of
reinventing them per feature — while `docs/02-architecture.md` already establishes that
empty, speculative abstraction layers are worse than none. `ProductClient` is the
existing example: it deliberately has no Service wrapper because the read it performs
enforces no business rule of its own.

**Decision**
Base classes (`BaseFormRequest`, a Service/Action base, controller helpers) are
introduced when either a second real consumer already shares the behavior, or the
behavior is a cross-cutting concern every consumer of that type must get right
(authorization, transaction safety, response shape, redaction). They are not
pre-built ahead of a second consumer.

**Reason**
- Matches the senior-engineer instinct: abstract from real duplication, not from
  anticipated duplication that may never arrive.
- Keeps `ProductClient`'s existing reasoning intact instead of forcing a retrofit.
- Still gives agents and developers a consistent place to put shared logic once it
  is warranted, rather than leaving every future feature to decide from scratch.

**Consequences**
- Introducing `App\Http\Requests\BaseFormRequest` is authorized now, since
  `ListProductsRequest`'s helpers are the first of at least two known upcoming
  consumers (Purchase Request, etc.).
- A Service/Action base is deferred until the first write adapter (e.g. Purchase
  Request) is built — that is the first operation with an actual business rule to
  enforce.
- Do not treat "the docs told me to use a base class" as license to wrap a
  pass-through read or a single-use controller action in an unnecessary layer.

  ---

## ADR-016 — Multi-Provider Integration Model (Adapters + Canonical DTOs)

**Status:** Accepted

**Context**
The gateway was originally scoped around a single upstream, the ERP ESB. The project's
scope has been widened: the gateway will also connect to other external APIs, acting as
a source, a destination, or both, with data flowing in either direction between them and
the ESB. Integrating each new system directly against ESB-specific classes would make
every additional system's cost grow with the number of systems already connected
(a mapping to every other system), not with the complexity of that one system.

**Decision**
Every external system the gateway connects to, including the ESB, is modeled as a
**provider**. Each provider is integrated through:

- an `OutboundAdapter` and/or `InboundAdapter` (per `docs/02-architecture.md`) that
  knows only that provider's contract;
- a small set of internal **canonical DTOs** (`App\Domain\Canonical\...`) representing
  the business entities that actually move between systems;
- orchestration in Services/Actions (ADR-007) that reads/writes canonical DTOs and never
  contains a specific provider's request/response shape.

No adapter calls another adapter directly, and no adapter contains another provider's
contract.

**Reason**
- Keeps the cost of adding a provider linear (one adapter pair) instead of quadratic
  (a mapping to every already-connected system).
- Matches the isolation principle already in AGENT.md ("external ESB integration must be
  isolated behind dedicated integration classes") — this generalizes that principle
  rather than replacing it.
- Keeps ESB-specific knowledge (envelope format, error codes, token lifecycle) out of
  code that has nothing to do with ESB.

**Rejected**
- Point-to-point mapping between each pair of systems as they are added — simplest for
  exactly two systems, but does not scale past that, and was the situation this ADR
  exists to avoid.
- A fully generic, runtime-configurable "any API" mapping engine — over-engineered for a
  small, deliberately integrated set of systems; each provider still gets an explicit,
  reviewed adapter (see ADR-017 on sequencing).

**Consequences**
- `docs/02-architecture.md`'s directory structure gains `Integrations/Contracts/` and
  `Domain/Canonical/`.
- The existing ESB integration code (`App\Integrations\ESB\...` or equivalent) becomes
  the reference implementation of this shape; it does not need to be renamed or
  restructured until it stops satisfying the contract.
- A new table, `integration_providers`, replaces "ESB families" as the top-level registry
  concept; ESB's existing family model (ADR-010) becomes one provider's internal detail,
  not the top-level concept. ADR-010 is not superseded — it still governs how ESB's own
  base URLs are structured.
- A new table, `sync_transactions`, tracks business-record-level flow between providers,
  distinct from `integration_logs` (which stays a per-HTTP-call log). See
  `docs/07-database-design.md`.

---

## ADR-017 — Do Not Scaffold a Second Provider Speculatively

**Status:** Accepted — gate amended for the extraction step by ADR-019

**Context**
ADR-016 establishes the shape future integrations should take. Without a real second
provider under contract, building `integration_providers`, `sync_transactions`, the
`Integrations/Contracts` interfaces, and `Domain/Canonical` DTOs now would be
abstraction built against a guess of what a second provider will need.

**Decision**
The provider/adapter/canonical-model shape in ADR-016 is the target architecture and
governs how any new integration is built. The generic infrastructure itself
(`integration_providers` table, `sync_transactions` table, `Contracts` interfaces,
`Domain/Canonical` namespace) is built when the first real second provider is
integrated — extracted from that concrete need — not ahead of it.

**Reason**
- Matches the existing project norm ("do not create empty abstraction layers just in
  case", `docs/02-architecture.md`).
- A contract designed against one real example (ESB) and speculation is more likely to
  need rework than one designed against two real examples.

**Consequences**
- `docs/04-functional-requirements.md` module 7 ("Provider & Sync Management") is marked
  foundational/not yet implemented, not a current build target.
- `docs/project-state.md` and `TODO.md` should not carry tasks to build this
  infrastructure until a second provider is named.
- When a second provider is named, the first task is generalizing the ESB adapter to fit
  the `OutboundAdapter`/`InboundAdapter` contracts, not building the contracts in the
  abstract first.

---

## ADR-018 — ESB Connections Are Editable Records, With Credentials Encrypted at Rest

**Status:** Accepted — supersedes ADR-013; inactive-row rule amended by ADR-020; unique key amended by ADR-035

**Context**
ADR-013 decided that ESB connections are configuration only, and closed with an explicit
condition: *"Revisit if the business needs to add ESB environments at runtime without a
deploy. That would need encrypted-at-rest credential storage and a key management story,
neither of which exists today."* That condition has now been met — the business does need
connections to be manageable at runtime (confirmed 2026-09-10).

`docs/04-functional-requirements.md` §2 describes the intended module: configure logical
ESB connection settings, test connectivity, display health/status, protect secrets, and
maintain an audit trail, with secret values never displayed in plaintext after storage.

`docs/10-security.md` forbids secrets in "database plaintext **unless explicitly required
and protected**". This ADR is that explicit requirement, and it defines the protection.

**Decision**
An `esb_connections` table exists and is editable through the UI, under these rules:

- The table holds, per base URL family: environment, base URL, auth mechanism, credential
  material, and an active flag.
- Credential columns are **encrypted at rest** using Laravel's `encrypted` cast, keyed by
  `APP_KEY` which stays in environment/secret management. No credential is ever written
  to the database in plaintext.
- Credentials are **write-only through the interface**. After storage, no route, page
  prop, API response, log line, or export returns the value. Reads return a masked
  presence indicator ("configured" / "not configured") only.
- Editing requires `esb-connections.manage`. That permission already exists and, until
  now, granted nothing beyond `esb-connections.view`; this is what it was reserved for.
- Every create, update, and delete writes an immutable `audit_logs` row in the same
  transaction (ADR-012), recording **which** field changed and by whom — never the value.
- `config/esb.php` remains the bootstrap source and the fallback. Where an active
  database row exists for a family, it wins. Precedence is one-directional and resolved
  in exactly one place; nothing ever writes back into config.
- Connectivity probing is unchanged and still governed by ADR-014.
- The production guard in `app:check-production-readiness` stays, and is evaluated
  against the **effective** connection after precedence is applied, not against
  `config/esb.php` alone. A non-production install pointed at the production ESB must
  still fail the check — a database row must not be a way around it.

**Reason**
- ADR-013 anticipated this exact revisit and named its two preconditions. Encryption at
  rest plus `APP_KEY` in secret management satisfies both.
- Encryption, write-only reads, and an audit row answer the three objections ADR-013
  raised: credentials are not in plaintext, the two sources of truth cannot silently
  disagree because precedence is explicit and one-directional, and a production/staging
  switch is no longer one mis-click away because it is audited, permission-gated, and
  still caught by the readiness check.
- Runtime configuration is a real operational need: adding an ESB environment should not
  require a deploy window.

**Consequences**
- The `esb_connections` section in `docs/07-database-design.md` returns from "superseded"
  to a specification to build.
- The existing test asserting that no `esb-connections.update` route exists is
  **inverted**: it becomes a test that the route exists and rejects a user without
  `esb-connections.manage`. Deleting that test outright would lose the authorization
  guarantee it was really protecting.
- `APP_KEY` becomes a data-loss risk. Losing it, or rotating it without re-encrypting,
  makes every stored credential unrecoverable. Key rotation needs a documented
  re-encryption path before this ships.
- Encrypted columns cannot be searched, indexed, or compared by value in SQL.
- A database backup now carries credential material, encrypted. Backup handling inherits
  the same protection requirements as the application.

**Rejected**
- Keeping ADR-013 as-is — rejected because the business need it named as its revisit
  condition has actually arrived.
- Storing only *references* to keys in an external secret manager — architecturally
  cleaner and the preferred end state, but no secret manager is provisioned for this
  project. Revisit when one exists; it would supersede the encryption approach here
  rather than the editability decision.
- Plaintext columns protected by permissions alone — rejected. A database backup, a
  read-only replica, or a stray query log would expose every credential, and none of
  those paths pass through the permission check.

**Open**
- Rotation and retention policy for stored credentials.
- Whether an external secret manager will be provisioned, which would change *how*
  credentials are stored but not *that* connections are editable.


---

## ADR-019 — Extract the Provider Contracts From ESB Before a Second Provider Is Named

**Status:** Accepted — amends the gate in ADR-017

**Context**
ADR-016 sets the target architecture: every external system is a provider, integrated
through an adapter pair against canonical DTOs. ADR-017 gates that work — "the generic
infrastructure itself ... is built when the first real second provider is integrated —
extracted from that concrete need — not ahead of it" — and names the trigger as a second
provider being contracted.

No second provider is named or contracted. The project owner nevertheless directed that
Phase 9 begin, and reaffirmed it after the gate was pointed out. That is a decision the
owner is entitled to make, and this ADR records it rather than leaving the deviation
undocumented in a commit message.

Two facts bound what could honestly be built:

- A second provider's contract — its auth model, envelope, error catalogue, and
  pagination style — is not known. Inventing one would be indistinguishable from
  fabricating vendor documentation, which `AGENT.md` forbids for the ESB and which is no
  more acceptable for a system nobody has named.
- ADR-017's own ordering states that when the gate opens, "the first task is generalizing
  the ESB adapter to fit the `OutboundAdapter`/`InboundAdapter` contracts, not building
  the contracts in the abstract first." Generalizing existing, working, tested code is
  grounded in a real example even without the second one.

**Decision**
The gate in ADR-017 is amended for exactly the extraction step. The contracts and
canonical DTOs are extracted **from the working ESB implementation**:

- `App\Domain\Canonical\Product`, `Pagination`, `ProductPage`, and `ProductQuery`.
- `App\Integrations\Contracts\OutboundAdapter` and `ProductSource`.
- `ProductClient` implements `ProductSource`; `ProductController` depends on the contract,
  and `AppServiceProvider` binds it.

Everything in ADR-017 that describes a *second* provider's needs stays gated and unbuilt:
`integration_providers`, `sync_transactions`, `InboundAdapter`, machine-to-machine
inbound authentication, `routes/api.php`, `SyncOrchestrator`, per-provider queues,
per-provider health and rate limiting, and the replay/dead-letter path. None of them can
be designed from one example, and building them now would be the speculation ADR-017
exists to prevent.

`OutboundAdapter` carries only `provider()`. Capability is declared by narrower contracts
such as `ProductSource`, so a provider is never made to stub out an operation it does not
have.

**Reason**
- The extraction is verifiable against real code and real tests; it changed the shape of
  a working feature without changing its behaviour.
- Depending on `ProductSource` rather than `ProductClient` makes a second provider a
  binding change instead of a rewrite of every caller.
- Leaving the rest gated keeps ADR-017's actual protection intact: the parts that need two
  examples still wait for the second one.

**Consequences**
- `App\Integrations\ESB\DTOs\ProductSummary`, `ProductListResult`, and `ProductListQuery`
  are removed; their roles moved to `App\Domain\Canonical`. `EsbPagination` remains the
  ESB list-envelope shape and gains `toCanonical()`.
- Canonical `Product` carries a `provider` key, exposed to the frontend. A canonical
  record is only identifiable together with its origin once more than one provider exists.
- The canonical field set is the ESB's, because the ESB is the only example. Expect
  revision when a second provider lands. `bomId`/`bomName` are the likeliest fields to
  turn out ERP-specific rather than canonical.
- `ProductSource::listProducts()` still declares `EsbException`. A provider-neutral
  exception hierarchy needs a second error model to design against.
- The risk ADR-017 names — a contract designed against one example needing rework — is
  accepted, not avoided. The mitigation is that the contract is deliberately narrow.

**Rejected**
- Building the full Phase 9 list, including `integration_providers` and
  `sync_transactions`. Their columns encode assumptions about a provider nobody has named.
- Refusing to start at all. ADR-017's ordering already puts ESB generalization first, so
  the extraction step is the one part that does not depend on the unnamed provider.

**Open**
- The name and contract of the second provider. Until it exists, `ProductQuery::SORTABLE`
  holds the ESB's own column names rather than a canonical sort vocabulary, and is marked
  TBD in that class.
- Whether `InboundAdapter` is needed at all. No inbound flow exists today, so it is not
  written.


---

## ADR-020 — An Inactive ESB Connection Disables Its Family

**Status:** Accepted — amends ADR-018 (the inactive-row rule only)

**Context**
ADR-018 gave each `esb_connections` row an active flag, and the resolver treated an
inactive row as absent: the family fell back to the `ESB_BASE_URL_*` override or to
`config/esb.php`. The edit form never exposed the flag (it always sent `true`), so in
practice every family was always "active".

On 2026-09-29 the staging install had Core repointed to `https://stg7.esb.co.id/core-stg`
while Voucher, FnB Backend, and POS still pointed at `https://stg-erp.esb.co.id`, which
answered HTTP 500 to every request. The project owner asked to be able to say which
connections are active, and chose, when asked, that switching one off must stop the
gateway using that family entirely rather than re-route it.

**Decision**
- A row with `is_active = false` for a family in the configured environment **disables
  that family**. `EsbConnectionResolver::resolve()` throws `EsbConfigurationException`;
  nothing is sent to the ESB and nothing falls back to the override or `config/esb.php`.
- `EsbConnectionResolver::source()` reports `disabled` for such a family, and the
  connections screen shows it as Disabled with its stored base URL kept for re-enabling.
- Probing a disabled family returns `reachable: null, outcome: "disabled"` without an
  HTTP call.
- The edit form exposes the Active checkbox, and starts from the row's current
  `auth_mechanism` instead of defaulting to `static_token`.
- `EsbClient` rethrows `EsbConfigurationException` unchanged instead of wrapping it as an
  upstream failure and retrying it.
- Reverting a disabled connection deletes the row, which re-enables the family under
  configuration.

**Reason**
- An operator who switches a connection off means "do not talk to this host". Silently
  routing to a configured default sends traffic somewhere they did not choose, possibly a
  different ESB environment.
- A configuration error is not transient; retrying it only delays a clear message.

**Consequences**
- The ADR-018 test `an_inactive_row_falls_back_to_configuration` is replaced by
  `an_inactive_row_disables_the_family`.
- Disabling the family named in `esb.auth.family` (Core) removes that row's credentials
  from `auth()`, which falls back to configured credentials. Because Core itself is then
  disabled, that fallback can only authenticate calls to the other families.
- There is now no way to "park" a row and keep using configuration. Use Revert for that.

**Rejected**
- Keeping the ADR-018 fallback and only exposing the toggle. The owner rejected this
  because "inactive" would silently mean "use another host".

---

## ADR-021 — One Write Guard for ESB Writes, and Show the ESB's Field Errors

**Status:** Accepted

**Context**
Purchase request slice 3 added create, update, delete, and file import next to the
existing authorize/reject decision. That makes five non-idempotent ESB writes with the
same rules: one write at a time, exactly one attempt, and an audit row with the
correlation id when the outcome is unknown. ADR-015 deferred an Action base "until the
first write adapter is built". This is now proven duplication.

Create and import also need the ESB's per-field and per-row `errors[]`. Without them, a
refused import sheet only says "rejected as invalid". The envelope `message` is kept away
from users because it can leak internals (a documented case carries a PHP file path).

**Decision**
- `App\Actions\Support\GuardedEsbWrite::run($lockKey, $write, $onUnconfirmed)` holds the
  lock, runs the write, calls `$onUnconfirmed` for an exception whose
  `mayHaveBeenApplied()` is true, and rethrows. Each Action composes it and keeps its own
  audit rows. It is composition, not a base class, because the Actions have different
  signatures and return values.
- Writes to an existing purchase request (update, delete, authorize, reject) share one
  lock per document, `purchase-request-write:{number}`. Create and import have no number
  yet, so they lock per person. `WriteAlreadyInFlight` replaces `DecisionAlreadyInFlight`.
- `ErrorClassifier` copies the envelope's `errors[]` onto every `EsbException` as
  `fieldErrors` (`EsbFieldError`: `field`, `row`, `message`). Entries are capped at 100
  and messages at 300 characters. A `field` that is not an identifier is dropped and a
  non-positive `row` becomes null. These messages may be shown to the person who filled
  the form or sheet. `upstreamMessage` still is not.
- The base `Controller` gets the `toast()` helper, and `BaseFormRequest` gets
  `userHoldsAll()`, each now with three or more consumers.

**Reason**
- Five copies of the lock-and-audit logic would drift. The unconfirmed-write rule is the
  one most costly to get subtly wrong.
- A shared per-document lock closes a race the per-decision lock left open: an update
  racing a reject on the same document.
- `errors[]` entries are written for form users ("branchID is required", "qty must be
  greater than 0"). The envelope message is a diagnostic string.

**Consequences**
- The decision lock key changed from `purchase-request-decision:{number}` to
  `purchase-request-write:{number}`.
- A new ESB write should use `GuardedEsbWrite` rather than taking its own lock.
- Screens other than the purchase request form and import do not show `fieldErrors` yet.
  The data is available on the exception when they want it.

**Rejected**
- An abstract `EsbWriteAction` base class. It would force one `handle()` signature on
  actions that take a number, a draft, a file, or a decision.
- Showing the envelope `message` for validation failures instead of `errors[]`. It is
  the less specific of the two and the one known to leak internals.


---

## ADR-022 — Inbound POS Sales Data: API-Client Tokens, a Stored Push, and a Queue

**Status:** Accepted

**Context**
The business asked for ESB Push Sales Data V2 (`POST /extv1/push/sales-data`, FnB
backend family) with POS systems as the source of the data. Until now every ESB call
was started by a person in the web UI. A POS is a machine: it has no session, sends
transactions at any hour, and must not lose one when the ESB is down.

The vendor documents that "when push sales with the existing salesNum, it will overwrite
the existing sales data". It is the first ESB write documented as safe to repeat, and
also one where sending an older version after a newer one silently replaces good data.

The project has no API routes, no Sanctum, and no job classes. AGENT.md still forbids
scaffolding `InboundAdapter`, `integration_providers`, and `sync_transactions` before a
second provider's contract exists (ADR-017).

**Decision**
- `/api/v1` routes (`routes/api.php`) authenticate with an **API client token**: a row
  in `api_clients` holding the SHA-256 of a random 48-character token. Tokens are issued
  and revoked with `php artisan api-client:create|revoke`, audited as
  `api-client.issued` / `.revoked`, and shown once. A web session is never accepted.
  Rate limited per client (`throttle:sales-push-api`).
- `POST /api/v1/sales-data` takes the ESB's own V2 body. It validates only identity
  and structure, stores the transaction in `sales_pushes` (payload `encrypted:array`),
  answers `202` with a ULID, and queues `PushSalesData`. `GET /api/v1/sales-data/{id}`
  returns the status and the ESB's messages to the client that sent it.
- The body is forwarded **unchanged**. `/api/*` skips `TrimStrings` and
  `ConvertEmptyStringsToNull`. There is no canonical sales model; `SalesDataSink`
  declares the provider's shape, as `importPurchaseRequests()` does for its sheet.
- `PushSalesData` repeats unknown outcomes (bounded `tries` and `backoff`) because the
  ESB overwrites by `salesNum`. A refusal ends as `rejected`, a credential or
  configuration problem as `failed`. A push is `superseded` and never sent when a newer
  push of the same `salesNum` is queued or succeeded; pushes of one `salesNum` never run
  side by side.
- A web screen lists pushes (`sales-pushes.view`) and lets an operator queue a `failed`
  or `rejected` push again (`sales-pushes.retry`, audited `sales-push.retried`).

**Reason**
- A queue is the only way to keep a POS transaction when the ESB is unavailable, and the
  vendor's overwrite rule makes a queue retry safe.
- A hashed token table is about 100 lines and needs no new dependency. Sanctum would add
  a package, a migration, and a `tokenable` model for one kind of caller.
- Forwarding the vendor shape keeps the gateway out of tax and rounding rules it does not
  own. The vendor documentation disagrees with itself on several field types, so
  re-validating every field here would reject data the ESB accepts, or the reverse.
- `sales_pushes` is a feature table, not the generic `sync_transactions` ADR-017 gates.

**Consequences**
- The gateway now stores sales payloads with customer names and payment details. They
  are encrypted at rest and never shown on a page or returned by the API. Their
  retention is `TBD`.
- A production installation must run a queue worker for sales pushes to leave the
  gateway.
- `ErrorCode` accepts the FnB backend's HTTP-style codes (`"200"`, `400`, `401`), and
  `ErrorClassifier` reads `data[]` strings as field errors.
- POS clients must call the status endpoint to learn about refusals. There is no webhook
  back to them.

**Rejected**
- Laravel Sanctum — a dependency for what one table and one middleware do.
- Calling the ESB inside the POS request — the POS would lose the transaction whenever
  the ESB is slow or down, and a POS retry loop would multiply the load.
- Validating every documented attribute in the gateway — see Reason.
- Upload-a-file or manual-entry screens — the owner chose the POS API (2026-10-01).

**Open**
- The vendor documents a **static token** for this operation. The gateway sends its
  configured credential, the Core username/password login token, on the owner's
  instruction (2026-10-01). Whether the FnB backend accepts it is `TBD` on staging.
- Retention of `sales_pushes` and its payload.
- Managing API clients from the UI instead of the console.

## ADR-023 — Document Template Spreadsheet Import: Staged in the Gateway, Then Synced

**Status:** Accepted

**Context**
The business keeps supplier document templates in a spreadsheet ("Document Template
ESB_Supplier.xlsx": 22 templates, 178 product rows) and will send more files like it.
The owner asked (2026-10-15) that the rows be stored in the gateway's own database
**before** anything is POSTed to the ESB, "so it is known which succeeded and which did
not", with a separate sync to the ESB.

Facts that shaped the design:
- `POST /document-template` is not documented as idempotent (`[ESB-016]`). Its 201
  example result is `{}`, so the new id is not promised back.
- The ESB has `POST /document-template/upload`, but its column layout is undocumented
  and it "queues it for asynchronous import. result is null". The gateway could not
  tell what happened to each template.
- The sheet gives branch **codes** and product **code + unit**; the create body needs
  branch ids and `productDetailID`s, which only the ERP can resolve
  (`GET /branch`, `GET /product/list` + `GET /product/{productID}`; see `[ESB-016]` for
  why not `/product-detail/browse`). Resolving 126 product codes is about
  150 ESB reads: too many for one web request.
- The sheet lists branches per product row, but the ESB holds branches per template.
- The project had no spreadsheet reader. `ImportPurchaseRequests` forwards the file to
  the ESB unread.

**Decision**
- Three steps, each started by a person holding `esb.invoke` and
  `document-templates.manage`:
  1. **Upload** reads the first sheet (`DocumentTemplateSheetReader`,
     `DocumentTemplateSheetParser`) into `document_template_imports`,
     `document_template_import_entries` (one per template), and
     `document_template_import_lines`. No ESB call. A template the sheet already gets
     wrong is `invalid` (final; fix the file and upload again), every other one
     `pending`.
  2. **Validate** (queued job, reads only) resolves branch codes, product code + unit
     (exact code, unit compared ignoring case and spacing), and checks that the name is
     not in the ERP. Each template becomes `ready`, or `blocked` with every reason found.
     An `unconfirmed` template whose name the ERP now has is settled as `synced`.
  3. **Sync** (queued job) sends `ready` templates one at a time in file order through
     `CreateDocumentTemplate`, the same guarded write as the create form, on behalf of
     the person who asked. The name is checked again right before each create.
     Accepted: `synced` (with the ERP id if returned). Refused: `failed` with the ESB's
     reasons, and the run continues. No definite answer: `unconfirmed`, and the run
     **stops**.
- Owner's rules (2026-10-15): branches of all a template's rows are **merged**; the
  **Kategori** column becomes `requestTemplateDetailName`; a name already in the ERP
  **stops that template** with the reason.
- An import is claimed (`idle` → `validating`/`syncing`) before its job is queued, and
  each template is claimed (`ready` → `syncing`) before it is sent. Two clicks never
  send a template twice. Both jobs have `tries = 1`.
- The file itself is not stored: only its name, its SHA-256, and what was read.
- **Dependency:** `openspout/openspout` ^4 (MIT) reads the .xlsx. Rows are read with
  `SHOULD_PRESERVE_EMPTY_ROWS`, so row numbers in messages match Excel. Reading stops
  at 5000 rows; upload is capped at 2 MB and must start with the zip signature.

**Reason**
- Staging gives each template its own visible status and reason, which the owner asked
  for. The ESB upload endpoint gives no per-template outcome.
- Validating before sending turns a vague ESB refusal into a precise reason ("row 76:
  product AC0006 has no unit PACK (it has: PC)"). Every problem is listed at once, so
  the file can be fixed in one pass.
- Reusing `CreateDocumentTemplate` keeps one write path: the same lock, single attempt,
  and audit row per created template (ADR-021).
- Stopping on an unconfirmed create stops hammering an ESB that may be down. It also
  leaves at most one template in an unknown state, which validate then settles.
- openspout streams the sheet instead of loading a whole workbook object model. It has
  no further dependencies and needs only `ext-zip`/`ext-xmlreader`, both already present.
  Parsing OOXML by hand would put zip and XML edge cases in project code.

**Consequences**
- A queue worker must run for validate and sync. This was already required by ADR-022.
- The gateway now stores template names, branch codes, and product codes. None of this
  is personal or financial data. Retention is `TBD`, like the other tables.
- A template blocked because the ERP lacks a product or unit needs a fix in the file
  (and a new upload) or in the ERP (then validate again). Imported rows cannot be
  edited in the gateway.
- `CreateDocumentTemplate::handle()` takes an optional actor id and audit context, for
  callers outside a web request.

**Rejected**
- ESB `POST /document-template/upload` — undocumented layout, asynchronous, no
  per-template result.
- Sending straight from the upload request — no record of what failed, and ~150 reads
  plus 22 writes would outlast the request.
- Splitting a template whose rows list different branches — the owner chose merging.
- phpoffice/phpspreadsheet — heavier, loads the whole workbook into memory, and more
  than reading one sheet needs.
- Fuzzy unit matching — a near miss is reported, not guessed.

**Open**
- `productCode` on `/product/list` matches partially (staging, 2026-10-15), which the
  vendor does not document. The gateway compares the code itself.
- Sheet cells may be formulas (Product Code is a `VLOOKUP` into another workbook). The
  reader takes the result Excel saved with the formula; a formula whose result was an
  error reads as empty.
- The create result's id key (assumed `requestTemplateID`, see `[ESB-016]`).
- Editing imported rows in the gateway instead of re-uploading. Not requested yet.

## ADR-024 — Frontend Component Tests With `vp test` and React Testing Library

**Status:** Accepted — the `vite-plus` / Vitest versions and the Node 20.19 constraint are amended by ADR-028

**Context**
- The UI is tested only through Inertia props asserted in PHPUnit. Nothing exercises
  what a page renders or how a component responds to the keyboard or a click.
- `TODO-modules.md` UI-2 adds shared components (`DataTable`, `FilterBar`,
  `ApprovalActions`, pickers) used by ~24 new modules. AGENT.md requires test-first
  work, and `AGENT.md` › Testing allows frontend tests "when the project test setup
  supports them". It does not yet.
- `vite-plus` 0.3.0 (already a devDependency; it provides `vp build` / `vp check`)
  ships Vitest 4.1.11 as `vp test`. Its docs: "Vitest APIs are available from
  `vite-plus/test`, so a single `vite-plus` install is enough — you do not need to
  install `vitest` directly", and "Put test configuration directly in the `test`
  block in `vite.config.ts` … We do not recommend using `vitest.config.ts`."
- Vitest has no DOM. Rendering React needs a DOM implementation and a renderer.

**Decision**
- Frontend tests run with `vp test` (script `npm run test:ui`). Configuration lives
  in the `test` block of `vite.config.ts`; there is no `vitest.config.ts`.
- Test files are `resources/js/**/*.test.{ts,tsx}`, next to the code they test.
  Environment `jsdom`. Setup file `resources/js/test/setup.ts` registers the
  jest-dom matchers and cleans up after each test.
- Test APIs are imported from `vite-plus/test`, not `vitest`.
- New devDependencies, pinned to exact versions (all MIT):
  `@testing-library/react` 16.3.3, `@testing-library/dom` 10.4.2,
  `@testing-library/user-event` 14.6.7, `@testing-library/jest-dom` 6.9.1,
  `jsdom` 29.1.1. These are the newest releases that still run on Node 20.19 (local
  development) as well as Node 22 (CI): jsdom 30 requires Node `^22.22.2`, and
  jest-dom from 6.10 requires Node `>=22`.
- `composer ci:check` runs `npm run test:ui`, so CI runs the frontend tests.
- Tests assert behaviour a user sees — role, accessible name, text, keyboard — not
  implementation details or class names. Prefer `getByRole`.

**Reason**
- `vp test` reuses the toolchain already installed and its Vite config. No second
  runner and no `vitest` dependency to keep in step with vite-plus.
- React Testing Library is the standard way to test React through what the user
  sees. Role-based queries also check basic accessibility for free (UI-5).
- jsdom is the most complete DOM for Vitest. It is a devDependency only.
- Exact pins: these packages only run in development and CI; a pin means an update is
  a deliberate change, reviewed like any other.

**Consequences**
- `npm install` grows by jsdom and the Testing Library packages (dev only; nothing
  reaches the production bundle).
- Shared components in UI-2 are built test-first in Vitest. Page-level behaviour that
  depends on Laravel (routes, permissions, ESB) stays in PHPUnit.
- Updating vite-plus can change the bundled Vitest version; re-run `npm run test:ui`
  after any vite-plus upgrade.
- Moving local development to Node 22 unlocks jsdom 30 / jest-dom 7. That upgrade is
  a separate change.
- `npm audit` reports advisories in existing dependencies (`@rolldown/plugin-babel`,
  `concurrently`, `@tailwindcss/vite`, `vite-plus`). None comes from this change, and
  they are not fixed here.

**Rejected**
- Installing `vitest` directly with its own `vitest.config.ts` — duplicates what
  vite-plus already ships, against its documented recommendation.
- `happy-dom` — faster, but less complete DOM behaviour (focus, layout-free events);
  speed does not matter at this suite size.
- Vitest browser mode / Playwright component tests — need a real browser in CI.
  Playwright stays an optional later step for end-to-end smoke tests (UI-0).
- Snapshot tests as the main assertion — they pin markup, not behaviour.

## ADR-025 — POST Operations the Vendor Documents as Reads Are Retried Like Reads

**Status:** Accepted

**Context**
- `EsbClient` decides the retry policy from the HTTP method alone: `GET` gets three
  attempts with backoff, every other method exactly one (`docs/05-api-integration.md`,
  ADR-021), because no write has a documented idempotency key.
- Several operations the next modules need are reads sent as `POST`. From the
  generated catalogs (`docs/esb/`): Core `POST /accounting/general-ledger` ("List
  general ledger entries"), `POST /accounting/general-ledger/summary` ("List general
  ledger summary"), `POST /inventory/goods-transfer-request/detail` ("Get goods
  transfer request product details"), `POST /inventory/goods-delivery/get-products`
  ("Get products by product detail IDs"); OMS Master POS
  `POST /external/general/get-payment-method`, `get-branch`, `get-menu`.
- Under the method rule these would get one attempt, so one dropped connection fails
  a report or a picker that is safe to ask again.
- Other `POST`s *look* like reads but are not: `POST /report/accounting/general-ledger/export`
  ("Queue general ledger report export") starts a job; `POST /auth/session` belongs to
  authentication. The method or path alone cannot tell them apart.

**Decision**
- `EsbClient::postRead()` sends a `POST` with the read retry policy: three attempts
  with exponential backoff, retryable failures only — the same as `get()`.
- An adapter uses `postRead()` only when the vendor's own summary for that operation
  describes a read ("Get…", "List…", "Search…") and nothing in its documentation
  mentions a side effect. The `[ESB-0xx]` entry in `docs/05-api-integration.md` says
  "read via POST (ADR-025)". Anything that queues, exports, sends, creates, or
  authenticates stays on `post()`.
- `post()`, `put()`, `patch()`, `delete()` and `upload()` are unchanged: one attempt.
- The policy is never inferred from the path or the operation name; it is the method
  the adapter calls.

**Reason**
- A read has no state to duplicate, so repeating it is safe; giving it one attempt
  only makes it less reliable than the same data fetched by `GET`.
- An explicit method keeps the decision reviewable per operation, in the adapter and in
  its contract entry, instead of a pattern that would one day match an export.

**Consequences**
- `tests/Feature/Integrations/ESB/EsbClientTest.php` pins both sides: `postRead()`
  retries a connection failure and gives up after the read budget; `post()` still
  makes one attempt.
- If the vendor ever documents a side effect for an operation on `postRead()`, that
  adapter moves back to `post()` in the same change as the doc update.

**Rejected**
- Retrying every `POST` whose path contains `get`/`list`/`detail` — would match
  `/report/.../export`-style jobs sooner or later.
- Leaving POST reads at one attempt — a picker or report fails on the first network
  blip for no safety gain.

---

## ADR-026 — One Canonical Shape for the Inventory Documents

**Status:** Accepted

**Context**
- TODO-modules.md §3 adds five inventory documents at once: goods transfer request,
  goods delivery, goods receipt, item journal and simple transfer ([ESB-033]). Each has
  a paginated list and a detail by number, and each will later get authorize / reject /
  delete, create / update and attachments (S2–S4).
- Their payloads differ in field names (`transferNum`, `goodsDeliveryNum`,
  `simpleTransferNum`…) but not in meaning: a number, a date, a status, where the goods
  come from and go to (branch and / or location, or a customer or supplier), a
  reference document, notes, product lines with quantities, and who created, edited
  and authorized it.
- Purchase orders, simple purchases and purchase invoices each got their own canonical
  classes, mapper, controller and pages. Repeating that five more times is ~50 near
  copies. ADR-015 asks for a shared base only on proven duplication; five documents with
  the same shape, built in one phase, is that proof.

**Decision**
- `App\Domain\Canonical\InventoryKind` names the five documents (the route segment, e.g.
  `goods-deliveries`) and carries what differs between them that the gateway needs:
  label, documented statuses, which list filters the vendor offers.
- One canonical shape: `InventoryDocumentSummary` (list row), `InventoryDocument`
  (detail), `InventoryLine`, `InventoryParty` (a branch / location / customer /
  supplier side), `InventoryDocumentQuery`, `InventoryDocumentPage`. A field a document
  does not have is null; the frontend hides empty fields.
- One contract `InventoryDocumentSource` and one ESB adapter, with one mapper that
  `match`es on the kind for field names. Kind-specific reads (outstanding quantity,
  stock check) are optional parts of the detail.
- One controller and two pages (`inventory/index`, `inventory/show`), routed per kind
  with the kind as a route default, so every document keeps its own URLs and route
  names (`goods-deliveries.index`, `.show`).
- Writes (S2+) stay per kind where the vendor differs (finish / unfinished on transfer
  requests, create-from-reference on deliveries and receipts) and share
  `DocumentWrites` where it does not.

**Reason**
- One mapping of "where from / where to / lines" read the same way for every document is
  easier to keep correct than five; a fix to, say, zero-as-none handling lands once.
- Separate URLs, route names, permissions and audit actions per kind keep the documents
  distinct where people and audits see them.

**Consequences**
- Adding a field one document has means a nullable field on the shared shape. If a
  document grows many fields nobody else has, it gets its own detail class then.
- Tests are a base test case with one subclass per kind (as with the master data writes).

**Rejected**
- Per-document classes like purchase orders — five times the code for the same shape.
- A loose `array` payload passed through to the browser — loses the canonical boundary
  (ADR-016) and the defensive reads.

---

## ADR-027 — An Opted-In OMS Read May Answer a Bare JSON Array

**Status:** Accepted

**Context**
- `EsbClient` classifies every response by its `code` field alone; a body without one
  is "malformed" (`docs/05-api-integration.md`, ADR-021). That keeps an unreadable
  body from ever being taken for success.
- ESB OMS `GET /extv1/promotion` ("Promotion List", [ESB-049]) documents its success as
  a bare JSON array of promotions -- no envelope, no `code`. Its documented 401 is
  `{name, message, code: 0, status: 401}`.
- Under the code-only rule the list can never be read, although the vendor documents
  exactly this shape for it.

**Decision**
- `EsbClient::getBareList()` sends a `GET` (read retry policy) and accepts, as success,
  only an HTTP 2xx whose body is a JSON **list**. It returns the rows.
- Anything else on that call goes through the normal path: a body with a `code` is
  classified by it (a refusal is still a refusal); any other body is malformed.
- Opt-in per operation, in the adapter, and named in the operation's `[ESB-0xx]` entry
  ("bare list, ADR-027"). `get()` and every other method still reject a code-less body.
- In the integration log the call is recorded with code `200` (the HTTP-style success
  code of the FnB backend, `ErrorCode::HTTP_SUCCESS`).

**Reason**
- The shape is the vendor's documented contract for that operation, not a guess; the
  narrow rule (2xx + list, opted in) cannot mistake an error object or an HTML page for
  data.
- Keeping it a separate method keeps the decision visible per operation, as ADR-025
  did for POST reads.

**Consequences**
- `tests/Feature/Integrations/ESB/EsbClientTest.php` pins it: a bare list is read and
  retried like a read; an envelope is still classified; `get()` still calls a bare
  list malformed; a code-less object is malformed.
- The vendor's `code: 0` 401 is classified as unknown (code "0" is undocumented), so it
  does not trigger a token refresh. `TBD` with the ESB team.
- The rows are untrusted input like any other: the mapper drops what it cannot read.

**Rejected**
- Treating any 2xx body without a code as success -- would accept an HTML error page
  or a proxy's JSON.
- Leaving the promotion list unbuilt -- the shape is documented; refusing it gains no
  safety.

---

## ADR-028 — `vite-plus` 1.1.0 on Node 22, With `vite` Aliased to Its Core

**Status:** Accepted — amends ADR-024 (tool versions and the Node constraint)

**Context**
- `npm audit` (2026-10-21) reported a **critical** advisory in `tinypool` <=2.1.1
  ("Prototype Pollution gadget in worker options leads to Remote Code Execution",
  GHSA-5gmw-xhrv-c9v3, GHSA-85c8-ppgw-ccpr), reached through `vite-plus` 0.3.0 → `vitest`
  4.1.11 and `oxfmt` 0.64.0. The only fix is `vite-plus` >1.0.0, a major version.
- `vite-plus` 1.x requires Node `^22.18.0 || ^24.11.0 || >=26.0.0` and bundles Vitest
  5.0.x. Local development moved to Node 22.23.4 (npm 10.9.9) on 2026-10-22; CI already
  uses `node-version: '22'`.
- `vite-plus` 1.x refuses to build with a separate `vite` package: "Expected
  @voidzero-dev/vite-plus-core@1.1.0, but found vite@8.3.5 … Run `vp migrate` to align the
  Vite alias". Its README (Manual Installation & Migration): "Alias `vite` to
  `@voidzero-dev/vite-plus-core` … Pin `vitest` to `<vitest-version>` … The project and
  `vp test` then use the same Vitest copy."
- `vp migrate` also writes agent instruction files, editor config and pre-commit hooks.
- Release dates: `vite-plus` 1.1.0 2026-10-07, 1.2.0 2026-10-14, 1.3.0 2026-10-16.
  The audit still lists a **moderate** advisory for Vitest < 5.0.5 ("Servers misapply
  `server.fs.deny`, serving `.env`, private keys, `.git`, and the API token file"), fixed
  only in `vite-plus` 1.3.0.

**Decision**
- `vite-plus` is pinned to exactly `1.1.0` (devDependency).
- `vite` is `npm:@voidzero-dev/vite-plus-core@1.1.0`, both as the direct dependency and
  in `package.json` `overrides`, and `vitest` is overridden to `5.0.3` (the version
  `vp toolchain vitest` reports). The three move together on every `vite-plus` upgrade.
- The alias is set by hand; `vp migrate` is not run.
- Node 22 (`^22.18`) is the minimum for local development and CI.
- The lockfile is normalized by npm 10.9 (the npm CI runs through `composer setup`).
  Installs that must re-resolve peers may use `npx npm@11.21.0 install --before=<date>`
  to get past the npm 10 `#loadPeerSet` crash ("Cannot read properties of null (reading
  'edgesOut')"); afterwards `npm install` with npm 10 must leave the tree unchanged.

**Reason**
- Removes the critical `tinypool` path (`tinypool` 2.2.0, `oxfmt` 0.72.0 after the
  change) with the smallest major step.
- 1.1.0 is the newest release older than two weeks; 1.3.0 was six days old. A
  dev-toolchain release is executed on every developer machine and in CI, so a fresh
  release is a supply-chain risk on its own.
- The remaining moderate advisory needs a Vitest **server** (UI or browser mode).
  `npm run test:ui` is `vp test` with jsdom and `vp dev` is local only; neither serves
  Vitest's UI.
- Following the vendor's documented alias keeps `vp build`, `vp test` and the Vite
  plugins (`laravel-vite-plugin`, `@tailwindcss/vite`, `@inertiajs/vite`,
  `@vitejs/plugin-react`) on one Vite copy.

**Consequences**
- `node_modules/vite` is the vite-plus core; `vite` is no longer upgraded on its own.
- Node 20 can no longer install the frontend toolchain.
- Node 22 unlocks jsdom 30 / jest-dom 7 (ADR-024). Done the same day, still pinned
  exactly: `jsdom` 30.1.2 (30.1.3 was a week old) and `@testing-library/jest-dom` 7.0.1.
  `@testing-library/jest-dom/vitest` is unchanged in v7.
- The moderate Vitest advisory stays until `vite-plus` is raised (1.3.0 or later, once
  it is two weeks old). Do not run `vp test --ui` or browser mode before that.

**Rejected**
- `vite-plus` 1.3.0 now — fixes the moderate advisory too, but was six days old.
- `npm audit fix --force` — picks the newest major and rewrites unrelated ranges.
- `vp migrate` — adds files and hooks the project does not use.
- Regenerating the whole lockfile — npm 11 re-resolved React, Radix and Inertia to
  their newest in-range releases; reverted to keep the change to the toolchain.

---

## ADR-029 — Radix Tabs for Detail Page Sections

**Status:** Accepted

**Context**
- `TODO-modules.md` UI-2 left `DetailLayout` without tabs: "Tab belum: butuh
  `@radix-ui/react-tabs` → ADR dulu". Detail pages such as the master menu stack five or
  six bordered sections (prices, package, extras, related menus) below the header
  fields.
- A tab widget needs the WAI-ARIA tabs pattern: `tablist` / `tab` / `tabpanel` roles,
  `aria-selected`, `aria-controls`, and arrow-key movement with a roving tabindex.
- The project already uses 13 Radix primitives through shadcn-style wrappers in
  `resources/js/components/ui/` (MIT, same maintainers, same React 19 peer range).
- `@radix-ui/react-tabs` releases: 1.1.22 2026-10-05, 1.2.0 / 1.2.1 2026-10-12.

**Decision**
- Add `@radix-ui/react-tabs` `^1.1.22` (dependency).
- `components/ui/tabs.tsx` wraps it (Tabs, TabsList, TabsTrigger, TabsContent) in the
  shadcn style of the other `ui/` files; triggers reach 44px on touch screens
  (`pointer-coarse:min-h-11`), like Button.
- `components/detail-tabs.tsx` (`DetailTabs`) is the shared detail-page piece: a named
  tab list, an optional row count per tab, the first tab open unless `defaultValue`
  says otherwise. The header fields (`DetailFields` / `DetailSummary`) stay above the
  tabs, never inside one.
- First page: `pages/master-menus/show.tsx` — General above; Prices, Package, Extras
  and (when any) Related menus as tabs.

**Reason**
- Radix implements the keyboard and ARIA behaviour already used by the other
  primitives, which a hand-written widget would have to re-test.
- Consistent with the existing `ui/` layer; no new styling system.

**Consequences**
- Radix pins its internal packages exactly, so 1.1.22 brings its own copies of six
  `@radix-ui/react-*` internals (primitive, slot, collection, direction, presence,
  roving-focus) beside the hoisted ones. Small, and only in chunks that use tabs.
- The selected tab is not kept in the URL: after a write redirects back to the detail
  page the first tab opens again.
- Other detail pages may adopt `DetailTabs` one at a time (UI-6 style).

**Rejected**
- A hand-written tabs component — repeats Radix's roving focus and ARIA wiring.
- 1.2.x — newer than two weeks; nothing in it is needed.
- Keeping the tab in the URL hash — not needed by the first page; add when a page
  needs it.

---

## ADR-030 — One Menu Module Over Two ESB Sources

**Status:** Accepted

**Context**
- The gateway had two read-only menu modules: `/menus` from ESB Core
  (`GET /menu/browse`, [ESB-012]: name / code / active filters, no detail) and
  `/master-menus` from ESB OMS (`GET corev1/master/get-menu`, [ESB-013]: page and
  `menuCode` only, active menus only, with prices per template, packages and extras).
- Create and update exist only in OMS (`create-menu`, `update-menu`).
- Business decision 2026-10-22 (`TODO-modules.md` §6.2): keep both sources, but as one
  module — one list with a source tab Core | OMS; detail per source; create/edit only on
  the OMS tab.

**Decision**
- `GET /menus` is the one menu list. `source=core` (default) reads ESB Core,
  `source=oms` reads ESB OMS; both render `menus/index` with a `source` prop. Filters
  are validated per source (`ListMenusRequest`): Core keeps name / code / active, OMS
  takes only `page` and `menuCode` (OMS code limit). An unknown source is a validation
  error and nothing reaches the ESB.
- The source tabs are links (server-driven query), not client-side tabs: each tab is a
  different ESB call.
- `GET /master-menus` redirects (301) to `/menus?source=oms`, keeping `page` and
  `menuCode`. The OMS detail (`/master-menus/{code}`) and extras
  (`/master-menus/extras`) keep their URLs.
- The navigation has one "Menus" entry (plus "Menu extras"); "Master menu" is gone.
- The two adapters stay separate (`MenuSource`, `MasterMenuSource`): the canonical
  shapes differ and neither replaces the other.

**Reason**
- One place to find a menu, as the business asked, without pretending the two ESB
  families return the same data.
- Keeping the OMS detail and extras URLs avoids breaking links and bookmarks; the old
  list URL still lands on the same data.

**Consequences**
- The Core tab has no detail page (Core documents none); OMS rows open the OMS detail.
- OMS create/edit (§6.2 S3) belongs on the OMS tab when it is built.

**Rejected**
- Merging the two lists into one table — different fields, paging, and filters; rows
  could not be matched reliably across families.
- Dropping one source — the business chose to keep both.

---

## ADR-031 — List Exports Are CSV Built by the Gateway

**Status:** Accepted

**Context**
- The ERP's own export endpoints (`[ESB-032]` and the report export
  `/report/accounting/general-ledger/export`) answer with a URL into the ERP's file
  storage; the key and host differ between endpoints, and the browser would have to
  open the ERP's storage directly (ADR-006 keeps vendor URLs out of the browser).
- Business decision 2026-10-22 (`TODO-modules.md` §9): every export — general ledger,
  master data, journals, disbursements — is a CSV made by the gateway.
- Every list already reads the ESB through its contract with a page size of up to 100.

**Decision**
- `GET /<list>/export` takes the same filters as the list, validated by the same
  FormRequest and permission (`esb.invoke`), and answers a CSV download.
- `App\Exports\CsvExport` reads **every page first** (page size 100) and writes the file
  only when all reads succeeded: an ESB failure is a normal error response, never a
  truncated file. More than `CsvExport::MAX_ROWS` (5,000) rows is refused before the
  first page beyond the cap is read, with a "narrow the filters" message on the list.
- The columns are the gateway's canonical fields, chosen per list (`App\Exports\*`); the
  file is UTF-8 with a BOM (Excel), comma separated, one header row.
- A text cell starting with `=`, `+`, `-`, `@`, tab or carriage return is prefixed with
  `'` (CSV formula injection). Numbers are written as numbers.
- Each export is audited (`list.exported`: list name, filters, row count).
- The export routes use the `esb` rate limiter, like the lookups.

**Reason**
- No dependency on the ERP's inconsistent file URLs, and nothing from the ERP's storage
  reaches the browser.
- Reading before writing keeps a failed export from looking like a complete one.

**Consequences**
- The CSV layout is the gateway's, not the ERP's Excel template; it cannot be
  re-imported into the ERP as is.
- A large export is many ESB calls (up to 50 at 100 rows); the cap bounds it.

**Rejected**
- Proxying the ERP's export file — inconsistent URLs (`[ESB-032]`), and the ERP storage
  host would have to be trusted.
- An Excel (.xlsx) writer — a new dependency for no requirement CSV does not meet.
- Streaming while reading — a mid-way ESB failure would leave a truncated file.

---

## ADR-032 — Closing Recaps From sync-api Maharasa: a Holding Store, Then Operator-Sent Sales and Item Journals

**Status:** Accepted

**Context**
- sync-api Maharasa will push one closing recap per outlet per production date
  (`docs/spesifikasi-penerima-kirim-closing.md`, `docs/usulan-kontrak-kirim-closing.md`
  revision 2). Delivery is at-least-once. A repeat carries the same `messageId` and an
  identical body. A newer `sequence` for the same `(outlet.code, productionDate)`
  **replaces the whole recap**. The sender waits 10 s and treats `409` as "already there,
  do not retry".
- Business decisions (owner, 2026-11-09/10):
  - The recap is kept in the gateway first. Nothing reaches the ESB on receipt.
  - `totalSold` goes to ESB Push Sales Data V2 (`[ESB-011]`). The recap becomes **one**
    sales transaction. Prices, taxes and payments come from the sender, which revision 3
    of the contract adds.
  - `waste`, `adjustment` and `compensation` go to item journals (`[ESB-035]`), each with
    its own purpose. Lines are **raw materials**: the menu is expanded through its bill of
    material, **one level** deep.
  - The operator picks each menu's BOM (amended by ADR-040: it now comes from the ESB
    menu's own setting, and can be changed). Outlet, menu and purpose are all mapped in the
    gateway. `pos_only` items are identified by `productCode`.
  - Sending to the ESB is **manual**.
  - A revision of an item journal is **delete in the ESB, then create again**.
- Push Sales overwrites by `salesNum` (vendor). Item journals have no documented
  idempotency, and their deletable statuses are undocumented (`[ESB-034]`).
- An item journal line names a `productDetailID` once (`SaveInventoryDocumentRequest`),
  but one menu can have waste and compensation on the same day.

**Decision**
- **Receive.** `POST /api/v1/closing-totals` uses the existing API client token
  (ADR-022), with a client issued for sync-api and its own rate limiter.
  - API clients now carry **scopes**: `sales-data` and `closing-totals`. A route names
    the scope it needs, and a token without that scope gets `403`. A client created
    before scopes existed has `sales-data` only, and `api-client:create` defaults to
    it. A POS token therefore cannot write closing recaps, and the reverse.
  - It validates the contract (spec §4) and that `Idempotency-Key` equals `messageId`.
  - It stores the raw body, its SHA-256 and the items, then answers. It never calls the
    ESB.
  - Responses:
    - `201`: a new recap, or a newer `sequence` that replaced the old one.
    - `409` with `reason: duplicate_message`: the `messageId` is already stored.
    - `409` with `reason: stale_sequence` and the current sequence: the `sequence` is
      older.
    - `422`: a known `messageId` with a different body hash.
  - A unique-key race on the first recap of an outlet and date is retried inside the
    request, never answered `409`.
  - Outlet codes are compared after `UPPER(TRIM())`. Quantities are `NUMERIC`, read
    without float rounding.
- **Hold.** A recap has one current version plus every received submission, for audit.
  A newer sequence replaces the items in full. If the recap was already sent, it is
  marked *revised, not yet re-sent*.
- **Map.** These gateway tables are kept by the operator:
  - outlet code → `branchCode`, `branchID`, `locationID` (the outlet or warehouse
    location item journals use);
  - closing `menuId` → ESB menu (for sales) and `bomID` (picked by hand);
  - `pos_only` `productCode` → ESB menu;
  - kind (`waste` | `adjustment` | `compensation`) → `purposeID` and a direction (+1/−1);
  - POS payment method (P30) → ESB `coaNo` and `merchantDiscountRate`. sync-api sends
    only the method's name, so the account is the gateway's to decide.
  - A recap with any missing mapping cannot be processed, and the screen lists what is
    missing.
- **Prepare** (operator action). From the current version, the gateway builds:
  - **One Push Sales body per visit purpose** (P30; P29 built one per recap).
    - sync-api splits a recap's sales by `visitPurposeName` (contract revision 3 as
      sync-api proposed it). Each element is one ESB transaction.
    - `salesNum` = `CL` + `branchCode` + `YYMMDD` + a slot digit, at most 19 characters.
      The slot is fixed per recap and visit purpose: a revision reuses it, a new purpose
      takes the next unused one, and a purpose gone from a revision keeps its slot.
    - `salesDate` = `productionDate`.
    - Menu lines are the item price lines of that visit purpose, with the prices and
      taxes the sender gave. The header totals and the payment amounts are the
      sender's, forwarded as given; each payment's `coaNo` and `merchantDiscountRate`
      come from the payment method mapping.
    - Sales wait while any visit purpose has no payments (sync-api does not pull them
      from the POS yet) or a payment method is unmapped.
  - **Up to three item journals**, one per kind that has a non-zero line.
    - Each menu qty is multiplied by the BOM's first-level material lines, then by the
      purpose direction.
    - The results are summed per `productDetailID`.
    - `itemJournalDate` = `productionDate`. `additionalInfo` names the outlet, the date
      and the sequence.
  - **A snapshot of the BOM lines used** is stored with the prepared documents.
    Substitutes are ignored.
- **Send** (operator action, separate permission).
  - The sales body goes through the existing `sales_pushes` table and the `PushSalesData`
    queue. A row with no API client is a closing push, and the existing supersede rule
    per `salesNum` applies.
  - Item journals are created through the existing inventory write path (ADR-021), one
    attempt each. An unknown outcome is *needs checking*, as with `write-unconfirmed`.
- **Re-send a revision.**
  - Push Sales is sent again under the same `salesNum`.
  - Every item journal of the earlier send is deleted in the ESB first, then the new ones
    are created. There is no `PUT` branch.
  - A prepared revision with no journals of its own (an emptied recap, or no waste
    left) still sends: it only deletes (P30).
  - Each step has its own status, so a failure resumes from the failed step. Possible
    states include *delete refused*, *old journals deleted, new not yet created*, and
    *created*.
  - An unknown delete outcome is resolved with a GET before anything is created.
- Permissions: `closing-recaps.view`, `closing-recaps.process` (prepare and send),
  `closing-mappings.manage`. Every prepare, send, delete and mapping change is audited.

**Reason**
- Holding first keeps the sender's 10-second budget independent of the ESB, and the
  operator sees mapping gaps before anything is written.
- The two `409` reasons keep the sender from reading a refused older sequence as
  delivered.
- One sales transaction per visit purpose with a fixed `salesNum` makes revisions safe
  through the vendor's own overwrite rule, and keeps the ESB's visit purpose reports
  right.
- One journal per purpose avoids a duplicate `productDetailID` in one journal, and keeps
  each purpose reversible on its own.
- Delete-then-create is the owner's rule, and a single path is simpler to test than
  "PUT while New, delete otherwise".
- The BOM snapshot keeps sent journals traceable after a recipe changes.

**Consequences**
- The sender must add per-item prices and taxes, header totals and payments (contract
  revision 3). Until it does, sales cannot be prepared. Holding and item journals do not
  depend on it.
- Using `totalSold` assumes the outlet's POS does not also push its sales to the ESB.
  If it does, sales are counted twice.
- Each revision changes the item journal numbers. Between a delete and a create, the
  ESB's stock is missing that day's waste, adjustment and compensation, and the screen
  must show it.
- Semi-finished materials in a BOM are reduced as semi-finished stock, not as their own
  ingredients.
- The mapping screens store the IDs, names and codes the picker sent, so the mapping
  pages need no ESB call. These values are for display only. Preparing a recap reads
  each BOM from the ERP again. The branch, location and purpose IDs are sent as mapped;
  the ERP validates them on create, and a refusal shows on the journal. The branch code
  needs no second check: the column holds at most 10 characters, so `CL` + code +
  `YYYYMMDD` always fits the 20-character `salesNum`.
- As built in P28:
  - A journal whose create outcome is unknown, or whose delete is unknown and still
    readable, blocks further preparing and sending of that recap. The ERP has no search
    by notes, so the operator checks the ERP and settles it: *created* (with the
    number) or *not created*, *deleted* or *still there*. Settling is audited
    (`closing-item-journal.resolved`).
  - A version that already has a journal in the ERP cannot be prepared again, because
    that would create it twice. Failed journals of that version are sent again with
    Send.
  - A create that the ERP accepts without returning `itemJournalNum` is treated as
    unconfirmed. Without the number, a later revision could not delete it.
- A visit purpose that was sent and is gone from a later revision stays in the ESB:
  Push Sales has no delete. The recap screen warns about it, and the operator voids it
  in the ERP.
- An emptied recap (`items: []`, `sales: []`) is accepted. Its item journals are
  deleted on send; its sales sent before are the case above.
- Five new tables (submissions, recaps, recap items, plus the outlet, menu and purpose
  mappings), a payment method mapping table (P30) and a prepared-documents table. These are feature tables, not ADR-017's
  `sync_transactions`.

**Rejected**
- Sending to the ESB on receipt — the owner wants an operator in between, and a revision
  would write the ESB without review.
- One item journal with a `purposeID` per line — the same material would appear twice.
- `PUT` to an existing item journal on revision — not the owner's rule, and it would
  still need the delete path for authorized journals.
- Deriving the BOM from menu → product → active BOM — ambiguous when a product has more
  than one BOM.
- Multi-level BOM expansion — not needed yet. Semi-finished goods are stocked.
- Computing prices or taxes from ESB pricelists — the owner chose the sender's figures.
- A reconciliation `GET` for the sender — not needed yet. The gateway screen serves the
  team.

**Open**
- Contract revision 3: the exact price, tax and payment fields, how one menu sold at more
  than one price is sent, and the price of colorplate sales.
  - P29 was built against our own proposal (`docs/balasan-kontrak-kirim-closing.md`
    §2.1).
  - **P30 follows sync-api's answer** (`docs/usulan-kontrak-kirim-closing.md`
    revision 3, 17 November 2026): `sales` is a list, one element per
    `visitPurposeName`, each with its own `payments` (`[]` for now); every
    `items[].prices[]` names its `visitPurposeName`; colorplate portions are priced at
    the plate price inside the menu's `prices`. `coaNo` and `merchantDiscountRate` are
    not taken from the sender. `items` may be empty. A revision 2 recap (no `sales`) is
    still accepted, but its sales cannot be prepared.
  - Still unconfirmed by sync-api: that the gateway accepts these as described, the
    official `visitPurposeName` list (sync-api sends `SALEMODE n` until then; the ESB
    may refuse them), and the field for POS `OtherIncome` (sent as `orderFee` for now).
- Whether Push Sales accepts a transaction without payments. **Assumed not**: sales wait
  for the payments.
- Push Sales values the recap does not carry, **assumed** as constants on
  `PrepareClosingSalesPush`:
  - `salesDateIn` / `salesDateOut` = production date `23:59:59`;
  - `billNum` = `salesNum`;
  - `createdBy` = `CLOSING`;
  - head `statusID` 8 and menu `statusID` 13, from the vendor example;
  - `paxTotal` and the other totals as sync-api sent them.
- Sales and item journals are prepared and sent separately. Sales need only the outlet
  and the menu mappings. The recap status follows the item journals; the sales show
  their own state and the sales push's.
- Whether the ESB deletes an authorized item journal — try on staging. Until then, a
  refusal stops the revision at *delete refused*.
- The BOM quantity basis (per portion or per output qty, recipe UOM or stock UOM).
  **Assumed in P28:** a BOM line's `qty` is per one unit of the menu, in the material's
  stock unit, and `uomQty` / `convertionQty` are not applied. This lives in
  `PrepareClosingItemJournals::perUnit()` alone. Check it against real BOMs on staging.
- The precision of an item journal quantity. **Assumed:** rounded half-up to 4 decimals
  (`Decimal::JOURNAL_SCALE`), as for simple transfers.
- Whether `pos_only` `productCode` equals the ESB `menuCode` often enough to pre-fill the
  mapping.
- The `salesDateIn` time, the item journal date if the stock period is closed, and the
  retention of submissions.

## ADR-033 — Production on One VPS: Two Containers, the App Under supervisord

**Status:** Accepted

**Context**
`docs/13-deployment.md` listed the components the application needs (TLS-terminating
proxy, PHP-FPM, queue workers, exactly one scheduler, PostgreSQL, Redis) and left the
topology TBD. The owner decided on 2026-11-19:

- one VPS, deployed with Docker Compose, images **built on the VPS** from the checkout;
- PostgreSQL is the **existing** container `maharasa-postgres` on the Docker network
  `posgresql_default`, shared with other applications;
- there is no Redis on the VPS yet;
- TLS is terminated by the **existing Nginx Proxy Manager** (NPM), domain
  `esbgate.maharasa.id`;
- `ESB_ENV=production` — there is no staging install;
- **only two containers** (`app` and `redis`): the VPS already runs too many. A first
  draft with six (migrate, app, worker, scheduler, web, redis) was turned down.

Facts from the code that constrain the setup:

- Redis must be shared by web and workers (ADR-005, ADR-009).
- The document template import jobs set `$timeout = 1800`, while
  `config/queue.php` defaults `retry_after` to 90 seconds. A job that runs longer than
  `retry_after` is handed to a second worker while the first is still running.
- `bootstrap/app.php` trusted no proxy, so behind NPM every request looked like plain
  http from the proxy's address: no HSTS, and rate limits and audit rows keyed on the
  proxy's IP.
- NPM appends the address it saw to any `X-Forwarded-For` the client sent, and Symfony
  reads the **left-most** entry — so trusting the header as-is lets a client choose its
  own IP. NPM also passes a client-sent `X-Forwarded-Host` through.
- PHP-FPM speaks FastCGI, not HTTP; NPM can only forward HTTP, so an HTTP server must
  sit in front of FPM.
- The Wayfinder Vite plugin runs `php artisan wayfinder:generate` during `vite build`,
  so the asset build needs PHP and Node in one stage.
- `DatabaseSeeder` imports the endpoint catalog from `docs/esb/` at runtime.

**Decision**
- `docker-compose.yml` runs two services: `app` and `redis` (new, password + AOF).
- `app` is one PHP 8.4 FPM image (`Dockerfile`, target `app`; 8.4 because
  `composer.lock` resolves Symfony 8.1, which requires PHP >= 8.4.1) whose
  `docker/supervisord.conf` runs **nginx, php-fpm, the queue worker
  (`queue:work redis`) and the scheduler (`schedule:work`)**. supervisord and the
  nginx/FPM masters run as root; every PHP process that touches the app runs as
  `www-data`.
- `docker/entrypoint.sh` builds the config, route, event and view caches (as
  `www-data`), then — for the default `supervisord` command only — runs
  `app:check-production-readiness` and `migrate --force` before starting supervisord.
  A failed check exits the container. `RUN_MIGRATIONS=false` skips both.
- No service publishes a host port. `app` joins NPM's network (external, name in
  `PROXY_NETWORK`) with the alias `erp-gateway-app`, and `posgresql_default`
  (external).
- `bootstrap/app.php` trusts the immediate peer (`trustProxies(at: '*')`) for
  `X-Forwarded-For` and `X-Forwarded-Proto` **only**. `docker/nginx/default.conf`
  forwards only the right-most `X-Forwarded-For` entry to PHP and blanks
  `X-Forwarded-Host` / `X-Forwarded-Port`. FPM listens on `127.0.0.1:9000` only.
- Production sets `REDIS_QUEUE_RETRY_AFTER=1860`. supervisord gives the worker
  `stopwaitsecs=1860`; Compose gives the container `stop_grace_period: 32m`.
- One named volume `storage`. Logs go to stderr (`LOG_CHANNEL=stderr`, nginx logs
  linked to stdout/stderr).

**Reason**
- The owner's constraint on container count. Everything except Redis runs from the same
  code and configuration anyway, which ADR-009 depends on.
- Trusting `*` is safe only because nothing but NPM can reach the app: no host port is
  published, and FPM is bound to loopback.
- Running the readiness check before migrations in the entrypoint makes the deploy
  sequence in `docs/13-deployment.md` automatic rather than a step someone can skip.

**Consequences**
- **A redeploy is downtime.** Compose stops the old container fully before starting
  the new one, and stopping waits for a running import (up to ~31 minutes). Check for
  running imports before deploying.
- `docker compose ps` shows one `app` state; a crashed worker or scheduler is visible
  only through `docker compose exec app supervisorctl status` (supervisord restarts
  them). All four processes log into one stream.
- `app` must never be scaled: it carries the only scheduler, and migrations would race.
- `docker compose exec` runs as root by default; artisan must be run with
  `-u www-data` so nothing in `storage/` becomes root-owned.
- Building on the VPS uses its CPU and disk; old images must be pruned. Rollback relies
  on tagging images per release (`IMAGE_TAG`).
- `APP_KEY` lives only in the VPS `.env`; it must be backed up separately from the
  database because it encrypts the stored ESB credentials (ADR-018).
- A production install writes to the real ERP from the first ESB call; there is no
  staging to rehearse on.

**Rejected**
- Six containers (separate migrate, web, worker, scheduler) — better isolation and a
  redeploy that does not wait on the worker, but turned down by the owner for container
  count on the VPS.
- FrankenPHP instead of nginx + FPM — would drop nginx from the image, but the
  `X-Forwarded-For` sanitizing is already written and reviewed for nginx.
- Publishing the app on a host port for NPM to reach via the host IP — Docker's port
  publishing bypasses host firewalls such as `ufw`, which would expose the app without
  TLS.
- Trusting `X-Forwarded-Host` — would let a client pick the host that absolute URLs
  (password reset links) are built on.
- Building config caches into the image — they would capture the build environment,
  not the VPS `.env`.

**Open**
- The image build has not been run yet (no Docker on the development machine). The
  first build on the VPS is its test.
- Backup schedule for `erp_gateway` and for `APP_KEY`, and a rehearsed restore.
- Worker count (one process) until the ESB's rate limits are known.
- Whether NPM's default upload limit needs raising for 20 MB imports.

---

## ADR-034 — PR Outstanding Report: Assembled Live From Request Monitoring and Purchase Orders

**Status:** Accepted (2026-11-19)

**Context**
- Business request 2026-10-28: a report of purchase request items not finished along
  PR → PO → Goods Receipt — what was asked for but not ordered, ordered but not
  (fully) received, or received differently from the request — and for how long.
- The ESB has no such report. Its pieces, observed on staging 2026-10-28
  (`docs/esb/open-questions.md` §6):
  - `POST /purchase/request-monitoring` lists PR items not yet processed, one call, not
    paginated (`page`/`limit` ignored). `sumQty` is the quantity **not yet ordered**
    (10 of 11 partly ordered items: `sumQty = PR qty − PO qty`). `requestProcessID`
    1 "- ALL -", 2 Purchase, 3 Transfer.
  - `GET /purchase/purchase-order` lists POs (status 3 Authorized, 4 Receiving, 8
    Finished, 25 Closed seen), with the PR numbers comma separated; its rows carry no
    lines. `GET /purchase/purchase-order/{purchaseNum}` carries per line `qty`,
    `fullReceipt` (1 when received in full) and `requestQty`, and the order's goods
    receipts (`goodsReceiptHead`). Its `detailQty`, documented as "Qty already
    received", equals `convertionQty` on every line seen on staging (2026-11-19),
    received or not: it is not used.
  - `GET /inventory/goods-receipt/{goodsReceiptNum}` lines carry `qty` in the order's
    unit. Received quantity counts once a receipt is authorized (business
    confirmation 2026-10-28).
- Owner decisions 2026-10-28: only POs raised from a PR; a closed PO is not outstanding;
  read live from the ESB (no local copy).

**Decision**
- One report, `GET /pr-outstanding` (`esb.invoke`), with four stages per item:
  1. **not ordered** — request-monitoring rows of process 1 or 2 (Transfer is left
     out: it never becomes a PO); outstanding = `sumQty`; age from the PR date;
  2. **not received** — a line of a status 3/4 PO with a PR, nothing received;
  3. **partially received** — `0 < received < qty` and not `fullReceipt`;
  4. **not as requested** — received in full but `received ≠ requestQty` (a
     `requestQty` of 0 — a product not asked for — is never this stage).
  "Received" is the sum of the order's goods receipt lines for the product, except
  receipts still New (1) or Rejected (2); a product on several lines fills them in
  order.
  Age of stages 2–4 from the PO date; overdue days from the required date.
- Nothing is read until a required-date period (at most
  `OutstandingRequestQuery::MAX_DAYS`, 92) is given; both sources filter by required
  date. Branch and PR number are optional filters sent to both.
- At most `BuildOutstandingRequestReport::MAX_ORDERS` (100) POs are read in detail per
  report; more is refused with "narrow the filters" before any detail is read.
- The assembled report is cached for 5 minutes per filter set (not per page), so paging
  and the CSV export do not repeat the reads. The ESB credential is shared (ADR-009),
  so the cache is not per user.
- Paging, stage and overdue filters, sorting (most overdue first) and the stage counts
  are the gateway's.
- The CSV export follows ADR-031.

**Reason**
- Every figure is the ERP's own; the gateway only joins and classifies them.
- Bounding the period and the PO count bounds one report: two order lists, up to 100
  order details, request monitoring, and two reads per goods receipt of those orders
  (detail and the stock check `InventoryDocumentSource` makes).

**Consequences**
- A PO raised from several PRs cannot be split per PR: the line shows all its PR
  numbers, and "not as requested" uses the ERP's `requestQty` as is.
- Data can be up to 5 minutes old.
- The report depends on undocumented semantics (`sumQty` as "not yet ordered",
  `requestProcessID` values, open order and counted receipt statuses); each is a
  constant or docblock marked `TBD` until the ESB team confirms.
- On staging one report for the busiest branch over 30 days took ~29 s (≈50 orders),
  close to PHP's default 30 s limit; the 5-minute cache only spares repeat reads.
- `requestQty` is usually in the order's unit, but a line was seen with `qty` 300 and
  `requestQty` 9000 (likely a request in another unit), so "not as requested" can be a
  unit difference.

**Rejected**
- A scheduled snapshot in a local table — faster for large ranges, but turned down by
  the owner (approach A, live).
- Reading every authorized PR's detail for stage 1 — N+1 calls and no way to see a
  partly ordered item; request monitoring already answers it.

---

## ADR-035 — Named ESB Connections, for Syncing Transactions Between Two ESB Databases

**Status:** Accepted — amends ADR-009 (one token per connection) and ADR-018 (unique key);
amended by ADR-039 (one credential per family of a connection)

**Context**
- The owner needs transactions sent from one ESB database (DB 1, API token 1) to
  another (DB 2, API token 2). The two have the same structure, and their master data
  is already the same (2026-12-04). The design is in
  `docs/usulan-sinkronisasi-antar-koneksi-esb.md`. The work plan is in
  `TODO-sync-transaksi.md`.
- The owner chose (2026-12-07) to pull the documents into the gateway's PostgreSQL
  first, then push them to DB 2. This follows ADR-023 and ADR-032.
- Until now the gateway knew one ESB credential per install. `EsbConnectionResolver::auth()`
  returned one credential set. `TokenManager` cached one session under
  `esb:token:{env}`. `esb_connections` was unique on `(family, environment)`. Every
  adapter was bound to that single client.
- ESB `/push` and `/pull` endpoints exist only for master data between a parent and a
  child company (`docs/esb/esb-core-endpoints.md`). None of them covers transactions.

**Decision**
- An ESB connection has a **name** (`EsbConnectionName`: a lowercase slug, at most 32
  characters). Every existing row and every existing caller is `default`.
- `esb_connections` gains `connection` (default `'default'`). The unique key becomes
  `(connection, family, environment)`. `integration_logs` gains `connection`, and
  `EsbContext` carries it.
- `EsbConnectionResolver::forConnection($name)` returns a resolver for that name.
  - `default` keeps the ADR-018/ADR-020 precedence exactly: active row, then override,
    then `config/esb.php`.
  - Any other name resolves **only** from its own active rows. It never uses the
    environment override, `config/esb.php`, or the default connection's rows or
    credential. A missing row or an inactive row throws `EsbConfigurationException`.
- `TokenManager` caches one session per connection. `default` keeps the key
  `esb:token:{env}`. A named connection uses `esb:token:{name}:{env}`. Changing a
  connection's credential forgets only that connection's token.
- `EsbAdapters::for($name)` returns an `EsbConnectionScope`, which builds that
  connection's resolver, token manager and `EsbClient` together.
  - `make(Source::class)` builds the bound adapter, passing that client as
    `EsbClient $client`.
  - It refuses a class that does not take `EsbClient $client`, or that also takes
    another ESB plumbing class, because such a class would be built on `default`.
  - The bindings in `AppServiceProvider` are unchanged and stay on `default`.
- The connections screen and its routes take an optional `connection`: a query
  parameter on the index, a body field on update, delete and probe. Absent means
  `default`.
  - A new name opens an empty connection. Nothing is stored until a family is saved.
  - The rules of ADR-018 apply to a named connection unchanged: encrypted, write-only,
    audited (the audit row names the connection), and `esb-connections.manage` only.
- `app:check-production-readiness` checks every connection with rows in the configured
  environment, not just `default`.

**Reason**
- A sync must call DB 1 and DB 2 in the same job. That cannot be done with one
  credential per install.
- If a named connection fell back to configuration, a write meant for DB 2 could reach
  DB 1, and nothing would look wrong. ADR-020 already rejected silent rerouting for the
  same reason.
- Keeping `default` byte-for-byte compatible protects every existing module, and keeps
  the cached session on deploy. A changed cache key would force a fresh login, which
  logs out any other session using the same credential (ADR-009).
- Every adapter already takes `EsbClient $client`, so a per-connection factory reuses
  all adapters, mappers, retry rules and the write guard (ADR-021) without changing
  any of them.

**Consequences**
- A named connection needs at least its `core` row with a credential. The vendor
  authenticates on `esb.auth.family`. Every other family it uses needs its own row.
  The screen offers the default connection's host so that it does not have to be
  retyped.
- With the login mechanism, each connection holds its own ESB session. Each still needs
  a dedicated integration credential (ADR-009).
- An adapter that gains a second ESB dependency can no longer be made for a named
  connection until the factory learns about it. `make()` throws rather than guessing.
- Reverting a named connection's row removes that family from the connection. There is
  no configuration to hand it back to.
- This is **not** a second provider. ADR-017's gate on `integration_providers` and
  `sync_transactions` stays closed. The sync tables of `TODO-sync-transaksi.md`
  (Phase 2: `sync_documents`, `sync_document_events`, `sync_runs`) are scoped to
  ESB-to-ESB transfer and named accordingly.

**Rejected**
- A second gateway install holding token 2, called over HTTP. That means two
  deployments, two user bases, and an inbound API for transactions that does not exist.
- Database-to-database replication. The gateway has no access to the ESB databases,
  and writing ERP tables directly bypasses numbering, approval and posting (ADR-006).
- Letting a named connection fall back to `default` for families it has no row for.
  That is silent rerouting into the wrong database.
- Keeping one cache key and switching credentials per call. Concurrent jobs on two
  connections would overwrite each other's session.

**Decided since** (2026-12-07, by the business owner, for Phase 3)
- **B1: match by code.** No source id is sent to the target as it is, even if the two
  databases happen to share ids. A branch is matched by its code, a request template
  by its name on the target branch, and a purchase request line by product code, unit
  and request process name on the target template. The target template gives the
  target's own `productDetailId` and `requestProcessId`. The template is the line's own
  `requestTemplateID`, or else the header's: staging requests without a header template
  still name one on each line (2026-12-08). A line with no template at all (a request
  made by import or by hand) is matched by product code and unit only, and its
  `requestProcessId` is copied as it is: the vendor documents process ids as a fixed
  0-3 enum, assumed the same in every company (owner, 2026-12-16). Branch and template matches
  are remembered per connection pair in `sync_reference_map`. "Reload mapping" clears
  them. A reference without exactly one match blocks the document, with every reason
  listed. Nothing is sent with a guessed id.
  A request template no longer active at the source (owner, 2026-12-16) is left out:
  the document is sent without it, and its lines are matched like lines with no
  template (product code and unit, `requestProcessId` copied). A line whose own
  template is inactive does not fall back to the header's. The request in the target
  is not linked to any template. (A first try that matched the inactive template by
  name, inactive target templates included, was replaced the same day: it still
  failed.) Because of this, the source template list is read on every validation,
  even when the template match is remembered.
- **B3: every source status is sent.** Validation does not check the source document's
  status.
- **B4: follow the source status** (Phase 4). After the gateway creates a document on the
  target, it authorizes it there if the source has authorized it. A draft sent earlier is
  authorized by a later send once the source authorizes it. For a purchase request,
  "authorized" means source status name `Authorized`, the only one seen in a real
  response. Status ids are undocumented. Any other status leaves the target's copy a
  draft, which is the safe side.
- **T6: the target token holds create and authorize rights** (confirmed by the business
  owner).
- **Sending** (Phase 4). A copy becomes `sending`, committed, before its create is sent.
  A create is never retried. No answer, or no document number, makes the copy
  `unconfirmed` and stops the run. A person settles it by hand: "found in the target"
  with its number, or "not there, send again". A refusal for the document's own sake
  makes it `failed` and the run goes on. A refusal every document would share (token,
  rights, configuration) puts the copy back to `ready` and stops the run.
- **B2: memorial journal is the second type** (Phase 5.1). A journal has no branch of
  its own, so a pull of journals cannot be narrowed to branches. Each line is matched on
  its own: the branch by its code, the currency by its sign (remembered in
  `sync_reference_map` as `currency`), and the account number as it is. The account
  must be an active account on the target, checked once per validation run. A line is on
  exactly one side, with a rate above zero. Whether the lines balance is the ERP's to
  judge. "Authorized" means status name `Authorized` (status 3 in the vendor's list).
- **B2: disbursement is the third type** (Phase 5.1). The header and line branches are
  matched by code, the currency by its sign, the supplier by its code (remembered as
  `supplier`). Line accounts and the cash / bank account must be active accounts on the
  target. The bank details are plain text and are copied as they are: the create of
  `DisbursementSource` now takes an optional `DisbursementCarryOver` for them. The
  gateway's form still sends none. Attachments, and the payments and settlements made
  against a disbursement, are not synced. A pull for one branch asks the ESB for it; a
  pull for several reads every branch and keeps theirs.
- **Goods transfer request is the fourth type** (Phase 5.1, 2026-12-08). B2 names no
  order after disbursement, so this follows the order in `TODO-sync-transaksi.md`. The
  origin and destination branches are matched by code. The origin location has no code,
  so it is matched by its name among the matched branch's locations (remembered as
  `location`). Each line's product is matched by its exact code and its unit, read
  through `GET /product/list?productCode=` + `GET /product/{id}`, the same way the
  template import does. This is read once per run and not remembered. A request raised
  from purchase requests points at their target numbers, so those requests must have
  been sent by this sync first (`synced`, `approved` or `changed_at_source`). Until then
  the request is blocked. The create of `InventoryDocumentSource` now takes an optional
  `InventoryCarryOver` for those numbers. The gateway's form still sends none. Asset
  requests are blocked. "Authorized" means `Authorized`, `Delivering` or `Finished`:
  the vendor documents the last two, and a request reaches them only after it has been
  authorized. The list gives the origin branch's name but not its id, so a pull for
  several branches compares names against the source's own branch list.
- **Item journal and simple transfer are the fifth and sixth types** (Phase 5.1,
  2026-12-08). Branches by code, locations by name on the matched branch, products by
  code and unit, as for the transfer request. Their detail lines name the product detail
  but not the product code, so the code is read from the source first: from
  `GET /product/{productID}` when the line names the product (item journal), else from the
  source's `GET /product/browse-transfer` for the origin branch (simple transfer). A
  product detail the source no longer lists blocks the line. An item journal line's
  purpose has no code either, so it is matched by name (remembered as `purpose`). A
  journal's quantity may be negative, as on the form; its cost (HPP) is copied; a date in
  the future blocks it. The request template a journal was filled from is **not**
  carried: it only records where the lines came from, and it is not known to be one of
  the purchase request templates the sync can match. A simple transfer's list takes no
  branch, so every row is given its branch by the source's own branch names. The ERP
  takes the same product on two simple transfer lines, so that is not blocked.
  "Authorized" is `Authorized`, `Waiting For Approval` or `Approved` for a journal (it
  reaches the last two only once authorized) and `Authorized` for a simple transfer.
- **Goods delivery and goods receipt are raised from a sent document** (Phase 5.2,
  2026-12-08, Usulan §6.8). The ERP creates them from a reference,
  `POST /inventory/goods-delivery/{refNum}` and `POST /inventory/goods-receipt/{refNum}`.
  The path carries the reference's **target** number, taken from the sync's own record
  of what it sent (`sentDocument`). A delivery's reference must be a transfer request
  (`transType` "Transfer Request"). A receipt's reference must be a goods delivery or,
  since the purchase order type below, a purchase order (`transType` "Purchase Order").
  Any other reference is taken to be a delivery, which is an assumption, see open
  question 3.2.
  Until the reference is sent, the document is `blocked` with "send it first". The send
  order is therefore transfer request → delivery → receipt, one run per type. A
  delivery is kept at its origin branch, a receipt at its receiving branch. Both are
  matched like the other inventory documents. A receipt line also sends the target's
  `productID`, which is read from the same product lookup. Assets, expiry batches,
  deliveries to several addresses, cost centers and projects block the document. The
  goods receipt create answers with the saved receipt, and the vendor documents its
  number as "left empty on create". A receipt create without a number is therefore
  `unconfirmed`, like the transfer request. "Authorized" is `Authorized` or `Finished`
  for a delivery. For a receipt it is `Authorized`, `Received`, `Finished`, `Invoice`
  or `Closed`.
- **Purchase order is a type, with a create adapter of its own** (Phase 5.3,
  2026-12-08, [ESB-071]). The gateway had no purchase order create, so one was added for
  the sync only. There is no form. Branch and supplier are matched by code, currency by
  sign, products by code and unit. Prices, discounts, VAT and the tax base are copied
  from the source; the target's pricelist is not consulted. An order raised from
  purchase requests waits until they are sent, then sends their target numbers. A cost
  center, project or supplier branch blocks the order. The supplier's contact person is
  dropped. A goods receipt of a purchase order now waits for that order, like a receipt
  of a delivery. "Authorized" is `Authorized`, `Finished` or `Closed` (only the first is
  documented).
- **Purchase invoice is a type, with a create adapter of its own** (Phase 5.3,
  2026-12-08, [ESB-072]). As for the order, the create was added for the sync only, with
  no form. The create takes no branch: the ERP follows the references. Each line names
  the document it is invoiced from (`refNum`). That is a goods receipt, or the purchase
  order itself when the reference equals the line's order number (inferred, TBD). The
  invoice waits until that document is sent, then sends its target number. Supplier by
  code, currency by sign, products by code and unit, cost accounts must be active on the
  target. Prices, discounts, tax figures and totals are copied name for name (which
  figure is which is open question 3.2b). A line's extra tax (`taxID`) is matched like
  a simple purchase's, below. A cost center, a project or unverified payable lines
  block the invoice. "Authorized" is `Authorized`, `Paid` or `Closed` (no statuses are
  documented).
- **Simple purchase is a type, with a create adapter of its own** (Phase 5.3,
  2026-12-08, [ESB-073]). Same pattern: a create for the sync only, no form. Branch by
  code, location by name at the target branch, supplier by code, currency by sign,
  products by code and unit. A cash purchase's account and every cost account must be
  active on the target; a credit purchase sends no account. The create is always sent
  with `flagDraft` 1, because the vendor's 0 authorizes at once and B4 decides that
  separately. `mode` is 1 with lines and 2 for a purchase of costs only (inferred: the
  detail does not return it). **Taxes are matched by name and rate** (`/tax/list`):
  taxes have no code, and a name alone could pair taxes of different rates. The match
  is remembered like the other references. A cost center, a project or expiry dates
  block the purchase; the supplier's contact person and the payments listed against
  the purchase are not synced. "Authorized" is `Authorized`, `Paid` or `Closed` (TBD).

**Open**
- Whether DB 1 and DB 2 share a host (T1). This does not change this ADR.
- Cost centers and projects have no adapter. A purchase request, a memorial journal
  line, a disbursement, a goods transfer request, a simple transfer, a goods delivery or
  a goods receipt, a purchase order, a purchase invoice or a simple purchase that carries either is blocked until one is written from a real ESB response (ADR-019).

---

## ADR-036 — Master Data Sync Between Named ESB Connections: Operator-Chosen Create or Update

**Status:** Accepted (2026-12-08) — builds on ADR-035; amends its "copies are never
edited / nothing is changed on the target" rule for master data only

**Context**
- ADR-035 syncs **transactions**: each is created once on the target, never edited, and
  a reference the target lacks blocks the document. Purchase order, purchase invoice
  and simple purchase are often blocked because the supplier or a product does not
  exist on DB 2 yet (`docs/project-state.md`, update 2026-12-08 (7)).
- The owner wants master data synced too (2026-12-08). The first modules are **supplier
  category, supplier, pricelist, customer and customer pricelist**. The owner will name
  further modules later.
- Master data is not a document. It is identified by a code or a name, not a document
  number, and it changes over time. A change at the source has to reach the target as
  an update, not as a new copy.
- ESB offers `/push` and `/pull` for customer, pricelist, customer pricelist and
  customer category pricelist, between a parent and a child company only
  (`docs/esb/esb-core-endpoints.md`). It offers none for suppliers or supplier
  categories. DB 1 and DB 2 are parent and child today (T8, 2026-12-08), but the owner
  will remove one of them: in the end only `db_prod` remains.
- Write endpoints exist for all five modules: `POST /supplier/category/`, `PUT
  /supplier/category/{id}`; `POST /supplier`, `PATCH /supplier/{id}`; `POST /customer`,
  `PUT /customer/{id}`; `POST /pricelist` (a temporary pricelist), `PATCH
  /pricelist/temp/{num}/authorize`, `PUT /pricelist/{id}`; `POST /customer-pricelist`,
  `PATCH /customer-pricelist/{id}`.

**Decision**
- Master sync is a **separate kind of sync** beside transaction sync. It has its own
  contract, `App\Sync\Masters\SyncableMaster`, and its own registry,
  `SyncMasterTypes`, with one implementation per module (`SyncMasterType` enum). It
  reuses the named connections, `EsbAdapters::for()`, `ReferenceResolver`,
  `sync_reference_map`, `StartSyncRun`, the write guard (ADR-021) and the audit log. A
  transaction type and a master type are never mixed in one run.
- Records are held in their own table, `sync_master_records`. The key is `(source,
  target, master_type, source_key)`. A record stores the source payload, its hash, the
  target match it was compared with, and the field-by-field difference.
- **Matching is by a natural key, never by source id** (as B1). Proposed keys, to be
  checked against real responses before each module is built:
  - supplier category: name;
  - supplier: supplier code;
  - customer: customer code;
  - pricelist: supplier code + product code + unit + currency;
  - customer pricelist: customer code + product code + unit + currency.
  References inside a record (category, currency, COA account, product, payment method
  and so on) are matched as in ADR-035. A reference without exactly one match blocks the
  record, with every reason listed.
- **The operator chooses the action for every record. The gateway never chooses.**
  Comparing a record gives one of these results:
  - `new`: no target record has the key. **Create** is offered.
  - `different`: exactly one target record has the key, and some fields differ.
    **Update** is offered, and **Create** too.
  - `same`: one match, nothing differs. No action is needed.
  - `ambiguous`: more than one target record has the key. No action until it is
    resolved on the target.
  - `blocked`: a reference cannot be matched. No action.
  Before each action, the screen shows the source data, the matched target record (its
  id, code and name), and each field that would change (old value → new value), with a
  plain explanation of what the action will do. Create on a `different` record warns
  that the target already holds a record with the same key, and that the ERP may refuse
  the create or keep both.
- **Update overwrites the target with the source** for every field the module sends.
  Fields the source does not have are left as they are on the target.
- **All the data is copied** (owner, 2026-12-08). For a supplier this includes contacts,
  bank accounts (shown in full, as decided 2026-10-22) and supplier product codes.
  Attachments are copied if the ESB lets the gateway download them from the source.
- **A pricelist is authorized automatically** on the target after it is created (owner,
  2026-12-08). The create makes a temporary pricelist, and the gateway authorizes it at
  once. A failed authorize leaves it as a proposal and is reported. The create is not
  undone.
- The sending rules of ADR-035 apply unchanged. A record is held in `sending` before its
  write. A write is never retried. An unclear outcome makes the record `unconfirmed` and
  stops the run. A refusal for the record's own sake makes it `failed`.
- The gateway **never deletes, deactivates or restores** a master record on the target.
- Modules that depend on another one are not cascaded. A supplier whose category is not
  on the target is `blocked` until the category is synced. Order: supplier category →
  supplier → pricelist; customer → customer pricelist.
- Permissions: `master-sync.view` and `master-sync.run`, for Super Admin only.

**Reason**
- An automatic choice between create and update can duplicate a supplier or overwrite
  the wrong customer. Both are hard to undo in an ERP. The operator knows the data; the
  gateway shows what will happen.
- The transaction contract (`create()` once, `changed_at_source` for later changes)
  cannot express an update of an existing target record. Stretching it would weaken the
  "never edited" rule that transactions rely on.
- A separate table keeps master records out of the document lists, statuses and
  counts of transaction sync.
- ESB's own push/pull covers only some of the modules, and it needs the parent–child
  link, which will go away. The gateway's sync works through the public API between any
  two connections.

**Consequences**
- Master sync needs create and update adapters that the gateway does not have yet:
  supplier create/update (blocked on `docs/esb/open-questions.md` 2.8: `greetingID` has
  no list endpoint, and it is unclear whether `PATCH` without `supplierBank[]` deletes
  the bank accounts) and every customer write. Supplier category, pricelist and
  customer pricelist writes exist.
- The pricelist key is a guess. A pricelist row may also depend on the branch or the
  price date. If so, the key changes before that module is built.
- A transaction blocked on a missing supplier or product can be unblocked by syncing
  that master first, then running "Reload mapping and validate".
- Once only `db_prod` remains, master sync has nothing to do. It is built for the period
  while two databases exist.

**Rejected**
- Triggering ESB's own `/push` or `/pull`. It does not cover suppliers or supplier
  categories, and it depends on a parent–child link that the owner will remove.
- Choosing create or update automatically from the match. See Reason.
- Adding master types to `SyncDocumentType` and `sync_documents`. See Reason.
- Deactivating on the target the records that are no longer active at the source.
  Nothing on the target is removed or deactivated automatically, as in ADR-035.

**Open**
- Further master modules (the owner will name them).
- Supplier `greetingID` and bank account behaviour on update (open questions 2.8).
- Whether supplier attachments can be read from the source.
- The pricelist and customer pricelist keys, checked on staging.
- Whether "update" of a pricelist should edit the active pricelist (`PUT
  /pricelist/{id}`) or propose a new temporary pricelist and authorize it.

**Decided since** (2026-12-09, Phases M1–M4 for supplier category, customer price, customer and supplier price)
- Master runs have their own table, `sync_master_runs`, rather than a `master_type`
  column on `sync_runs`: the transaction run model casts `document_type` to its enum,
  and the transaction screen's run list stays free of master runs.
- A record that is **inactive at the source** is `blocked`: the sync never creates or
  changes inactive data. A target record that is inactive is shown with a note; the
  sync does not restore it.
  - Exception, **document templates** (owner, 2026-12-16): a template inactive at the
    source is compared like any other and a Create makes it **inactive** in the target
    (`flagActive` 0). An Update keeps the target template's own status, so an inactive
    source never deactivates it. A type opts in with the `CopiesInactiveRecords` marker
    interface; every other type is still blocked.
- The send runs in the request, one record at a time, as its own `send` run under the
  same one-run-per-pair lock. Right before the write it compares the record again and
  refuses (`stale`) when the result differs from the `compared_hash` the operator was
  shown.
- A successful write leaves the record `synced` with the target id, and no action is
  offered until the next comparison.
- An `unconfirmed` send is settled by "I have checked the target": the record goes
  back to `pulled`, and the next comparison shows whether the write happened. No id is
  typed in by hand.
- **Supplier category** key: the name, without case and with runs of spaces as one.
  Two spellings of the same name compare as `different`, and an update makes the
  target's spelling the source's. The target's list is read whole once per run: its
  name filter is not documented to match exactly.
- A key the source lists twice in one pull keeps the first row; the later one is only
  counted (`duplicate`) and recorded as an event on the kept record, so two rows never
  take turns as the record.
- **Customer price** (2026-12-09) key: customer name, product code, unit, currency and
  price date, which is what both sides' lists carry; the source is read from its list
  alone. The price date is in the key because the ERP keeps a price per date: a later
  price is a new row (Create), not an update of the earlier one. Price and expire date
  are what an update changes. The target customer is matched by name (no code on the
  price), the product detail by product code and unit, the currency by name or sign;
  each one missing is a block reason ("sync the customer first"). The ERP answers a
  create with no id, so the target's list is read again for the key: exactly one row
  is the new one; otherwise the send is `unconfirmed`. Whether the ERP allows two
  rows for one customer, product and currency on different dates is to be checked on
  staging.
- **Customer** (2026-12-09) key: the customer code without case, or the name (case and
  spacing ignored) when there is no code. The source's detail is read per customer. The
  target's category is matched by name, its sales representative by code, and the
  receivable account must be an active account there with the same number. A contact's
  `greetingID` is copied as it is (the ERP lists none; assumed the same in every
  company). The ERP's `PUT` replaces contacts, branches and bank accounts, and the sync
  never deletes in the target, so an update sends the source's rows -- each with the id
  of the target row it matches (contacts and branches by name, bank accounts by account
  number) -- followed by every row only the target has, unchanged except that it stops
  being the default contact when the source names one. The comparison compares exactly
  what the update would leave.
- **Supplier price / Pricelist** (2026-12-09) key: supplier code, product code, unit,
  currency sign and price date. The list rows carry only ids and names, and names
  differ between databases, so each side's supplier codes and currency signs are read
  from that side's own lookup lists; a supplier with no code there is keyed by its
  name (and then blocked). The target's supplier and currency are matched by code /
  sign, the product detail by code and unit, and each specific branch by its code;
  "all branches" stays all. A price with no expire date is blocked (the ERP requires
  one). An update changes price, expire date and branches.
  - **Create** = propose (`POST /pricelist`) and **authorize at once**. The proposals
    waiting for approval are read before and after; only the one new proposal holding
    exactly this price is authorized. None, several, or a failed authorize →
    `unconfirmed`, with the proposal number in the reason; it is never deleted.
  - **Update** = `PUT /pricelist/{id}` on the matched active price (owner, 2026-12-09,
    instead of a new proposal). Because the list id is not documented to be the id PUT
    takes (open-questions 2.4), the price is read by that id first; a different
    supplier, product detail or currency → nothing is sent.
  - A type may now stop a send before writing (`SyncMasterNotWritten` → the record goes
    back) or report a write whose result is uncertain (`SyncMasterWriteUnconfirmed` →
    `unconfirmed` with its own reason).
- **Supplier** (2026-12-09, owner decisions) key: the code without case, or the name.
  The source's detail is read per supplier. The target's category is matched by name;
  payable and advance purchase accounts must be active there with the same numbers; a
  supplier product code's product is looked up at the source by name in
  `product-detail/browse` (the row names only its detail id) and matched in the target
  by code and unit. Greeting ids are copied as they are. The payment method is never
  copied (its list is unreadable): a create sends none, an update sends the target's
  own. An update sends every row -- the source's with the target row ids (contacts by
  name, bank accounts by number, product codes by product detail), then the target's
  own -- so nothing is dropped whatever the ERP does with omitted rows.
- **Bulk send** (2026-12-09): the operator ticks records on the list and chooses one
  action. Create goes only to `new` records: a create beside a matching target record
  carries a duplicate warning and stays a one-record decision. At most 50 per request,
  one connection pair, one `send` run, in the order ticked. Each record is still
  compared again and checked against the hash the list showed (a changed one is skipped,
  `stale`); a refusal fails that record and the batch goes on; the first `unconfirmed`,
  stopped or busy send stops the batch and the rest count as `not_sent`. The batch
  reuses one type instance and one reference resolver, so lists are read once.

## ADR-037 — Log the Payloads of an ESB Validation Refusal

**Status:** Accepted

**Context**
`EsbClient` records metadata only: `integration_logs` and the `ESB call failed` warning
carry the correlation ID, operation, path, status and ESB code, never a body
(`docs/11-logging-monitoring.md`, `docs/05-api-integration.md` § Logging). ESB Core
answers many refusals with `EC03100003 "Validation Error"` and an empty `errors[]`. Then
the operator sees only "The ERP service rejected this request as invalid (reference: …)",
and nothing on our side says which field was refused. A customer pricelist master sync
on 2026-12-14 failed this way and could not be diagnosed.

**Decision**
When a call ends in `EsbValidationException`, `EsbClient` also writes the warning
`ESB validation refusal payload` to the application log, with the same `correlation_id`,
the request query and body, the names of any uploaded files and the response body.
Values under secret-looking keys are replaced by `[redacted]` at any depth, file contents
are never included, and each body over 16 KiB of JSON is cut short. Nothing is added to
`integration_logs`. On by default; `ESB_LOG_VALIDATION_PAYLOADS=false`
(`esb.logging.validation_payloads`) turns it off.

**Reason**
- A refusal with no field errors cannot be fixed without seeing what was sent and what
  came back.
- Only refused calls are logged, so the volume and the business data in the log stay
  small; successful calls and other failures stay metadata only.
- The application log is the diagnostic channel; `integration_logs` is visible in the
  app and kept for retention, so it stays free of payloads.

**Consequences**
- The log file can now contain business data (customer, product, price, document
  fields) from refused requests. Log file access and rotation must reflect that, or the
  flag must be off.
- Redaction is by key name. A secret under an unexpected key name would be logged; new
  credential-bearing payloads must use a key the pattern covers, or the pattern must grow.
- The request body logged is the one the gateway sent, so the ESB's view (defaults it
  fills) is not shown.

**Rejected**
- Logging every request and response — far more personal and financial data in the log
  for no diagnostic gain on successful calls.
- Storing payloads in `integration_logs` — shown in the app, and its retention is still TBD.
- Logging only for customer pricelist — the same empty-`errors[]` refusal happens on
  other Core writes (supplier category, pricelist authorize).

**Open**
Log retention and access for production (`docs/11-logging-monitoring.md`, TBD) decide
whether the flag stays on there.

## ADR-038 — Pricelist Master Sync Matches a Supplier With No Code by Name

**Status:** Accepted (amends ADR-036 for the pricelist type; extended to the document
template type on 2026-12-16, see "Decided since")

**Context**
ADR-036 matches the pricelist's supplier in the target by supplier code, through
`ReferenceResolver::supplier()`, and a supplier with no code is blocked (B1: match by
code). `supplierCode` is optional in the ERP, and real suppliers have none: on
2026-12-14 a production pricelist sync was blocked with "Supplier "AROMA JAYA" has no
code at default, so it cannot be matched in db_prod." The supplier master sync already
keys a supplier with no code by its name, so such a supplier can exist in both databases
and still have its prices blocked.

**Decision**
For the pricelist master sync only, a source supplier that is active with no code is
matched by name: `ReferenceResolver::supplierByCodeOrName()` takes the one active
target supplier whose name is the same, ignoring case and spacing. No match, or more
than one, blocks the price with that reason. A supplier with a code still goes through
`supplier()`, and a supplier inactive at the source stays blocked. A name match is never
written to `sync_reference_map`. `PricelistMaster` also indexes each target price under
its supplier's name, so a source price keyed by name finds it, and a draft matched by
name carries no supplier code, so a create finds its new price the same way.

**Reason**
- Owner decision, 2026-12-14: prices of suppliers without a code must sync.
- Keeping the fallback out of `supplier()` and out of the remembered map leaves the
  transaction syncs (PO, purchase invoice, simple purchase, disbursement) on B1.

**Consequences**
- Two different suppliers with the same name, one per database, are paired. Names are
  unique per database in the ERP (`supplierName*` unique on create), and a name shared by
  several target suppliers blocks.
- A source price of a supplier with no code can match a target price whose supplier has
  a code, through the name index.

**Rejected**
- A name fallback in `supplier()` itself — it would reach transaction syncs and be
  remembered.
- Requiring a code (fix the data) — left to the operator as before; the owner chose the
  fallback.

**Decided since**
- 2026-12-16 (owner): the **document template** master sync uses the same rule for a
  template's supplier. A document template sync was blocked with "Supplier "ARALUZ" has no
  code at default, so it cannot be matched in db_prod." `DocumentTemplateMaster` now calls
  `supplierByCodeOrName()`: a supplier with a code is still matched by code; one with no
  code is matched only when exactly one active target supplier has the same name (case and
  spacing ignored), else the template is blocked with that reason. Transaction syncs stay
  on B1 (match by code).

---

## ADR-039 — ESB Credentials Chosen per Family, Not One per Connection

**Status:** Accepted, 2026-12-21. Amends ADR-009 (the shared session is the Core login
session only), ADR-010 (a family has its own credential as well as its own host) and
ADR-035 (a connection holds one credential per family). Implemented through Fase 3 of
`TODO-esb-auth-per-family.md` (resolver, `TokenManager`, `EsbClient`). The screen
polish, the readiness check and staging verification are still open.

**Context**
The vendor documents a different credential for each host family. The sources are the
ESB Core OpenAPI document (`https://developers.esb.co.id/esb-core/openapi.json`) and the
ESB OMS apiDoc (`https://developers.esb.co.id/esb-oms/api_data.json`), both read on
2026-12-21.

| Family (host) | Operations | Credential the vendor documents |
| --- | --- | --- |
| `core` (`services.esb.co.id/core`) | all 1,245 operations except `/auth/login` and `/auth/session` | `Authorization: Bearer {accessToken}` from `POST /auth/login` |
| `fnb_backend` (`core-api.esb.co.id`) | `/corev1/master/*`, `/corev1/promotion/`, `/extv1/promotion`, `/extv1/member`, `/extv1/push/sales-data`, `/corev1/shift-data/push`, `/corev1/sales/*`, `/extv1/sales/sales-menu-summary` | `Authorization: Bearer {Static token}`, "obtained by contacting the project PIC" |
| `fnb_backend` (exceptions) | `/extv1/master/branch`, `/extv1/master/voucher` | `Bearer {Access token}` from the Login API |
| `pos` (`esbcore.co.id`, `int-erp.esb.co.id`) | every `/external/general/*`, `/external/push/sales-data`, `/external/push/shift-data` | `Authorization: Basic base64(backend_username:backend_password)` |

- The Core intro now says: "Every endpoint except the **Login API** needs an access
  token. The token is not issued separately; it always comes from the Login API." It
  defines a `BasicAuth` scheme, but no Core operation uses it.
- The gateway sends one credential to every family. `EsbClient::dispatch()` always calls
  `Http::withToken($this->tokenManager->token())`. `EsbConnectionResolver::auth()` reads
  only the row of `esb.auth.family` (`core`). `auth_mechanism` and `credentials` of the
  other family rows are stored but never read.
- Five clients call `fnb_backend`: `MasterMenuClient`, `MenuCategoryClient`,
  `PromotionClient`, `SalesDataClient`, and the OMS lookups in `LookupClient`. With the
  login mechanism, they send the Core access token where the vendor documents a static
  token. Whether `fnb_backend` accepts the Core token is still unconfirmed
  (`[ESB-011]`, ADR-022 Open).
- On staging, `ESB_STATIC_TOKEN` is rejected by Core (`EC03100001`), and the login
  credential works (2026-09-29, `docs/project-state.md`). This matches the new Core
  intro.
- The gateway has no Basic auth support, so it cannot call any `pos` operation.

**Decision**
- A credential is chosen by the **family of the host being called**. Each
  `(connection, family, environment)` row of `esb_connections` already has its own
  `auth_mechanism` and `credentials`, and now they are used.
- `App\Integrations\ESB\Auth\EsbAuthMechanism` is an enum with four cases:
  - `login`: a username and password are exchanged for an access token at
    `/auth/login`. The token is cached, refreshed, and locked as in ADR-009. It is
    allowed **only on the `esb.auth.family` row** (`core`).
  - `static_token`: sent as `Authorization: Bearer {token}`.
  - `basic`: sent as `Authorization: Basic base64(username:password)`.
  - `inherit`: uses the credential of the same connection's `esb.auth.family` row.
    This is today's behavior for every non-Core family.
- `EsbConnectionResolver::auth(EsbFamily $family)` returns the credential for that
  family. A non-Core family with no row, or with no mechanism, resolves to `inherit`.
  - The `default` connection can also take a family's credential from configuration
    (`esb.auth.families.{family}`, environment
    `ESB_AUTH_{FAMILY}_MECHANISM|_STATIC_TOKEN|_USERNAME|_PASSWORD`), after its row,
    as in ADR-018.
  - A named connection resolves only from its own rows (ADR-035). `inherit` means its
    own `core` row, never the `default` one.
- `TokenManager::authorize(PendingRequest $request, EsbFamily $family)` puts the
  family's credential on the request. `forget(EsbFamily $family)` only drops a cached
  login session; there is nothing cached to drop for `static_token` or `basic`. The
  cache keys of ADR-035 do not change, because only the `core` login session is
  cached.
- `EsbClient` authorizes each request through the family it calls. On
  `EC03100001`/HTTP 401 it forgets only the session that credential uses. A
  `static_token` or `basic` credential that is rejected is an
  `EsbAuthenticationException` and is not retried. It never triggers a login.
  Exception (decided 2026-12-21, Fase 5): `EC03100001` with HTTP 5xx is a server
  failure (the vendor also uses the code for "Internal Server Error"), so a read keeps
  its normal retries. Writes are never retried.
- A migration sets `auth_mechanism = 'inherit'` on every existing row whose family is
  not `esb.auth.family`. Calls behave exactly as before the deploy until an operator
  sets a family's own credential.
- The connections form offers the mechanisms per family: `core` offers `login` or
  `static_token`; every other family offers `inherit`, `static_token` or `basic`.
  Credentials stay write-only, encrypted and audited (ADR-018). `mergeCredentials`
  keeps `username`/`password` for `basic` as it does for `login`.
- An operation documented with a credential other than its host family's names it
  explicitly in its client: `EsbClient` takes an optional `credentialFamily`. No such
  operation is used yet (`/extv1/master/branch`, `/extv1/master/voucher`), so the
  parameter is added with the first one, together with its test.
- `app:check-production-readiness` checks each family the configured environment uses.
  It reports `core` on `static_token` (the vendor says Core takes only login tokens), a
  family whose mechanism lacks its credential, and `login` on a non-auth family.

**Reason**
- This is the contract the vendor documents. One credential cannot satisfy Core (login
  only) and the FnB backend (static token) at the same time.
- `login` stays on one row because the ESB allows one session per credential (ADR-009).
  A second family logging in with the same username would log the first out. `inherit`
  covers "this family uses the Core session" without a second login.
- Defaulting to `inherit`, and migrating existing rows to it, keeps every deployed
  module byte-for-byte unchanged. That includes the cached Core session.
- The schema already holds a credential per family row, so no table change is needed
  beyond the data migration.

**Consequences**
- Turning on a static token for `fnb_backend` is an operator action on the connections
  screen. Menus, menu categories, promotions, OMS lookups and sales push all move to it
  together.
- `pos` operations become possible, but they still need their base URLs confirmed
  (`docs/05-api-integration.md`, Base URLs) and an adapter each.
- A named connection that uses `fnb_backend` with a static token needs that token in its
  own row. Token 1 and token 2 of ADR-035 can differ per family.
- Integration logs and exceptions must never carry the `Authorization` header, a static
  token, or a Basic credential. This is an existing rule (ADR-018), now with a new
  secret type.

**Rejected**
- **Mechanism per operation, declared in every client.** The vendor groups credentials
  by host. Per-operation declarations would repeat one fact about 40 times, and they
  would drift. The two FnB exceptions use `credentialFamily`.
- **`login` allowed on any family.** If two families logged in with the same
  credential, they would invalidate each other (ADR-009). A different credential per
  family would need several dedicated ESB accounts for no documented gain.
- **Switching every family to its documented mechanism on deploy.** No static token or
  backend credential has been issued yet. The FnB calls that work today would break.

**Open**
- A static token for `fnb_backend` from the project PIC, per environment: not issued
  yet. Until it is, `fnb_backend` stays on `inherit`.
- Whether `fnb_backend` accepts the Core login token (`[ESB-011]`, ADR-022 Open). If it
  does, `inherit` can stay.
- The backend username and password for `pos`, and whether they are per company or per
  branch: TBD with the ESB team.
- Which refresh operation a server-to-server client should use. The new Core document
  describes `GET /auth/refresh` with `Bearer {refreshToken}`, which is what
  `TokenManager` already sends. `POST /auth/refresh-token` also needs the current access
  token in `token`. No change.

## ADR-040 — A Closing Menu Takes Its Bill of Material from the ESB Menu

**Status:** Accepted, 2026-12-21. Amends ADR-032 ("the operator picks each menu's BOM",
and the ERP menu picker).

**Context**
- ADR-032 had the operator pick each closing menu's BOM by hand. The ERP menu picker
  read ESB Core `/menu/browse` (`[ESB-012]`), which carries no BOM. The only way to a BOM
  from Core was menu → product → active BOM, which ADR-032 rejected as ambiguous.
- A closing item's `menuID` goes to Push Sales Data on `fnb_backend` (`[ESB-011]`), so
  the picker now reads the FnB master menu, `GET /corev1/master/get-menu` (`[ESB-013]`,
  lookup kind `pos-menus`), instead of Core.
- That FnB row carries the menu's own `bomID` and `bomName`, as set in the ESB menu
  settings (vendor example: `tests/Fixtures/OmsGetMenu.php`). The BOM is already chosen
  in the ESB, once per menu, so there is nothing ambiguous left to resolve.

**Decision**
- `MasterMenu` gains `bomId`. The ESB sends `0` for a menu without a BOM; that is `null`.
- A `pos-menus` lookup option carries `meta.bomId` and `meta.bomName`.
- On `/closing-mappings/items`, picking the ERP menu of a closing menu fills its BOM
  from that menu. If the ESB menu has none, the BOM is cleared and the screen asks the
  operator to pick one. The operator can still change the BOM by hand.
- The mapping still **stores** `bom_id` and `bom_name`. Item journals and the readiness
  check read the stored value, as before. A recap's journals do not change when a menu's
  BOM is changed in the ESB later; the operator re-picks the menu to take the new one.
- A `pos_only` product still has no BOM.

**Consequences**
- Existing item mappings hold Core menu IDs and hand-picked BOMs. They need the ERP menu
  picked again from the FnB list, which also brings the menu's BOM.
- The FnB list has no search parameter and a fixed page size. The picker searches only
  the loaded page, as it does for promotions.

**Rejected**
- Reading the BOM from the ESB at prepare time, with no stored BOM. A BOM change in the
  ESB would silently change what a re-prepared recap sends, and the readiness check
  would need an ESB call per menu.
- Dropping the hand-picked BOM entirely. A menu without a BOM in the ESB would then
  block its recap until the ESB is changed.

**Open**
- Whether the FnB `bomID` is the same ID that Core `/product/bom/{bomID}` reads, which
  `PrepareClosingItemJournals` uses for the recipe lines. Likely (one ESB database), not
  yet confirmed. Check one menu on staging.

## ADR-041 — Auto-Map Closing Items to the FnB Master Menu by Code

**Status:** Accepted, 2026-12-23. Adds to ADR-032 and ADR-040.

**Context**
- `/closing-mappings/items` maps one item at a time. A new outlet brings hundreds of
  closing menus and POS products, each needing a dialog.
- Every closing item carries a code: `menuCode` for a closing menu, `productCode` for a
  POS product. Every FnB master menu row has a `menuCode` (`[ESB-013]`), and since
  ADR-040 also the menu's BOM.
- The FnB list (`GET /corev1/master/get-menu`) has a fixed page size and no search, so
  matching needs the whole list.

**Decision**
- `GET /closing-mappings/items/auto-map` (JSON) reads **every page** of the FnB master
  menu and matches each **unmapped** item by code, compared after `UPPER(TRIM())`:
  - one ESB menu with that code → **matched**, with the ESB menu and, for a closing
    menu, the BOM set on it (ADR-040). A POS product takes no BOM;
  - more than one ESB menu with that code → **ambiguous**: never guessed, mapped by hand;
  - no ESB menu with that code, or the item has no code → **unmatched**.
- The operator reviews the matches in a dialog and unticks any to leave out.
- `POST /closing-mappings/items/auto-map` takes only **which** items were kept
  (`source`, `key`). The server reads the ESB again and maps each kept item that is still
  unmapped and still a single match. The browser never names the menu. The toast says
  how many were mapped and how many skipped.
- Each mapping is saved through `SaveClosingMapping::item`, so each is audited like a
  hand-made one.
- An item already mapped is never changed by auto-map.
- Both routes need `closing-mappings.manage` and `esb.invoke`, and use the `esb` rate
  limiter.
- A master menu longer than `AutoMapClosingItems::MAX_PAGES` (200) pages is refused, not
  half read: a partial list cannot tell a unique code from a duplicate.

**Consequences**
- Apply reads the whole master menu a second time. That costs one request per page and
  keeps the result correct if the ESB changed since the preview.
- A closing menu whose ESB menu has no BOM is mapped without one. Its recap still lists
  the BOM as missing until the operator picks it by hand.

**Rejected**
- Saving what the preview returned, sent back by the browser. It would trust the browser
  with menu IDs, and act on a stale read.
- CSV import. Kept for later, for codes that differ between sync-api and the ESB.
- Overwriting existing mappings by code. A hand-made mapping is a deliberate choice.

**Open**
- Whether sync-api codes equal the ESB `menuCode` in practice. Check the preview against
  staging data.

## ADR-042 — A Payment Method's ERP Account per Outlet, with a Default

**Status:** Accepted, 2026-12-23. Amends ADR-032 (P30: one account per payment method).

**Context**
- The POS has one `Cash` method for every outlet, but the ERP keeps a cash account per
  outlet (Kas Outlet A, Kas Outlet B). One account per method books every outlet's cash
  to the same account.
- Other methods (QRIS, cards) usually book to one account for all outlets.

**Decision**
- `closing_payment_mappings` gains `outlet_code`. `''` is the method's **default**; a
  code is that outlet's **own account**. The unique key is `(payment_method,
  outlet_code)`. `''` rather than `NULL` keeps that key able to refuse a second default.
  Existing rows become defaults.
- Push Sales takes the recap outlet's own account, else the method's default
  (`ClosingMappingSet::payment($method, $outlet)`). The merchant discount rate comes from
  the same row, so it may differ per outlet too.
- A recap's sales wait while its method has neither: "Payment method Cash has no ERP
  account for outlet STTSM."
- `/closing-mappings/payments` shows each method's default ("All outlets") and its outlet
  accounts below it. "Add outlet" offers the outlets seen in recaps or mapped to a
  branch, minus those that already have their own account.
- `PUT /closing-mappings/payments/{method}` takes an optional `outletCode`; `DELETE`
  takes `?outlet=`. Removing an outlet's account leaves the default, and the reverse.
- The audit key is `CASH` for a default and `CASH@STTSM` for an outlet's account.

**Rejected**
- An account per outlet only, with no default: every new outlet would block on every
  method, QRIS included.
- A separate outlet-override table: two tables to read for one lookup, and the same
  columns twice.

## ADR-043 — A Closing Menu's BOM Found by Name, and Missing BOMs Completed

**Status:** Accepted, 2026-12-24. Adds to ADR-040 and ADR-041.

**Context**
- After ADR-040, closing menus mapped to an ESB menu that has a BOM still showed no BOM.
  `/menus?source=oms` shows the BOM's **name** for those menus, read from the same FnB
  `get-menu` row. The closing flow took a BOM only when the row also carried a
  non-zero `bomID`, so a name with no ID was dropped. The real rows could not be read
  from development (the FnB credential is refused there), so the exact shape is
  unconfirmed.
- Auto-map (ADR-041) skips mapped items, and the item dialog sets the BOM only when the
  menu is picked again. Items mapped before ADR-040 kept no BOM.

**Decision**
- The FnB `bomID` is read as `bomID` or `bomId`. The `pos-menus` option carries the
  BOM's name even when it has no ID.
- A BOM the FnB row names without an ID is looked up in Core `/product/bom` by that name
  (`FindBomByName`, and the same rule in the item dialog). It is taken only when exactly
  one active BOM has that name, case and surrounding spaces ignored. Otherwise the
  operator picks it, and the screen names the BOM it could not find. The Core ID is the
  one the item journals read the recipe with.
- Auto-map also lists **closing menus mapped to an ESB menu but to no BOM**
  (`bomFills`), with their ESB menu's BOM, found by ID by the mapped menu's ID. Applying
  sets the BOM only and keeps the mapped menu. A mapping that has a BOM is never
  changed.
- The preview lists the ESB BOM names no single Core BOM matches (`bomNotFound`).
- The dialog's button counts both kinds of change ("Apply N changes").

**Consequences**
- A BOM looked up by name costs one Core request per distinct name in a preview.

**Open**
- The real FnB row's BOM fields, read on staging: whether `bomID` is ever filled, and
  whether it is the Core ID.

## ADR-044 — The OMS Menu List Filtered in the Gateway, from a Five-Minute Copy

**Status:** Accepted, 2026-12-24. Adds to ADR-030.

**Context**
- `/menus?source=oms` could filter by code only: FnB Get Menu (`[ESB-013]`) documents
  `page` and `menuCode` and nothing else, with a fixed page size.
- Operators need to find menus by name, category, whether they have a BOM, and tax.
  Filtering one ESB page at a time would show partial, misleading results.

**Decision**
- With no filter but the code, the ESB still pages the list, as before.
- Any of `menuName`, `category`, `bom` (`with` | `without`) and `tax` (`No` |
  `Yes, Tax` | `Yes, VAT`) makes the gateway read **every page** of Get Menu, keep the
  list in the cache for **5 minutes** per ESB connection and environment
  (`ListOmsMenus`), and filter and page it (20 a page). The code filter then also
  matches anywhere in the code.
- Text filters match anywhere, case ignored. The name filter also reads the short and
  alternative names. "With BOM" means the row has a BOM ID or a BOM name (ADR-043).
- The page says when the gateway filtered a list it read whole, how many menus, and
  when it was read. "Read the ESB again" (`refresh=1`) drops the kept copy.
- A list longer than `ListOmsMenus::MAX_PAGES` (200) pages is refused, not half read.
- The table gains a BOM column.
- *Added 2026-12-29:* the `pos-menus` picker (closing item mappings, promotions) searches
  this same whole list, by code or any name. It used to search one ESB page at a time, so
  menus on later pages looked missing. Without a search text the ESB still pages it.
- *Added 2026-12-29:* the list is cached as plain arrays (`MasterMenu::toArray()`), because
  `config/cache.php` lets no class be unserialized.

**Consequences**
- A menu changed in the ESB shows in filtered results up to five minutes late, unless
  the operator refreshes. The unfiltered list stays live.
- The first filtered view reads one request per ESB page.

**Rejected**
- Filtering only the current ESB page: results would depend on where a menu falls in
  the ESB's paging.
- Reading the whole list on every filter or page change, with no copy kept: tens of ESB
  requests per click.

## ADR-045 — Menus the POS Sent Are Added to the ESB, One at a Time, by a Person

**Status:** Accepted, 2026-12-30 (owner asked for a master sync whose source is the POS).

**Context**
- Closing recaps (ADR-032) name menus and products the ESB may not have. Until now a
  person had to create each in the ERP before it could be mapped.
- Of what the POS sends (outlets, menus, products, visit purposes, payment methods), the
  ESB documents a create only for menus: OMS `create-menu` (`[ESB-077]`). There is none for
  payment methods (`[ESB-028]`) or branches (`[ESB-051]`).
- `create-menu` needs values the POS does not send: category detail, sales / COGS /
  discount accounts, tax and other tax.

**Decision**
- `/pos-masters` lists every item the recaps carried and compares it with the whole OMS
  menu list (`ListOmsMenus`, ADR-044) by code, case and spaces ignored: `new`, `in-esb`,
  `ambiguous` or `mapped`.
- A `new` item can be added on its own form. The POS fills code, name and short name and
  shows its newest price; the category fills the accounts it has in the ESB. **Tax, other
  tax, category and template prices are never guessed**: they start empty.
- Before the write, the code is looked up in a fresh ESB list. The write is made once
  (`RecordWrites`), audited as `menu.created` or `menu.write-unconfirmed`.
- A confirmed create with an id also saves the closing item mapping, so adding needs
  `menus.manage` **and** `closing-mappings.manage`.
- Create only. `update-menu` stays blocked (open-questions 5.1a).
- *Added 2026-12-30 (owner):* a second tab, `/pos-masters/payment-methods`, follows the
  same steps for payment methods. The ESB has no create for them (OMS apiDoc checked again
  that day; only `get-payment-method`), so what is added is the method's ERP account and
  merchant discount rate in the gateway (ADR-042), which Push Sales sends with the name.
  The page says so. A method is `new` while any outlet that used it has no account. An
  existing account is never written over here. Needs `closing-mappings.manage` only.

**Consequences**
- Get Menu returns active menus only, so one inactive in the ESB shows as `new`; the page
  says so. The ESB refuses a code already taken.
- Templates are those the ESB's menus are priced on; one with no menu yet is not offered.
- Packages, extras, icons, checkers and stations are set in the ERP afterwards.

**Rejected**
- A type in `/master-sync`: that compares two named ESB connections and copies complete
  records (ADR-036); the POS is neither, and its records are incomplete.
- Adding many at once with default tax and accounts: a wrong default would book every sale
  of those menus wrongly.

## ADR-046 — Push Sales Sends the ESB's Own Payment Method and Visit Purpose Names

**Status:** Accepted, 2026-12-30 (owner). Amends ADR-032 and ADR-045.

**Context**
- Staging refused two closing transactions: "Payment Method not found:
  saleshead.payment[n].paymentMethod" and "Visit Purpose not found:
  salesHead.visitPurposeName". An ERP account (`coaNo`) is not enough: both names must
  exist in the ESB.
- The POS sends its own names (`SALEMODE 1`, some 47 payment methods and vouchers). The
  ESB documents no create for either, and its lists need a POS backend credential the
  gateway does not hold (`[ESB-028]`, `[ESB-052]`).
- A version already handed over could not be prepared again, even when refused.

**Decision**
- A person says what the ESB calls each: `closing_payment_names` (one per method, for every
  outlet) and `visit_purposes.esb_name`. Several POS names may share one ESB name.
- Push Sales sends the ESB names. The POS names stay on the draft, in `additionalInfo` and
  in the sales number's slot.
- A missing name holds the sales in the gateway (gaps `payment-name`,
  `visit-purpose-name`), so a payment method new in the POS waits until it is given an
  account and an ESB name, on one form in `/pos-masters/payment-methods`. All names can be
  edited together in `/pos-masters/payment-methods/esb-names`.
- Of a version already sent, the transactions the ESB refused, or that ran out of
  attempts, can be prepared and sent again (`ClosingRecap::salesToPrepare()`). The others
  are left alone. The ESB overwrites by `salesNum`.

**Consequences**
- Names are typed, not picked: a misspelt one is still refused by the ESB.
- Sales pushed through `/api/v1/sales-data` are not renamed (ADR-022: forwarded as sent).

**Rejected**
- Sending the POS name when none is set: the ESB refuses it, which is what happened.
- A catch-all ESB method and account for unknown methods: it would book money nobody
  looked at.
- Creating payment methods in the ESB: no endpoint is documented (open-questions 2.7).

## ADR-047 — The POS Host's Reads Answer Groups Without an Envelope

**Status:** Accepted, 2026-12-30 (owner asked for the payment method module). Extends
ADR-027 to the `pos` family.

**Context**
- `POST /external/general/get-payment-method` (`[ESB-028]`) is the only payment method
  operation the ESB documents: a read of one branch. It takes HTTP Basic, which ADR-039
  supports, but answers `{"1": {paymentMethodType, paymentMethods: [...]}, ...}` with no
  `code`, which `EsbClient` calls malformed.
- Its refusals differ too: `{"errors": {field: [message]}}`, documented under "success",
  and `[{"name": "Unauthorized", "status": 401}]`.

**Decision**
- `EsbClient::postReadGroups()` sends a POST with the read retry policy (ADR-025) and takes
  as success only an HTTP 2xx whose every entry holds a list under the named key. Opt-in per
  operation.
- `GroupsResponse` turns the documented shapes into an envelope with the HTTP-style codes
  `200`, `400` and `401`, so classifying and logging stay in one place. A body with a `code`
  is classified by it; anything else is malformed.
- `PaymentMethodClient` never calls the host with an inherited credential: the Core token
  is not what it takes, and a refusal would end the shared Core session. The page says the
  connection is not set up instead.

**Consequences**
- Until the `pos` family has a base URL and a backend username and password, the page shows
  only that message. `staging_int` has no documented host.
- The list is not yet used to pick ESB names (ADR-046), which are still typed.
- `get-visit-purpose` (`[ESB-052]`) is on the same host and could be read the same way.

**Rejected**
- Reading any 2xx body without a code as success (see ADR-027).
- Keeping a copy in the gateway: the ESB owns the list and offers no write.
