---
layout: home

hero:
  name: Commerz
  text: An embeddable commerce engine for Laravel
  tagline: Headless and transport-agnostic. Twelve Composer packages covering catalog, stock, pricing, promotions, shipping, sales, stored value, subscriptions, and B2B on PostgreSQL.
  actions:
    - theme: brand
      text: Get started
      link: /getting-started/introduction
    - theme: alt
      text: Quick start
      link: /getting-started/quick-start-shop
    - theme: alt
      text: Comparison
      link: /comparison
    - theme: alt
      text: API reference
      link: /reference/api/

features:
  - title: Embeddable 12-package family
    details: Install everything via commerz-full for a storefront, or pick only core + sales for a CRM selling custom entities through SellableProvider.
  - title: Typed #[Api] and #[Spi] contracts
    details: Commands are final readonly DTOs, modules expose strict interfaces, and every public symbol carries a Packman surface attribute under SemVer governance.
  - title: Invariants enforced in PostgreSQL
    details: Non-negative stock, double-entry stored-value ledgers, coupon caps, single-placement orders, and quote-digest checks hold under real multi-process contention.
  - title: Engineered for 1,000,000 products
    details: Covering and partial PostgreSQL indexes, trigger-backed pg_trgm search, keyset pagination, batched storefront projection, and chunked outbox relay.
  - title: Extensible plugin architecture
    details: Closed Packman extension kinds for payment gateways, carriers, tax engines, promotion rules, quote stages, pickup providers, and order splitters.
  - title: Production operations & testkit
    details: Multi-stage SHA-pinned CI, doctor checks, idempotent reconciliation, security policy gates, in-memory port fakes, and multi-process concurrency harnesses.
---
