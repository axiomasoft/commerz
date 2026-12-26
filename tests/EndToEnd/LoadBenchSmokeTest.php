<?php

declare(strict_types=1);

use Commerz\Bench\BenchConfig;
use Symfony\Component\Process\Process;

it('rejects unsafe benchmark database targets and passes the smoke tier on PostgreSQL', function (): void {
    $guard = new BenchConfig(
        tier: 'smoke',
        driver: 'pgsql',
        profiles: [],
        products: 100,
        variantsPerProduct: 1,
        categories: 5,
        attributesPerProduct: 3,
        iterations: 2,
        warmup: 1,
        repetitions: 1,
        workers: [1],
        runExplain: false,
        reuseSeed: false,
        outputDir: sys_get_temp_dir(),
        dbHost: 'db.production.example.com',
        dbPort: 5432,
        dbDatabase: 'shop_prod',
        dbUsername: 'app',
        dbPassword: 'secret',
        sqlitePath: '',
    );

    expect(static fn () => $guard->assertSafeDatabase())->toThrow(RuntimeException::class);

    $badDb = new BenchConfig(
        tier: 'smoke',
        driver: 'pgsql',
        profiles: [],
        products: 100,
        variantsPerProduct: 1,
        categories: 5,
        attributesPerProduct: 3,
        iterations: 2,
        warmup: 1,
        repetitions: 1,
        workers: [1],
        runExplain: false,
        reuseSeed: false,
        outputDir: sys_get_temp_dir(),
        dbHost: '127.0.0.1',
        dbPort: 54329,
        dbDatabase: 'commerz_prod',
        dbUsername: 'commerz',
        dbPassword: 'commerz',
        sqlitePath: '',
    );

    expect(static fn () => $badDb->assertSafeDatabase())->toThrow(InvalidArgumentException::class);

    $outDir = sys_get_temp_dir().'/commerz_bench_smoke_'.bin2hex(random_bytes(4));
    $process = new Process([
        PHP_BINARY,
        '-d',
        'opcache.enable_cli=1',
        dirname(__DIR__, 2).'/bench/bin/run.php',
        '--tier=smoke',
        '--driver=pgsql',
        '--explain',
        '--out='.$outDir,
    ]);
    $process->setTimeout(180);
    $process->run();

    $jsonPath = $outDir.'/smoke-pgsql.json';
    expect($process->getExitCode())->toBe(0, $process->getOutput()."\n".$process->getErrorOutput())
        ->and(is_file($jsonPath))->toBeTrue();

    /** @var array<string, mixed> $report */
    $report = json_decode((string) file_get_contents($jsonPath), true, flags: JSON_THROW_ON_ERROR);
    expect($report['errors'] ?? null)->toBe(0)
        ->and($report['operations'] ?? null)->toBeArray()->not->toBeEmpty();

    @unlink($jsonPath);
    @unlink($outDir.'/smoke-pgsql.md');
    @rmdir($outDir);
})->group('pg');
