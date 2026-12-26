# Commerz Load Benchmark — `million` (pgsql)

- **PHP:** 8.6.0 (OPcache CLI: on)
- **Database:** PostgreSQL 19.0 (Debian 19.0-2.pgdg13+1) on x86_64-pc-linux-gnu
- **Host ID:** `b93abd53ae1fa666` (32 CPUs)
- **Errors:** 0

## Dataset

| Table / Metric | Count |
|---|---:|
| `products` | 1,000,466 |
| `variants` | 1,000,100 |
| `listings` | 1,000,000 |
| `attribute_index` | 3,001,353 |
| `storefront_products` | 999,995 |
| `prices` | 1,000,000 |
| `stock_items` | 1,000,000 |
| `stock_levels` | 1,000,000 |
| `categories` | 50 |
| `seed_seconds` | 0.19 |

## Operations

| Profile | Operation | W | p50 (ms) | p95 (ms) | p99 (ms) | ops/s | SQL/op | RSS (MiB) | Stable |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| `catalog-browse` | `products_page_first` | 1 | 6.49 | 7.45 | 8.57 | 163.9 | 3.00 | 28.0 | no |
| `catalog-browse` | `products_page_deep` | 1 | 6.99 | 8.58 | 8.71 | 136.2 | 3.00 | 28.0 | yes |
| `catalog-browse` | `products_channel_first` | 1 | 12.22 | 12.88 | 13.10 | 81.4 | 3.00 | 28.0 | yes |
| `catalog-browse` | `products_category_subtree` | 1 | 12.72 | 15.05 | 16.20 | 79.8 | 3.00 | 28.0 | yes |
| `catalog-search-facets` | `search_term_rare` | 1 | 36.24 | 38.85 | 38.85 | 27.8 | 4.00 | 28.0 | no |
| `catalog-search-facets` | `search_newest_page` | 1 | 312.98 | 330.75 | 330.75 | 3.2 | 4.00 | 28.0 | no |
| `catalog-search-facets` | `search_attr_range_featured` | 1 | 214.55 | 222.64 | 222.64 | 4.6 | 6.00 | 28.0 | yes |
| `catalog-search-facets` | `search_term_facets` | 1 | 66.67 | 68.65 | 68.65 | 14.9 | 8.00 | 28.0 | yes |
| `storefront-projection` | `find_by_handle` | 1 | 1.54 | 1.76 | 1.81 | 675.9 | 1.00 | 28.0 | no |
| `storefront-projection` | `list_instock_price` | 1 | 2.97 | 3.08 | 3.29 | 335.5 | 1.00 | 28.0 | yes |
| `storefront-projection` | `list_deep_cursor` | 1 | 2.79 | 2.88 | 3.00 | 358.0 | 1.00 | 28.0 | yes |
| `storefront-projection` | `project_product` | 1 | 33.55 | 36.17 | 36.17 | 29.2 | 16.00 | 28.0 | yes |
| `pricing-resolution` | `resolve_many_20` | 1 | 4.47 | 4.62 | 4.64 | 226.0 | 1.00 | 30.0 | yes |
| `pricing-resolution` | `resolve_many_50` | 1 | 7.47 | 7.71 | 7.72 | 136.7 | 1.00 | 30.0 | yes |
| `pricing-resolution` | `prices_list_page` | 1 | 3.02 | 3.23 | 3.30 | 336.9 | 1.00 | 30.0 | yes |
| `inventory-availability` | `availability_50` | 1 | 11.50 | 11.82 | 11.88 | 87.5 | 2.00 | 30.0 | yes |
| `inventory-availability` | `stock_levels_page` | 1 | 3.77 | 4.07 | 4.09 | 264.0 | 1.00 | 30.0 | yes |
| `checkout-concurrent` | `place_order` | 1 | 227.76 | 365.77 | 365.77 | 3.9 | 0.00 | 34.0 | yes |
| `checkout-concurrent` | `place_order` | 4 | 221.38 | 318.49 | 319.90 | 15.9 | 0.00 | 34.0 | yes |
| `checkout-concurrent` | `place_order` | 8 | 240.25 | 328.84 | 366.48 | 28.8 | 0.00 | 34.0 | yes |
| `catalog-bulk-ingest` | `upsert_products_batch` | 1 | 138.61 | 144.43 | 144.43 | 7.4 | 14.00 | 32.0 | yes |
| `catalog-bulk-ingest` | `upsert_variants_batch` | 1 | 63.28 | 63.28 | 63.28 | 15.8 | 14.00 | 32.0 | yes |
| `outbox-relay` | `relay_batch` | 1 | 2.55 | 2.55 | 2.55 | 392.3 | 1.00 | 32.0 | yes |

## EXPLAIN (ANALYZE, BUFFERS)

| Query | Exec (ms) | Plan (ms) | Pass | Detail |
|---|---:|---:|---|---|
| `products_page_deep` | 0.16 | 0.28 | PASS | Index-backed plan (Limit, Index Scan) |
| `products_channel_first` | 4.02 | 0.77 | PASS | Index-backed plan (Limit, Nested Loop, Index Scan, Index Only Scan) |
| `search_term_trgm_union` | 8.20 | 0.78 | PASS | Index-backed plan (Limit, Sort, Nested Loop, Aggregate, Append, Bitmap Heap Scan, Bitmap Index Scan, Index Only Scan, Index Scan) |
| `search_newest_page` | 0.03 | 0.10 | PASS | Index-backed plan (Limit, Index Only Scan) |
| `search_attr_featured_lookup` | 0.04 | 0.10 | PASS | Index-backed plan (Limit, Index Only Scan) |
| `storefront_find_by_handle` | 0.10 | 0.19 | PASS | Index-backed plan (Limit, Index Scan) |
| `storefront_list_instock_price` | 18.76 | 0.32 | PASS | Index-backed plan (Limit, Index Scan) |
| `prices_list_page` | 0.07 | 0.17 | PASS | Index-backed plan (Limit, Index Scan) |
| `prices_resolve_many_50` | 3.15 | 0.21 | PASS | Index-backed plan (Index Scan) |
| `stock_levels_by_location_page` | 0.06 | 0.17 | PASS | Index-backed plan (Limit, Index Scan) |

## Correctness checks

| Profile | Check | Pass | Detail |
|---|---|---|---|
| `catalog-browse` | `page_sizes` | PASS | first=24, deep=24 |
| `catalog-search-facets` | `rare_term_matches` | PASS | rareTotal=1001, newestCount=24 |
| `catalog-search-facets` | `disjunctive_facet_nonzero` | PASS | color=blue count=1000 |
| `storefront-projection` | `handle_and_list` | PASS | foundHandle=true, listCount=24 |
| `pricing-resolution` | `resolved_all_50` | PASS | resolved=50, listCount=50 |
| `inventory-availability` | `availability_and_levels` | PASS | checked=50, levels=50 |
| `checkout-concurrent` | `exact_order_count` | PASS | created=65, expected=65 |
| `catalog-bulk-ingest` | `batch_ingested` | PASS | variantsUpserted=100 |
| `outbox-relay` | `relay_delivered_all` | PASS | delivered=652, batch=500 |
