<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\QueryCounter;
use Commerz\Outbox\Internal\OutboxRelay;

/**
 * Benchmarks batched `OutboxRelay::relay()` delivery throughput with our single-UPDATE batch acknowledgement.
 */
final class OutboxRelayProfile implements BenchProfile
{
    public function id(): string
    {
        return 'outbox-relay';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $batchSize = $context->config->tier === 'smoke' ? 100 : 500;
        $db = $context->connection;

        // Seed deterministic pending outbox events.
        $db->statement(<<<SQL
            insert into cmz_outbox_messages (event_id, type, version, aggregate_ref, payload, occurred_at, available_at, attempts)
            select
                ('01950099-0000-7000-9900-' || lpad(to_hex(g), 12, '0'))::uuid,
                'bench.ping',
                1,
                'bench:' || g,
                jsonb_build_object('seq', g),
                now(),
                now() - interval '1 second',
                0
            from generate_series(1, {$batchSize}) g
            on conflict (event_id) do update set delivered_at = null, available_at = now() - interval '1 second', attempts = 0
            SQL);

        $relay = app(OutboxRelay::class);
        $deliveredTotal = 0;

        $ops = [
            BenchRunner::measure($context->config, $counter, $this->id(), 'relay_batch', function () use ($relay, $batchSize, &$deliveredTotal): void {
                $report = $relay->relay($batchSize);
                $deliveredTotal += $report->delivered;
            }, iterations: 1),
        ];

        return [
            'operations' => $ops,
            'explain_checks' => [],
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'relay_delivered_all',
                    'passed' => $deliveredTotal >= $batchSize,
                    'detail' => "delivered={$deliveredTotal}, batch={$batchSize}",
                ],
            ],
        ];
    }
}
