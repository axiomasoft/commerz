<?php

declare(strict_types=1);

use Commerz\Context\CommerceContext;
use Commerz\EndToEnd\Support\CommittedDatabase;
use Commerz\EndToEnd\Support\ShopWorld;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Identity\IdempotencyKey;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Quotes\Exceptions\QuoteFailed;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\RemoveCartLine;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Shipping\Methods\Data\MethodId;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\Options\Exceptions\DeliveryUnavailable;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

beforeEach(fn () => CommittedDatabase::prepare());

afterEach(fn () => CommittedDatabase::truncate());

/** @return array{localMethod: MethodId, pudoMethod: MethodId} */
function cpSetupPickup(ShopWorld $world): array
{
    $ru = static fn (string $text): LocalizedText => LocalizedText::of('ru', $text);
    $rub = Currency::of('RUB');
    $zone = Shipping::zones()->create(new CreateZone('ru_pickup', 'Russia Pickup', [ZoneMember::country('RU')]));
    $zeroRate = [new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::zero($rub)]), taxIncluded: true)];

    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'local',
        'p1',
        $ru('Пункт 1'),
        new Address('RU', city: 'Москва', lines: ['Проезд Макетов, 1']),
        DeliveryMode::LocalPickup,
        openingHours: '10-18',
    ));

    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'local',
        'p2',
        $ru('Пункт 2'),
        new Address('RU', city: 'Москва', lines: ['Проезд Макетов, 2']),
        DeliveryMode::PickupPoint,
        openingHours: '10-18',
    ));

    $localMethod = Shipping::methods()->create(new CreateMethod(
        'pickup',
        $ru('Самовывоз'),
        'manual',
        [$world->channel],
        $zeroRate,
        mode: DeliveryMode::LocalPickup,
    ));

    $pudoMethod = Shipping::methods()->create(new CreateMethod(
        'pudo',
        $ru('ПВЗ'),
        'manual',
        [$world->channel],
        $zeroRate,
        mode: DeliveryMode::PickupPoint,
    ));

    return ['localMethod' => $localMethod->id, 'pudoMethod' => $pudoMethod->id];
}

it('places LocalPickup and PickupPoint orders without buyer shippingAddress and persists point snapshot', function (DeliveryMode $mode, string $method, string $code, string $street): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->mug, 1));
    $point = new PickupPointDestination($code, 'local', $mode, new Address('RU', city: 'Москва', lines: [$street]), name: 'Пункт');
    $cart = Sales::carts()->selectDelivery(new SelectDelivery($cart->id, $method, $mode, $point));

    $quote = Sales::carts()->quote($cart->id);
    $order = Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of("cp-{$mode->value}")));

    // Disable point after acceptance; persisted order snapshot must remain intact.
    Shipping::pickupPoints()->disable('local', $code);

    $fetched = Sales::orders()->find($order->id);
    expect($fetched->state)->toBe(OrderState::Placed)
        ->and($fetched->shippingAddress)->toBeNull()
        ->and($fetched->delivery?->mode)->toBe($mode)
        ->and($fetched->delivery?->pickupPoint?->provider)->toBe('local')
        ->and($fetched->delivery?->pickupPoint?->pointId)->toBe($code)
        ->and($fetched->delivery?->pickupPoint?->mode)->toBe($mode)
        ->and($fetched->delivery?->pickupPoint?->address->lines)->toBe([$street]);
})->with([
    'LocalPickup' => [DeliveryMode::LocalPickup, 'pickup', 'p1', 'Проезд Макетов, 1'],
    'PickupPoint' => [DeliveryMode::PickupPoint, 'pudo', 'p2', 'Проезд Макетов, 2'],
]);

