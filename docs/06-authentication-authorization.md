# Authentication & Authorization

## Application Authentication

The Laravel application authenticates users through the application's chosen
authentication mechanism (to be confirmed during scaffolding — e.g. Laravel's standard
session-based authentication).

## Authorization

Use:

- Roles for broad responsibility grouping.
- Permissions for specific actions.
- Policies/Gates for resource-level authorization.

Never rely on frontend visibility as the security boundary. Every protected operation
must be checked server-side.

## Implemented Roles

Implemented via `spatie/laravel-permission` (ADR-011). The definitions live in
`app/Authorization/Role.php` and `app/Authorization/Permission.php`; the database is
synced from those enums by `RolePermissionSeeder`.

**These four roles still require business confirmation. Do not assume they are final.**

| Role | Grants |
| --- | --- |
| Super Admin | Every ability, via a `Gate::before` hook |
| IT Admin | Administers the gateway: users, roles, connections, catalog, settings, audit log |
| Integration Operator | Runs ERP transactions: invoke ESB operations, test connections, read logs, view and retry sales pushes |
| Viewer | Read-only: dashboard, connections, catalog, integration logs |

Rules that the implementation enforces:

- A user holds **exactly one** role.
- A user with no role can do nothing — authentication alone grants no access.
- Nobody may change their own role, Super Admin included. `assignRole` is deliberately
  excluded from the Super Admin `Gate::before` short-circuit, so the no-self-promotion
  rule holds for everyone. Without that exclusion an IT Admin could quietly promote
  themselves and erase the separation between administering the gateway and running ERP
  transactions through it.
- Administering the gateway and invoking ESB operations are separate responsibilities:
  IT Admin cannot invoke ESB operations, and Integration Operator cannot manage users.
- Approving purchasing is separate again. Authorizing or rejecting a purchase request
  needs `purchase-requests.approve` **and** `esb.invoke`. No role is granted
  `purchase-requests.approve` yet, so only Super Admin can do it (2026-09-25). Which role
  approves purchase requests is for the business to confirm. Granting it is a one-line
  change in `Role::permissions()` followed by re-running `RolePermissionSeeder`.
- The ERP records the gateway's shared service credential (ADR-009) as the approver.
  The gateway's audit log (`purchase-request.authorized` / `.rejected` /
  `.write-unconfirmed`; `.decision-unconfirmed` before 2026-10-22) is the only record
  of which person made the decision.
- Raising purchasing documents is separate from approving them. Creating, editing,
  deleting, and importing purchase requests needs `purchase-requests.manage` **and**
  `esb.invoke` (2026-09-30), so the person who raises a request need not be the one who
  approves it. No role holds `purchase-requests.manage` yet; only Super Admin can use it
  until the business says which role raises purchase requests. These writes are audited
  as `purchase-request.created` / `.updated` / `.deleted` / `.imported`, and as
  `.write-unconfirmed` when the ESB gave no definite answer.
- Purchase invoices have their own permissions (2026-09-30). Authorizing or rejecting
  one needs `purchase-invoices.approve` **and** `esb.invoke`. Deleting one needs
  `purchase-invoices.manage` **and** `esb.invoke`. Neither is implied by the purchase
  request permissions: approving a supplier invoice commits the company to paying it,
  which is a finance decision. No role holds either yet, so only Super Admin can use them
  until the business decides. Audited as `purchase-invoice.authorized` / `.rejected` /
  `.deleted`, and `.write-unconfirmed`.
- Purchase orders have their own permissions (2026-10-19, `[ESB-017]`). Authorizing or
  rejecting one needs `purchase-orders.approve` **and** `esb.invoke`; a rejection must
  carry a reason. Deleting one needs `purchase-orders.manage` **and** `esb.invoke`.
  Neither is implied by the purchase request or invoice permissions: authorizing an
  order commits the company to a supplier. No role holds either yet, so only Super Admin
  can use them until the business decides. Audited as `purchase-order.authorized` /
  `.rejected` (with the reason) / `.deleted`, and `.write-unconfirmed`.
