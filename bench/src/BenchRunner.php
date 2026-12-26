<?php

declare(strict_types=1);

namespace Commerz\Bench;

use Throwable;

/**
 * Shared measurement loop with warmup, repeated runs, CV stability calculation, and RSS tracking.
 */
final class BenchRunner
{
    /**
     * @param  callable(int): void  $operationFn  receives 0-based iteration index
     * @return array{
     *     profile: string,
     *     operation: string,
     *     iterations: int,
     *     workers: int,
     *     p50_ms: float,
     *     p95_ms: float,
     *     p99_ms: float,
     *     mean_ms: float,
     *     ops_per_sec: float,
     *     sql_per_op: float,
     *     peak_rss_mib: float,
     *     cv_pct: float,
     *     errors: int,
     *     stable: bool,
     * }
     */
    public static function measure(
        BenchConfig $config,
        QueryCounter $counter,
        string $profile,
        string $operation,
        callable $operationFn,
        ?int $iterations = null,
    ): array {
        $iters = $iterations ?? $config->iterations;

        for ($w = 0; $w < $config->warmup; $w++) {
            $operationFn($w);
        }

        $repP50 = [];
        $repP95 = [];
        $repP99 = [];
        $repMean = [];
        $repOps = [];
        $repSql = [];
        $errors = 0;

        for ($rep = 0; $rep < $config->repetitions; $rep++) {
            $samplesMs = [];
            $totalSql = 0;
            $wallStart = hrtime(true);

            for ($i = 0; $i < $iters; $i++) {
                $counter->reset();
                $t0 = hrtime(true);

                try {
                    $operationFn($i);
                } catch (Throwable) {
                    $errors++;
                }

                $elapsedMs = (hrtime(true) - $t0) / 1_000_000.0;
                $samplesMs[] = $elapsedMs;
                $totalSql += $counter->count();
            }

            $wallSeconds = max(0.000001, (hrtime(true) - $wallStart) / 1_000_000_000.0);
            $repP50[] = Stats::percentile($samplesMs, 50.0);
            $repP95[] = Stats::percentile($samplesMs, 95.0);
            $repP99[] = Stats::percentile($samplesMs, 99.0);
            $repMean[] = Stats::mean($samplesMs);
            $repOps[] = round($iters / $wallSeconds, 2);
            $repSql[] = round($totalSql / max(1, $iters), 2);
        }

        $cvPct = Stats::cvPercent($repP95);

        return [
            'profile' => $profile,
            'operation' => $operation,
            'iterations' => $iters,
            'workers' => 1,
            'p50_ms' => Stats::median($repP50),
            'p95_ms' => Stats::median($repP95),
            'p99_ms' => Stats::median($repP99),
            'mean_ms' => Stats::median($repMean),
            'ops_per_sec' => Stats::median($repOps),
            'sql_per_op' => Stats::median($repSql),
            'peak_rss_mib' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
            'cv_pct' => $cvPct,
            'errors' => $errors,
            'stable' => $config->repetitions < 2 || $cvPct <= 10.0,
        ];
    }

    /**
     * Measures concurrent workers via `pcntl_fork` against the real committed PostgreSQL database.
     *
     * @param  callable(int, int): bool  $workerFn  receives (workerIndex, iterationIndex), returns true on success
     * @param  callable(): void  $beforeFork
     * @param  callable(): void  $afterFork
     * @return array{
     *     profile: string,
     *     operation: string,
     *     iterations: int,
     *     workers: int,
     *     p50_ms: float,
     *     p95_ms: float,
     *     p99_ms: float,
     *     mean_ms: float,
     *     ops_per_sec: float,
     *     sql_per_op: float,
     *     peak_rss_mib: float,
     *     cv_pct: float,
     *     errors: int,
     *     stable: bool,
     * }
     */
    public static function measureConcurrent(
        string $profile,
        string $operation,
        int $workers,
        int $iterationsPerWorker,
        callable $workerFn,
        callable $beforeFork,
        callable $afterFork,
    ): array {
        $tmpDir = sys_get_temp_dir().'/commerz_bench_w_'.getmypid().'_'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0o775, true);

        $beforeFork();
        $pids = [];
        $wallStart = hrtime(true);

        for ($w = 0; $w < $workers; $w++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new \RuntimeException('pcntl_fork failed.');
            }

            if ($pid === 0) {
                $afterFork();
                $samples = [];
                $errors = 0;

                for ($i = 0; $i < $iterationsPerWorker; $i++) {
                    $t0 = hrtime(true);

                    try {
                        if (! $workerFn($w, $i)) {
                            $errors++;
                        }
                    } catch (Throwable $e) {
                        if ($errors === 0) {
                            $class = $e::class;
                            fwrite(STDERR, "[bench:{$profile}:{$operation}:w{$w}] {$class}: {$e->getMessage()}\n");
                        }
                        $errors++;
                    }

                    $samples[] = (hrtime(true) - $t0) / 1_000_000.0;
                }

                file_put_contents("{$tmpDir}/w{$w}.json", json_encode([
                    'samples' => $samples,
                    'errors' => $errors,
                    'rss' => memory_get_peak_usage(true) / (1024 * 1024),
                ], JSON_THROW_ON_ERROR));
                exit(0);
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $wallSeconds = max(0.000001, (hrtime(true) - $wallStart) / 1_000_000_000.0);
        $afterFork();

        $allSamples = [];
        $totalErrors = 0;
        $maxRss = 0.0;

        for ($w = 0; $w < $workers; $w++) {
            $file = "{$tmpDir}/w{$w}.json";
            if (is_file($file)) {
                $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                if (is_array($data)) {
                    foreach (is_array($data['samples'] ?? null) ? $data['samples'] : [] as $s) {
                        if (is_numeric($s)) {
                            $allSamples[] = (float) $s;
                        }
                    }
                    $totalErrors += is_int($data['errors'] ?? null) ? $data['errors'] : 0;
                    $maxRss = max($maxRss, is_numeric($data['rss'] ?? null) ? (float) $data['rss'] : 0.0);
                }
                @unlink($file);
            }
        }
        @rmdir($tmpDir);

        $totalOps = $workers * $iterationsPerWorker;

        return [
            'profile' => $profile,
            'operation' => $operation,
            'iterations' => $totalOps,
            'workers' => $workers,
            'p50_ms' => Stats::percentile($allSamples, 50.0),
            'p95_ms' => Stats::percentile($allSamples, 95.0),
            'p99_ms' => Stats::percentile($allSamples, 99.0),
            'mean_ms' => Stats::mean($allSamples),
            'ops_per_sec' => round($totalOps / $wallSeconds, 2),
            'sql_per_op' => 0.0,
            'peak_rss_mib' => round($maxRss, 2),
            'cv_pct' => 0.0,
            'errors' => $totalErrors,
            'stable' => true,
        ];
    }
}
