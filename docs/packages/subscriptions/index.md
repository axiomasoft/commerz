# axiomasoft/commerz-subscriptions

Recurring billing for Commerz: subscription contracts derived from universal
`SellingPlan` definitions, due billing cycle scheduling with configurable retry
backoff, and idempotent renewal order orchestration.

## Install

```bash
composer require axiomasoft/commerz-subscriptions
```

Requires `axiomasoft/commerz`. Service provider:
`Commerz\Subscriptions\SubscriptionsServiceProvider` (discovered automatically).

## Configuration

`--tag=commerz-subscriptions-config` → `config/commerz-subscriptions.php`.

| Key | Default | Meaning |
|---|---|---|
| `batch_size` | `100` | Maximum due billing cycles processed per batch run |
| `retry_policy.max_attempts` | `4` | Total attempts per billing cycle (initial + retries) |
| `retry_policy.backoff_delays_seconds` | `[86400, 259200, 604800]` | Delay before each retry (1d, 3d, 7d) |
| `retry_policy.exhausted_action` | `'cancel'` | Contract transition after retries exhaust: `cancel`, `pause`, or `keep_past_due` |

## Root and facade

`Commerz\Subscriptions\Subscriptions` (facade `Commerz\Subscriptions\Facades\Subscriptions`):

| Accessor | Contract | Purpose |
|---|---|---|
| `contracts()` | `SubscriptionContracts` | Create, pause, resume, cancel, and inspect subscription contracts |
| `billing()` | `BillingSchedule` | Compute and run due billing cycles with retry backoff |
| `renewals()` | `RenewalOrders` | Track renewal orders linked to billing cycles |

## Integration

Domain packages remain isolated: `commerz-subscriptions` reacts to core outbox
events rather than importing `commerz-sales` internals, and processed event ids
guarantee idempotent handling.

## API reference

See [subscriptions API reference](../../reference/api/subscriptions).
