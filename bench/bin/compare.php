#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Compares two benchmark result JSON files produced on the same host and tier.
 * Flags stable p95 regressions (>20% and >1ms) or throughput drops (>20%).
 */
$args = $_SERVER['argv'] ?? [];
if (! is_array($args) || count($args) < 3) {
    fwrite(STDERR, "Usage: php bench/bin/compare.php BASE.json HEAD.json\n");
    exit(2);
}

$baseFile = is_string($args[1]) ? $args[1] : '';
$headFile = is_string($args[2]) ? $args[2] : '';

if (! is_file($baseFile) || ! is_file($headFile)) {
    fwrite(STDERR, "Both baseline and candidate JSON files must exist.\n");
    exit(2);
}

/** @var array<string, mixed> $base */
$base = json_decode((string) file_get_contents($baseFile), true, flags: JSON_THROW_ON_ERROR);
/** @var array<string, mixed> $head */
$head = json_decode((string) file_get_contents($headFile), true, flags: JSON_THROW_ON_ERROR);

$baseEnv = is_array($base['environment'] ?? null) ? $base['environment'] : [];
$headEnv = is_array($head['environment'] ?? null) ? $head['environment'] : [];

if (($baseEnv['host_id'] ?? null) !== ($headEnv['host_id'] ?? null)) {
    fwrite(STDERR, "Refusing comparison across different host_id values.\n");
    exit(2);
}

if (($base['tier'] ?? null) !== ($head['tier'] ?? null) || ($base['driver'] ?? null) !== ($head['driver'] ?? null)) {
    fwrite(STDERR, "Refusing comparison across different tier or driver.\n");
    exit(2);
}

$indexOps = static function (array $report): array {
    $map = [];
    foreach (is_array($report['operations'] ?? null) ? $report['operations'] : [] as $op) {
        if (! is_array($op)) {
            continue;
        }
        $key = sprintf(
            '%s:%s:w%d',
            is_string($op['profile'] ?? null) ? $op['profile'] : '',
            is_string($op['operation'] ?? null) ? $op['operation'] : '',
            is_int($op['workers'] ?? null) ? $op['workers'] : 1,
        );
        $map[$key] = $op;
    }

    return $map;
};

$baseOps = $indexOps($base);
$headOps = $indexOps($head);
$regressions = [];

foreach ($headOps as $key => $headOp) {
    if (! isset($baseOps[$key]) || ($headOp['stable'] ?? false) !== true || ($baseOps[$key]['stable'] ?? false) !== true) {
        continue;
    }

    $baseOp = $baseOps[$key];
    $baseP95 = is_numeric($baseOp['p95_ms'] ?? null) ? (float) $baseOp['p95_ms'] : 0.0;
    $headP95 = is_numeric($headOp['p95_ms'] ?? null) ? (float) $headOp['p95_ms'] : 0.0;
    $baseOpsSec = is_numeric($baseOp['ops_per_sec'] ?? null) ? (float) $baseOp['ops_per_sec'] : 0.0;
    $headOpsSec = is_numeric($headOp['ops_per_sec'] ?? null) ? (float) $headOp['ops_per_sec'] : 0.0;

    if ($baseP95 > 0.0 && $headP95 > $baseP95 * 1.2 && ($headP95 - $baseP95) > 1.0) {
        $regressions[] = sprintf('%s p95 regressed: %.2fms -> %.2fms', $key, $baseP95, $headP95);
    }
    if ($baseOpsSec > 0.0 && $headOpsSec < $baseOpsSec * 0.8) {
        $regressions[] = sprintf('%s throughput dropped: %.1f/s -> %.1f/s', $key, $baseOpsSec, $headOpsSec);
    }
}

if ($regressions !== []) {
    fwrite(STDERR, "Benchmark regressions detected:\n");
    foreach ($regressions as $line) {
        fwrite(STDERR, "  - {$line}\n");
    }
    exit(1);
}

fwrite(STDOUT, "No benchmark regressions detected.\n");
