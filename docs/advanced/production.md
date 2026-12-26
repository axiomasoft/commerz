# Production

Operational guidance for running Commerz reliably on PostgreSQL 16 or 19 in
production.

## PostgreSQL extensions and tuning

Required extensions created by migrations (grant `CREATE` on the database to
the migrating role):

- `btree_gist` (pricing exclusion constraints)
- `pg_trgm` (catalog trigram search on `search_text`, `variants.sku`, and `attribute_index.term`)

Recommended starting points for large catalogs (1M+ products):

| Setting | Guidance |
|---|---|
| `shared_buffers` | 25% of available RAM on dedicated DB hosts |
| `effective_cache_size` | 50–75% of RAM so the planner favors index scans |
| `work_mem` | 32–64 MB for facet aggregations and projection sorts |
| `random_page_cost` | `1.1` on NVMe/SSD storage |
| `autovacuum` | Tighten `autovacuum_vacuum_scale_factor` (e.g. `0.02–0.05`) on high-churn tables: `cmz_outbox_messages`, `cmz_carts`, `cmz_stock_levels`, `cmz_storefront_products` |

Run `ANALYZE` after bulk catalog imports or initial storefront projections.

## Workers and scheduling

Supervise long-running workers with Supervisor, systemd, or Horizon-style
process managers:

```bash
php artisan commerz:outbox:relay          # deliver committed integration events
php artisan commerz:webhooks:dispatch     # dispatch HMAC-signed outbound webhooks
php artisan commerz:subscriptions:bill    # process due subscription billing cycles
php artisan commerz:sales:expire-orders   # cancel unpaid orders past payment_due_at
php artisan commerz:operations:prune      # delete expired receipts and delivered outbox rows
```

Run `commerz:outbox:relay` with `--once` in cron or as a supervised daemon
handling `SIGTERM`/`SIGINT` cleanly (requires `pcntl`/`posix`).

## Deploy checklist

1. Back up the database before schema changes.
2. Run `php artisan migrate --force`.
3. Run `php artisan packman:doctor` and fail the deploy if exit code is non-zero.
4. Keep `commerz.table_prefix` immutable once installed; changing it causes a
   boot failure against `cmz_schema_state`.
5. Keep `payments.lease_seconds` strictly above your payment gateway's HTTP
   timeout so concurrent retries never race an in-flight call.
6. Set `APP_ENV=production` and enable PHP OPcache (`opcache.enable=1`,
   `opcache.validate_timestamps=0` on immutable builds).

See [Install and doctor](../operations/install-and-doctor) and
[Reconciliation](../operations/reconcile).
