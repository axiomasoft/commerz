import { defineConfig } from 'vitepress'

// Available at build time (Node) without pulling in @types/node.
declare const process: { env: Record<string, string | undefined> }

const base = process.env.VITEPRESS_BASE || '/commerz/'
const repo = 'https://github.com/axiomasoft/commerz'

const packages = [
  'core',
  'catalog',
  'inventory',
  'pricing',
  'promotions',
  'shipping',
  'sales',
  'stored-value',
  'subscriptions',
  'b2b',
  'testkit',
  'full',
]

const sidebar = [
  {
    text: 'Getting started',
    items: [
      { text: 'Introduction', link: '/getting-started/introduction' },
      { text: 'Installation', link: '/getting-started/installation' },
      { text: 'Quick start: shop', link: '/getting-started/quick-start-shop' },
      { text: 'Embedding in a CRM', link: '/getting-started/crm-embedding' },
    ],
  },
  {
    text: 'Concepts',
    items: [
      { text: 'Stores and channels', link: '/concepts/stores-and-channels' },
      { text: 'Money and measures', link: '/concepts/money-and-measures' },
      { text: 'Sellables', link: '/concepts/sellables' },
      { text: 'The quote pipeline', link: '/concepts/quotes-pipeline' },
      { text: 'Ports and plugins', link: '/concepts/ports-and-plugins' },
      { text: 'Operations and idempotency', link: '/concepts/operations-and-idempotency' },
      { text: 'Events and outbox', link: '/concepts/events-and-outbox' },
      { text: 'Invariants and locking', link: '/concepts/invariants-and-locking' },
    ],
  },
  {
    text: 'Packages',
    collapsed: false,
    items: packages.map((name) => ({ text: name, link: `/packages/${name}/` })),
  },
  {
    text: 'How-to',
    collapsed: true,
    items: [
      { text: 'Configure Commerz', link: '/how-to/configure' },
      { text: 'Write a plugin', link: '/how-to/write-a-plugin' },
      { text: 'A custom sellable provider', link: '/how-to/custom-sellable-provider' },
      { text: 'A payment gateway', link: '/how-to/payment-gateway' },
      { text: 'A carrier', link: '/how-to/carrier' },
      { text: 'A custom quote stage', link: '/how-to/custom-quote-stage' },
      { text: 'Run the workers', link: '/how-to/run-workers' },
      { text: 'Test with the testkit', link: '/how-to/testing-with-testkit' },
    ],
  },
  {
    text: 'Operations',
    collapsed: true,
    items: [
      { text: 'Install and doctor', link: '/operations/install-and-doctor' },
      { text: 'Commands', link: '/operations/commands' },
      { text: 'Reconciliation', link: '/operations/reconcile' },
      { text: 'Upgrades', link: '/operations/upgrades' },
    ],
  },
  {
    text: 'Reference',
    collapsed: false,
    items: [
      { text: 'API reference', link: '/reference/api/' },
      { text: 'Artisan commands', link: '/reference/artisan-commands' },
      { text: 'Configuration', link: '/reference/configuration' },
      { text: 'Error codes', link: '/reference/error-codes' },
      { text: 'Events', link: '/reference/events' },
      { text: 'Extension kinds', link: '/reference/extension-kinds' },
      { text: 'Data model', link: '/reference/data-model' },
      { text: 'SemVer policy', link: '/reference/semver-policy' },
      { text: 'Compatibility', link: '/reference/compatibility' },
    ],
  },
  {
    text: 'API by package',
    collapsed: true,
    items: packages
      .filter((name) => name !== 'full')
      .map((name) => ({ text: name, link: `/reference/api/${name}` })),
  },
  {
    text: 'Advanced',
    collapsed: false,
    items: [
      { text: 'Performance', link: '/advanced/performance' },
      { text: 'Consistency', link: '/advanced/consistency' },
      { text: 'Production', link: '/advanced/production' },
      { text: 'Security', link: '/advanced/security' },
    ],
  },
  {
    text: 'Architecture',
    collapsed: true,
    items: [
      { text: 'Overview', link: '/architecture/README' },
      { text: 'Packages', link: '/architecture/packages' },
      { text: 'API conventions', link: '/architecture/api' },
      { text: 'Extension model', link: '/architecture/extension' },
      { text: 'Data conventions', link: '/architecture/data' },
      { text: 'Invariants', link: '/architecture/invariants' },
      { text: 'Decisions', link: '/architecture/decisions' },
    ],
  },
  {
    text: 'More',
    items: [
      { text: 'Comparison', link: '/comparison' },
      { text: 'Report a vulnerability', link: '/security' },
    ],
  },
]

export default defineConfig({
  lang: 'en-US',
  title: 'Commerz',
  description: 'Embeddable commerce engine for Laravel: headless, transport-agnostic, PostgreSQL-backed, engineered for 1M+ products.',
  base,
  srcExclude: ['discovery/**'],
  cleanUrls: true,
  lastUpdated: false,
  themeConfig: {
    siteTitle: 'Commerz',
    search: { provider: 'local' },
    nav: [
      { text: 'Guide', link: '/getting-started/introduction', activeMatch: '/(getting-started|concepts|how-to|operations)/' },
      { text: 'Packages', link: '/packages/core/', activeMatch: '/packages/' },
      { text: 'Reference', link: '/reference/api/', activeMatch: '/reference/' },
      { text: 'Advanced', link: '/advanced/performance', activeMatch: '/advanced/' },
      { text: 'Architecture', link: '/architecture/README', activeMatch: '/architecture/' },
    ],
    sidebar,
    socialLinks: [{ icon: 'github', link: repo }],
    footer: {
      message: 'Released under the MIT License.',
      copyright: 'Copyright © 2026-present Axioma Studio',
    },
    editLink: {
      pattern: `${repo}/edit/main/docs/:path`,
      text: 'Edit this page on GitHub',
    },
  },
})
