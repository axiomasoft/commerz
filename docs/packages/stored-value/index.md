# axiomasoft/commerz-stored-value

Gift cards, customer wallets, an immutable double-entry ledger, and the post-tax
`StoredValueTender` core port. Plaintext gift card codes are never stored —
only SHA-256 `code_hash` digests.

## Install

```bash
composer require axiomasoft/commerz-stored-value
```

Requires `axiomasoft/commerz`. Service provider:
`Commerz\StoredValue\StoredValueServiceProvider` (discovered automatically).

## Configuration

`--tag=commerz-stored-value-config` → `config/commerz-stored-value.php`.

| Key | Default | Meaning |
|---|---|---|
| `max_tenders_per_quote` | `5` | Maximum stored-value tenders accepted on one quote settlement |
| `default_hold_ttl_seconds` | `1800` | Default TTL for checkout holds when `expiresAt` is omitted (`null` = no auto-expiry) |
| `gift_cards.code_length` | `16` | Generated random code length (excluding prefix/separators) |
| `gift_cards.code_alphabet` | `23456789ABCDEFGHJKMNPQRSTUVWXYZ` | 16–64 distinct uppercase alphanumeric characters |
| `gift_cards.code_prefix` | `GC` | Optional uppercase prefix prepended to generated gift-card codes |
| `gift_cards.default_expiry_days` | `null` | Default validity in days (`null` = never expires) |

## Root and facade

`Commerz\StoredValue\StoredValue` (facade `Commerz\StoredValue\Facades\StoredValue`):

| Accessor | Contract | Purpose |
|---|---|---|
| `giftCards()` | `GiftCards` | Issue, redeem, disable, inspect gift cards |
| `wallets()` | `CustomerWallets` | Manage customer wallet accounts and balances |
| `ledger()` | `StoredValueLedger` | Immutable double-entry postings, holds, captures, releases, refunds |
| `tender()` | `StoredValueTender` | Core port consumed during post-tax checkout settlement |

## Invariants

- Every monetary movement posts balanced double-entry journal rows (`INV-SV-001`).
- Gift card codes are hashed with SHA-256 before persistence and lookup.
- Holds, captures, releases, and refunds run atomically under PostgreSQL row
  locks and never produce negative account balances.

## API reference

See [stored-value API reference](../../reference/api/stored-value).
