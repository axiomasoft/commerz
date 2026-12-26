<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\ExplainVerifier;
use Commerz\Bench\QueryCounter;
use Commerz\Catalog\Products\Data\ProductId;
use Commerz\Catalog\Projection\Contracts\StorefrontProjection;
use Commerz\Catalog\Projection\Data\ListStorefrontProducts;
use Commerz\Pagination\Cursor;

/**
 * Benchmarks storefront projection handle lookups, filtered keyset lists, and single-product rebuilds.
 */
final class StorefrontProjectionProfile implements BenchProfile
{
    public function id(): string
    {
        return 'storefront-projection';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $projection = app(StorefrontProjection::class);
        $channel = $context->channelId;
        $handles = $context->productHandles;
        $productIds = $context->productIds;
        $deepCursor = Cursor::after($productIds[max(0, count($productIds) - 10)]);

        $foundHandle = false;
        $listCount = 0;

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'find_by_handle', function (int $i) use ($projection, $channel, $handles, &$foundHandle): void {
                $handle = $handles[$i % count($handles)];
                $view = $projection->findByHandle($channel, 'en', $handle);
                $foundHandle = $view !== null && $view->handle === $handle;
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'list_instock_price', function () use ($projection, $channel, &$listCount): void {
                $page = $projection->list(new ListStorefrontProducts(
                    channel: $channel,
                    locale: 'en',
                    inStock: true,
                    minPriceMinor: 10100,
                    maxPriceMinor: 200000,
                    first: 24,
                ));
                $listCount = count($page->items);
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'list_deep_cursor', static function () use ($projection, $channel, $deepCursor): void {
                $projection->list(new ListStorefrontProducts(
                    channel: $channel,
                    locale: 'en',
                    first: 24,
                    after: $deepCursor,
                ));
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'project_product', static function (int $i) use ($projection, $channel, $productIds): void {
                $projection->projectProduct(new ProductId($productIds[$i % count($productIds)]), $channel);
            }, iterations: max(5, intdiv($context->config->iterations, 2))),
        ];

        $explains = [];
        if ($context->config->runExplain && $context->config->driver === 'pgsql') {
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'storefront_find_by_handle',
                "select * from cmz_storefront_products where channel_id = ?::uuid and locale = 'en' and (snapshot ->> 'handle') = ? limit 1",
                [$channel->value, $handles[0]],
                ['cmz_storefront_products'],
            );
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'storefront_list_instock_price',
                "select * from cmz_storefront_products where channel_id = ?::uuid and locale = 'en' and in_stock = true and price_max_minor >= 20000 and price_min_minor <= 200000 order by product_id asc limit 25",
                [$channel->value],
                ['cmz_storefront_products'],
            );
        }

        return [
            'operations' => $ops,
            'explain_checks' => $explains,
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'handle_and_list',
                    'passed' => $foundHandle && $listCount > 0,
                    'detail' => 'foundHandle='.($foundHandle ? 'true' : 'false').", listCount={$listCount}",
                ],
            ],
        ];
    }
}
