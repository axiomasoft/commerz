# Commerz

An embeddable, headless commerce engine for Laravel. Commerz owns the domain of
trade — stores and channels, catalog, stock, prices and taxes, promotions and
coupons, delivery, cart → order → payment → fulfillment → return, stored value
(gift cards and wallets), subscriptions, and B2B procurement — as a family of
12 Composer packages. It is transport-agnostic: the host application builds its
storefront, API or CRM on top and keeps its own data.

- **Embeddable.** A shop installs everything via `axiomasoft/commerz-full`; a
  CRM installs the core and sales and sells its own entities through a
  `SellableProvider`.
- **Typed.** Commands are `final readonly` data classes, modules are contracts,
  public types carry `#[Api]` / `#[Spi]` and follow SemVer.
- **Correct under load.** Invariants live in PostgreSQL (constraints, locks,
  quote digests, a fixed lock order) and are proved by N-process concurrency
  tests.
- **1M-product ready.** Covering/partial PostgreSQL indexes, `pg_trgm`
  `search_text`, keyset pagination, chunked batch loaders, and batched
  storefront projection / outbox relay.
- **Extensible.** Closed Packman extension kinds for payment gateways, carriers,
  tax engines, promotion rules, quote stages, pickup providers, and order
  splitters.

Stack: PHP 8.5–8.6 (`>=8.5 <8.7`), Laravel 13, PostgreSQL ≥ 16 (CI runs 16 and 19).

## Packages

| Package | Composer | Owns |
|---|---|---|
| [core](packages/core) | `axiomasoft/commerz` | money, context, ports, plugins, stores and channels, operations, outbox, webhooks |
| [catalog](packages/catalog) | `axiomasoft/commerz-catalog` | products, variants, options, attributes, categories, collections, brands, SEO routes, search, storefront projection |
| [inventory](packages/inventory) | `axiomasoft/commerz-inventory` | locations, stock items and levels, reservations, transfers, shortfall handling |
| [pricing](packages/pricing) | `axiomasoft/commerz-pricing` | price lists, prices, history (Omnibus), tax classes, zones and rates |
| [promotions](packages/promotions) | `axiomasoft/commerz-promotions` | promotions, rules, coupons, campaign budgets, usage limits, near-miss hints |
| [shipping](packages/shipping) | `axiomasoft/commerz-shipping` | zones, methods, rates, carrier bookings, pickup points, parcel packing |
| [sales](packages/sales) | `axiomasoft/commerz-sales` | carts, confirmed checkout, orders, order changes, payments, collections, fulfillment, returns, exchanges, refunds |
| [stored-value](packages/stored-value) | `axiomasoft/commerz-stored-value` | gift cards (hashed codes), customer wallets, double-entry ledger, tender port |
| [subscriptions](packages/subscriptions) | `axiomasoft/commerz-subscriptions` | subscription contracts, billing schedules, retries, renewal orders |
| [b2b](packages/b2b) | `axiomasoft/commerz-b2b` | business units, approval flows, payment terms, credit accounts, 3-stage negotiated quotes |
| [testkit](packages/testkit) | `axiomasoft/commerz-testkit` | test case, port fakes, contract tests, concurrency harness |
| [full](packages/full) | `axiomasoft/commerz-full` | metapackage: core and all 9 domain packages |

## Quick start

```bash
composer require axiomasoft/commerz-full
php artisan commerz:install
php artisan packman:doctor
```

```php
use Commerz\Context\CommerceContext;
use Commerz\Money\Currency;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Facades\Sales;

$context = CommerceContext::for($channelId, Currency::of('RUB'), 'ru');
$cart = Sales::carts()->create(new CreateCart($context))->id;
Sales::carts()->addLine(new AddCartLine($cart, $variantSellable, 2));

$quote = Sales::carts()->quote($cart);                       // what the buyer sees
$order = Sales::checkout()->place(new PlaceOrder($cart, $quote->total)); // what the buyer accepted
```

Stores, channels, catalog, stock, prices and delivery are data you create
through the same typed API; the documentation walks through a whole shop.

## Documentation

The documentation is a VitePress site in [`docs/`](docs):

```bash
npm ci --prefix docs
npm run docs:dev --prefix docs
```

- Getting started: [introduction](docs/getting-started/introduction.md),
  [installation](docs/getting-started/installation.md),
  [quick start: shop](docs/getting-started/quick-start-shop.md),
  [embedding in a CRM](docs/getting-started/crm-embedding.md)
- Advanced: [performance](docs/advanced/performance.md),
  [consistency](docs/advanced/consistency.md),
  [production](docs/advanced/production.md),
  [security](docs/advanced/security.md)
- [Comparison](docs/comparison.md) and [security reporting](docs/security.md)
- [Architecture](docs/architecture/README.md) — the binding design documents
- [API reference](docs/reference/api/index.md) — generated from the package manifests

## Development

Packages live under `packages/<name>/`. Check out Packman in `../packman` for
the Composer path repositories. Run PHP 8.5 or 8.6 and Composer:

```bash
composer lint:check
composer analyse
composer refactor:check
composer gate
composer test
composer test:pg       # PostgreSQL integration and concurrency tests
composer bench:smoke   # 500-product benchmark sanity check with EXPLAIN
composer bench:million # 1,000,000-product benchmark on PostgreSQL 19
```

## License

MIT. See [LICENSE](LICENSE).
