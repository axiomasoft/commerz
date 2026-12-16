<?php

declare(strict_types=1);

use Commerz\Sales\Carts\Exceptions\CartNotOpen;
use Commerz\Sales\Checkout\BeforeCheckout;
use Commerz\Testkit\Commerce;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/CartExport.php';

uses(RefreshDatabase::class);

it('exports saved decimal quantities before checkout on PostgreSQL 19', function (): void {
    expect(DB::scalar("select current_setting('server_version_num')::integer"))->toBeGreaterThanOrEqual(190000);
    ctAssertExport(DB::connection());
})->group('pg');

it('enforces stored unit and scale constraints and excludes converted carts', function (): void {
    Commerce::fake()->sellables->add(ctSnapshot('sku:a'));
    $cart = ctAdd(ctCart(), 'sku:a');
    foreach ([['qty_unit' => ''], ['qty_scale' => -1], ['qty_scale' => 7]] as $change) {
        try {
            DB::transaction(static fn (): int => DB::table('cmz_cart_lines')->where('cart_id', $cart->id->value)->update($change));
            throw new RuntimeException('Invalid measure persisted.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('23514');
        }
    }

    ctConvert($cart);
    expect(fn () => app(BeforeCheckout::class)->dispatch($cart->id, static fn (): bool => true))->toThrow(CartNotOpen::class);
})->group('pg');
