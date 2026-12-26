# axiomasoft/commerz-b2b

B2B commerce governance for Commerz: hierarchical business units and
associates, configurable approval flows, payment terms with credit accounts and
limit validation, and three-stage negotiated quotes (RFQ → staged → negotiated).

## Install

```bash
composer require axiomasoft/commerz-b2b
```

Requires `axiomasoft/commerz`. Service provider:
`Commerz\B2b\B2bServiceProvider` (discovered automatically).

## Configuration

`--tag=commerz-b2b-config` → `config/commerz-b2b.php`.

| Key | Default | Meaning |
|---|---|---|
| `default_quote_validity_days` | `30` | Default validity window in days for staged B2B quotes |
| `max_hierarchy_depth` | `10` | Maximum nesting depth for `BusinessUnit` hierarchies (`0` = root) |
| `allow_self_approval` | `false` | Whether an `ApprovalFlow` requester may approve their own request |
| `quote_request_prefix` | `'RFQ'` | Prefix prepended to generated RFQ numbers |

## Root and facade

`Commerz\B2b\B2b` (facade `Commerz\B2b\Facades\B2b`):

| Accessor | Contract | Purpose |
|---|---|---|
| `businessUnits()` | `BusinessUnits` | Manage nested companies, departments, and associates |
| `approvals()` | `ApprovalFlows` | Define approval rules and evaluate purchase requests |
| `paymentTerms()` | `PaymentTermsCatalog` | Manage net-N / invoice payment terms |
| `creditAccounts()` | `CreditAccounts` | Credit limits, holds, utilization, and release |
| `creditValidator()` | `CreditLimitValidator` | Check whether an order fits available credit |
| `quotes()` | `B2bQuotes` | 3-stage RFQ → staged quote → negotiated quote lifecycle |

## API reference

See [b2b API reference](../../reference/api/b2b).
