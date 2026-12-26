#!/usr/bin/env php
<?php

declare(strict_types=1);

use Commerz\Bench\BenchConfig;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\QueryCounter;
use Commerz\Bench\ResultWriter;
use Commerz\Bench\Seeder;
use Commerz\Catalog\CatalogServiceProvider;
use Commerz\CommerzServiceProvider;
use Commerz\Inventory\InventoryServiceProvider;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Promotions\PromotionsServiceProvider;
use Commerz\Sales\SalesServiceProvider;
use Commerz\Shipping\ShippingServiceProvider;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application as LaravelApplication;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/**
 * @param  list<string>  $argv
 * @return array<string, string|bool>
 */
function parseArgs(array $argv): array
{
    $options = [
        'tier' => 'mini',
        'driver' => 'pgsql',
        'profile' => 'all',
        'out' => '',
        'explain' => false,
        'reuse-seed' => false,
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--explain') {
            $options['explain'] = true;

            continue;
        }
        if ($arg === '--reuse-seed') {
            $options['reuse-seed'] = true;

            continue;
        }
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            $options[$k] = $v;
        }
    }

    return $options;
}

try {
    $rawArgv = $_SERVER['argv'] ?? [];
    $argvList = [];
    if (is_array($rawArgv)) {
        foreach ($rawArgv as $item) {
            if (is_string($item)) {
                $argvList[] = $item;
            }
        }
    }
    $opts = parseArgs($argvList);
    $tierRaw = is_string($opts['tier'] ?? null) ? $opts['tier'] : 'mini';
    $tier = match ($tierRaw) {
        'smoke', 'mini', 'ci', 'million' => $tierRaw,
        default => throw new InvalidArgumentException("Invalid --tier={$tierRaw}"),
    };
    $driverRaw = is_string($opts['driver'] ?? null) ? $opts['driver'] : 'pgsql';
    $driver = match ($driverRaw) {
        'pgsql', 'sqlite' => $driverRaw,
        default => throw new InvalidArgumentException("Invalid --driver={$driverRaw}"),
    };
    $profileFilter = is_string($opts['profile'] ?? null) ? $opts['profile'] : 'all';
    $requested = $profileFilter === 'all' ? [] : array_values(array_filter(array_map('trim', explode(',', $profileFilter)), static fn (string $v): bool => $v !== ''));
    $outDir = is_string($opts['out'] ?? null) ? $opts['out'] : '';

    $config = BenchConfig::forTier(
        tier: $tier,
        driver: $driver,
        profiles: $requested,
        runExplain: ($opts['explain'] ?? false) === true,
        reuseSeed: ($opts['reuse-seed'] ?? false) === true,
        outputDir: $outDir,
    );

    $envVars = [
        'APP_ENV' => 'testing',
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'DB_CONNECTION' => $driver,
        'DB_HOST' => $config->dbHost,
        'DB_PORT' => (string) $config->dbPort,
        'DB_DATABASE' => $config->dbDatabase,
        'DB_USERNAME' => $config->dbUsername,
        'DB_PASSWORD' => $config->dbPassword,
    ];

    foreach ($envVars as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    // Ensure dedicated database exists for PostgreSQL bench runs BEFORE Laravel boots.
    if ($driver === 'pgsql') {
        try {
            new PDO(
                "pgsql:host={$config->dbHost};port={$config->dbPort};dbname={$config->dbDatabase}",
                $config->dbUsername,
                $config->dbPassword,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
        } catch (Throwable) {
            $admin = new PDO(
                "pgsql:host={$config->dbHost};port={$config->dbPort};dbname=postgres",
                $config->dbUsername,
                $config->dbPassword,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $admin->exec('CREATE DATABASE "'.str_replace('"', '""', $config->dbDatabase).'"');
        }
    }

    // Boot minimal Testbench container with providers registered before BootProviders freezes registries.
    $testbenchEnv = array_map(
        static fn (string $key, string $value): string => "{$key}={$value}",
        array_keys($envVars),
        array_values($envVars),
    );

    TestbenchApplication::create(
        resolvingCallback: static function (LaravelApplication $app) use ($driver, $config): void {
            $app->booting(static function () use ($app, $driver, $config): void {
                $repo = $app->make(ConfigRepository::class);
                $repo->set('commerz.stock', 'inventory');
                $repo->set('commerz.connection', $driver);
                $repo->set('database.default', $driver);
                $repo->set('database.connections.pgsql', [
                    'driver' => 'pgsql',
                    'host' => $config->dbHost,
                    'port' => $config->dbPort,
                    'database' => $config->dbDatabase,
                    'username' => $config->dbUsername,
                    'password' => $config->dbPassword,
                    'charset' => 'utf8',
                    'prefix' => '',
                    'schema' => 'public',
                    'sslmode' => 'prefer',
                ]);
            });
        },
        options: [
            'extra' => [
                'dont-discover' => ['*'],
                'env' => $testbenchEnv,
                'providers' => [
                    CommerzServiceProvider::class,
                    CatalogServiceProvider::class,
                    InventoryServiceProvider::class,
                    PricingServiceProvider::class,
                    PromotionsServiceProvider::class,
                    ShippingServiceProvider::class,
                    SalesServiceProvider::class,
                ],
            ],
        ],
    );
    restore_exception_handler();

    $connection = DB::connection($driver);

    $context = Seeder::seed($config, $connection);
    $counter = new QueryCounter($connection);
    $counter->start();

    /** @var array{profiles: list<array{id: string, class: class-string<BenchProfile>}>} $manifest */
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__).'/profiles.json'), true, flags: JSON_THROW_ON_ERROR);

    $operations = [];
    $explainChecks = [];
    $correctnessChecks = [];
    $totalErrors = 0;

    foreach ($manifest['profiles'] as $entry) {
        if ($config->profiles !== [] && ! in_array($entry['id'], $config->profiles, true)) {
            continue;
        }

        fwrite(STDOUT, "[bench] running profile {$entry['id']}...\n");
        $profile = new ($entry['class'])();
        $result = $profile->run($context, $counter);

        foreach ($result['operations'] as $op) {
            $operations[] = $op;
            $totalErrors += $op['errors'];
        }
        array_push($explainChecks, ...$result['explain_checks']);
        array_push($correctnessChecks, ...$result['correctness_checks']);
    }

    $dbVersionRow = $connection->selectOne('select version() as v');
    $rawVersion = is_object($dbVersionRow) ? (get_object_vars($dbVersionRow)['v'] ?? null) : null;
    $dbVersion = is_string($rawVersion) ? explode(',', $rawVersion)[0] : $driver;

    $cpus = is_readable('/proc/cpuinfo') ? max(1, substr_count((string) file_get_contents('/proc/cpuinfo'), 'processor')) : 1;

    $report = [
        'schema' => 'urn:commerz:bench:result:1',
        'generated_at' => gmdate('c'),
        'tier' => $config->tier,
        'driver' => $config->driver,
        'environment' => [
            'host_id' => BenchConfig::hostId(),
            'php_version' => PHP_VERSION,
            'opcache_cli' => filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL),
            'db_version' => $dbVersion,
            'os' => PHP_OS_FAMILY,
            'cpus' => $cpus,
        ],
        'dataset' => $context->dataset,
        'operations' => $operations,
        'explain_checks' => $explainChecks,
        'correctness_checks' => $correctnessChecks,
        'errors' => $totalErrors,
    ];

    $basename = "{$config->tier}-{$config->driver}";
    $paths = ResultWriter::write($report, $config->outputDir, $basename);

    fwrite(STDOUT, "\n".ResultWriter::renderMarkdown($report)."\n");
    fwrite(STDOUT, "[bench] wrote {$paths['json']} and {$paths['markdown']}\n");

    $failedExplain = array_filter($explainChecks, static fn (array $e): bool => ! $e['passed']);
    $failedCorrectness = array_filter($correctnessChecks, static fn (array $c): bool => ! $c['passed']);

    if ($totalErrors > 0 || $failedExplain !== [] || $failedCorrectness !== []) {
        fwrite(STDERR, sprintf(
            "[bench] FAILED: errors=%d, failed_explain=%d, failed_correctness=%d\n",
            $totalErrors,
            count($failedExplain),
            count($failedCorrectness),
        ));
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, sprintf(
        "[bench] FATAL %s: %s (%s:%d)\n%s\n",
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString(),
    ));
    exit(1);
}
