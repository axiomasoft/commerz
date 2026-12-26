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

    $envString = static function (string $primary, string $fallback, string $default): string {
        $first = getenv($primary);
        if (is_string($first) && $first !== '') {
            return $first;
        }

        $second = getenv($fallback);
        if (is_string($second) && $second !== '') {
            return $second;
        }

        return $default;
    };

    $host = $envString('PGSQL_HOST', 'DB_HOST', '127.0.0.1');
    $port = $envString('PGSQL_PORT', 'DB_PORT', '54329');
    $username = $envString('PGSQL_USERNAME', 'DB_USERNAME', 'commerz');
    $password = $envString('PGSQL_PASSWORD', 'DB_PASSWORD', 'commerz');
    $smokeDb = 'commerz_smoke_bench';

    $outDir = sys_get_temp_dir().'/commerz_bench_smoke_'.bin2hex(random_bytes(4));
    $jsonPath = $outDir.'/smoke-pgsql.json';
    $process = new Process(
        command: [
            PHP_BINARY,
            '-d',
            'opcache.enable_cli=1',
            dirname(__DIR__, 2).'/bench/bin/run.php',
            '--tier=smoke',
            '--driver=pgsql',
            '--explain',
            '--out='.$outDir,
        ],
        env: [
            'BENCH_DB_HOST' => $host,
            'BENCH_DB_PORT' => $port,
            'BENCH_DB_DATABASE' => $smokeDb,
            'BENCH_DB_USERNAME' => $username,
            'BENCH_DB_PASSWORD' => $password,
            'PACKMAN_TEST_DESTRUCTIVE_OPT_IN' => '1',
        ],
    );
    $process->setTimeout(180);

    try {
        $process->run();

        $output = $process->getOutput()."\n".$process->getErrorOutput();
        expect($process->getExitCode())->toBe(0, $output)
            ->and(is_file($jsonPath))->toBeTrue($output);

        /** @var array<string, mixed> $report */
        $report = json_decode((string) file_get_contents($jsonPath), true, flags: JSON_THROW_ON_ERROR);
        expect($report['errors'] ?? null)->toBe(0)
            ->and($report['operations'] ?? null)->toBeArray()->not->toBeEmpty();
    } finally {
        @unlink($jsonPath);
        @unlink($outDir.'/smoke-pgsql.md');
        @rmdir($outDir);

        try {
            $admin = new PDO(
                "pgsql:host={$host};port={$port};dbname=postgres",
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $admin->exec('DROP DATABASE IF EXISTS "'.$smokeDb.'" WITH (FORCE)');
        } catch (Throwable) {
            // Best-effort cleanup of the isolated smoke benchmark database.
        }
    }
})->group('pg');
