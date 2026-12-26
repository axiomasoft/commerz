# Consistency

Commerz places critical trade invariants in PostgreSQL rather than application
memory alone. Every state transition is atomic, idempotent, and safe under
concurrent worker or checkout load.

## Order placement guarantees

`Checkout::place(new PlaceOrder(...))` executes inside a single local
PostgreSQL transaction following the global lock order (receipt → cart →
order snapshot → stock reservations → promotion usage → outbox).

Two complementary staleness guards protect buyers from silent price or cart
changes between quote and submission:

1. **Accepted quote digest (`expectedQuoteDigest`).** When supplied, Commerz
   checks `$cart->version !== $prepared->version` first (`CartChanged`), then
   re-quotes under `SaleTermsGuard::shared()` and compares
   `AcceptedQuoteDigest::fromQuote($freshQuote)` (`QuoteCompositionChanged`).
   The idempotency fingerprint includes `'cart'`, `'version'`,
   `'expected_total'`, and `'expected_quote_digest'`.
2. **Confirmed checkout terms (`lastQuotedVersion` / `lastQuotedTermsHash`).**
   When `expectedQuoteDigest` is omitted, Commerz enforces the FlexCMS
   conditional cart fences (`ConfirmedCheckout`, `ConditionalCartChanges`,
   `SaleTermsGuard`) with a 3-field fingerprint (`'cart'`, `'version'`,
   `'expected_total'`).

Pickup orders using `CheckedPickup` / `LocalCheckedPickup` do not require a
shipping address while retaining the same quote and version guarantees.

## Network calls outside transactions

Payment gateways, refund calls, carrier bookings, and the outbox relay **refuse
to run inside an open database transaction**. Instead, each uses a durable
journal row (`payments`, `refunds`, `shipping_bookings`, `outbox_messages`)
with:

- Unique idempotency key / reference
- `FOR UPDATE` claim with lease and `attempts` fencing
- External HTTP call outside any lock
- Reconcile/recovery path for `unknown` outcomes

## Double-entry and stock invariants

- **Inventory:** conditional `UPDATE` under ordered `FOR NO KEY UPDATE` row
  locks guarantees `reserved ≤ on_hand` (where policy is `tracked`).
- **Promotions:** `FOR KEY SHARE` on definitions plus conditional counter
  updates enforce campaign budgets and coupon caps without deadlocks.
- **Stored value:** append-only double-entry ledger (`INV-SV-001`) balances
  every posting inside the transaction.
- **OMS edits:** two-phase `OrderChange` uses optimistic concurrency control
  (`INV-OMS-001`).

## Transactional outbox

Every committed domain event destined for external systems is written to
`cmz_outbox_messages` in the same transaction as the state change. Nested
`Transactions::run` calls use savepoints so a rolled-back sub-operation never
leaks pending events or poisons receipt keys.

See [Invariants](../architecture/invariants) for the full lock order and
invariant registry.
