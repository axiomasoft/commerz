<?php

declare(strict_types=1);

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Identity\Uuid7;
use Commerz\Money\Money;
use Commerz\Money\Rate;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Stock\Data\ReservationResult;
use Commerz\Ports\Stock\Data\ReserveStock;
use Commerz\Ports\Stock\Exceptions\InsufficientStock;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Data\QuoteTotals;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Commerz\Sales\Carts\Data\EnterCode;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Checkout\Internal\SplitAmountAllocator;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Payments\Contracts\PaymentCollections;
use Commerz\Sales\Payments\Data\AuthorizeGatewaySession;
use Commerz\Sales\Payments\Data\CapturePaymentSession;
use Commerz\Sales\Payments\Data\CreatePaymentCollection;
use Commerz\Sales\Tests\Fixtures\AcquiringRecordingGateway;
use Commerz\Schema\CommerzMigration;
use Commerz\Stores\Data\ChannelId;
use Commerz\Testkit\Commerce;
use Commerz\Testkit\Concurrency;
use Illuminate\Support\Facades\DB;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\Assert;

require_once __DIR__.'/../Feature/Refunds/Helpers.php';

uses(SlsEnvironmentHarness::class);

function marketplaceItem(string $seller): SellableSnapshot
{
    return new SellableSnapshot(SellableRef::of('fake', $seller), $seller, $seller, SellableKind::Physical, false,
        basePrice: Money::ofMinor(1000, 'RUB'), sellerRef: SellerRef::of('seller', $seller));
}

/** @param list<Adjustment> $adjustments
 * @param  list<TaxLine>  $taxes
 */
function marketplaceLine(string $id, array $adjustments = [], array $taxes = [], int $total = 1000): QuotedLine
{
    $price = Money::ofMinor(1000, 'RUB');

    return new QuotedLine($id, marketplaceItem($id), 1, $price, null, false, 'base', $price,
        $adjustments, $taxes, Money::ofMinor($total, 'RUB'));
}

/** @param list<QuotedLine> $lines
 * @param  list<TaxLine>  $taxes
 */
function marketplaceQuote(array $lines, int $discount, int $delivery, int $tax, int $total, array $taxes = []): QuoteResult
{
    $money = static fn (int $value): Money => Money::ofMinor($value, 'RUB');

    return new QuoteResult(slsContext(ChannelId::generate()), $lines, [], null, [], $taxes,
        new QuoteTotals($money(count($lines) * 1000), $money($discount), $money($delivery), $money($tax), $money($total)),
        [], [], str_repeat('a', 64));
}

it('attributes discounts and both kinds of tax to the seller of the quoted line', function (): void {
    $tax = new TaxLine(AdjustmentTarget::Line, 'b', 'vat', new Rate(2200), Money::ofMinor(198, 'RUB'), false);
    $included = new TaxLine(AdjustmentTarget::Delivery, null, 'vat', new Rate(2200), Money::ofMinor(18, 'RUB'), true);
    $line = marketplaceLine('b', [Adjustment::line('b', Money::ofMinor(-100, 'RUB'), 'sale', 'sale')], [$tax], 1098);
    $quote = marketplaceQuote([marketplaceLine('a'), $line], 100, 100, 216, 2198, [$tax, $included]);
    $children = (new SplitAmountAllocator)->allocate($quote, [['b'], ['a']]);
    $a = $children['seller:a']->totals;
    $b = $children['seller:b']->totals;

    expect([$a->discountTotal->amountMinor, $b->discountTotal->amountMinor])->toBe([0, 100])
        ->and([$a->taxTotal->amountMinor, $b->taxTotal->amountMinor])->toBe([9, 207])
        ->and([$a->total->amountMinor, $b->total->amountMinor])->toBe([1050, 1148])
        ->and($a->total->currency->code)->toBe('RUB');
    $children = (new SplitAmountAllocator)->allocate(marketplaceQuote([marketplaceLine('a'), $line], 100, 0, 198, 2098, [$tax]), [['a'], ['b']]);
    expect($children['seller:a']->totals->taxTotal->amountMinor)->toBe(0);
});

