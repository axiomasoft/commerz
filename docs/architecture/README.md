# Commerz architecture

Commerz is a **headless, transport-agnostic commerce engine for Laravel**: the
domain core of trade (stores and channels, catalog, stock, prices and taxes,
promotions and coupons, delivery, cart → order → payment → fulfillment →
return, stored value, subscriptions, and B2B procurement) shipped as a family
of 12 Composer packages. The host application builds its product on top of
Commerz and owns its own data.

These documents are the binding architecture. Plans and research are
temporary; when they disagree with this directory, this directory wins until a
new decision is recorded in [decisions.md](decisions.md).

## Positioning

The main criterion for every decision is embeddability: an online store, a B2B
portal, and a CRM must all install Commerz without carrying code they do not
use.

| Consumer | Installs | Host provides |
|---|---|---|
| Online store | `axiomasoft/commerz-full` | storefront, authentication, payment adapter |
| CRM (Flex CRM and others) | core + `commerz-sales` (+ pricing/promotions) | its own sellable entities via `SellableProvider`, customers via `CustomerDirectory` |
| Stock / accounting sync | core + `commerz-inventory` | item source, import |
| PIM / catalog showcase | core + `commerz-catalog` (+ pricing) | UI, media |
| POS / B2B portal | `commerz-full` or targeted packages | transport, permissions |

Commerz deliberately is **not**: a storefront or admin panel (future
`commerz-http`, `commerz-filament`), a payment provider or carrier (SPI and
adapters only), a full WMS/ERP (bins, lots, serials, cost price), a marketplace
payout settlement engine, or a jurisdiction tax engine (port only).

Flexibility principle: **data is as flexible as possible, configuration is
minimal and typed, behavior changes only through a closed set of SPIs.** No
Eloquent model swapping, no generic before/after hooks, no executable code in
configuration.

## Package map

```mermaid
flowchart BT
    catalog[commerz-catalog] --> core[axiomasoft/commerz]
    inventory[commerz-inventory] --> core
    pricing[commerz-pricing] --> core
    promotions[commerz-promotions] --> core
    shipping[commerz-shipping] --> core
    sales[commerz-sales] --> core
    storedValue[commerz-stored-value] --> core
    subscriptions[commerz-subscriptions] --> core
    b2b[commerz-b2b] --> core
    testkit[commerz-testkit] --> core
    full[commerz-full] --> catalog & inventory & pricing & promotions & shipping & sales & storedValue & subscriptions & b2b
```

Domain packages depend only on the core and talk to each other through core
ports (`Commerz\Ports\*`) and events. Details: [packages.md](packages.md).

## Documents

| Document | Contents |
|---|---|
| [packages.md](packages.md) | packages, table ownership, dependency rules, code layout, future packages |
| [api.md](api.md) | public API conventions and abbreviated per-package examples |
| [extension.md](extension.md) | the extension mechanisms, plugins, contribution kinds, quote pipeline |
| [data.md](data.md) | table prefix, keys, money, quantities, snapshots, tenancy and context |
| [invariants.md](invariants.md) | invariant registry, order placement transaction, global lock order |
| [decisions.md](decisions.md) | accepted architecture decisions D1–D48 with rationale |

Research corpus behind these choices: `docs/discovery/2026-10-08/`.

## Stack

PHP `>=8.5 <8.7` (CI on 8.5, 8.6, and 8.5 `prefer-lowest`), Laravel ^13
(`illuminate/*` ^13), PostgreSQL ≥ 16 (CI on 16 and 19), Pest with Orchestra
Testbench, PHPStan level max with strict rules and Larastan, Pint, Rector.

## Quality gates

- Tests live in `packages/<pkg>/tests/{Unit,Feature}`; feature tests run on
  real PostgreSQL (`postgres:16` and `postgres:19`). SQLite never proves
  locking or 1M-product index plans.
- Architecture gates in `tests/Arch`: dependency direction, no foreign
  `Internal` imports, `#[Api]`/`#[Spi]` markers on public types, migrations
  touch only the package's own table nouns, no Eloquent types in public
  signatures, strict types, workflow pin/privilege policies.
- Concurrency tests prove stock, promotion limits, stored-value ledgers,
  order placement, and payment webhooks across N parallel processes on
  PostgreSQL via `Commerz\Testkit\Concurrency`.
- Load benchmarks in `bench/` exercise all hot paths against PostgreSQL with
  automated `EXPLAIN (ANALYZE, BUFFERS)` plan verification up to 1,000,000
  products.
