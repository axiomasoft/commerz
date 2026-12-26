<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\ExplainVerifier;
use Commerz\Bench\QueryCounter;
use Commerz\Catalog\Categories\Data\CategoryId;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\ListProducts;
use Commerz\Catalog\Products\Enums\ProductStatus;
use Commerz\Pagination\Cursor;

/**
 * Benchmarks keyset-paginated catalog browsing at first page, deep cursor (90%), channel listing, and category subtree.
 */
final class CatalogBrowseProfile implements BenchProfile
{
    public function id(): string
    {
        return 'catalog-browse';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $deepCursor = Cursor::after($context->deepHandleCursor);
        $channel = $context->channelId;
        $category = new CategoryId($context->categoryIds[0]);

        $firstPageCount = 0;
        $deepPageCount = 0;

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'products_page_first', function () use (&$firstPageCount): void {
                $page = Catalog::products()->list(new ListProducts(status: ProductStatus::Active, first: 24));
                $firstPageCount = count($page->items);
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'products_page_deep', function () use ($deepCursor, &$deepPageCount): void {
                $page = Catalog::products()->list(new ListProducts(status: ProductStatus::Active, first: 24, after: $deepCursor));
                $deepPageCount = count($page->items);
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'products_channel_first', static function () use ($channel): void {
                Catalog::products()->list(new ListProducts(channel: $channel, first: 24));
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'products_category_subtree', static function () use ($category): void {
                Catalog::products()->list(new ListProducts(category: $category, first: 24));
            }),
        ];

        $explains = [];
        if ($context->config->runExplain && $context->config->driver === 'pgsql') {
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'products_page_deep',
                'select * from cmz_products where status = ? and handle > ? order by handle asc limit 25',
                ['active', $context->deepHandleCursor],
                ['cmz_products'],
            );
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'products_channel_first',
                "select p.* from cmz_products p where p.status = 'active' and exists (select 1 from cmz_listings l where l.product_id = p.id and l.channel_id = ? and l.status = 'published') order by p.handle asc limit 25",
                [$channel->value],
                ['cmz_products', 'cmz_listings'],
            );
        }

        return [
            'operations' => $ops,
            'explain_checks' => $explains,
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'page_sizes',
                    'passed' => $firstPageCount === 24 && $deepPageCount === 24,
                    'detail' => "first={$firstPageCount}, deep={$deepPageCount}",
                ],
            ],
        ];
    }
}
