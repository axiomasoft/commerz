# Comparison with other engines

Each commerce engine fits a different team and architecture. This page
compares Commerz objectively against common Laravel and PHP alternatives.

| Engine | Architecture | Primary focus |
|---|---|---|
| **Commerz** | 12 headless, decoupled Composer packages (`>=8.5 <8.7`, Laravel 13, PostgreSQL ≥ 16) | Embeddable commerce core for storefronts, B2B portals, and CRMs |
| **Lunar** | Laravel package with Filament admin panel | Full-stack headless storefront + built-in admin panel |
| **Bagisto** | Full Laravel application/package suite | Ready-to-deploy e-commerce storefront, admin, and themes |
| **Sylius** | Symfony-based decoupled platform | Enterprise Symfony commerce platform |
| **Custom Eloquent code** | Bespoke app models | Small, unique workflows with minimal domain rules |

## Feature matrix

✅ built in · ➖ possible with custom code · ❌ not built in

| Capability | Commerz | Lunar | Bagisto | Sylius | Custom Eloquent |
|---|---|---|---|---|---|
| Transport-agnostic headless API (no UI coupling) | ✅ | ➖ | ❌ | ➖ | ✅ |
| Embed only sales/pricing into a CRM (no catalog) | ✅ | ❌ | ❌ | ❌ | ✅ |
| Sell host entities via typed `SellableProvider` | ✅ | ➖ | ❌ | ➖ | ✅ |
| Strict `#[Api]` / `#[Spi]` SemVer attributes | ✅ | ❌ | ❌ | ➖ | ❌ |
| PostgreSQL-enforced invariants (`EXCLUDE`, locks, keyset) | ✅ | ➖ | ❌ | ➖ | ➖ |
| Multi-process concurrency test suite | ✅ | ❌ | ❌ | ❌ | ❌ |
| Built-in storefront / Blade / Vue themes | ❌ | ➖ | ✅ | ✅ | ➖ |
| Built-in admin UI | ❌ (headless panels only) | ✅ (Filament) | ✅ | ✅ | ➖ |
| Double-entry stored value (gift cards + wallets) | ✅ | ❌ | ➖ | ➖ | ➖ |
| Subscriptions + 3-stage B2B quotes | ✅ | ➖ | ➖ | ➖ | ➖ |
| 1M-product scale benchmarks + `EXPLAIN` gates | ✅ | ❌ | ❌ | ❌ | ❌ |

## When to choose something else

- **You want a ready-made storefront and admin UI on day one.** Bagisto or
  Lunar with Filament will get a basic shop live much faster than building a
  transport layer over Commerz.
- **You run on MySQL.** Commerz requires PostgreSQL ≥ 16 for `EXCLUDE`,
  partial/covering/GIN (`pg_trgm`) indexes, `SKIP LOCKED`, and transactional
  DDL.
- **Your team already runs Symfony.** Sylius is the mature PHP choice in the
  Symfony ecosystem.
- **You only sell a single fixed plan with one payment link.** A direct Stripe
  or YooKassa integration is far simpler than a commerce engine.

## Where Commerz shines

- **True embeddability.** A CRM installs only `commerz` + `commerz-sales` and
  sells its own entities without dragging in catalogs, warehouses, or themes.
- **Predictable correctness under load.** Stock reservations, coupon budgets,
  double-entry ledgers, idempotent payments, and quote-digest checks are
  enforced inside PostgreSQL transactions and tested across parallel processes.
- **Scale from day one.** Keyset pagination, `pg_trgm` `search_text`, covering
  indexes, chunked queries, and batched projections are built in and verified
  against 1,000,000-product datasets.
