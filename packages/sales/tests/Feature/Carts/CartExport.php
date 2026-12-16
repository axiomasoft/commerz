<?php

declare(strict_types=1);

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\SellableRef;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\SetCartLineQuantity;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Checkout\BeforeCheckout;
use Commerz\Testkit\Commerce;
use Illuminate\Database\ConnectionInterface;

require_once __DIR__.'/Helpers.php';

function ctAssertExport(ConnectionInterface $db): void
{
    Commerce::fake()->sellables->add(ctSnapshot('sku:a'), ctSnapshot('sku:b'));
    $id = ctCart()->id;
    $ref = SellableRef::fromString('sku:a');
    ctCarts()->addLine(new AddCartLine($id, $ref, 325_000, 'kg', 6));

    $row = $db->table('cmz_cart_lines')->where('cart_id', $id->value)->first(['quantity', 'qty_unit', 'qty_scale']);
    expect((array) $row)->toBe(['quantity' => 325000, 'qty_unit' => 'kg', 'qty_scale' => 6]);

    $read = ctCarts()->find($id);
    $line = $read->lines[0];
    expect([$line->quantity, $line->qtyUnit, $line->qtyScale])->toBe([325000, 'kg', 6]);

    $wire = app(BeforeCheckout::class)->dispatch($id, static function (CartView $cart, array $lines): string {
        expect($cart->version)->toBe(2);

        return json_encode(['lines' => $lines], JSON_THROW_ON_ERROR);
    });
    expect($wire)->toBe('{"lines":[{"sellable_ref":"sku:a","qty_unit":"kg","QtyMicro":"325000"}]}')
        ->and(ctCarts()->find($id)->state)->toBe(CartState::Open)
        ->and($db->table('cmz_orders')->count())->toBe(0);

    expect(fn () => ctCarts()->quote($id))->toThrow(InvalidCommand::class);
    foreach ([[1, 'kg', 3], [1, 'g', 6], [PHP_INT_MAX, 'kg', 6]] as [$quantity, $unit, $scale]) {
        expect(fn () => ctCarts()->addLine(new AddCartLine($id, $ref, $quantity, $unit, $scale)))
            ->toThrow(InvalidCommand::class);
    }

    ctCarts()->addLine(new AddCartLine($id, $ref, 99_999_675_000, 'kg', 6));
    expect(ctCarts()->find($id)->lines[0]->qtyMicro())->toBe('100000000000')
        ->and(fn () => ctCarts()->addLine(new AddCartLine($id, $ref, 1, 'kg', 6)))->toThrow(InvalidCommand::class)
        ->and(fn () => ctCarts()->setLineQuantity(new SetCartLineQuantity($id, $line->id, 100_000_000_001)))->toThrow(InvalidCommand::class);

    ctCarts()->setLineQuantity(new SetCartLineQuantity($id, $line->id, 500_000));
    ctCarts()->addLine(new AddCartLine($id, SellableRef::fromString('sku:b'), 325, 'kg', 3));
    $lines = ctCarts()->find($id)->lines;
    expect([$lines[0]->qtyMicro(), $lines[1]->qtyMicro()])->toBe(['500000', '325000']);
}
