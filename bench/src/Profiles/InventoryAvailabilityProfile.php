<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\ExplainVerifier;
use Commerz\Bench\QueryCounter;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\Stock\Data\ListStockLevels;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Data\AvailabilityLine;
use Commerz\Ports\Stock\Data\CheckAvailability;

/**
 * Benchmarks lock-free stock availability checks (50 sellables) and keyset stock-level pagination over 1M+ rows.
 */
final class InventoryAvailabilityProfile implements BenchProfile
{
    public function id(): string
    {
        return 'inventory-availability';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $availability = app(StockAvailability::class);
        $lines50 = array_map(
            static fn (string $id): AvailabilityLine => new AvailabilityLine(SellableRef::of('variant', $id), 1),
            array_slice($context->variantIds, 0, min(50, count($context->variantIds))),
        );
        $channel = $context->channelId;
        $location = $context->locationId;

        $checkedCount = 0;
        $levelsCount = 0;

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'availability_50', function () use ($availability, $channel, $lines50, &$checkedCount): void {
                $answer = $availability->check(new CheckAvailability($channel, $lines50));
                $checkedCount = count($answer->lines);
            }),
            BenchRunner::measure($context->config, $counter, $this->id(), 'stock_levels_page', function () use ($location, &$levelsCount): void {
                $page = Inventory::stock()->list(new ListStockLevels(location: $location, first: 50));
                $levelsCount = count($page->items);
            }),
        ];

        $explains = [];
        if ($context->config->runExplain && $context->config->driver === 'pgsql') {
            $explains[] = ExplainVerifier::verify(
                $context->connection,
                'stock_levels_by_location_page',
                'select * from cmz_stock_levels where location_id = ?::uuid order by id asc limit 51',
                [$location->value],
                ['cmz_stock_levels'],
            );
        }

        return [
            'operations' => $ops,
            'explain_checks' => $explains,
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'availability_and_levels',
                    'passed' => $checkedCount === count($lines50) && $levelsCount > 0,
                    'detail' => "checked={$checkedCount}, levels={$levelsCount}",
                ],
            ],
        ];
    }
}