- Simple purchases have their own permissions (2026-10-19, `[ESB-018]`), on the same
  rules as purchase orders: `simple-purchases.approve` + `esb.invoke` to authorize or
  reject (with a reason), `simple-purchases.manage` + `esb.invoke` to delete. Not
  implied by any other purchasing permission. No role holds either yet. Audited as
  `simple-purchase.authorized` / `.rejected` / `.deleted` / `.write-unconfirmed`.
- Simple sales have their own permissions (2026-12-04, `[ESB-058]`–`[ESB-061]`).
  Reading needs `esb.invoke`. Authorizing or rejecting one (no reason: the vendor takes
  none) needs `simple-sales.approve` **and** `esb.invoke`: authorizing books the sale.
  Creating, editing, deleting and importing need `simple-sales.manage` **and**
  `esb.invoke`. Not implied by any purchasing permission. No role holds either yet, so
  only Super Admin can use them until the business decides. Audited as
  `simple-sale.authorized` / `.rejected` / `.deleted` / `.created` / `.updated` /
  `.write-unconfirmed`.
- Receipts and Cash received share their permissions (2026-12-04, `[ESB-062]`,
  `[ESB-063]`): Cash received is the receipt list locked to cash. Reading needs
  `esb.invoke`. Authorizing or rejecting one (with an optional reason) needs
  `receipts.approve` **and** `esb.invoke`: authorizing books the money. Deleting needs
  `receipts.manage` **and** `esb.invoke`, as do creating, editing, attaching files and
  the Excel import (P38/P40).
  No role holds either yet, so only Super Admin can use them until the business
  decides. Audited as `receipt.authorized` / `.rejected` / `.deleted` /
  `.write-unconfirmed`.
- Intercash transfers have their own permissions (2026-12-04, `[ESB-066]`,
  `[ESB-067]`). Reading needs `esb.invoke`. Authorizing or rejecting one (no reason:
  the vendor takes none) needs `intercash.approve` **and** `esb.invoke`: authorizing
  moves money between cash / bank accounts. Deleting needs `intercash.manage` **and**
  `esb.invoke`, as do creating and editing one and attaching or removing its files
  (P39/P40). No role holds either
  yet. Audited as `intercash.authorized` / `.rejected` / `.deleted` /
  `.write-unconfirmed`.
- Document templates (2026-10-15, `[ESB-016]`). Reading them needs `esb.invoke`.
  Creating one needs `document-templates.manage` **and** `esb.invoke`: a template
  decides which products every branch it is assigned to can request. No role holds
  `document-templates.manage` yet, so only Super Admin can create templates until the
  business decides. Audited as `document-template.created`, and
  `document-template.write-unconfirmed` when the ESB gave no definite answer.
  Importing templates from a spreadsheet (ADR-023) needs the same two permissions.
  It is audited as `document-template-import.uploaded`, `.validation-requested`, and
  `.sync-requested`. Each template the sync creates is audited as
  `document-template.created`, with the person who started the sync as the actor.
- Master data writes (2026-10-19, `TODO-modules.md` §2 S2). Deleting, deactivating, and
  restoring a unit, product category, product sub-category, or supplier category needs
  the module's own permission — `units.manage`, `product-categories.manage`,
  `product-sub-categories.manage`, `supplier-categories.manage` — **and**
  `esb.invoke`. Reading is not enough. No role holds them yet; only Super Admin can use
  them until the business decides who maintains each list. Audited as
  `<module>.deleted` / `.deactivated` / `.restored`, and `<module>.write-unconfirmed`
  when the ESB gave no definite answer.
- Master data create / update (2026-10-19, §2 S3, `[ESB-030]`): the same
  `<module>.manage` **and** `esb.invoke` cover the create and edit forms for units,
  product categories, product sub-categories and supplier categories. Audited as
  `<module>.created` / `.updated`, plus `<module>.write-unconfirmed` (operation
  `create` / `update`).
- Products, pricelists, COA (2026-10-19, `[ESB-031]`): creating / editing products
  needs `products.manage`; proposing a pricelist and editing a proposal needs
  `pricelists.manage`; moving a COA account up / down needs `coa.manage` — each **and**
  `esb.invoke`. Audited as `product.created` / `.updated`, `pricelist.created` /
  `.updated`, `coa.moved`, plus `*.write-unconfirmed`.
