<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\ExplainVerifier;
use Commerz\Bench\QueryCounter;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Money\Currency;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\Prices\Data\ListPrices;

/**
 * Benchmarks batch price resolution (20-item cart, 50-item listing) and keyset pagination over 1M+ prices.
 */
final class PricingResolutionProfile implements BenchProfile
{
    public function id(): string
    {
        return 'pricing-resolution';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $ctx = CommerceContext::for($context->channelId, Currency::of('RUB'), 'en');
        $requests20 = array_map(
            static fn (string $id): ResolvePrice => new ResolvePrice(SellableRef::of('variant', $id), 1),
            array_slice($context->variantIds, 0, min(20, count($context->variantIds))),
        );
        $requests50 = array_map(
            static fn (string $id): ResolvePrice => new ResolvePrice(SellableRef::of('variant', $id), 1),
            array_slice($context->variantIds, 0, min(50, count($context->variantIds))),
        );

        $resolvedCount = 0;
        $listCount = 0;

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'resolve_many_20', static function () use ($requests20, $ctx): void {
                Pricing::prices()->resolveMany($requests20, $ctx);
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'resolve_many_50', function () use ($requests50, $ctx, &$resolvedCount): void {
                $resolvedCount = count(Pricing::prices()->resolveMany($requests50, $ctx));
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'prices_list_page', function () use ($context, &$listCount): void {
                $listCount = count(Pricing::prices()->list(new ListPrices($context->priceListId, first: 50))->items);
            }),
        ];

        $explains = [];
        if ($context->config->runExplain && $context->config->driver === 'pgsql') {
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'prices_list_page',
                'select * from cmz_prices where price_list_id = ?::uuid order by sellable_ref asc, id asc limit 51',
                [$context->priceListId->value],
                ['cmz_prices'],
            );
            $refs = array_slice($context->variantIds, 0, min(50, count($context->variantIds)));
            $placeholders = implode(', ', array_fill(0, count($refs), '?'));
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'prices_resolve_many_50',
                "select id, sellable_ref, amount_minor from cmz_prices where price_list_id = ?::uuid and sellable_ref in ({$placeholders})",
                [$context->priceListId->value, ...array_map(static fn (string $id): string => 'variant:'.$id, $refs)],
                ['cmz_prices'],
            );
        }

        return [
            'operations' => $ops,
            'explain_checks' => $explains,
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'resolved_all_50',
                    'passed' => $resolvedCount === count($requests50) && $listCount === min(50, $context->config->products * $context->config->variantsPerProduct),
                    'detail' => "resolved={$resolvedCount}, listCount={$listCount}",
                ],
            ],
        ];
    }
}