it('assigns the last minor unit of order-level amounts in canonical seller order', function (): void {
    $quote = marketplaceQuote(array_map(marketplaceLine(...), ['b', 'c', 'a']), 100, 100, 0, 3000);
    $children = (new SplitAmountAllocator)->allocate($quote, [['c'], ['a'], ['b']]);

    expect(array_keys($children))->toBe(['seller:a', 'seller:b', 'seller:c']);
    foreach (['seller:a' => 34, 'seller:b' => 33, 'seller:c' => 33] as $seller => $share) {
        $totals = $children[$seller]->totals;
        expect([$totals->discountTotal->amountMinor, $totals->deliveryTotal->amountMinor, $totals->total->amountMinor])->toBe([$share, $share, 1000]);
    }
});

it('rejects invalid partitions even when line prices coincide', function (): void {
    $quote = marketplaceQuote([marketplaceLine('a'), marketplaceLine('b')], 0, 0, 0, 2000);
    foreach ([
        [[['a'], ['a']], 'sales.invalid_split_partition'],
        [[['a']], 'sales.invalid_split_partition'],
        [[['a'], ['unknown']], 'sales.invalid_split_partition'],
        [[['a', 'b']], 'sales.split_seller_mismatch'],
    ] as [$splits, $error]) {
        expect(fn () => (new SplitAmountAllocator)->allocate($quote, $splits))->toThrow(function (InvalidCommand $e) use ($error): void {
            expect($e->code())->toBe($error);
        });
    }
});

it('requires a boolean opt-in for multi-seller checkout', function (): void {
    expect(SalesOptions::fromArray([])->multiOrderSplit)->toBeFalse()
        ->and(fn () => SalesOptions::fromArray(['checkout' => ['multi_seller_split' => null]]))->toThrow(InvalidConfiguration::class);
});

function marketplaceSetup(bool $enabled = true): Commerce
{
    $commerce = Commerce::fake();
    foreach (['a', 'b', 'c'] as $id) {
        $commerce->sellables->add(marketplaceItem($id));
    }
    app()->instance(OrderSplitterPort::class, new class implements OrderSplitterPort
    {
        public function split(QuoteResult $quote): array
        {
            $groups = [];
            foreach ($quote->lines as $line) {
                $groups[(string) $line->sellable->sellerRef][] = $line->lineId;
            }

            return $groups !== [] ? array_values($groups) : throw new LogicException('Expected cart lines.');
        }
    });
    slsConfig(['checkout' => ['multi_seller_split' => $enabled, 'require_delivery' => false]]);

    return $commerce;
}

/** @param Closure(): mixed $statement */
function marketplaceSqlState(Closure $statement, string $expected): void
{
    try {
        DB::transaction($statement);
    } catch (PDOException $e) {
        expect((string) $e->getCode())->toBe($expected);

        return;
    }
    Assert::fail("Expected SQLSTATE {$expected}.");
}

