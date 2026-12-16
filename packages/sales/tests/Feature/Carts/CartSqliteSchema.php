<?php

declare(strict_types=1);

use Commerz\Configuration\CommerzOptions;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Quotes\Contracts\QuotePipeline;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Schema\CommerzMigration;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

function ctSqliteSchema(): ConnectionInterface
{
    config()->set('database.connections.cart_split_sqlite', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    config()->set('commerz.connection', 'cart_split_sqlite');
    app()->forgetInstance(CommerzOptions::class);
    app()->forgetInstance(Stores::class);
    app()->forgetInstance(Channels::class);
    app()->forgetInstance(Carts::class);
    app()->forgetInstance(QuotePipeline::class);
    DB::purge('cart_split_sqlite');

    $db = DB::connection('cart_split_sqlite');
    $db->statement('PRAGMA foreign_keys = ON');

    $db->statement(<<<'SQL'
        create table cmz_stores (
            id text primary key,
            code text not null unique,
            name text not null,
            default_currency text not null,
            order_number_prefix text not null default '',
            status text not null default 'active',
            created_at text not null,
            updated_at text not null
        )
    SQL);

    $db->statement(<<<'SQL'
        create table cmz_channels (
            id text primary key,
            store_id text not null references cmz_stores(id),
            code text not null unique,
            name text not null,
            currencies text not null,
            default_currency text not null,
            locales text not null,
            default_locale text not null,
            prices_include_tax integer not null default 0,
            status text not null default 'active',
            created_at text not null,
            updated_at text not null
        )
    SQL);

    $db->statement(<<<'SQL'
        create table cmz_carts (
            id text primary key,
            kind text not null default 'cart',
            state text not null default 'open',
            channel_id text not null,
            currency text not null,
            locale text not null,
            customer_ref text,
            customer_groups text not null default '[]',
            codes text not null default '[]',
            shipping_address text,
            billing_address text,
            delivery_method text,
            pickup_point text,
            delivery_groups text not null default '[]',
            created_by_ref text,
            version integer not null default 1,
            converted_at text,
            created_at text not null,
            updated_at text not null
        )
    SQL);

    $db->statement(<<<'SQL'
        create table cmz_cart_lines (
            id text primary key,
            cart_id text not null references cmz_carts(id) on delete cascade,
            sellable_ref text not null,
            seller_ref text,
            quantity integer not null,
            position integer not null,
            created_at text not null,
            updated_at text not null,
            unique (cart_id, sellable_ref)
        )
    SQL);

    app()->singleton(Transactions::class, static fn (): Transactions => new class($db) implements Transactions
    {
        public function __construct(private readonly ConnectionInterface $db) {}

        public function run(callable $work, int $lockTimeoutMs = 3000): mixed
        {
            return $this->db->transaction(static fn (): mixed => $work());
        }

        public function inTransaction(): bool
        {
            return $this->db->transactionLevel() > 0;
        }
    });

    $migration = require __DIR__.'/../../../database/migrations/2026_12_16_000001_add_commerz_cart_quantity_units.php';
    if (! $migration instanceof CommerzMigration || ! is_callable([$migration, 'up'])) {
        throw new RuntimeException('Expected the cart quantity migration.');
    }
    $migration->up();

    return $db;
}
