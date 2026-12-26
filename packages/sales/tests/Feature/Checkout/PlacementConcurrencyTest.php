<?php

declare(strict_types=1);

use Commerz\Identity\CustomerRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use Commerz\Sales\Carts\Data\CartView;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartCustomer;
use Commerz\Sales\Carts\Data\SetCartLineQuantity;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Checkout\Exceptions\QuoteCompositionChanged;
use Commerz\Sales\Tests\Fixtures\StaticSellables;
use Commerz\Testkit\Concurrency;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

require_once __DIR__.'/../Helpers.php';

uses(SlsEnvironment::class);

// C1–C3 of knowledge/sales-design#tests (ORD-01). Committed data across processes: no transactional isolation; the
// tables are emptied after each test. Sellables come from the static registry and stock is unlimited, since in-memory
// fakes are not shared with the forked workers.

beforeEach(function (): void {
    if (! function_exists('pcntl_fork')) {
        Assert::markTestSkipped('pcntl is required.');
    }

    slsPending($this->artisan('migrate'))->assertSuccessful();
    StaticSellables::define(StaticSellables::item('a', '100.00'));
    slsConfig(['checkout' => ['require_delivery' => false]]);
    $this->web = slsChannel();
});

afterEach(function (): void {
    StaticSellables::reset();
    DB::statement('truncate cmz_payment_events, cmz_refunds, cmz_payments, cmz_return_lines, cmz_returns,'
        .' cmz_fulfillment_lines, cmz_fulfillments, cmz_order_events, cmz_order_lines, cmz_orders, cmz_cart_lines,'
        .' cmz_carts, cmz_channels, cmz_stores, cmz_outbox_messages, cmz_operation_receipts cascade');
});

function pccPlace(CartView $cart, ?string $key): string
{
    try {
        return slsCheckout()->place(new PlaceOrder($cart->id, slsCarts()->quote($cart->id)->total, $key === null ? null : IdempotencyKey::of($key)))->id->value;
    } catch (CartAlreadyPlaced) {
        return 'already_placed';
    }
}

it('places one order for processes that submit one cart with one key (C1)', function (): void {
    $cart = slsCartWith($this->web, ['test:a' => 2]);

    $outcomes = Concurrency::run(6, fn (): string => pccPlace($cart, 'checkout-1'), timeoutSeconds: 60);

    expect(array_unique($outcomes))->toHaveCount(1)
        ->and(DB::table('cmz_orders')->pluck('id')->all())->toBe([$outcomes[0]])
        ->and(DB::table('cmz_order_lines')->count())->toBe(1)
        ->and(DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count())->toBe(1)
        ->and(DB::table('cmz_carts')->where('id', $cart->id->value)->value('state'))->toBe('converted');
})->group('concurrency');

it('lets one of the processes that submit one cart without a key through (C2)', function (): void {
    $cart = slsCartWith($this->web, ['test:a' => 1]);

    $outcomes = Concurrency::run(6, fn (): string => pccPlace($cart, null), timeoutSeconds: 60);
    $placed = array_values(array_filter($outcomes, static fn (string $outcome): bool => $outcome !== 'already_placed'));

    expect($placed)->toHaveCount(1)
        ->and(array_count_values($outcomes)['already_placed'])->toBe(5)
        ->and(DB::table('cmz_orders')->pluck('id')->all())->toBe($placed);
})->group('concurrency');

it('numbers the orders of different carts placed together apart (C3)', function (): void {
    $carts = array_map(fn (): CartView => slsCartWith($this->web, ['test:a' => 1]), range(0, 3));

    $outcomes = Concurrency::run(4, fn (int $worker): string => pccPlace($carts[$worker], "checkout-{$worker}"), timeoutSeconds: 60);
    $numbers = [];

    foreach (DB::table('cmz_orders')->pluck('number') as $number) {
        if (! is_string($number)) {
            throw new RuntimeException('Expected an order number.');
        }

        $numbers[] = $number;
    }

    expect(array_unique($outcomes))->toHaveCount(4)
        ->and($numbers)->toHaveCount(4)
        ->and(array_unique($numbers))->toHaveCount(4)
        ->and($numbers)->each->toMatch('/\AW-\d+\z/');
})->group('concurrency');

it('rejects parallel equal-total conversions until the new composition is accepted', function (): void {
    StaticSellables::define(StaticSellables::item('a', '90.00'));
    $cart = slsCartWith($this->web, ['test:a' => 1]);
    slsCarts()->selectDelivery(new SelectDelivery($cart->id, 'flat:10.00'));
    $accepted = slsCarts()->quote($cart->id);
    $command = new PlaceOrder($cart->id, $accepted->total, IdempotencyKey::of('shared'), expectedQuoteDigest: AcceptedQuoteDigest::fromQuote($accepted));

    StaticSellables::define(StaticSellables::item('a', '85.00'));
    slsCarts()->selectDelivery(new SelectDelivery($cart->id, 'flat:15.00'));
    $rejected = Concurrency::run(3, static function () use ($command): string {
        try {
            return slsCheckout()->place($command)->id->value;
        } catch (QuoteCompositionChanged $e) {
            return $e->code();
        }
    });

    expect($rejected)->toBe(array_fill(0, 3, 'sales.quote_composition_changed'))
        ->and(DB::table('cmz_orders')->count())->toBe(0)
        ->and(DB::table('cmz_operation_receipts')->count())->toBe(0);

    $quote = slsCarts()->quote($cart->id);
    $confirmed = new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of('new'), expectedQuoteDigest: AcceptedQuoteDigest::fromQuote($quote));
    $orders = Concurrency::run(3, static fn (): string => slsCheckout()->place($confirmed)->id->value);

    expect(array_unique($orders))->toHaveCount(1)
        ->and(DB::table('cmz_orders')->pluck('id')->all())->toBe([$orders[0]])
        ->and(DB::table('cmz_operation_receipts')->count())->toBe(1)
        ->and(DB::table('cmz_outbox_messages')->where('type', 'sales.order_placed')->count())->toBe(1);
})->group('concurrency');

it('reports a concurrent line edit before a composition conflict after locking', function (): void {
    $cart = slsCartWith($this->web, ['test:a' => 1]);
    slsCarts()->setCustomer(new SetCartCustomer($cart->id, CustomerRef::of('crm', '1')));
    $quote = slsCarts()->quote($cart->id);
    $command = new PlaceOrder(
        $cart->id, $quote->total, IdempotencyKey::of('stale'),
        expectedQuoteDigest: AcceptedQuoteDigest::fromString('v1:'.str_repeat('0', 64)),
    );

    // This directory is read after quoting. Commit a real edit on a separate connection before the cart lock.
    app()->instance(CustomerDirectory::class, new class($cart) implements CustomerDirectory
    {
        public function __construct(private readonly CartView $cart) {}

        public function find(CustomerRef $customer): ?CustomerProfile
        {
            Assert::assertSame(0, DB::transactionLevel());
            $edit = new SetCartLineQuantity($this->cart->id, $this->cart->lines[0]->id, 2);
            Concurrency::run(1, static fn (): int => slsCarts()->setLineQuantity($edit)->version);

            return null;
        }
    });
    slsConfig([]);

    expect(fn () => slsCheckout()->place($command))->toThrow(CartChanged::class)
        ->and(slsCarts()->find($cart->id)->lines[0]->quantity)->toBe(2)
        ->and(DB::table('cmz_orders')->count())->toBe(0)
        ->and(DB::table('cmz_operation_receipts')->count())->toBe(0);
})->group('concurrency');
