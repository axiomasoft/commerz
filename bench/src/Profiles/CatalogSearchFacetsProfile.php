<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\ExplainVerifier;
use Commerz\Bench\QueryCounter;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\AttributeFilter;
use Commerz\Catalog\Products\Data\VariantFilter;
use Commerz\Catalog\Search\Data\CatalogSearchQuery;
use Commerz\Catalog\Search\Enums\SearchSort;

/**
 * Benchmarks PostgreSQL search, trigram rare-term lookup, newest sort, attribute range filtering, and disjunctive facets.
 */
final class CatalogSearchFacetsProfile implements BenchProfile
{
    public function id(): string
    {
        return 'catalog-search-facets';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $rareTotal = 0;
        $newestCount = 0;
        $facetBlue = 0;
        $iters = max(5, intdiv($context->config->iterations, 2));

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'search_term_rare', function () use (&$rareTotal): void {
                $result = Catalog::search()->search(new CatalogSearchQuery(
                    term: 'rareneedle',
                    sort: SearchSort::HandleAsc,
                    first: 24,
                ));
                $rareTotal = $result->total;
            }, iterations: $iters),
            BenchRunner::measure($context->config, $counter, $this->id(), 'search_newest_page', function () use ($context, &$newestCount): void {
                $result = Catalog::search()->search(new CatalogSearchQuery(
                    channel: $context->channelId,
                    sort: SearchSort::Newest,
                    first: 24,
                ));
                $newestCount = count($result->items());
            }, iterations: $iters),
            BenchRunner::measure($context->config, $counter, $this->id(), 'search_attr_range_featured', static function (): void {
                Catalog::search()->search(new CatalogSearchQuery(
                    filters: [
                        AttributeFilter::equals('featured', true),
                        AttributeFilter::between('gram_weight', 200, 400),
                    ],
                    sort: SearchSort::HandleAsc,
                    first: 24,
                ));
            }, iterations: max(3, intdiv($iters, 2))),
            BenchRunner::measure($context->config, $counter, $this->id(), 'search_term_facets', function () use (&$facetBlue): void {
                $result = Catalog::search()->search(new CatalogSearchQuery(
                    term: 'rareneedle',
                    filters: [VariantFilter::axes(['color' => 'red'])],
                    facets: ['color', 'material'],
                    sort: SearchSort::HandleAsc,
                    first: 24,
                ));
                $facetBlue = $result->facet('color')?->countFor('blue') ?? 0;
            }, iterations: max(3, intdiv($iters, 2))),
        ];

        $explains = [];
        if ($context->config->runExplain && $context->config->driver === 'pgsql') {
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'search_term_trgm_union',
                <<<'SQL'
                select p.id, p.handle from cmz_products p
                where p.status <> 'archived'
                  and p.id in (
                    select tp.id from cmz_products tp where tp.search_text ilike ? escape '\'
                    union select sv.product_id from cmz_variants sv where sv.status = 'active' and sv.sku ilike ? escape '\'
                    union select si.product_id from cmz_attribute_index si where si.term is not null and si.term ilike ? escape '\'
                  )
                order by p.handle asc, p.id asc
                limit 25
                SQL,
                ['%rareneedle%', '%rareneedle%', '%rareneedle%'],
                ['cmz_products', 'cmz_variants', 'cmz_attribute_index'],
            );
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'search_newest_page',
                "select p.id from cmz_products p where p.status = 'active' order by p.created_at desc, p.id desc limit 25",
                [],
                ['cmz_products'],
            );
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'search_attr_featured_lookup',
                'select product_id from cmz_attribute_index where attribute_id = ?::uuid and flag = true limit 25',
                [$context->featuredAttrId],
                ['cmz_attribute_index'],
            );
        }

        return [
            'operations' => $ops,
            'explain_checks' => $explains,
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'rare_term_matches',
                    'passed' => $rareTotal >= max(1, intdiv($context->config->products, 1000)) || $context->config->products < 1000,
                    'detail' => "rareTotal={$rareTotal}, newestCount={$newestCount}",
                ],
                [
                    'profile' => $this->id(),
                    'name' => 'disjunctive_facet_nonzero',
                    'passed' => $context->config->products < 5000 || $facetBlue > 0,
                    'detail' => "color=blue count={$facetBlue}",
                ],
            ],
        ];
    }
}
