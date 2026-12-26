# Performance

Commerz is engineered for catalogs with **1,000,000+ products** on PostgreSQL 16
and 19. Every hot path avoids sequential scans, unbounded `IN (...)` parameter
lists, offset pagination, and per-row transactions.

## Scale architecture

| Subsystem | Optimization | Why it matters at 1M products |
|---|---|---|
| Product search (`PgCatalogSearch`) | Trigger-backed `search_text` column with `pg_trgm` GIN index + `UNION` across `search_text`, `variants.sku`, and `attribute_index.term` | Avoids full-table `ILIKE` scans; inner refinement keeps GIN active even when `locale` is filtered |
| Attribute filtering & facets | Partial covering indexes per typed value column in `cmz_attribute_index` + short-circuit when `total === 0` | Evaluates filters via index scans instead of scanning millions of rows; skips useless facet aggregations |
| Storefront reads | Functional index on `(channel_id, locale, (snapshot ->> 'handle'))` + filtered keyset covering indexes on `cmz_storefront_products` | Constant-time PDP lookup by handle and O(page) keyset catalog browsing |
| Storefront projection (`DatabaseStorefrontProjection`) | Keyset-streamed batched reads via `StorefrontBatchLoader` (binary-split `PriceNotFound` fallback, cached table check) + `StorefrontSnapshotBuilder` + set-based SQL `WHERE NOT EXISTS` stale deletion | Eliminates PG 65,535-parameter crashes and 1,000,000 individual projection transactions |
| Bulk catalog & order lookups | Chunked `whereIn` in `VariantSellables`, `DatabaseCollections`, `DatabaseProducts`, `PriceCandidates`, `DatabasePrices`, `LevelQueries`, `DatabaseOrders` | Never exceeds PostgreSQL's 65,535 bind-parameter limit |
| Pricing & inventory | Composite indexes on `cmz_prices` (`price_list_id, sellable_ref, ...`), `cmz_stock_levels` (`location_id, id`, `stock_item_id, id`), `cmz_stock_movements` (`location_id, id`) | Keeps price resolution and warehouse listing index-bound |
| Orders & carts | DESC keyset indexes on `cmz_orders` (`placed_at desc, id desc`, prefixed by `channel_id`, `customer_ref`, `state`) and partial open-cart indexes on `cmz_carts` | Constant-time order history feeds and open-cart lookups |
| Outbox relay (`OutboxRelay`) | Batched delivery acknowledgements (`UPDATE ... WHERE id IN (...)`), flushed on error or end of batch | Cuts round trips per delivered event batch |

All scale migrations are PostgreSQL-guarded so SQLite unit tests stay fast and
every index carries a full `down()` rollback and obeys PostgreSQL's 63-byte
identifier limit.

## Load benchmark harness

`bench/` exercises all 8 profiles against a real database with automated
`EXPLAIN (ANALYZE, BUFFERS)` checks verifying **zero sequential scans** on
tables with ≥ 10,000 rows:

- `CatalogBrowseProfile` — keyset catalog browsing & handle lookups
- `CatalogSearchFacetsProfile` — trigram search, SKU/term lookup, attribute filters, disjunctive facets
- `StorefrontProjectionProfile` — batched storefront projection
- `PricingResolutionProfile` — bulk price resolution
- `InventoryAvailabilityProfile` — warehouse availability reads
- `CheckoutConcurrentProfile` — concurrent order placement under lock contention
- `CatalogBulkIngestProfile` — idempotent bulk `upsertMany`
- `OutboxRelayProfile` — batched outbox relay delivery

```bash
composer bench:smoke    # 500 products (sanity check, seconds)
composer bench:load     # mini tier (also runnable manually in CI)
composer bench:million  # 1,000,000 products on PostgreSQL 19
```

Each run writes JSON (`bench/schema/result.v1.json`) and Markdown summaries to
`bench/results/`. Compare two runs with:

```bash
php bench/bin/compare.php bench/results/baseline.json bench/results/candidate.json
```

## 1,000,000-product benchmark results

