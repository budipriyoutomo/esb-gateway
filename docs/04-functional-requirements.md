# Functional Requirements

## Initial Modules

### 1. Dashboard

**Implemented**, from `integration_logs` over a 24-hour window.

Show operational summaries such as:

- ESB availability/health;
- recent requests;
- success/failure counts;
- queued jobs;
- recent errors;
- integration activity.

As additional providers are connected, this should extend to per-provider health rather
than assuming ESB is the only source of activity.

### 2. ESB Connections

**Implemented** (ADR-018).

Capabilities:

- configure logical ESB connection settings — editable under `esb-connections.manage`;
- test connectivity — ADR-014;
- display health/status;
- protect secrets;
- maintain audit trail.

Secret values must never be displayed in plaintext after storage. ADR-018 makes this
concrete: credentials are encrypted at rest and write-only, so after storage no route,
page prop, log line, or export returns the value — reads show a masked presence
indicator only. Editing requires `esb-connections.manage`, and every change writes an
immutable audit row recording which field changed, never the value.

A saved connection overrides `config/esb.php` for one family in the configured
environment. Precedence runs one way — database row, then `ESB_BASE_URL_*` override, then
the family table — and the screen names which layer won for each family, so an override
that has no effect can be diagnosed rather than guessed at. Reverting drops the row and
hands the family back to configuration.

A row cannot be used to slip past the environment guard:
`php artisan app:check-production-readiness` resolves the effective base URL, so a
non-production install pointed at the production ESB still fails the check.

Probing stays as ADR-014 defines it: a documented, read-only, cheap request per family
where one exists, and an honest "cannot be probed" where none does — never a green light
nobody verified.

This is the first, concrete instance of what ADR-016/ADR-017 generalize as
**provider connections**. A future provider gets the same shape, not a bespoke screen.

See `docs/07-database-design.md` (`esb_connections`) and `DECISIONS.md` (ADR-013 —
superseded, ADR-014, ADR-018).

### 3. API/Endpoint Catalog

Maintain metadata for supported integrations:

- name;
- module;
- endpoint identifier;
- HTTP method;
- description;
- status;
- authentication requirement;
- request/response documentation reference.

**Implemented.** `php artisan esb:import-catalog` parses the generated files in
`docs/esb/` into `integration_endpoints`, and the UI makes all 1262 operations searchable
by name, path, group, method, and family. The import is idempotent and prunes operations
the vendor has withdrawn.

The catalog remains documentation/configuration: nothing dispatches from the table, and
it has no write routes. `docs/esb/` stays the source of truth, so editing a row would
create a second one that silently disagrees.

Version is part of an operation's identity, not decoration — the vendor ships two
distinct operations at `Report`/`get-sales-information` that differ only by version,
method, and host.

### 4. Integration Logs

**Implemented.** Written by `EsbClient` on every call, with a viewer filtered by
correlation ID, operation, outcome, family, and date range.

Record useful metadata:

- correlation ID;
- operation;
- endpoint identifier;
- request time;
- duration;
- status;
- response status;
- error classification.

Sensitive payload fields must be redacted.

This is per-HTTP-call operational history. It answers "did this call to the ESB
succeed?" It does not answer "did this business record get from system A to system B?"
— that is the `sync_transactions` concern, see item 7 below and
`docs/07-database-design.md`.

### 5. User & Access Management

Initial capabilities:

- users;
- roles;
- permissions;
- authorization policies;
- audit trail for privileged changes.

### 6. System Configuration

Configuration should distinguish:

- application configuration;
- environment secrets;
- business configuration;
- integration configuration, per provider (ESB today, others later).

### 7. Transaction Sync (one ESB database to another)

**Implemented** (ADR-035), for purchase requests, memorial journals, disbursements, goods
transfer requests, item journals and simple transfers. **Not yet tried on staging** with a real second token. The plan
is `TODO-sync-transaksi.md`, and the design and its reasons are in
`docs/usulan-sinkronisasi-antar-koneksi-esb.md`.

Purpose: copy transactions from one ESB database (DB 1, the `default` connection) into
another (DB 2, a *named* connection with its own token), without anyone retyping them.

The gateway does not pass documents straight through. It works in four steps, and a
person starts each one from the Transaction sync page (System):

1. **Pull.** Read the documents of one type for a period (at most 31 days) from the
   source, optionally narrowed to branches, and keep a read-only copy in the gateway.
   Only reads are made. A copy that is not sent yet is replaced when the source changes.
   A copy that is already sent is marked `changed_at_source` and is not replaced.