describe('PostgreSQL checkout', function (): void {
    beforeEach(fn () => slsCommitted());
    afterEach(fn () => slsTruncate());

    it('keeps legacy receipts and rejects multiple sellers on disabled checkout', function (): void {
        marketplaceSetup(false);
        $channel = slsChannel();
        $single = slsCartWith($channel, ['fake:a' => 1]);
        $order = slsPlace($single, 'legacy');
        expect(DB::table('cmz_cart_placements')->where('cart_id', $single->id->value)->value('mode'))->toBe('single')
            ->and(slsJsonObject(DB::table('cmz_operation_receipts')->where('key', 'legacy')->value('result')))->toBe(['order_id' => $order->id->value])
            ->and(slsPlace($single, 'legacy'))->toEqual($order);
        $cart = slsCartWith($channel, ['fake:a' => 1, 'fake:b' => 1]);
        $command = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total);
        foreach ([slsCheckout()->place(...), slsCheckout()->placeGroup(...)] as $place) {
            expect(fn () => $place($command))->toThrow(fn (InvalidCommand $e) => expect($e->code())->toBe('sales.multi_seller_split_unsupported'));
        }
    });

    it('backfills a single checkout and replays its receipt across the schema upgrade', function (): void {
        marketplaceSetup();
        $cart = slsCartWith(slsChannel(), ['fake:a' => 1]);
        $command = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total, IdempotencyKey::of('existing'));
        $order = slsCheckout()->place($command);
        $migration = require __DIR__.'/../../database/migrations/2026_12_02_000001_create_commerz_order_groups.php';
        $offerHardening = require __DIR__.'/../../database/migrations/2026_12_30_000001_harden_checkout_offers.php';
        if (
            ! $migration instanceof CommerzMigration || ! is_callable([$migration, 'down']) || ! is_callable([$migration, 'up'])
            || ! $offerHardening instanceof CommerzMigration || ! is_callable([$offerHardening, 'down']) || ! is_callable([$offerHardening, 'up'])
        ) {
            throw new LogicException('Expected an order group migration.');
        }
        DB::transaction(static function () use ($offerHardening, $migration): void {
            $offerHardening->down();
            $migration->down();
        });
        DB::transaction(static function () use ($migration, $offerHardening): void {
            $migration->up();
            $offerHardening->up();
        });

        expect(DB::table('cmz_cart_placements')->where('cart_id', $cart->id->value)->value('order_id'))->toBe($order->id->value)
            ->and(slsCheckout()->place($command))->toEqual($order);
    });

    it('refuses equal-value duplicate lines from a custom splitter before writing a group', function (): void {
        marketplaceSetup();
        app()->instance(OrderSplitterPort::class, new class implements OrderSplitterPort
        {
            public function split(QuoteResult $quote): array
            {
                $line = $quote->lines[0]->lineId;

                return [[$line], [$line]];
            }
        });
        $cart = slsCartWith(slsChannel(), ['fake:a' => 1, 'fake:b' => 1]);
        $command = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total);
        expect(fn () => slsCheckout()->place($command))->toThrow(fn (InvalidCommand $e) => expect($e->code())->toBe('sales.multi_seller_split_unsupported'))
            ->and(fn () => slsCheckout()->placeGroup($command))->toThrow(fn (InvalidCommand $e) => expect($e->code())->toBe('sales.invalid_split_partition'))
            ->and(DB::table('cmz_cart_placements')->count())->toBe(0);
    });

    it('places three orders once and keeps capture, refund and cancellation local to their seller', function (): void {
        $commerce = marketplaceSetup();
        $cart = slsCartWith(slsChannel(), ['fake:c' => 1, 'fake:b' => 1, 'fake:a' => 1]);
        slsCarts()->enterCode(new EnterCode($cart->id, 'promo:group'));
        slsCarts()->selectDelivery(new SelectDelivery($cart->id, 'flat:1.00'));
        $command = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total, IdempotencyKey::of('three'));
        $group = slsCheckout()->placeGroup($command);
        expect(slsCheckout()->placeGroup($command))->toEqual($group)
            ->and(fn () => slsCheckout()->placeGroup(new PlaceOrder($cart->id, $command->expectedTotal)))->toThrow(CartAlreadyPlaced::class)
            ->and(DB::table('cmz_order_groups')->count())->toBe(1)
            ->and(DB::table('cmz_orders')->distinct()->count('number'))->toBe(3)
            ->and(DB::table('cmz_order_group_allocations')->count())->toBe(3)
            ->and(DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count())->toBe(3)
            ->and(array_keys($commerce->promotions->consumed))->toBe(['checkout_group:'.$group->groupId])
            ->and($commerce->stock->reserved)->toHaveCount(3)
            ->and($group->total->amountMinor)->toBe($command->expectedTotal->amountMinor)
            ->and(array_column(array_column($group->allocations, 'delivery'), 'amountMinor'))->toBe([34, 33, 33]);

        $child = $group->orders[1];
        AcquiringRecordingGateway::reset();
        $payments = app(PaymentCollections::class);
        $collection = $payments->create(CreatePaymentCollection::forOrder($child->id, $child->amountDue));
        $authorized = $payments->authorizeGatewaySession(new AuthorizeGatewaySession($collection->id, AcquiringRecordingGateway::KEY));
        $payments->captureSession(new CapturePaymentSession($authorized->sessions[0]->id, Money::of('1.00', 'RUB'), false));
        $payment = rfCaptured($child, '2.00');
        rfIssue($child, '0.50', $payment);
        slsOrders()->cancel(new CancelOrder($child->id, CancelReason::Customer));
        $after = slsCheckout()->placeGroup($command);
        expect($after->allocations[1]->captured->amountMinor)->toBe(300)
            ->and($after->allocations[1]->refunded->amountMinor)->toBe(50)
            ->and($after->orders[1]->state)->toBe(OrderState::Cancelled)
            ->and($after->allocations[1]->status)->toBe(OrderState::Cancelled);
        foreach ([0, 2] as $i) {
            expect($after->allocations[$i])->toEqual($group->allocations[$i])
                ->and($after->orders[$i])->toEqual($group->orders[$i]);
        }
    });

    it('allows one placement when single and group commands race with different keys', function (): void {
        marketplaceSetup();
        $cart = slsCartWith(slsChannel(), ['fake:a' => 1]);
        $total = slsCarts()->quote($cart->id)->total;
        $results = Concurrency::race(2, static function (int $worker) use ($cart, $total): string {
            $command = new PlaceOrder($cart->id, $total, IdempotencyKey::of('race-'.$worker));
            $worker === 0 ? slsCheckout()->place($command) : slsCheckout()->placeGroup($command);

            return 'placed';
        }, [CartAlreadyPlaced::class => 'already_placed']);

        expect(Concurrency::tally($results))->toBe(['already_placed' => 1, 'placed' => 1])
            ->and(DB::table('cmz_cart_placements')->count())->toBe(1)
            ->and(DB::table('cmz_orders')->count())->toBe(1);
    })->group('concurrency');

    it('rolls back earlier stock reservations when the last seller has insufficient stock', function (): void {
        $commerce = marketplaceSetup();
        DB::statement('create temporary table checkout_test_stock (demand text primary key)');
        $stock = $this->createMock(StockReservations::class);
        $stock->expects($this->exactly(3))->method('reserve')->willReturnCallback(static function (ReserveStock $request): ReservationResult {
            if ((string) $request->lines[0]->sellable === 'fake:c') {
                throw new InsufficientStock('fake:c', 1, 0);
            }
            DB::table('checkout_test_stock')->insert(['demand' => $request->demand]);

            return new ReservationResult($request->demand, []);
        });
        app()->instance(StockReservations::class, $stock);
        $cart = slsCartWith(slsChannel(), ['fake:a' => 1, 'fake:b' => 1, 'fake:c' => 1]);
        slsCarts()->enterCode(new EnterCode($cart->id, 'promo:group'));
        $command = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total, IdempotencyKey::of('rollback'));
        expect(fn () => slsCheckout()->placeGroup($command))->toThrow(InsufficientStock::class)
            ->and($commerce->promotions->consumed)->toBe([]);
        foreach (['checkout_test_stock', 'cmz_cart_placements', 'cmz_order_groups', 'cmz_orders', 'cmz_order_group_allocations', 'cmz_outbox_messages'] as $table) {
            expect(DB::table($table)->count())->toBe(0);
        }
        expect(DB::table('cmz_operation_receipts')->where('key', 'rollback')->count())->toBe(0);
    });

    it('enforces placement mode and the cart, group and seller of every reference in SQL', function (): void {
        marketplaceSetup();
        $channel = slsChannel();
        $single = slsPlace(slsCartWith($channel, ['fake:a' => 1]));
        $cart = slsCartWith($channel, ['fake:a' => 1, 'fake:b' => 1]);
        $group = slsCheckout()->placeGroup(new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total));
        $other = slsCartWith($channel, ['fake:a' => 1]);
        $otherGroup = slsCheckout()->placeGroup(new PlaceOrder($other->id, slsCarts()->quote($other->id)->total));

        $row = DB::table('cmz_order_groups')->where('id', $group->groupId)->firstOrFail();
        $copy = get_object_vars($row);
        unset($copy['placement_mode']);
        $copy['id'] = Uuid7::generate();
        $copy['cart_id'] = $single->cart->value;
        marketplaceSqlState(fn () => DB::table('cmz_order_groups')->insert($copy), '23503');

        $copy = get_object_vars(DB::table('cmz_orders')->where('id', $single->id->value)->firstOrFail());
        unset($copy['placement_mode']);
        $copy['id'] = Uuid7::generate();
        $copy['number'] = 'G-1';
        $copy['cart_id'] = $cart->id->value;
        marketplaceSqlState(fn () => DB::table('cmz_orders')->insert($copy), '23503');
        $copy['order_group_id'] = $group->groupId;
        marketplaceSqlState(fn () => DB::table('cmz_orders')->insert($copy), '23514');
        $copy['seller_ref'] = 'seller:new';
        $copy['cart_id'] = $other->id->value;
        marketplaceSqlState(fn () => DB::table('cmz_orders')->insert($copy), '23503');

        marketplaceSqlState(fn () => DB::table('cmz_order_group_allocations')->where('order_group_id', $otherGroup->groupId)
            ->update(['seller_ref' => 'seller:wrong']), '23503');
    });

    it('rejects swapped targets at commit for two otherwise valid placements', function (bool $grouped): void {
        marketplaceSetup();
        $channel = slsChannel();
        $targets = $carts = [];
        $column = $grouped ? 'order_group_id' : 'order_id';
        foreach (['a', 'b'] as $seller) {
            $cart = slsCartWith($channel, ['fake:'.$seller => 1]);
            $cmd = new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total);
            $targets[] = $grouped ? slsCheckout()->placeGroup($cmd)->groupId : slsCheckout()->place($cmd)->id->value;
            $carts[] = $cart->id->value;
        }
        $swapped = false;
        marketplaceSqlState(function () use ($carts, $column, $targets, &$swapped): void {
            $rows = DB::table('cmz_cart_placements');
            // Vacate the unique target before exchanging it. All three statements must succeed.
            (clone $rows)->where('cart_id', $carts[0])->update([$column => Uuid7::generate()]);
            (clone $rows)->where('cart_id', $carts[1])->update([$column => $targets[0]]);
            (clone $rows)->where('cart_id', $carts[0])->update([$column => $targets[1]]);
            $swapped = true;
        }, '23503');
        expect($swapped)->toBeTrue()->and(DB::table('cmz_cart_placements')->where('cart_id', $carts[0])->value($column))->toBe($targets[0]);
    })->with([false, true]);
})->group('pg');

