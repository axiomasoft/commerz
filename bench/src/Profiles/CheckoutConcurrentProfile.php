<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\QueryCounter;
use Commerz\Context\CommerceContext;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Money\Currency;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Facades\Sales;
use Illuminate\Support\Facades\DB;

/**
 * Benchmarks multi-process concurrent checkout (cart -> quote -> AcceptedQuoteDigest -> placeOrder)
 * against the real PostgreSQL database, proving zero double orders and bounded latency.
 */
final class CheckoutConcurrentProfile implements BenchProfile
{
    public function id(): string
    {
        return 'checkout-concurrent';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        // Seeded variant IDs have sequential hex suffix `v` (1-based); stock is 0 whenever v % 5 === 0.
        $inStockVariants = [];
        foreach ($context->variantIds as $id) {
            if (((int) hexdec(substr($id, -12))) % 5 !== 0) {
                $inStockVariants[] = $id;
            }
        }

        if ($inStockVariants === []) {
            $inStockVariants = [$context->variantIds[0]];
        }

        $channel = $context->channelId;
        $address = new Address('RU', 'RU-MOW', 'Moscow', '101000', ['Tverskaya 1'], 'Bench', '+70000000000');
        $ordersBefore = DB::table('cmz_orders')->count();
        $runNonce = bin2hex(random_bytes(4));

        $workerFn = static function (int $worker, int $iter) use ($channel, $inStockVariants, $address, $runNonce): bool {
            $variantId = $inStockVariants[($worker * 13 + $iter) % count($inStockVariants)];
            $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($channel, Currency::of('RUB'), 'en')));
            Sales::carts()->addLine(new AddCartLine($cart->id, SellableRef::of('variant', $variantId), 1));
            Sales::carts()->setAddress(new SetCartAddress($cart->id, AddressRole::Shipping, $address));
            Sales::carts()->selectDelivery(new SelectDelivery($cart->id, 'courier'));
            $quote = Sales::carts()->quote($cart->id);
            $order = Sales::checkout()->place(new PlaceOrder(
                $cart->id,
                $quote->total,
                IdempotencyKey::of("bench-{$runNonce}-{$worker}-{$iter}"),
                expectedQuoteDigest: AcceptedQuoteDigest::fromQuote($quote),
            ));

            return $order->id->value !== '';
        };

        $ops = [];
        $expectedNew = 0;

        foreach ($context->config->workers as $workers) {
            $perWorker = $context->config->tier === 'smoke' ? 2 : 5;
            $expectedNew += $workers * $perWorker;
            $stageFn = static function (int $worker, int $iter) use ($workerFn, $workers): bool {
                return $workerFn($worker + ($workers * 100), $iter);
            };
            $ops[] = BenchRunner::measureConcurrent(
                profile: $this->id(),
                operation: 'place_order',
                workers: $workers,
                iterationsPerWorker: $perWorker,
                workerFn: $stageFn,
                beforeFork: static function (): void {
                    DB::disconnect();
                },
                afterFork: static function (): void {
                    DB::reconnect();
                },
            );
        }

        $ordersAfter = DB::table('cmz_orders')->count();
        $created = $ordersAfter - $ordersBefore;

        return [
            'operations' => $ops,
            'explain_checks' => [],
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'exact_order_count',
                    'passed' => $created === $expectedNew,
                    'detail' => "created={$created}, expected={$expectedNew}",
                ],
            ],
        ];
    }
}