Measured on **2026-12-26** with PHP **8.6.0** (OPcache CLI on), **PostgreSQL 19.0**
(`shared_buffers=512MB`, `work_mem=32MB`, `effective_cache_size=2GB`,
`random_page_cost=1.1`, `/dev/shm=1G`), 32 CPUs, host ID `b93abd53ae1fa666`.
Full output: [`bench/results/million-pgsql.md`](https://github.com/axiomasoft/commerz/blob/main/bench/results/million-pgsql.md).

- **Dataset:** 1,000,466 `products`, 1,000,100 `variants`, 1,000,000 `listings`,
  3,001,353 `attribute_index`, 999,995 `storefront_products`, 1,000,000
  `prices`, 1,000,000 `stock_items`, 1,000,000 `stock_levels`, 50 `categories`.
- **Errors:** **0** · **EXPLAIN checks:** **10/10 PASS** (zero sequential scans
  on tables ≥ 10,000 rows) · **Correctness checks:** **9/9 PASS** ·
  **Peak RSS:** **28–34 MiB**.

| Profile | Operation | W | p50 (ms) | p95 (ms) | p99 (ms) | ops/s | SQL/op |
|---|---|---:|---:|---:|---:|---:|---:|
| `catalog-browse` | `products_page_first` | 1 | 6.49 | 7.45 | 8.57 | 163.9 | 3.00 |
| `catalog-browse` | `products_page_deep` | 1 | 6.99 | 8.58 | 8.71 | 136.2 | 3.00 |
| `catalog-browse` | `products_channel_first` | 1 | 12.22 | 12.88 | 13.10 | 81.4 | 3.00 |
| `catalog-browse` | `products_category_subtree` | 1 | 12.72 | 15.05 | 16.20 | 79.8 | 3.00 |
| `catalog-search-facets` | `search_term_rare` | 1 | 36.24 | 38.85 | 38.85 | 27.8 | 4.00 |
| `catalog-search-facets` | `search_newest_page` | 1 | 312.98 | 330.75 | 330.75 | 3.2 | 4.00 |
| `catalog-search-facets` | `search_attr_range_featured` | 1 | 214.55 | 222.64 | 222.64 | 4.6 | 6.00 |
| `catalog-search-facets` | `search_term_facets` | 1 | 66.67 | 68.65 | 68.65 | 14.9 | 8.00 |
| `storefront-projection` | `find_by_handle` | 1 | 1.54 | 1.76 | 1.81 | 675.9 | 1.00 |
| `storefront-projection` | `list_instock_price` | 1 | 2.97 | 3.08 | 3.29 | 335.5 | 1.00 |
| `storefront-projection` | `list_deep_cursor` | 1 | 2.79 | 2.88 | 3.00 | 358.0 | 1.00 |
| `storefront-projection` | `project_product` | 1 | 33.55 | 36.17 | 36.17 | 29.2 | 16.00 |
| `pricing-resolution` | `resolve_many_20` | 1 | 4.47 | 4.62 | 4.64 | 226.0 | 1.00 |
| `pricing-resolution` | `resolve_many_50` | 1 | 7.47 | 7.71 | 7.72 | 136.7 | 1.00 |
| `pricing-resolution` | `prices_list_page` | 1 | 3.02 | 3.23 | 3.30 | 336.9 | 1.00 |
| `inventory-availability` | `availability_50` | 1 | 11.50 | 11.82 | 11.88 | 87.5 | 2.00 |
| `inventory-availability` | `stock_levels_page` | 1 | 3.77 | 4.07 | 4.09 | 264.0 | 1.00 |
| `checkout-concurrent` | `place_order` | 1 | 227.76 | 365.77 | 365.77 | 3.9 | 0.00 |
| `checkout-concurrent` | `place_order` | 4 | 221.38 | 318.49 | 319.90 | 15.9 | 0.00 |
| `checkout-concurrent` | `place_order` | 8 | 240.25 | 328.84 | 366.48 | 28.8 | 0.00 |
| `catalog-bulk-ingest` | `upsert_products_batch` | 1 | 138.61 | 144.43 | 144.43 | 7.4 | 14.00 |
| `catalog-bulk-ingest` | `upsert_variants_batch` | 1 | 63.28 | 63.28 | 63.28 | 15.8 | 14.00 |
| `outbox-relay` | `relay_batch` | 1 | 2.55 | 2.55 | 2.55 | 392.3 | 1.00 |

### Key optimization highlight

Correlating `cmz_attribute_index` EXISTS subqueries against `v.product_id`
instead of grandparent `p.id` in `FilterCompiler` allowed PostgreSQL 19 to
decorrelate nested attribute filters into `Parallel Hash Semi Join` over the
partial covering indexes, improving `search_attr_range_featured` at 1,000,000
products from **3,615.79 ms** down to **214.55 ms** (**16.9× faster**).

`search_newest_page` (312.98 ms) includes an exact `count(*)` across all
1,000,000 active published products; the keyset page query itself executes in
**0.03 ms** via `Index Only Scan`.

## Sizing caveats

- Numbers depend on hardware, `shared_buffers`, `work_mem`, OPcache, and network
  latency. Always compare two refs on the same host rather than fixed global
  thresholds.
- Run `ANALYZE` after bulk imports or initial catalog seeding so PostgreSQL's
  planner picks the covering and GIN indexes accurately.
- Prefer keyset pagination (`Cursor` / `Page`) everywhere over high `OFFSET`
  values.