it('rejects disabled pickup point and twin point across providers with DeliveryUnavailable', function (): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    Shipping::pickupPoints()->disable('local', 'p1');
    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'alpha',
        'p1',
        LocalizedText::of('ru', 'Alpha P1'),
        new Address('RU', city: 'Москва', lines: ['Альфа, 1']),
        DeliveryMode::LocalPickup,
    ));
    Shipping::pickupPoints()->disable('alpha', 'p1');
    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'beta',
        'p1',
        LocalizedText::of('ru', 'Beta P1'),
        new Address('RU', city: 'Москва', lines: ['Бета, 9']),
        DeliveryMode::LocalPickup,
    ));

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->mug, 1));
    $point = new PickupPointDestination('p1', 'alpha', DeliveryMode::LocalPickup, new Address('RU', city: 'Москва', lines: ['Альфа, 1']));
    Sales::carts()->selectDelivery(new SelectDelivery($cart->id, 'pickup', DeliveryMode::LocalPickup, $point));

    try {
        Sales::carts()->quote($cart->id);
        Assert::fail('Expected QuoteFailed wrapping DeliveryUnavailable');
    } catch (QuoteFailed $e) {
        expect($e->stage)->toBe('delivery')
            ->and($e->reason)->toBe('method_unavailable')
            ->and($e->getPrevious())->toBeInstanceOf(DeliveryUnavailable::class);
    }

    expect(DB::table('cmz_orders')->count())->toBe(0);
});

it('rejects courier delivery without shippingAddress with sales.shipping_address_required', function (): void {
    $world = ShopWorld::build();

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->mug, 1));
    Sales::carts()->selectDelivery(new SelectDelivery($cart->id, ShopWorld::COURIER, DeliveryMode::Shipping));

    expect(fn () => Sales::carts()->quote($cart->id))->toThrow(ShippingAddressRequired::class)
        ->and(fn () => Sales::checkout()->place(new PlaceOrder($cart->id, Money::of('500.00', 'RUB'))))->toThrow(ShippingAddressRequired::class);
});

it('rejects equal-total variant swap between quote and place without reserving stock', function (): void {
    $world = ShopWorld::build();

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->small, 1));
    Sales::carts()->setAddress(new SetCartAddress($cart->id, AddressRole::Shipping, new Address('RU', 'RU-MOW', 'Moscow', '101000', ['Tverskaya 1'])));
    Sales::carts()->selectDelivery(new SelectDelivery($cart->id, ShopWorld::COURIER, DeliveryMode::Shipping));

    $quote = Sales::carts()->quote($cart->id);
    $lineId = Sales::carts()->find($cart->id)->lines[0]->id;
    Sales::carts()->removeLine(new RemoveCartLine($cart->id, $lineId));
    Sales::carts()->addLine(new AddCartLine($cart->id, $world->medium, 1));

    expect(fn () => Sales::checkout()->place(new PlaceOrder($cart->id, $quote->total, IdempotencyKey::of('cp-equal-total'))))
        ->toThrow(CartChanged::class);

    expect(DB::table('cmz_orders')->count())->toBe(0)
        ->and(DB::table('cmz_stock_reservations')->count())->toBe(0);
});

