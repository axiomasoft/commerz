<?php

declare(strict_types=1);

namespace Commerz\Bench;

use Commerz\Catalog\ProductTypes\Data\ProductTypeId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\StoreId;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * Deterministic high-speed seeder using PostgreSQL set-based `generate_series` SQL so that
 * seeding 1,000,000 products (+ variants, listings, prices, stock levels, 3M+ attribute_index
 * rows, and 1,000,000 storefront_products rows) completes rapidly with accurate planner stats.
 */
final class Seeder
{
    public static function seed(BenchConfig $config, Connection $db): BenchContext
    {
        $config->assertSafeDatabase();
        $started = microtime(true);

        if ($config->reuseSeed && self::hasExistingSeed($db, $config->products)) {
            return self::loadContext($config, $db, round(microtime(true) - $started, 2));
        }

        if ($config->driver !== 'pgsql') {
            throw new RuntimeException('Bench Seeder currently requires PostgreSQL (--driver=pgsql).');
        }

        $exit = Artisan::call('migrate:fresh', ['--force' => true]);
        if ($exit !== 0) {
            throw new RuntimeException('migrate:fresh failed: '.Artisan::output());
        }

        $db->statement('set synchronous_commit = off');
        $db->statement("set work_mem = '128MB'");
        $db->statement("set maintenance_work_mem = '512MB'");

        // Fixed deterministic UUIDs so repeated runs hit the same keys.
        $storeId = '01950000-0000-7000-8000-000000000001';
        $channelId = '01950000-0000-7000-8000-000000000002';
        $typeId = '01950000-0000-7000-8000-000000000003';
        $locationId = '01950000-0000-7000-8000-000000000004';
        $priceListId = '01950000-0000-7000-8000-000000000005';
        $taxClassId = '01950000-0000-7000-8000-000000000006';
        $taxZoneId = '01950000-0000-7000-8000-000000000007';
        $colorOptId = '01950000-0000-7000-8000-000000000010';
        $materialAttrId = '01950000-0000-7000-8000-000000000011';
        $weightAttrId = '01950000-0000-7000-8000-000000000012';
        $featuredAttrId = '01950000-0000-7000-8000-000000000013';

        $db->table('cmz_stores')->insert([
            'id' => $storeId,
            'code' => 'bench-shop',
            'name' => 'Bench Shop',
            'default_currency' => 'RUB',
            'order_number_prefix' => 'BN-',
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $db->table('cmz_channels')->insert([
            'id' => $channelId,
            'store_id' => $storeId,
            'code' => 'web',
            'name' => 'Web',
            'currencies' => json_encode(['RUB'], JSON_THROW_ON_ERROR),
            'default_currency' => 'RUB',
            'locales' => json_encode(['en'], JSON_THROW_ON_ERROR),
            'default_locale' => 'en',
            'prices_include_tax' => true,
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $db->table('cmz_stock_locations')->insert([
            'id' => $locationId,
            'code' => 'msk',
            'name' => 'Moscow WH',
            'kind' => 'warehouse',
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $db->table('cmz_stock_sources')->insert([
            'id' => '01950000-0000-7000-8000-000000000019',
            'channel_id' => $channelId,
            'location_id' => $locationId,
            'priority' => 100,
        ]);

        $db->table('cmz_price_lists')->insert([
            'id' => $priceListId,
            'code' => 'retail',
            'name' => 'Retail',
            'currency' => 'RUB',
            'priority' => 10,
            'tax_included' => true,
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $db->table('cmz_price_list_channels')->insert([
            'price_list_id' => $priceListId,
            'channel_id' => $channelId,
        ]);

        $db->table('cmz_tax_classes')->insert([
            'id' => $taxClassId,
            'code' => 'standard',
            'name' => 'Standard',
        ]);

        $db->table('cmz_tax_zones')->insert([
            'id' => $taxZoneId,
            'code' => 'ru',
            'name' => 'Russia',
        ]);

        $db->table('cmz_tax_zone_members')->insert([
            'tax_zone_id' => $taxZoneId,
            'country' => 'RU',
            'region' => null,
        ]);

        $db->table('cmz_tax_rates')->insert([
            'id' => '01950000-0000-7000-8000-000000000020',
            'tax_zone_id' => $taxZoneId,
            'tax_class_id' => $taxClassId,
            'code' => 'vat',
            'rate_bp' => 2000,
        ]);

        $zone = Shipping::zones()->create(new CreateZone('ru', 'Russia', [ZoneMember::country('RU')]));
        Shipping::methods()->create(new CreateMethod('courier', LocalizedText::of('en', 'Courier'), 'manual', [new ChannelId($channelId)], [
            new ZoneRate($zone->id, Currency::of('RUB'), new RateSpec('flat', ['amount' => Money::of('300.00', 'RUB')]),
                Money::of('5000.00', 'RUB'), taxIncluded: true),
        ]));

        // Options & attributes for search/facet testing.
        $db->table('cmz_options')->insert([
            'id' => $colorOptId,
            'code' => 'color',
            'name' => json_encode(['en' => 'Color'], JSON_THROW_ON_ERROR),
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $colors = ['red', 'blue', 'green', 'black', 'white'];
        foreach ($colors as $idx => $color) {
            $db->table('cmz_option_values')->insert([
                'id' => sprintf('01950000-0000-7000-8100-%012d', $idx + 1),
                'option_id' => $colorOptId,
                'code' => $color,
                'label' => json_encode(['en' => ucfirst($color)], JSON_THROW_ON_ERROR),
                'position' => $idx,
                'created_at' => '2026-01-01 00:00:00+00',
                'updated_at' => '2026-01-01 00:00:00+00',
            ]);
        }

        $db->table('cmz_attributes')->insert([
            [
                'id' => $materialAttrId,
                'code' => 'material',
                'type' => 'enum',
                'name' => json_encode(['en' => 'Material'], JSON_THROW_ON_ERROR),
                'config' => '{}',
                'config_version' => 1,
                'filterable' => true,
                'status' => 'active',
                'created_at' => '2026-01-01 00:00:00+00',
                'updated_at' => '2026-01-01 00:00:00+00',
            ],
            [
                'id' => $weightAttrId,
                'code' => 'gram_weight',
                'type' => 'integer',
                'name' => json_encode(['en' => 'Weight'], JSON_THROW_ON_ERROR),
                'config' => '{}',
                'config_version' => 1,
                'filterable' => true,
                'status' => 'active',
                'created_at' => '2026-01-01 00:00:00+00',
                'updated_at' => '2026-01-01 00:00:00+00',
            ],
            [
                'id' => $featuredAttrId,
                'code' => 'featured',
                'type' => 'boolean',
                'name' => json_encode(['en' => 'Featured'], JSON_THROW_ON_ERROR),
                'config' => '{}',
                'config_version' => 1,
                'filterable' => true,
                'status' => 'active',
                'created_at' => '2026-01-01 00:00:00+00',
                'updated_at' => '2026-01-01 00:00:00+00',
            ],
        ]);

        $materials = ['cotton', 'linen', 'wool', 'silk', 'nylon'];
        foreach ($materials as $idx => $material) {
            $db->table('cmz_attribute_choices')->insert([
                'id' => sprintf('01950000-0000-7000-8200-%012d', $idx + 1),
                'attribute_id' => $materialAttrId,
                'code' => $material,
                'label' => json_encode(['en' => ucfirst($material)], JSON_THROW_ON_ERROR),
                'position' => $idx,
                'created_at' => '2026-01-01 00:00:00+00',
                'updated_at' => '2026-01-01 00:00:00+00',
            ]);
        }

        $db->table('cmz_product_types')->insert([
            'id' => $typeId,
            'code' => 'apparel',
            'name' => json_encode(['en' => 'Apparel'], JSON_THROW_ON_ERROR),
            'kind' => 'physical',
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00+00',
            'updated_at' => '2026-01-01 00:00:00+00',
        ]);

        $db->table('cmz_product_type_attributes')->insert([
            ['product_type_id' => $typeId, 'attribute_id' => $materialAttrId, 'level' => 'product', 'required' => false, 'position' => 0],
            ['product_type_id' => $typeId, 'attribute_id' => $weightAttrId, 'level' => 'product', 'required' => false, 'position' => 1],
            ['product_type_id' => $typeId, 'attribute_id' => $featuredAttrId, 'level' => 'product', 'required' => false, 'position' => 2],
        ]);

        $db->table('cmz_product_type_options')->insert([
            'product_type_id' => $typeId,
            'option_id' => $colorOptId,
            'position' => 0,
        ]);

        // Categories forest.
        $db->statement(<<<SQL
            insert into cmz_categories (id, parent_id, code, name, position, status, created_at, updated_at)
            select
                ('01950000-0000-7000-8300-' || lpad(to_hex(g), 12, '0'))::uuid,
                case when g > 5 then ('01950000-0000-7000-8300-' || lpad(to_hex(((g - 1) % 5) + 1), 12, '0'))::uuid else null end,
                'cat-' || lpad(g::text, 3, '0'),
                jsonb_build_object('en', 'Category ' || g),
                g,
                'active',
                '2026-01-01 00:00:00+00'::timestamptz,
                '2026-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$config->categories}) g
            SQL);

        $n = $config->products;
        $vpp = $config->variantsPerProduct;
        $cats = $config->categories;

        // Disable search_text trigger during bulk seed and populate search_text directly for max ingest speed.
        $db->statement('alter table cmz_products disable trigger cmz_products_sync_search_text_tg');

        fwrite(STDOUT, "[bench] seeding {$n} products (x{$vpp} variants)...\n");

        // 1. Products (deterministic UUIDv7-shaped IDs ordered monotonically with g).
        $db->statement(<<<SQL
            insert into cmz_products (id, product_type_id, handle, name, description, status, attributes, search_text, created_at, updated_at)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                '{$typeId}'::uuid,
                'prod-' || lpad(g::text, 7, '0') || '-' || (array['alpha','bravo','cobalt','delta','ember','frost','graphite','hazel'])[1 + (g % 8)],
                jsonb_build_object('en', (array['Cotton Shirt','Linen Jacket','Wool Sweater','Silk Scarf','Nylon Parka','Merino Coat','Canvas Tote','Denim Jeans'])[1 + (g % 8)] || ' #' || g),
                jsonb_build_object('en', 'Durable bench item ' || g || ' ' || case when g = 1 or g % 1000 = 0 then 'rareneedle' else 'standard' end || ' designed for high-scale commerce verification.'),
                'active',
                jsonb_build_object(
                    'material', (array['cotton','linen','wool','silk','nylon'])[1 + (g % 5)],
                    'gram_weight', 100 + (g % 900),
                    'featured', (g % 10 = 0)
                ),
                'prod-' || lpad(g::text, 7, '0') || '-' || (array['alpha','bravo','cobalt','delta','ember','frost','graphite','hazel'])[1 + (g % 8)]
                    || ' ' || (array['Cotton Shirt','Linen Jacket','Wool Sweater','Silk Scarf','Nylon Parka','Merino Coat','Canvas Tote','Denim Jeans'])[1 + (g % 8)] || ' #' || g
                    || ' Durable bench item ' || g || ' ' || case when g = 1 or g % 1000 = 0 then 'rareneedle' else 'standard' end || ' designed for high-scale commerce verification.',
                '2025-01-01 00:00:00+00'::timestamptz + make_interval(secs => g),
                '2025-01-01 00:00:00+00'::timestamptz + make_interval(secs => g)
            from generate_series(1, {$n}) g
            SQL);

        $db->statement('alter table cmz_products enable trigger cmz_products_sync_search_text_tg');

        // 2. Product options & category assignments.
        $db->statement(<<<SQL
            insert into cmz_product_options (product_id, option_id, position)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                '{$colorOptId}'::uuid,
                0
            from generate_series(1, {$n}) g
            SQL);

        $db->statement(<<<SQL
            insert into cmz_category_products (category_id, product_id, position)
            select
                ('01950000-0000-7000-8300-' || lpad(to_hex(1 + (g % {$cats})), 12, '0'))::uuid,
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                g
            from generate_series(1, {$n}) g
            SQL);

        // 3. Listings.
        $db->statement(<<<SQL
            insert into cmz_listings (product_id, channel_id, status, available_from, available_until, created_at, updated_at)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                '{$channelId}'::uuid,
                'published',
                null,
                null,
                '2025-01-01 00:00:00+00'::timestamptz,
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$n}) g
            SQL);

        // 4. Variants & option values.
        $totalVariants = $n * $vpp;
        $db->statement(<<<SQL
            insert into cmz_variants (id, product_id, sku, option_signature, status, position, attributes, tax_class, weight_grams, created_at, updated_at)
            select
                ('01950002-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9100-' || lpad(to_hex(v), 12, '0'))::uuid,
                ('01950001-' || lpad(to_hex(p / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(p), 12, '0'))::uuid,
                'SKU-' || lpad(p::text, 7, '0') || '-' || s,
                ('01950000-0000-7000-8100-' || lpad(to_hex(1 + ((p + s) % 5)), 12, '0')),
                'active',
                s,
                '{}'::jsonb,
                'standard',
                100 + (p % 900),
                '2025-01-01 00:00:00+00'::timestamptz + make_interval(secs => p),
                '2025-01-01 00:00:00+00'::timestamptz + make_interval(secs => p)
            from generate_series(1, {$n}) p
            cross join generate_series(1, {$vpp}) s
            cross join lateral (select ((p - 1) * {$vpp} + s) as v) ids
            SQL);

        $db->statement(<<<SQL
            insert into cmz_variant_option_values (variant_id, product_id, option_id, option_value_id)
            select
                ('01950002-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9100-' || lpad(to_hex(v), 12, '0'))::uuid,
                ('01950001-' || lpad(to_hex(p / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(p), 12, '0'))::uuid,
                '{$colorOptId}'::uuid,
                ('01950000-0000-7000-8100-' || lpad(to_hex(1 + ((p + s) % 5)), 12, '0'))::uuid
            from generate_series(1, {$n}) p
            cross join generate_series(1, {$vpp}) s
            cross join lateral (select ((p - 1) * {$vpp} + s) as v) ids
            SQL);

        // 5. Attribute index (3 rows per product = 3,000,000 rows at million tier).
        $db->statement(<<<SQL
            insert into cmz_attribute_index (product_id, variant_id, attribute_id, choice_id, num, flag)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                null,
                '{$materialAttrId}'::uuid,
                ('01950000-0000-7000-8200-' || lpad(to_hex(1 + (g % 5)), 12, '0'))::uuid,
                null,
                null
            from generate_series(1, {$n}) g
            SQL);

        $db->statement(<<<SQL
            insert into cmz_attribute_index (product_id, variant_id, attribute_id, choice_id, num, flag)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                null,
                '{$weightAttrId}'::uuid,
                null,
                (100 + (g % 900))::numeric(38,12),
                null
            from generate_series(1, {$n}) g
            SQL);

        $db->statement(<<<SQL
            insert into cmz_attribute_index (product_id, variant_id, attribute_id, choice_id, num, flag)
            select
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                null,
                '{$featuredAttrId}'::uuid,
                null,
                null,
                (g % 10 = 0)
            from generate_series(1, {$n}) g
            SQL);

        // 6. Prices (1 per variant).
        $db->statement(<<<SQL
            insert into cmz_prices (id, price_list_id, sellable_ref, customer_group, min_quantity, amount_minor, compare_at_minor, currency, valid_from, valid_until, created_at, updated_at)
            select
                ('01950003-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9200-' || lpad(to_hex(v), 12, '0'))::uuid,
                '{$priceListId}'::uuid,
                'variant:' || ('01950002-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9100-' || lpad(to_hex(v), 12, '0')),
                null,
                1,
                10000 + (v % 500000),
                null,
                'RUB',
                null,
                null,
                '2025-01-01 00:00:00+00'::timestamptz,
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$totalVariants}) v
            SQL);

        // 7. Stock items, links, and levels (1 per variant).
        $db->statement(<<<SQL
            insert into cmz_stock_items (id, sku, name, unit, policy, status, created_at, updated_at)
            select
                ('01950004-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9300-' || lpad(to_hex(v), 12, '0'))::uuid,
                'SKU-' || lpad(((v - 1) / {$vpp} + 1)::text, 7, '0') || '-' || (((v - 1) % {$vpp}) + 1),
                'Item ' || v,
                'pcs',
                'tracked',
                'active',
                '2025-01-01 00:00:00+00'::timestamptz,
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$totalVariants}) v
            SQL);

        $db->statement(<<<SQL
            insert into cmz_stock_item_links (id, sellable_ref, stock_item_id, quantity_per_unit, created_at, updated_at)
            select
                ('01950005-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9400-' || lpad(to_hex(v), 12, '0'))::uuid,
                'variant:' || ('01950002-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9100-' || lpad(to_hex(v), 12, '0')),
                ('01950004-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9300-' || lpad(to_hex(v), 12, '0'))::uuid,
                1,
                '2025-01-01 00:00:00+00'::timestamptz,
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$totalVariants}) v
            SQL);

        $db->statement(<<<SQL
            insert into cmz_stock_levels (id, stock_item_id, location_id, on_hand, reserved, safety_stock, version, created_at, updated_at)
            select
                ('01950006-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9500-' || lpad(to_hex(v), 12, '0'))::uuid,
                ('01950004-' || lpad(to_hex(v / 65536), 4, '0') || '-7000-9300-' || lpad(to_hex(v), 12, '0'))::uuid,
                '{$locationId}'::uuid,
                case when v % 5 = 0 then 0 else 1000 end,
                0,
                0,
                1,
                '2025-01-01 00:00:00+00'::timestamptz,
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$totalVariants}) v
            SQL);

        // 8. Storefront products projection (1 per product).
        $db->statement(<<<SQL
            insert into cmz_storefront_products (channel_id, locale, product_id, snapshot, price_min_minor, price_max_minor, in_stock, updated_at)
            select
                '{$channelId}'::uuid,
                'en',
                ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0'))::uuid,
                jsonb_build_object(
                    'product_id', ('01950001-' || lpad(to_hex(g / 65536), 4, '0') || '-7000-9000-' || lpad(to_hex(g), 12, '0')),
                    'handle', 'prod-' || lpad(g::text, 7, '0') || '-' || (array['alpha','bravo','cobalt','delta','ember','frost','graphite','hazel'])[1 + (g % 8)],
                    'name', 'Bench Item #' || g,
                    'kind', 'physical',
                    'currency', 'RUB',
                    'product_attributes', jsonb_build_object('material', (array['cotton','linen','wool','silk','nylon'])[1 + (g % 5)]),
                    'categories', jsonb_build_array('cat-' || lpad((1 + (g % {$cats}))::text, 3, '0')),
                    'collections', '[]'::jsonb,
                    'variants', '[]'::jsonb
                ),
                10000 + (g % 500000),
                10000 + (g % 500000),
                (g % 5 <> 0),
                '2025-01-01 00:00:00+00'::timestamptz
            from generate_series(1, {$n}) g
            SQL);

        // Flush GIN pending lists, build visibility maps, and refresh planner statistics so PostgreSQL selects optimal index plans deterministically.
        foreach ([
            'cmz_products', 'cmz_variants', 'cmz_variant_option_values', 'cmz_listings',
            'cmz_category_products', 'cmz_attribute_index', 'cmz_storefront_products',
            'cmz_prices', 'cmz_stock_items', 'cmz_stock_item_links', 'cmz_stock_levels',
        ] as $table) {
            $db->statement("vacuum analyze {$table}");
        }

        $elapsed = round(microtime(true) - $started, 2);
        fwrite(STDOUT, "[bench] seed completed in {$elapsed}s\n");

        return self::loadContext($config, $db, $elapsed);
    }

    private static function hasExistingSeed(Connection $db, int $expectedProducts): bool
    {
        try {
            $row = $db->selectOne('select count(*) as c from cmz_products');
            $rawCount = is_object($row) ? (get_object_vars($row)['c'] ?? null) : null;
            $count = is_numeric($rawCount) ? (int) $rawCount : 0;

            return $count >= $expectedProducts;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function loadContext(BenchConfig $config, Connection $db, float $seedSeconds): BenchContext
    {
        $n = $config->products;
        $vpp = $config->variantsPerProduct;
        $sampleCount = min(100, $n);
        $suffixes = ['alpha', 'bravo', 'cobalt', 'delta', 'ember', 'frost', 'graphite', 'hazel'];

        $productIds = [];
        $variantIds = [];
        $stockItemIds = [];
        $handles = [];
        $step = max(1, intdiv($n, $sampleCount));

        for ($i = 0; $i < $sampleCount; $i++) {
            $g = min($n, ($i * $step) + 1);
            $v = (($g - 1) * $vpp) + 1;
            $productIds[] = sprintf('01950001-%04x-7000-9000-%012x', intdiv($g, 65536), $g);
            $variantIds[] = sprintf('01950002-%04x-7000-9100-%012x', intdiv($v, 65536), $v);
            $stockItemIds[] = sprintf('01950004-%04x-7000-9300-%012x', intdiv($v, 65536), $v);
            $handles[] = sprintf('prod-%07d-%s', $g, $suffixes[$g % 8]);
        }

        $deepG = max(1, intdiv($n * 9, 10));
        $deepHandleCursor = sprintf('prod-%07d-%s', $deepG, $suffixes[$deepG % 8]);

        $categoryIds = [];
        for ($c = 1; $c <= $config->categories; $c++) {
            $categoryIds[] = sprintf('01950000-0000-7000-8300-%012x', $c);
        }

        $counts = [
            'products' => self::tableCount($db, 'cmz_products'),
            'variants' => self::tableCount($db, 'cmz_variants'),
            'listings' => self::tableCount($db, 'cmz_listings'),
            'attribute_index' => self::tableCount($db, 'cmz_attribute_index'),
            'storefront_products' => self::tableCount($db, 'cmz_storefront_products'),
            'prices' => self::tableCount($db, 'cmz_prices'),
            'stock_items' => self::tableCount($db, 'cmz_stock_items'),
            'stock_levels' => self::tableCount($db, 'cmz_stock_levels'),
            'categories' => self::tableCount($db, 'cmz_categories'),
            'seed_seconds' => $seedSeconds,
        ];

        return new BenchContext(
            config: $config,
            connection: $db,
            storeId: new StoreId('01950000-0000-7000-8000-000000000001'),
            channelId: new ChannelId('01950000-0000-7000-8000-000000000002'),
            productTypeId: new ProductTypeId('01950000-0000-7000-8000-000000000003'),
            priceListId: new PriceListId('01950000-0000-7000-8000-000000000005'),
            locationId: new LocationId('01950000-0000-7000-8000-000000000004'),
            colorOptionId: '01950000-0000-7000-8000-000000000010',
            materialAttrId: '01950000-0000-7000-8000-000000000011',
            weightAttrId: '01950000-0000-7000-8000-000000000012',
            featuredAttrId: '01950000-0000-7000-8000-000000000013',
            deepHandleCursor: $deepHandleCursor,
            productIds: $productIds,
            variantIds: $variantIds,
            productHandles: $handles,
            categoryIds: $categoryIds,
            stockItemIds: $stockItemIds,
            dataset: $counts,
        );
    }

    private static function tableCount(Connection $db, string $table): int
    {
        $row = $db->selectOne('select reltuples::bigint as approx from pg_class where relname = ?', [$table]);
        $rawApprox = is_object($row) ? (get_object_vars($row)['approx'] ?? null) : null;
        $approx = is_numeric($rawApprox) ? (int) $rawApprox : -1;

        if ($approx >= 100_000) {
            return $approx;
        }

        $exact = $db->selectOne("select count(*) as c from {$table}");
        $rawExact = is_object($exact) ? (get_object_vars($exact)['c'] ?? null) : null;

        return is_numeric($rawExact) ? (int) $rawExact : 0;
    }
}
