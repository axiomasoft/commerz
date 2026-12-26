# Security model

Commerz treats every external input, plugin failure, and concurrent write as
potentially hostile and fails closed whenever an invariant cannot be verified.

## Fail-closed domain guarantees

- **Headless panel permissions.** All 20 commerce panels require a host binding
  of `Commerz\Panels\Contracts\PanelPermissions`. Missing containers, missing
  bindings, guest actors, mismatched references, and policy exceptions all deny
  access.
- **No plaintext gift card codes.** `commerz-stored-value` hashes gift card
  codes with SHA-256 before persistence and lookup.
- **No SQL injection or unsafe dynamic queries.** Typed DTO filters compile
  exclusively through parameterized query builders; internal identifiers are
  validated against closed allowlists.
- **Quote tamper resistance.** `PlaceOrder` re-quotes inside the cart lock and
  rejects stale totals (`QuoteChanged`), drifted cart versions (`CartChanged`),
  or silently altered quote compositions (`QuoteCompositionChanged`).
- **GDPR erasure.** Order/customer erasure (`erasePersonalData`) scrubs PII
  without breaking immutable financial or double-entry ledgers.
- **Webhook verification.** Inbound webhooks pass through
  `InboundWebhookGateway` with semantic event ID deduplication.

## Supply-chain and CI controls

Every push and pull request runs automated security checks with no nightly
schedule or Dependabot noise:

- **Action pinning:** all third-party GitHub Actions in `.github/workflows/`
  and `.github/actions/` are pinned to full 40-char commit SHAs and checked by
  `scripts/check-workflow-pins.py`.
- **Workflow least privilege:** top-level `permissions: {}` on every workflow,
  explicit read-only job permissions, `timeout-minutes` on every job, and
  `zizmor --strict-collection --persona=pedantic`.
- **Dependency audits:** `composer audit --locked --abandoned=fail`,
  `osv-scanner` against `composer.lock` and `docs/package-lock.json`, and
  `npm audit --prefix docs --audit-level=high`.
- **License & Composer policies:** `scripts/license-policy.php` enforces
  approved production licenses; `scripts/composer-policy.php` restricts
  `allow-plugins` and forbids dangerous script commands.
- **Secret scanning:** `gitleaks` scans both the worktree and full Git history
  using `.gitleaks.toml`.

## Plugin trust boundary

Plugins are trusted in-process PHP code registered before graph resolution.
Commerz does not sandbox third-party PHP packages; review plugin source code
before adding it to `config/commerz.php`.

To report a vulnerability privately, see [Security reporting](../security).
