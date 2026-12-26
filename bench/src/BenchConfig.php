<?php

declare(strict_types=1);

namespace Commerz\Bench;

use InvalidArgumentException;
use RuntimeException;

/**
 * Immutable configuration for a Commerz benchmark tier and connection target.
 */
final readonly class BenchConfig
{
    /**
     * @param  'smoke'|'mini'|'ci'|'million'  $tier
     * @param  'pgsql'|'sqlite'  $driver
     * @param  list<string>  $profiles
     * @param  list<int>  $workers
     */
    public function __construct(
        public string $tier,
        public string $driver,
        public array $profiles,
        public int $products,
        public int $variantsPerProduct,
        public int $categories,
        public int $attributesPerProduct,
        public int $iterations,
        public int $warmup,
        public int $repetitions,
        public array $workers,
        public bool $runExplain,
        public bool $reuseSeed,
        public string $outputDir,
        public string $dbHost,
        public int $dbPort,
        public string $dbDatabase,
        public string $dbUsername,
        public string $dbPassword,
        public string $sqlitePath,
    ) {}

    /**
     * @param  'smoke'|'mini'|'ci'|'million'  $tier
     * @param  'pgsql'|'sqlite'  $driver
     * @param  list<string>  $profiles
     * @param  list<int>|null  $workers
     */
    public static function forTier(
        string $tier,
        string $driver = 'pgsql',
        array $profiles = [],
        ?array $workers = null,
        bool $runExplain = false,
        bool $reuseSeed = false,
        string $outputDir = '',
    ): self {
        [$products, $variantsPerProduct, $categories, $attributesPerProduct, $iterations, $warmup, $repetitions, $defaultWorkers] = match ($tier) {
            'smoke' => [500, 2, 10, 3, 10, 2, 1, [1, 2]],
            'mini' => [10_000, 1, 25, 3, 25, 5, 3, [1, 4]],
            'ci' => [100_000, 1, 40, 3, 25, 5, 3, [1, 4, 8]],
            'million' => [1_000_000, 1, 50, 3, 20, 5, 3, [1, 4, 8]],
        };

        $dbHost = self::env('BENCH_DB_HOST', self::env('PGSQL_HOST', '127.0.0.1'));
        $dbPort = (int) self::env('BENCH_DB_PORT', self::env('PGSQL_PORT', '54329'));
        $dbDatabase = self::env('BENCH_DB_DATABASE', $tier === 'million' ? 'commerz_bench' : self::env('PGSQL_DATABASE', 'commerz_test'));
        $dbUsername = self::env('BENCH_DB_USERNAME', self::env('PGSQL_USERNAME', 'commerz'));
        $dbPassword = self::env('BENCH_DB_PASSWORD', self::env('PGSQL_PASSWORD', 'commerz'));
        $sqlitePath = sys_get_temp_dir().'/commerz_bench_'.getmypid().'.sqlite';

        $config = new self(
            tier: $tier,
            driver: $driver,
            profiles: $profiles,
            products: $products,
            variantsPerProduct: $variantsPerProduct,
            categories: $categories,
            attributesPerProduct: $attributesPerProduct,
            iterations: $iterations,
            warmup: $warmup,
            repetitions: $repetitions,
            workers: $workers ?? $defaultWorkers,
            runExplain: $runExplain,
            reuseSeed: $reuseSeed,
            outputDir: $outputDir !== '' ? $outputDir : dirname(__DIR__).'/results',
            dbHost: $dbHost,
            dbPort: $dbPort,
            dbDatabase: $dbDatabase,
            dbUsername: $dbUsername,
            dbPassword: $dbPassword,
            sqlitePath: $sqlitePath,
        );

        $config->assertSafeDatabase();

        return $config;
    }

    /**
     * Safety guard mirroring AzGuard: refuse non-local hosts and databases not ending in `_test` or `_bench`.
     */
    public function assertSafeDatabase(): void
    {
        if ($this->driver === 'sqlite') {
            if (! str_starts_with($this->sqlitePath, sys_get_temp_dir()) && $this->sqlitePath !== ':memory:') {
                throw new RuntimeException("Refusing unsafe SQLite bench path: {$this->sqlitePath}");
            }

            return;
        }

        $localHosts = ['127.0.0.1', 'localhost', '::1', 'postgres'];

        if (! in_array(strtolower($this->dbHost), $localHosts, true)) {
            throw new RuntimeException("Refusing non-local PostgreSQL bench host: {$this->dbHost}");
        }

        if (! str_ends_with($this->dbDatabase, '_test') && ! str_ends_with($this->dbDatabase, '_bench')) {
            throw new InvalidArgumentException("Refusing PostgreSQL database '{$this->dbDatabase}': name must end with _test or _bench.");
        }
    }

    public static function hostId(): string
    {
        $raw = is_file('/etc/machine-id') ? trim((string) file_get_contents('/etc/machine-id')) : php_uname('n');

        return substr(hash('sha256', $raw), 0, 16);
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
