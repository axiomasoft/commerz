# Compatibility

Verified on PHP 8.6.0 and PostgreSQL 19.0 (`postgres:19`). The floor is
PHP 8.5 and PostgreSQL 16. Composer constraints are `>=8.5 <8.7`, so the next
unreleased PHP major is outside the declared range until verified the same way.

| Component | Supported |
|---|---|
| PHP | 8.5 and 8.6 (`>=8.5 <8.7`; extensions `bcmath`, `intl`, `mbstring`, `pdo_pgsql`; `pcntl`/`posix` for the outbox relay's signals and the testkit's concurrency). Continuous integration runs both, plus PHP 8.5 with `prefer-lowest`. |
| Laravel | ^13 (`illuminate/contracts`, `illuminate/support`, `illuminate/database` ^13) |
| PostgreSQL | ≥ 16; continuous integration runs 16 and 19 |
| `brick/math` | ^0.14.2 \|\| ^0.15 \|\| ^0.16 \|\| ^0.17 \|\| ^1.0 |
| Orchestra Testbench (testkit) | ^11.3 |

## Database

PostgreSQL only. Commerz relies on `CHECK`, partial, functional, covering
(`INCLUDE`), GIN (`pg_trgm`) and `UNIQUE … NULLS NOT DISTINCT` indexes,
`EXCLUDE USING gist` (the pricing migration enables `btree_gist`), `jsonb`,
row-level locks (`FOR UPDATE`, `FOR NO KEY UPDATE`, `FOR KEY SHARE`,
`SKIP LOCKED`), advisory locks, sequences and transactional DDL. SQLite and
MySQL are not supported and cannot prove the locking or 1M-product scale
guarantees.

## Packages

All 12 Commerz packages in one installation must be on the same `0.1` line. The
9 domain packages require the core at `^0.1`; `axiomasoft/commerz-full` requires
core and all 9 domain packages. The root repository maps every package to
`0.1.x-dev` through a path repository.

## Tenancy

One connection or database per tenant, chosen by the host through
`commerz.connection` (and `SchemaScope`). Several stores and channels in one
database are supported.

## What is deliberately not supported

Model swapping, a shared multi-tenant schema, other databases, currency
conversion, executable configuration, and storefront/admin UI bundles inside
core domain packages. See [Architecture](../architecture/README) for the
reasons.
