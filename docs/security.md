# Reporting security issues

Send vulnerability reports privately to [dv.vostrikov@gmail.com](mailto:dv.vostrikov@gmail.com).
Do not disclose vulnerability details in public issues or pull requests.

## Supported versions

| Line | Status |
|---|---|
| `0.1.x` (`main`) | Active pre-release development; security fixes applied on `main` |
| Older snapshots | Unsupported |

## What to include

- Affected package(s) (`axiomasoft/commerz`, `commerz-sales`, etc.)
- Minimal reproduction steps or failing test case
- Impact assessment (data exposure, invariant bypass, double-spend, DoS)
- Any suggested remediation if known

The maintainer aims to acknowledge reports within 3 business days and agree on
triage, fix timeline, and coordinated disclosure privately before any public
advisory is published.

## Key and credential rotation

If a secret or gateway credential is exposed:

1. Revoke and rotate the credential at the issuing payment provider, carrier,
   or infrastructure store immediately.
2. Check `cmz_payments`, `cmz_refunds`, `cmz_shipping_bookings`, and
   `cmz_outbox_messages` for unexpected `unknown` or replayed records.
3. Run `php artisan packman:doctor` after rotation and restart supervised
   workers (`commerz:outbox:relay`, queue workers).

See [Security model](./advanced/security) for the architecture and CI supply
chain controls.
