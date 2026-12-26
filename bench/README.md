# Commerz Load & Scale Benchmark

Measures Commerz under real PostgreSQL 16/19 query plans and multi-process checkout contention
across datasets up to **1,000,000 products**, **1,000,000+ variants**, **1,000,000+ prices**,
**1,000,000+ stock levels**, **3,000,000+ `attribute_index` rows**, and **1,000,000
`storefront_products` projection rows**.

## Quick start

```bash
composer bench:smoke     # 500 products, seconds (also verified by LoadBenchSmokeTest)
composer bench:load      # 10,000 products, EXPLAIN + multi-process checkout
composer bench:million   # 1,000,000 products, full EXPLAIN (ANALYZE, BUFFERS) verification
```

Compare two runs captured on the same host and tier:

```bash
php bench/bin/compare.php bench/results/base.json bench/results/head.json
```

## Safety guards

`BenchConfig::assertSafeDatabase()` refuses:
- non-local PostgreSQL hosts (only `127.0.0.1`, `localhost`, `::1`, `postgres` are allowed),
- database names not ending in `_test` or `_bench`.

## Tiers

| Tier | Products | Variants | `attribute_index` | `storefront_products` | Workers |
|---|---:|---:|---:|---:|---|
| `smoke` | 500 | 1,000 | 1,500 | 500 | 1, 2 |
| `mini` | 10,000 | 10,000 | 30,000 | 10,000 | 1, 4 |
| `ci` | 100,000 | 100,000 | 300,000 | 100,000 | 1, 4, 8 |
| `million` | 1,000,000 | 1,000,000 | 3,000,000 | 1,000,000 | 1, 4, 8 |

## Profiles (`profiles.json`)

1. `catalog-browse` — keyset `Products::list()` (first page, deep 90% cursor, channel listing, category subtree)
2. `catalog-search-facets` — trigram `term` search, `Newest` sort, attribute range + boolean filter, disjunctive facets
3. `storefront-projection` — `findByHandle()`, filtered `list()` (`inStock` + price bounds), deep cursor, `projectProduct()`
4. `pricing-resolution` — `resolveMany()` (20 and 50 sellables) and `Prices::list()` keyset pagination
5. `inventory-availability` — lock-free `StockAvailability::check()` (50 sellables) and `levels()` keyset pagination
6. `checkout-concurrent` — `pcntl_fork` multi-process cart → quote → `AcceptedQuoteDigest` → `Checkout::place()`
7. `catalog-bulk-ingest` — batched `Products::upsertMany()` and `Variants::upsertMany()`
8. `outbox-relay` — batched `OutboxRelay::relay()` delivery acknowledgement throughput

## Latest 1,000,000-product baseline (PostgreSQL 19.0)

Captured on **2026-12-26** (PHP 8.6.0, OPcache CLI on, 32 CPUs, host ID `b93abd53ae1fa666`).
Full report: [`bench/results/million-pgsql.md`](results/million-pgsql.md) / [`million-pgsql.json`](results/million-pgsql.json).

- **0 errors · 10/10 EXPLAIN PASS · 9/9 correctness PASS · 28–34 MiB peak RSS**
- Storefront `find_by_handle`: **1.54 ms p50** (675.9 ops/s, 1 SQL)
- Storefront `list_deep_cursor`: **2.79 ms p50** (358.0 ops/s, 1 SQL)
- Catalog `products_page_deep`: **6.99 ms p50** (136.2 ops/s, 3 SQL)
- Search `search_attr_range_featured`: **214.55 ms p50** (improved **16.9×** from 3,615.79 ms after decorrelating `i.product_id = v.product_id`)
- Pricing `resolve_many_50`: **7.47 ms p50** (136.7 ops/s, 1 SQL)
- Inventory `stock_levels_page`: **3.77 ms p50** (264.0 ops/s, 1 SQL)
- Outbox `relay_batch`: **2.55 ms p50** (392.3 ops/s, 1 SQL)
- Checkout concurrent (`pcntl_fork`): W=1 **3.9 ops/s** → W=4 **15.9 ops/s** → W=8 **28.8 ops/s** (65/65 exact orders)