- Customer pricelist (2026-12-08, `[ESB-070]`): reading and exporting need
  `esb.invoke`; creating, editing, deleting and importing need
  `customer-pricelists.manage` **and** `esb.invoke`. No role holds it yet. A saved price
  applies at once (the ERP documents no approval step). Audited as
  `customer-pricelist.created` / `.updated` / `.deleted`, plus
  `customer-pricelist.write-unconfirmed`; imports as `master-data.imported`.
- Customers (2026-12-09, `[ESB-074]`): reading needs `esb.invoke`; creating, editing,
  deleting and restoring need `customers.manage` **and** `esb.invoke`. No role holds it
  yet. Audited as `customer.created` / `.updated` / `.deleted` / `.restored`, plus
  `customer.write-unconfirmed`.
- Master data imports and attachments (2026-10-19, `[ESB-032]`): importing a sheet needs
  `esb.invoke` **and** the module's own manage permission (units, product categories,
  sub-categories, products, pricelists, suppliers, COA — checked per kind); audited as
  `master-data.imported` / `master-data.import-unconfirmed`. Attaching or removing
  supplier files needs `suppliers.manage` **and** `esb.invoke`; audited as
  `supplier.attachments-uploaded` / `.attachments-deleted`. Reading pricelist helper
  prices needs `esb.invoke` only.
- Suppliers and COA accounts (2026-10-19): deactivating and restoring need
  `suppliers.manage` or `coa.manage` **and** `esb.invoke`. The vendor's delete for both
  is a deactivation (COA: the account *and its active sub-accounts*), so the gateway
  offers no permanent delete. `coa.manage` is deliberately separate from every other
  master data permission. Audited as `supplier.deactivated` / `.restored` and
  `coa.deactivated` / `.restored`, plus `*.write-unconfirmed`.
- Proposed (temporary) pricelists (2026-10-19): authorizing or rejecting needs
  `pricelists.approve` **and** `esb.invoke`; deleting needs `pricelists.manage` **and**
  `esb.invoke`. Authorizing makes the proposed prices the active supplier prices.
  Audited as `pricelist.authorized` / `.rejected` / `.deleted`, plus
  `pricelist.write-unconfirmed`.
- Products (2026-10-19): deleting and restoring a product needs `products.manage`
  **and** `esb.invoke`. Audited as `product.deleted` / `.restored`, plus
  `product.write-unconfirmed`. Temporary-product authorize / reject is not built.
- Inventory documents (2026-10-20, `[ESB-034]`): goods transfer requests, goods
  deliveries, goods receipts, item journals and simple transfers each have their own
  `<kind>.approve` (authorize / reject) and `<kind>.manage` (delete; for transfer
  requests also finish / reopen) — e.g. `goods-deliveries.approve` — each **and**
  `esb.invoke`. One document's permissions never grant another's. No role holds them
  yet; only Super Admin can use them. Audited as `<document>.authorized` / `.rejected` /
  `.deleted`, `goods-transfer-request.finished` / `.reopened`, plus
  `<document>.write-unconfirmed`. `<kind>.manage` also creates and edits transfer
  requests, item journals and simple transfers (`[ESB-035]`), attaches and removes files
  (`[ESB-036]`), and imports simple transfer sheets — audited as `<document>.created` /
  `.updated`, `.attachments-uploaded` / `.attachments-deleted`, and
  `master-data.imported` (kind `simple-transfers`).
- Sales pushes (2026-10-01, ADR-022). `sales-pushes.view` shows the history of sales
  transactions POS clients sent; IT Admin and Integration Operator hold it.
  `sales-pushes.retry` queues a failed or rejected push again; only Integration Operator
  holds it. Neither shows payment card details. Retries are audited as
  `sales-push.retried`.