2. **Validate.** Match every reference on the target. Branches, currencies and suppliers
   are matched by code. Request templates, locations and purposes are matched by name,
   because they have no code. Products are matched by code and unit. Account numbers must be
   active accounts on the target. No source id is ever sent to the target. A document
   whose references all match becomes `ready`, with a preview of exactly what the target
   will receive. Otherwise it becomes `blocked`, with every reason listed. Validation
   runs by itself after a pull that finishes.
3. **Send.** Create the `ready` documents on the target, oldest first, at most 100 per
   run. Before asking for confirmation, the page names the target connection and its
   environment. A create is never retried. When the target refuses a document it becomes
   `failed` and the run goes on. When the outcome is unclear (no answer, or no document
   number) the document becomes `unconfirmed` and the run stops.
4. **Authorize** (follows the source, B4). A sent document whose source copy is
   authorized is authorized on the target too. A refused or unanswered authorize leaves
   the copy `synced` with the reason. It is not tried again by itself.

Rules that do not change:

- The `default` connection behaves exactly as before. A named connection never falls
  back to `.env`, `config/esb.php` or the `default` credentials.
- The gateway's copy of a document cannot be edited. An operator can only reload the
  remembered matches, validate again, and settle an `unconfirmed` send ("it is in the
  target" with its number, or "not there, send again").
- The gateway never deletes or cancels anything on the target by itself.
- The target's document number is always the one the target gave. The source number
  goes into the notes as `[SYNC <source>: <number>]`.
- Tokens, credentials and document contents never go into logs, audit rows or error
  messages.
- Only one run (pull, validate or send) at a time per type and connection pair.

Per type:

| Type | Pull narrowed by branch | Notes |
|---|---|---|
| Purchase request | yes | Each line is matched through its request template on the target: the line's own template, or else the header's. A request may have no header template, and its lines may come from several templates. A line without any template is matched by product code and unit, and its request process id is copied (owner, 2026-12-16). |
| Memorial journal | no (the branch is on each line) | Currency by sign. Whether the lines balance is the ERP's to judge. |
| Disbursement | yes | Supplier by code. Bank details are copied as text. Attachments and payments are not synced. |
| Goods transfer request | yes | Origin location by name on the matched branch. A request raised from purchase requests needs those sent first, and then points at their target numbers. Asset requests are not synced. |
| Item journal | yes | Location by name, each line's purpose by name. The product code is read from the source product first. Negative quantities and the cost are copied; the request template is not. |
| Simple transfer | yes (by the origin branch's name) | Origin and destination locations by name on their matched branches. The product code is read from the source's transfer products. Asset transfers are not synced. |
| Goods delivery | yes (origin branch) | Created on the target from the transfer request this sync sent there, so the transfer request is sent first. Only deliveries of transfer requests. Origin location by name. |
| Goods receipt | yes (receiving branch) | Created on the target from the goods delivery or purchase order this sync sent there, so that document is sent first. Receiving location by name; each line also names the target product. |
| Purchase order | yes | Supplier by code, currency by sign. Prices, discounts, VAT and the tax base are copied. An order raised from purchase requests needs those sent first, and then points at their target numbers. A supplier branch blocks it; the supplier's contact person is not carried. |
| Purchase invoice | yes (list only; the create takes none) | Supplier by code, currency by sign, cost accounts must be active on the target. Each line is invoiced from a goods receipt (or straight from a purchase order) this sync sent there, so that document is sent first. Prices, tax figures and totals are copied; an extra tax is matched by name and rate. A cost center, a project or unverified payable lines block it. |
| Simple purchase | yes (one branch per list read) | Branch by code, location by name at that branch, supplier by code, currency by sign, tax by name and rate. A cash purchase's account and cost accounts must be active on the target. Created as a draft, then authorized like the source. A cost center, a project or expiry dates block it; payments against it are not carried. |

Not supported yet. A document that uses any of these is blocked: cost centers and
projects (there is no adapter, ADR-019), asset transfers, deliveries and receipts;
expiry batches and deliveries to several addresses.

Not built yet: purchase invoices, simple purchases; resending a change made after a
send; scheduled runs; failure notifications; payload retention (TODO Phases 5–6).

Permissions (Super Admin only until the business decides otherwise):
`transaction-sync.view` to see the page and the copies, and `transaction-sync.run` to
pull, validate, send and settle.
Every pull, validate and send request, and every sent, authorized, unconfirmed and
manually settled document, writes an audit row. What happened to each document is
recorded in `sync_document_events`, which is append-only.

See `docs/07-database-design.md` (`sync_runs`, `sync_documents`,
`sync_document_events`, `sync_reference_map`) and `DECISIONS.md` (ADR-035).

### 7b. Master Data Sync (one ESB database to another)

**Implemented** (ADR-036) for supplier categories, suppliers, customers, customer prices
and supplier prices (pricelist).
**Not yet tried on staging.** The plan is `TODO-master-sync.md`.

Purpose: copy master data from one ESB database (the `default` connection) into another
(a named connection), with a person choosing, record by record, whether to **create** it
in the target or **update** the matching one.

Steps, from the Master sync page (System):

1. **Pull and compare** (reads only). Every record of the chosen type is read from the
   source and matched in the target by its natural key (a code, or a name where there is
   none), never by a source id. Each record gets one result:
   `new` (not in the target → Create), `different` (one match with fields that differ →
   Update, or Create with a duplicate warning), `same` (nothing to do), `ambiguous`
   (several matches → fix the target first), or `blocked` (a reference the record names
   is missing in the target, or the record is inactive at the source; every reason is
   listed).
2. **Send** (the only write). On a record's page the operator sees the source and the
   target side by side, the fields an update changes (old → new) and what each action
   will do, then confirms; the dialog names the target and its environment. Or the
   operator ticks several records on the list and sends them together: **Create** for
   records the target lacks, **Update** for records that differ. A create next to a
   matching target record is only offered one record at a time. Each record is compared
   again right before its write and skipped if the result is not what the operator saw.
   A write is never retried. A refusal marks the record `failed` (it may be sent again);
   an unclear outcome marks it `unconfirmed` and stops a bulk send, and a person settles
   it after looking in the target.

Per type:

| Type | Key | Notes |
|---|---|---|
| Supplier category | name (case and doubled spaces ignored) | Update makes the target's spelling the source's. |
| Supplier | code, or the name when there is none | Category by name, payable and advance purchase accounts by number, each supplier product code's product by code and unit. Contacts (greeting copied as it is), bank accounts and product codes are copied; rows only the target has are kept. The payment method is never copied: empty on create, kept on update. |
| Customer | code, or the name when there is none | Category by name, sales representative by code, receivable account by number. Contacts, branches and bank accounts are copied; rows only the target has are kept. |
| Customer price | customer name + product code + unit + currency + price date | A price from another date is a new row. Update changes price and expire date. |
| Supplier price | supplier code + product code + unit + currency sign + price date | Create proposes a temporary pricelist and authorizes it at once. Update edits the active price, after checking the target id opens that very price. A price without an expire date is blocked. |

Rules that do not change: the gateway never deletes, deactivates or restores anything in
the target; inactive source records are never sent; master and transaction runs are not
mixed; one run (pull, compare or send) at a time per type and connection pair.

Permissions (Super Admin only until the business decides otherwise):
`master-sync.view` to see the pages and `master-sync.run` to pull, compare, send and
settle. Pull and compare requests, sent and unconfirmed records, and manual settles
write audit rows; each record's history is in `sync_master_record_events`.

See `docs/07-database-design.md` and `DECISIONS.md` (ADR-036).

### 8. Provider & Sync Management (foundational, not yet implemented)

As soon as a second external system is contracted, this module governs it:

- registry of connected providers (`integration_providers`), their direction
  (inbound/outbound/bidirectional), and auth strategy;
- machine-to-machine credentials for providers that call into the gateway, separate
  from user authentication;
- visibility into in-flight and completed data flows between providers
  (`sync_transactions`): which record moved from where to where, its status, and
  whether it needs a manual replay;
- per-provider rate limiting and circuit-breaker state, mirroring the per-user ESB rate
  limit already in place.

Do not build the generic pieces of this module (registry table, canonical DTOs, adapter
contracts) speculatively before a second provider is actually contracted — see ADR-017.
Recording the concept now is so the *first* real second-provider integration follows this
shape from day one, instead of being bolted onto ESB-specific code.

## Future Integrations

Potential integration areas include:

- POS;
- purchasing;
- inventory;
- sales;
- master data;
- marketplaces or other external APIs that either supply data to be pushed into the ESB,
  or need data pushed to them from the ESB or other connected systems;
- other internal applications.

Do not implement future modules until their requirements and contracts are documented.
When one is, integrate it as a new provider (adapter pair + canonical mapping) per
`docs/02-architecture.md`, not as a special case inside the existing ESB integration
code.