it('supports ConfirmedCheckout quote, confirm with version increment, immutable replay after cancel, sticky rejections, and prune protection', function (): void {
    $world = ShopWorld::build();
    $methods = cpSetupPickup($world);

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, $cart->version, $world->small, 1));
    $cart = Sales::conditionalCartChanges()->pickup(new ChangePickup(
        $cart->id,
        $cart->version,
        new PickupChoice('pickup', DeliveryMode::LocalPickup, 'local', 'p1'),
    ));
    $versionBeforeConfirm = $cart->version;

    $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $versionBeforeConfirm,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));

    // Sticky conflict test: mutate cart, confirm with stale offer under key K_stale -> sticky cart_changed.
    $mutated = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, $versionBeforeConfirm, $world->small, 2));
    $staleKey = IdempotencyKey::of('cp-stale-key');
    $staleReceipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $offer->offerId,
        cartVersion: $versionBeforeConfirm,
        termsHash: $offer->termsHash,
        expectedTotal: $offer->total,
        idempotencyKey: $staleKey,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));
    expect($staleReceipt->isPlaced())->toBeFalse()
        ->and($staleReceipt->rejectionCode)->toBe('cart_changed')
        ->and(DB::table('cmz_orders')->count())->toBe(0);

    // Re-quote at mutated version and confirm under new key K_ok.
    $freshOffer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $mutated->version,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));
    $okKey = IdempotencyKey::of('cp-confirm-ok');
    $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $freshOffer->offerId,
        cartVersion: $mutated->version,
        termsHash: $freshOffer->termsHash,
        expectedTotal: $freshOffer->total,
        idempotencyKey: $okKey,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));

    expect($receipt->isPlaced())->toBeTrue()
        ->and($receipt->replayed)->toBeFalse()
        ->and($receipt->cartVersion)->toBe($mutated->version)
        ->and($receipt->convertedCartVersion)->toBe($mutated->version + 1)
        ->and($receipt->eventId)->not->toBeNull()
        ->and($receipt->orderId)->not->toBeNull();

    $convertedCart = Sales::carts()->find($cart->id);
    expect($convertedCart->state)->toBe(CartState::Converted)
        ->and($convertedCart->version)->toBe($mutated->version + 1);

    $orderId = $receipt->orderId;
    if (! $orderId instanceof OrderId) {
        Assert::fail('Expected confirmed order id.');
    }

    // Accepted offer snapshot is readable via acceptedForOrder.
    $accepted = Sales::confirmedCheckout()->acceptedForOrder($orderId);
    expect($accepted)->not->toBeNull()
        ->and($accepted?->offerId)->toBe($freshOffer->offerId)
        ->and($accepted?->termsHash)->toBe($freshOffer->termsHash);

    // Sticky conflict replay: repeating staleKey AFTER successful placement still returns original cart_changed!
    $staleReplay = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $offer->offerId,
        cartVersion: $versionBeforeConfirm,
        termsHash: $offer->termsHash,
        expectedTotal: $offer->total,
        idempotencyKey: $staleKey,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));
    expect($staleReplay->replayed)->toBeTrue()
        ->and($staleReplay->rejectionCode)->toBe('cart_changed');

    // Disable method & cancel order: replaying okKey MUST still return immutable Placed receipt!
    Shipping::methods()->disable(new DisableMethod($methods['localMethod']));
    Sales::orders()->cancel(new CancelOrder($orderId, CancelReason::Customer));

    $replayed = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $freshOffer->offerId,
        cartVersion: $mutated->version,
        termsHash: $freshOffer->termsHash,
        expectedTotal: $freshOffer->total,
        idempotencyKey: $okKey,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    ));
    expect($replayed->isPlaced())->toBeTrue()
        ->and($replayed->replayed)->toBeTrue()
        ->and($replayed->orderId?->value)->toBe($orderId->value)
        ->and($replayed->eventId)->toBe($receipt->eventId);

    // Different input under same key throws IdempotencyConflict.
    expect(fn () => Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $freshOffer->offerId,
        cartVersion: $mutated->version,
        termsHash: $freshOffer->termsHash,
        expectedTotal: Money::of('1.00', 'RUB'),
        idempotencyKey: $okKey,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        testMode: true,
    )))->toThrow(IdempotencyConflict::class);

    // Prune protection: aging receipts past 30 days prunes rejected receipt but preserves placed confirmation receipt.
    DB::table('cmz_operation_receipts')->update(['created_at' => now('UTC')->subDays(45)]);
    Artisan::call('commerz:operations:prune');

    expect(DB::table('cmz_operation_receipts')->where('key', $okKey->value)->count())->toBe(1)
        ->and(DB::table('cmz_operation_receipts')->where('key', $staleKey->value)->count())->toBe(0);
});