- Closing recaps (2026-11-10, ADR-032). `closing-recaps.view` covers the recaps
  sync-api Maharasa sent, which mappings each still needs, and the mapping pages; IT
  Admin and Integration Operator hold it. `closing-mappings.manage` saves or removes an
  outlet, item or purpose mapping. Only Integration Operator holds it, and the pickers
  also need `esb.invoke`. Changes are audited as `closing-mapping.saved` / `.deleted`,
  with the values before and after. `closing-recaps.process` (Integration Operator,
  together with `esb.invoke`) covers preparing a recap's item journals, sending them
  (which deletes an earlier version's journals in the ERP), settling one whose outcome
  was unknown, and preparing and queuing the recap's Push Sales transaction
  (`closing-sales.prepared` / `.sent`). That transaction then appears on the sales push
  screen with no client. These are audited as `closing-recap.prepared` / `.sent`,
  `closing-item-journal.resolved` and `item-journal.write-unconfirmed`.
- `menus.manage` creates a menu the POS sent in the ESB (`/pos-masters`, ADR-045), together
  with `closing-mappings.manage`, because the item is mapped to it. Super Admin only.

### API clients

`/api/v1` is for machines, not people (ADR-022). A caller sends
`Authorization: Bearer <token>`, where the token was issued by
`php artisan api-client:create <name>` and is shown once. Only its SHA-256 is stored.
`php artisan api-client:revoke <name>` stops it working. Both are audited
(`api-client.issued` / `.revoked`). A logged-in web session is not accepted on `/api`,
and an API client token gives no access to the web UI. Requests are rate limited per
client (`SALES_PUSH_RATE_LIMIT_PER_MINUTE`, default 120).

Each client carries **scopes** (ADR-032): `sales-data` for `POST /api/v1/sales-data` and
`closing-totals` for `POST /api/v1/closing-totals`. A token without the route's scope gets
`403`. `api-client:create` defaults to `sales-data`. A client issued before scopes
existed keeps `sales-data` only. The sync-api client is issued with:

```
php artisan api-client:create sync-api --scope=closing-totals
```

Closing requests have their own limit (`CLOSING_TOTALS_RATE_LIMIT_PER_MINUTE`, default
60), and a `429` carries `Retry-After`.

### Bootstrapping the first administrator

Granting a role through the UI requires already holding `users.manage`, so a fresh
installation has no way to promote anyone. Use the console:

```
php artisan user:assign-role someone@example.com "Super Admin"
```

The resulting audit entry has a null actor, which is how console-initiated changes are
distinguished from changes made by a signed-in administrator.

Note that `user:assign-role` promotes an account that already exists; it does not create
one. Because Fortify's registration feature was removed at scaffold time, a production
installation's first account has to be created deliberately — with `php artisan tinker`
or an equivalent — and then promoted with the command above.

### Seeded accounts for local and CI work

A production installation must not contain accounts with known passwords, so
`DatabaseSeeder` creates no users and `DatabaseSeederTest` keeps it that way. That leaves
local development with nothing to sign in as, which `DevUserSeeder` fills:

```
php artisan db:seed --class=DevUserSeeder
```

It creates one account per role — `superadmin@`, `itadmin@`, `operator@`, and `viewer@`
`maharasa.test` — all sharing the password `password`. Re-running it repairs the existing
accounts rather than duplicating them.

Two properties keep this from becoming a production weakness, and neither should be
relaxed to make the seeder more reusable:

- It is never called from `DatabaseSeeder`, so `php artisan db:seed` still creates zero
  accounts.
- It throws in the `production` environment rather than seeding.

Roles are assigned through `AssignUserRole`, the same action the UI and
`user:assign-role` use, so the one-role-per-user rule and the audit trail hold here too.
Assigning a role matters as much as creating the account: `/dashboard` is gated on
`dashboard.view`, so an account seeded without a role would authenticate and then be
refused, which reads as a broken login rather than as missing authorization.

### Frontend

`HandleInertiaRequests` shares `auth.role` and `auth.permissions`, and the
`usePermissions()` hook reads them so the UI can hide controls a user cannot act on.
This is a usability affordance only — every route and action is authorized server-side.
`resources/js/types/permissions.ts` mirrors the PHP enums and is kept honest by
`PermissionTypesInSyncTest`, which fails the build if the two drift.

## ESB Authentication

ESB authentication is separate from application user authentication.

The user session must not be used as a substitute for ESB credentials unless the ESB
explicitly supports that model (TBD).

ESB credentials/tokens:

- server-side only;
- encrypted/protected according to deployment requirements;
- never returned to React;
- never written to logs.

## Session Security

Use secure cookies and appropriate:

- CSRF protection;
- session expiration;
- secure transport;
- same-site policy;
- logout behavior.

Exact settings depend on deployment topology.
