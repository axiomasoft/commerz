<?php

declare(strict_types=1);

namespace Commerz\Bench;

/**
 * Contract for a single load/scale benchmark profile.
 */
interface BenchProfile
{
    public function id(): string;

    /**
     * @return array{
     *     operations: list<array{
     *         profile: string,
     *         operation: string,
     *         iterations: int,
     *         workers: int,
     *         p50_ms: float,
     *         p95_ms: float,
     *         p99_ms: float,
     *         mean_ms: float,
     *         ops_per_sec: float,
     *         sql_per_op: float,
     *         peak_rss_mib: float,
     *         cv_pct: float,
     *         errors: int,
     *         stable: bool,
     *     }>,
     *     explain_checks: list<array{
     *         name: string,
     *         passed: bool,
     *         execution_ms: float,
     *         planning_ms: float,
     *         shared_hit_blocks: int,
     *         shared_read_blocks: int,
     *         node_types: list<string>,
     *         seq_scan_tables: list<string>,
     *         detail: string,
     *     }>,
     *     correctness_checks: list<array{profile: string, name: string, passed: bool, detail: string}>,
     * }
     */
    public function run(BenchContext $context, QueryCounter $counter): array;
}
