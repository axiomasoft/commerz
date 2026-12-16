<?php

declare(strict_types=1);

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\SellableRef;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Checkout\BeforeCheckout;
use Commerz\Sales\Checkout\Exceptions\CartEmpty;
use Commerz\Testkit\Commerce;

require_once __DIR__.'/CartSqliteSchema.php';
require_once __DIR__.'/CartExport.php';

it('exports saved decimal quantities before checkout on SQLite', function (): void {
    $db = ctSqliteSchema();
    $db->statement('create table cmz_orders (id text primary key)');
    ctAssertExport($db);
});

it('preserves whole item limits and rejects malformed measures', function (): void {
    ctSqliteSchema();
    Commerce::fake()->sellables->add(ctSnapshot('sku:a'));
    $id = ctCart()->id;
    $ref = SellableRef::fromString('sku:a');
    expect(fn () => app(BeforeCheckout::class)->dispatch($id, static fn (): bool => true))->toThrow(CartEmpty::class);
    foreach ([['', 0], ['kg', -1], ['kg', 7]] as [$unit, $scale]) {
        expect(fn () => new AddCartLine($id, $ref, 1, $unit, $scale))->toThrow(InvalidCommand::class);
    }

    ctAdd($id, 'sku:a', 100000);
    $line = ctCarts()->find($id)->lines[0];
    expect([$line->qtyUnit, $line->qtyScale, $line->qtyMicro()])->toBe(['each', 0, '100000000000'])
        ->and(fn () => ctAdd($id, 'sku:a'))->toThrow(InvalidCommand::class);
});
