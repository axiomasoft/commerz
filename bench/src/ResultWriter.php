<?php

declare(strict_types=1);

namespace Commerz\Bench;

use RuntimeException;

/**
 * Writes structured JSON (result.v1.json) and Markdown summary tables for benchmark runs.
 */
final class ResultWriter
{
    /**
     * @param  array<string, mixed>  $report
     * @return array{json: string, markdown: string}
     */
    public static function write(array $report, string $outputDir, string $basename): array
    {
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0o775, true) && ! is_dir($outputDir)) {
            throw new RuntimeException("Unable to create benchmark output directory: {$outputDir}");
        }

        $jsonPath = rtrim($outputDir, '/')."/{$basename}.json";
        $mdPath = rtrim($outputDir, '/')."/{$basename}.md";

        file_put_contents($jsonPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        file_put_contents($mdPath, self::renderMarkdown($report));

        return ['json' => $jsonPath, 'markdown' => $mdPath];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public static function renderMarkdown(array $report): string
    {
        $tier = is_string($report['tier'] ?? null) ? $report['tier'] : 'unknown';
        $driver = is_string($report['driver'] ?? null) ? $report['driver'] : 'unknown';
        $env = is_array($report['environment'] ?? null) ? $report['environment'] : [];
        $dataset = is_array($report['dataset'] ?? null) ? $report['dataset'] : [];
        $ops = is_array($report['operations'] ?? null) ? $report['operations'] : [];
        $explains = is_array($report['explain_checks'] ?? null) ? $report['explain_checks'] : [];
        $checks = is_array($report['correctness_checks'] ?? null) ? $report['correctness_checks'] : [];
        $errors = is_int($report['errors'] ?? null) ? $report['errors'] : 0;

        $lines = [
            "# Commerz Load Benchmark — `{$tier}` ({$driver})",
            '',
            '- **PHP:** '.(is_string($env['php_version'] ?? null) ? $env['php_version'] : '?').' (OPcache CLI: '.(($env['opcache_cli'] ?? false) === true ? 'on' : 'off').')',
            '- **Database:** '.(is_string($env['db_version'] ?? null) ? $env['db_version'] : '?'),
            '- **Host ID:** `'.(is_string($env['host_id'] ?? null) ? $env['host_id'] : '?').'` ('.(is_int($env['cpus'] ?? null) ? (string) $env['cpus'] : '?').' CPUs)',
            '- **Errors:** '.$errors,
            '',
            '## Dataset',
            '',
            '| Table / Metric | Count |',
            '|---|---:|',
        ];

        foreach ($dataset as $k => $v) {
            if (is_int($v) || is_float($v)) {
                $lines[] = "| `{$k}` | ".(is_float($v) ? number_format($v, 2) : number_format($v)).' |';
            }
        }

        $lines[] = '';
        $lines[] = '## Operations';
        $lines[] = '';
        $lines[] = '| Profile | Operation | W | p50 (ms) | p95 (ms) | p99 (ms) | ops/s | SQL/op | RSS (MiB) | Stable |';
        $lines[] = '|---|---|---:|---:|---:|---:|---:|---:|---:|---|';

        foreach ($ops as $op) {
            if (! is_array($op)) {
                continue;
            }
            $stable = ($op['stable'] ?? false) === true ? 'yes' : 'no';
            $lines[] = sprintf(
                '| `%s` | `%s` | %d | %.2f | %.2f | %.2f | %.1f | %.2f | %.1f | %s |',
                is_string($op['profile'] ?? null) ? $op['profile'] : '',
                is_string($op['operation'] ?? null) ? $op['operation'] : '',
                is_int($op['workers'] ?? null) ? $op['workers'] : 1,
                is_numeric($op['p50_ms'] ?? null) ? (float) $op['p50_ms'] : 0.0,
                is_numeric($op['p95_ms'] ?? null) ? (float) $op['p95_ms'] : 0.0,
                is_numeric($op['p99_ms'] ?? null) ? (float) $op['p99_ms'] : 0.0,
                is_numeric($op['ops_per_sec'] ?? null) ? (float) $op['ops_per_sec'] : 0.0,
                is_numeric($op['sql_per_op'] ?? null) ? (float) $op['sql_per_op'] : 0.0,
                is_numeric($op['peak_rss_mib'] ?? null) ? (float) $op['peak_rss_mib'] : 0.0,
                $stable,
            );
        }

        if ($explains !== []) {
            $lines[] = '';
            $lines[] = '## EXPLAIN (ANALYZE, BUFFERS)';
            $lines[] = '';
            $lines[] = '| Query | Exec (ms) | Plan (ms) | Pass | Detail |';
            $lines[] = '|---|---:|---:|---|---|';

            foreach ($explains as $exp) {
                if (! is_array($exp)) {
                    continue;
                }
                $pass = ($exp['passed'] ?? false) === true ? 'PASS' : 'FAIL';
                $lines[] = sprintf(
                    '| `%s` | %.2f | %.2f | %s | %s |',
                    is_string($exp['name'] ?? null) ? $exp['name'] : '',
                    is_numeric($exp['execution_ms'] ?? null) ? (float) $exp['execution_ms'] : 0.0,
                    is_numeric($exp['planning_ms'] ?? null) ? (float) $exp['planning_ms'] : 0.0,
                    $pass,
                    is_string($exp['detail'] ?? null) ? $exp['detail'] : '',
                );
            }
        }

        if ($checks !== []) {
            $lines[] = '';
            $lines[] = '## Correctness checks';
            $lines[] = '';
            $lines[] = '| Profile | Check | Pass | Detail |';
            $lines[] = '|---|---|---|---|';

            foreach ($checks as $check) {
                if (! is_array($check)) {
                    continue;
                }
                $pass = ($check['passed'] ?? false) === true ? 'PASS' : 'FAIL';
                $lines[] = sprintf(
                    '| `%s` | `%s` | %s | %s |',
                    is_string($check['profile'] ?? null) ? $check['profile'] : '',
                    is_string($check['name'] ?? null) ? $check['name'] : '',
                    $pass,
                    is_string($check['detail'] ?? null) ? $check['detail'] : '',
                );
            }
        }

        return implode("\n", $lines)."\n";
    }
}