it('rounds the aggregate tax remainder once across multiple delivery tax codes', function (): void {
    $taxes = [
        new TaxLine(AdjustmentTarget::Delivery, null, 'city', new Rate(100), Money::ofMinor(1, 'RUB'), true),
        new TaxLine(AdjustmentTarget::Delivery, null, 'region', new Rate(100), Money::ofMinor(1, 'RUB'), false),
    ];
    $quote = marketplaceQuote([marketplaceLine('a'), marketplaceLine('b')], 0, 100, 2, 2101, $taxes);
    $children = (new SplitAmountAllocator)->allocate($quote, [['b'], ['a']]);
    expect($children['seller:a']->totals->taxTotal->amountMinor)->toBe(1)
        ->and($children['seller:b']->totals->taxTotal->amountMinor)->toBe(1)
        ->and($children['seller:a']->total->amountMinor + $children['seller:b']->total->amountMinor)->toBe(2101);
});

it('refuses a mismatch between currency or amount on a line and its quote', function (): void {
    $line = marketplaceLine('a');
    foreach ([Money::ofMinor(1000, 'USD'), Money::ofMinor(999, 'RUB')] as $total) {
        $invalid = new QuotedLine('a', $line->sellable, 1, $line->unitPrice, null, false, 'base',
            $line->subtotal, [], [], $total);
        $quote = marketplaceQuote([$invalid], 0, 0, 0, 1000);
        expect(fn () => (new SplitAmountAllocator)->allocate($quote, [['a']]))->toThrow(InvalidCommand::class);
    }
});

it('keeps an order-level discount on merchandise that still has a payable balance', function (): void {
    $free = marketplaceLine('a', [Adjustment::line('a', Money::ofMinor(-1000, 'RUB'), 'sale', 'free')], [], 0);
    $quote = marketplaceQuote([$free, marketplaceLine('b')], 1100, 0, 0, 900);
    $children = (new SplitAmountAllocator)->allocate($quote, [['a'], ['b']]);
    expect($children['seller:a']->total->amountMinor)->toBe(0)
        ->and($children['seller:b']->total->amountMinor)->toBe(900);
});
