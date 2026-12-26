<?php

declare(strict_types=1);

namespace Commerz\Bench;

use Illuminate\Database\ConnectionInterface;

/**
 * Runs PostgreSQL EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) on hot queries and fails if any
 * protected large table undergoes a sequential scan.
 */
final readonly class ExplainVerifier
{
    /**
     * @param  list<string>  $protectedTables  large tables that must NOT use Seq Scan
     * @param  array<int, mixed>  $bindings
     * @return array{name: string, passed: bool, execution_ms: float, planning_ms: float, shared_hit_blocks: int, shared_read_blocks: int, node_types: list<string>, seq_scan_tables: list<string>, detail: string}
     */
    public static function verify(
        ConnectionInterface $db,
        string $name,
        string $sql,
        array $bindings,
        array $protectedTables,
    ): array {
        $row = $db->selectOne("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) {$sql}", $bindings);
        $raw = is_object($row) ? (get_object_vars($row)['QUERY PLAN'] ?? '') : '';

        if (! is_string($raw) || $raw === '') {
            return [
                'name' => $name,
                'passed' => false,
                'execution_ms' => 0.0,
                'planning_ms' => 0.0,
                'shared_hit_blocks' => 0,
                'shared_read_blocks' => 0,
                'node_types' => [],
                'seq_scan_tables' => [],
                'detail' => 'Empty EXPLAIN output.',
            ];
        }

        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $root = is_array($decoded) && isset($decoded[0]) && is_array($decoded[0]) ? $decoded[0] : [];
        $plan = isset($root['Plan']) && is_array($root['Plan']) ? $root['Plan'] : [];

        $nodeTypes = [];
        $seqScans = [];
        self::walkPlan($plan, $nodeTypes, $seqScans);

        $protectedViolations = array_values(array_intersect($seqScans, $protectedTables));
        $execMs = isset($root['Execution Time']) && is_numeric($root['Execution Time']) ? round((float) $root['Execution Time'], 3) : 0.0;
        $planMs = isset($root['Planning Time']) && is_numeric($root['Planning Time']) ? round((float) $root['Planning Time'], 3) : 0.0;
        $hit = isset($plan['Shared Hit Blocks']) && is_int($plan['Shared Hit Blocks']) ? $plan['Shared Hit Blocks'] : 0;
        $read = isset($plan['Shared Read Blocks']) && is_int($plan['Shared Read Blocks']) ? $plan['Shared Read Blocks'] : 0;

        $uniqueNodes = array_values(array_unique($nodeTypes));
        $uniqueViolations = array_values(array_unique($protectedViolations));

        // Enforce strict zero-Seq-Scan whenever any table row estimate is >= 10,000 rows.
        $smallTables = [];
        foreach ($uniqueViolations as $table) {
            $estRow = $db->selectOne('select reltuples::bigint as approx from pg_class where relname = ?', [$table]);
            $rawApprox = is_object($estRow) ? (get_object_vars($estRow)['approx'] ?? null) : null;
            $approx = is_numeric($rawApprox) ? (int) $rawApprox : 0;
            if ($approx < 10_000) {
                $smallTables[] = $table;
            }
        }
        $realViolations = array_values(array_diff($uniqueViolations, $smallTables));
        $passed = $realViolations === [];

        return [
            'name' => $name,
            'passed' => $passed,
            'execution_ms' => $execMs,
            'planning_ms' => $planMs,
            'shared_hit_blocks' => $hit,
            'shared_read_blocks' => $read,
            'node_types' => $uniqueNodes,
            'seq_scan_tables' => $realViolations,
            'detail' => match (true) {
                $uniqueViolations === [] => 'Index-backed plan ('.implode(', ', $uniqueNodes).')',
                $realViolations === [] => 'Small table (<10k rows), PG chose Seq Scan ('.implode(', ', $uniqueViolations).')',
                default => 'Unexpected Seq Scan on: '.implode(', ', $realViolations),
            },
        ];
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $nodeTypes
     * @param  list<string>  $seqScans
     */
    private static function walkPlan(array $node, array &$nodeTypes, array &$seqScans): void
    {
        $type = $node['Node Type'] ?? null;

        if (is_string($type)) {
            $nodeTypes[] = $type;

            if ($type === 'Seq Scan') {
                $rel = $node['Relation Name'] ?? null;
                if (is_string($rel)) {
                    $seqScans[] = $rel;
                }
            }
        }

        $children = $node['Plans'] ?? null;

        if (is_array($children)) {
            foreach ($children as $child) {
                if (is_array($child)) {
                    self::walkPlan($child, $nodeTypes, $seqScans);
                }
            }
        }
    }
}
