<?php

declare(strict_types=1);

use Commerz\EndToEnd\Support\EndToEndTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;
use PHPUnit\Framework\Assert;

trait UsesSqliteTestDatabase
{
    private string $sqlitePath = '';

    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->sqlitePath = sys_get_temp_dir().'/commerz_sqlite_guard_'.bin2hex(random_bytes(6)).'_test';
        touch($this->sqlitePath);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }
}

uses(UsesSqliteTestDatabase::class);

abstract class SqliteMigrationGuardCase extends EndToEndTestCase
{
    use UsesSqliteTestDatabase;
}

afterEach(function (): void {
    DB::disconnect('testing');

    $path = $this->sqlitePath;
    if (is_string($path) && $path !== '' && is_file($path)) {
        @unlink($path);
    }
});

/** @return list<string> */
function sqliteCommerceTables(): array
{
    /** @var list<object{name: string}> $rows */
    $rows = DB::connection('testing')->select("select name from sqlite_master where type = 'table' and name like 'cmz_%' order by name");
    $tables = [];
    foreach ($rows as $row) {
        $tables[] = $row->name;
    }

    return $tables;
}

/** @param  Closure(): mixed  $callback */
function assertRejectsSqliteDriver(Closure $callback): void
{
    try {
        $callback();
        Assert::fail('Expected SQLite driver to be rejected.');
    } catch (InvalidConfiguration|SchemaSetException $exception) {
        expect(strtolower($exception->getMessage()))->toContain('sqlite');
    }
}

it('rejects SQLite migrations via SchemaMigrator with zero cmz_* tables created', function (): void {
    assertRejectsSqliteDriver(fn () => app(SchemaMigrator::class)->migrate(SchemaScope::Central));

    expect(sqliteCommerceTables())->toBe([]);
});

it('rejects raw Laravel artisan migrate and commerz:install on SQLite before creating any cmz_* tables', function (): void {
    assertRejectsSqliteDriver(fn () => $this->artisan('migrate'));

    expect(sqliteCommerceTables())->toBe([]);

    assertRejectsSqliteDriver(fn () => $this->artisan('commerz:install'));

    expect(sqliteCommerceTables())->toBe([]);
});
