# Introduction

Commerz is a **headless commerce engine for Laravel**. It owns the domain of
trade — stores and channels, catalog, stock, prices and taxes, promotions and
coupons, delivery, cart → order → payment → fulfillment → return, stored value
(gift cards and wallets), subscriptions, and B2B procurement — and nothing else.
The host application owns its transport, authentication, storefront and data.

Commerz is built to be embedded. The same 12-package family serves an online
store, a B2B portal, and a CRM:

| Consumer | Installs | Host provides |
|---|---|---|
| Online store | `axiomasoft/commerz-full` | storefront, authentication, payment adapter |
| CRM | `axiomasoft/commerz` + `axiomasoft/commerz-sales` (+ pricing) | its own sellable entities, customers |
| Stock sync | `axiomasoft/commerz` + `axiomasoft/commerz-inventory` | item source, import |
| PIM / showcase | `axiomasoft/commerz` + `axiomasoft/commerz-catalog` | UI, media |
| B2B / subscriptions | `commerz-full` or targeted domain packages | ERP sync, auth policies |

## Packages

| Package | Composer | Owns |
|---|---|---|
| [core](../packages/core/) | `axiomasoft/commerz` | money, context, ports, plugins, stores and channels, operations, outbox, webhooks |
| [catalog](../packages/catalog/) | `axiomasoft/commerz-catalog` | products, variants, options, attributes, categories, collections, brands, SEO routes, search, storefront projection |
| [inventory](../packages/inventory/) | `axiomasoft/commerz-inventory` | locations, stock items and levels, reservations, transfers, shortfall handling |
| [pricing](../packages/pricing/) | `axiomasoft/commerz-pricing` | price lists, prices, history (Omnibus), tax classes, zones and rates |
| [promotions](../packages/promotions/) | `axiomasoft/commerz-promotions` | promotions, rules, coupons, campaign budgets, usage limits, near-miss hints |
| [shipping](../packages/shipping/) | `axiomasoft/commerz-shipping` | zones, methods, rates, delivery options, carrier bookings, pickup points, parcel packing |
| [sales](../packages/sales/) | `axiomasoft/commerz-sales` | carts, confirmed checkout, orders, order changes, payments, collections, fulfillment, returns, exchanges, refunds |
| [stored-value](../packages/stored-value/) | `axiomasoft/commerz-stored-value` | gift cards (SHA-256 hashed codes), customer wallets, double-entry ledger, tender port |
| [subscriptions](../packages/subscriptions/) | `axiomasoft/commerz-subscriptions` | subscription contracts, billing cycles, retries, renewal orders |
| [b2b](../packages/b2b/) | `axiomasoft/commerz-b2b` | business units, approval flows, payment terms, credit accounts, 3-stage negotiated quotes |
| [testkit](../packages/testkit/) | `axiomasoft/commerz-testkit` | test case, port fakes, plugin contract tests, concurrency helper |
| [full](../packages/full/) | `axiomasoft/commerz-full` | metapackage requiring core and all 9 domain packages |

Domain packages depend only on the core and talk to each other through core
ports and events, so any subset installs on its own.

## Stack

PHP 8.5–8.6 (`>=8.5 <8.7`), Laravel ^13, PostgreSQL ≥ 16 (CI runs 16 and 19).
SQLite and MySQL are not supported: invariants and 1M-product scale rely on
`EXCLUDE` constraints, partial/covering/GIN (`pg_trgm`) indexes, `jsonb`, and
row locks.

## What Commerz is not

Not a storefront or admin panel, a payment provider or carrier (it defines the
SPI, you write the adapter), a full WMS/ERP, a marketplace payout settlement
engine, or a jurisdiction tax engine (it has a rates-based calculator and a port
for yours). See [Limitations](#limitations).

## Limitations

- Multi-tenancy is a host decision: one connection or database per tenant
  (configured via `commerz.connection` / `SchemaScope`). There is no shared
  `tenant_id` column.
- Version 0.1 is a pre-release line: public types are marked, but the
  [SemVer policy](../reference/semver-policy) only starts to bind with 1.0.
- Money is held in minor units with an explicit currency; there is no
  currency conversion.
- Plugins are trusted in-process code. No sandbox is promised.

## Where next

- [Installation](./installation) — require the packages, publish, migrate, verify.
- [Quick start: shop](./quick-start-shop) — a store from catalog to refund.
- [Embedding in a CRM](./crm-embedding) — the subset install.
- [Performance](../advanced/performance) — 1,000,000-product scale architecture and benchmarks.
- [Architecture](../architecture/README) — the binding design documents.
