<?php

declare(strict_types=1);

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\UnpublishProduct;
use Commerz\Catalog\Listings\Enums\ListingStatus;
use Commerz\Context\CommerceContext;
use Commerz\EndToEnd\Support\CommittedDatabase;
use Commerz\EndToEnd\Support\ShopWorld;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Facades\Commerz;
use Commerz\Identity\IdempotencyKey;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\ListPriceLists;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Quotes\Exceptions\QuoteFailed;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Carts\Data\ChangeQuantity;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\RemoveCartLine;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Data\SetCartPickupPoint;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Sales as SalesRoot;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\DisableMethod;
use Commerz\Shipping\Methods\Data\MethodId;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\Options\Exceptions\DeliveryUnavailable;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\PickupPoints\Enums\PickupPointStatus;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ArchiveStore;
use Commerz\Stores\Enums\ChannelStatus;
use Commerz\Stores\Enums\StoreStatus;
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

/**
 * Starts a separate PostgreSQL connection (Transaction A) holding a transaction-scoped advisory lock,
 * runs `$action` on the main connection (Transaction B), and verifies Transaction B waited on the
 * opposing advisory lock mode until Transaction A committed.
 *
 * @param  'shared'|'exclusive'  $holderMode
 * @param  callable(): mixed  $action
 * @return array{sawWaiter: bool, observedBeforeCommit: mixed, committedAtUs: int, actionFinishedAtUs: int, actionResult: mixed}
 */
function cpRunTwoConnectionFence(string $holderMode, string $verifySql, callable $action, ?string $holderMutationSql = null): array
{
    $connection = DB::connection();
    $rawConfig = $connection->getConfig();
    $config = is_array($rawConfig) ? $rawConfig : [];
    $host = is_string($config['host'] ?? null) ? $config['host'] : '127.0.0.1';
    $port = is_int($config['port'] ?? null) || is_string($config['port'] ?? null) ? (string) $config['port'] : '5432';
    $database = is_string($config['database'] ?? null) ? $config['database'] : '';
    $username = is_string($config['username'] ?? null) ? $config['username'] : '';
    $password = is_string($config['password'] ?? null) ? $config['password'] : '';
    $searchPath = is_string($config['search_path'] ?? null)
        ? $config['search_path']
        : (is_string($config['schema'] ?? null) ? $config['schema'] : null);

    $script = <<<'PHP'
<?php
declare(strict_types=1);

$payload = json_decode((string) stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$pdo = new PDO($payload['dsn'], $payload['username'], $payload['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
if (is_string($payload['searchPath']) && $payload['searchPath'] !== '') {
    $pdo->exec('SET search_path TO ' . $payload['searchPath']);
}
$pdo->beginTransaction();
$lockFn = $payload['holderMode'] === 'shared' ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';
$expectedWaitMode = $payload['holderMode'] === 'shared' ? 'ExclusiveLock' : 'ShareLock';
$pdo->query("SELECT {$lockFn}(1129142785, 1)")->fetch();
if (is_string($payload['holderMutationSql']) && $payload['holderMutationSql'] !== '') {
    $pdo->exec($payload['holderMutationSql']);
}
fwrite(STDOUT, "READY\n");
fflush(STDOUT);

$deadline = microtime(true) + 4.0;
$sawWaiter = false;
while (microtime(true) < $deadline) {
    $stmt = $pdo->prepare(
        "SELECT count(*) FROM pg_locks
         WHERE locktype = 'advisory'
           AND classid = 1129142785
           AND objid = 1
           AND mode = ?
           AND NOT granted
           AND pid <> pg_backend_pid()"
    );
    $stmt->execute([$expectedWaitMode]);
    if ((int) $stmt->fetchColumn() > 0) {
        $sawWaiter = true;
        break;
    }
    usleep(10_000);
}

$observed = $pdo->query($payload['verifySql'])->fetchColumn();
$committedAtUs = (int) round(microtime(true) * 1_000_000);
$pdo->commit();

fwrite(STDOUT, json_encode([
    'sawWaiter' => $sawWaiter,
    'observedBeforeCommit' => $observed,
    'committedAtUs' => $committedAtUs,
], JSON_THROW_ON_ERROR) . "\n");
fflush(STDOUT);
PHP;

    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $input = json_encode([
        'dsn' => "pgsql:host={$host};port={$port};dbname={$database}",
        'username' => $username,
        'password' => $password,
        'searchPath' => $searchPath,
        'holderMode' => $holderMode,
        'verifySql' => $verifySql,
        'holderMutationSql' => $holderMutationSql,
    ], JSON_THROW_ON_ERROR);

    $inlineCode = preg_replace('/\A<\?php\s*/', '', $script);
    $proc = proc_open([PHP_BINARY, '-r', (string) $inlineCode], $spec, $pipes);

    if (! is_resource($proc)) {
        Assert::fail('Failed to launch second PostgreSQL connection worker.');
    }

    fwrite($pipes[0], $input);
    fclose($pipes[0]);

    $readyLine = fgets($pipes[1]);
    if ($readyLine === false || trim($readyLine) !== 'READY') {
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        Assert::fail('Second PG connection failed before READY: '.(string) $stderr);
    }

    $actionResult = $action();
    $actionFinishedAtUs = (int) round(microtime(true) * 1_000_000);

    $jsonLine = fgets($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($exitCode !== 0 || ! is_string($jsonLine) || trim($jsonLine) === '') {
        Assert::fail("Second PG connection exited with {$exitCode}: ".(string) $stderr);
    }

    /** @var array{sawWaiter: bool, observedBeforeCommit: mixed, committedAtUs: int} $decoded */
    $decoded = json_decode(trim($jsonLine), true, 16, JSON_THROW_ON_ERROR);

    return [
        'sawWaiter' => $decoded['sawWaiter'],
        'observedBeforeCommit' => $decoded['observedBeforeCommit'],
        'committedAtUs' => $decoded['committedAtUs'],
        'actionFinishedAtUs' => $actionFinishedAtUs,
        'actionResult' => $actionResult,
    ];
}

it('enforces WriterFence across two PG connections for pickup point disable, price mutation, listing unpublish, store archive, and confirm', function (): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    // 1) Transaction A holds SaleTermsGuard::shared(); Transaction B disables pickup point and waits on exclusive() until A commits.
    $pickupFence = cpRunTwoConnectionFence(
        holderMode: 'shared',
        verifySql: "SELECT status FROM cmz_shipping_pickup_points WHERE provider = 'local' AND code = 'p1'",
        action: static fn () => Shipping::pickupPoints()->disable('local', 'p1'),
    );

    expect($pickupFence['sawWaiter'])->toBeTrue()
        ->and($pickupFence['observedBeforeCommit'])->toBe('active')
        ->and($pickupFence['actionFinishedAtUs'])->toBeGreaterThanOrEqual($pickupFence['committedAtUs'])
        ->and(Shipping::pickupPoints()->findView('local', 'p1')->status)->toBe(PickupPointStatus::Disabled);

    // Re-enable point for next check.
    Shipping::pickupPoints()->enable('local', 'p1');

    // 2) Transaction A holds SaleTermsGuard::shared(); Transaction B mutates price and waits on exclusive() until A commits.
    $retailList = Pricing::priceLists()->list(new ListPriceLists)->items[0];
    $smallRef = (string) $world->small;
    $priceFence = cpRunTwoConnectionFence(
        holderMode: 'shared',
        verifySql: "SELECT amount_minor FROM cmz_prices WHERE sellable_ref = '{$smallRef}' LIMIT 1",
        action: static fn () => Pricing::prices()->set(new SetPrice($retailList->id, $world->small, Money::of('1500.00', 'RUB'))),
    );

    $observedPriceBefore = $priceFence['observedBeforeCommit'];
    $updatedPriceRaw = DB::table('cmz_prices')->where('sellable_ref', $smallRef)->value('amount_minor');

    expect($priceFence['sawWaiter'])->toBeTrue()
        ->and(is_int($observedPriceBefore) || is_string($observedPriceBefore) ? (int) $observedPriceBefore : -1)->toBe(100_000)
        ->and($priceFence['actionFinishedAtUs'])->toBeGreaterThanOrEqual($priceFence['committedAtUs'])
        ->and(is_int($updatedPriceRaw) || is_string($updatedPriceRaw) ? (int) $updatedPriceRaw : -1)->toBe(150_000);

    // 3) Transaction A holds SaleTermsGuard::shared(); Transaction B unpublishes listing and waits on exclusive() until A commits.
    $mugProductId = Catalog::products()->findByHandle('mug')->id;
    $listingFence = cpRunTwoConnectionFence(
        holderMode: 'shared',
        verifySql: "SELECT status FROM cmz_listings WHERE product_id = '{$mugProductId->value}' AND channel_id = '{$world->channel->value}'",
        action: static fn () => Catalog::listings()->unpublish(new UnpublishProduct($mugProductId, $world->channel)),
    );

    expect($listingFence['sawWaiter'])->toBeTrue()
        ->and($listingFence['observedBeforeCommit'])->toBe(ListingStatus::Published->value)
        ->and($listingFence['actionFinishedAtUs'])->toBeGreaterThanOrEqual($listingFence['committedAtUs'])
        ->and(Catalog::listings()->find($mugProductId, $world->channel)->status)->toBe(ListingStatus::Unpublished);

    // 4) ReaderFence: Transaction A holds exclusive() and disables p1; Transaction B confirms offer, waits on shared(), then sees disabled point and rejects.
    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, $cart->version, $world->small, 1));
    $cart = Sales::conditionalCartChanges()->pickup(new ChangePickup(
        $cart->id,
        $cart->version,
        new PickupChoice('pickup', DeliveryMode::LocalPickup, 'local', 'p1'),
    ));
    $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $cart->version,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
    ));

    $confirmFence = cpRunTwoConnectionFence(
        holderMode: 'exclusive',
        verifySql: 'SELECT count(*) FROM cmz_orders',
        action: static fn () => Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: $offer->total,
            idempotencyKey: IdempotencyKey::of('cp-writer-fence-confirm'),
            scopeRef: 'site:s1',
            subjectRef: 'guest:g1',
        )),
        holderMutationSql: "UPDATE cmz_shipping_pickup_points SET status = 'disabled' WHERE provider = 'local' AND code = 'p1'",
    );

    $receipt = $confirmFence['actionResult'];
    if (! $receipt instanceof PlacementReceipt) {
        Assert::fail('Expected PlacementReceipt from confirm.');
    }

    $observedOrdersBefore = $confirmFence['observedBeforeCommit'];

    expect($confirmFence['sawWaiter'])->toBeTrue()
        ->and(is_int($observedOrdersBefore) || is_string($observedOrdersBefore) ? (int) $observedOrdersBefore : -1)->toBe(0)
        ->and($confirmFence['actionFinishedAtUs'])->toBeGreaterThanOrEqual($confirmFence['committedAtUs'])
        ->and($receipt->isPlaced())->toBeFalse()
        ->and($receipt->rejectionCode)->toBe('pickup_unavailable')
        ->and(DB::table('cmz_orders')->count())->toBe(0)
        ->and(DB::table('cmz_stock_reservations')->count())->toBe(0);

    // 5) Transaction A holds SaleTermsGuard::shared(); Transaction B archives store (and its active channels) and waits on exclusive() until A commits.
    $storeId = Commerz::channels()->find($world->channel)->store;
    $storeFence = cpRunTwoConnectionFence(
        holderMode: 'shared',
        verifySql: "SELECT status FROM cmz_stores WHERE id = '{$storeId->value}'",
        action: static fn () => Commerz::stores()->archive(new ArchiveStore($storeId)),
    );

    expect($storeFence['sawWaiter'])->toBeTrue()
        ->and($storeFence['observedBeforeCommit'])->toBe(StoreStatus::Active->value)
        ->and($storeFence['actionFinishedAtUs'])->toBeGreaterThanOrEqual($storeFence['committedAtUs'])
        ->and(Commerz::stores()->find($storeId)->status)->toBe(StoreStatus::Archived)
        ->and(Commerz::channels()->find($world->channel)->status)->toBe(ChannelStatus::Archived);
});

it('rejects bare cart pickupPoint without validated delivery when require_delivery is false', function (): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    $previousRequireDelivery = config('commerz-sales.checkout.require_delivery', true);
    config()->set('commerz-sales.checkout.require_delivery', false);
    foreach ([SalesOptions::class, Checkout::class, ConfirmedCheckout::class, SalesRoot::class] as $abstract) {
        app()->forgetInstance($abstract);
    }

    try {
        $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
        $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->mug, 1));

        // Attach an unvalidated pickup point without selecting any delivery method.
        $unvalidated = new PickupPointDestination(
            'nonexistent-point',
            'local',
            DeliveryMode::LocalPickup,
            new Address('RU', city: 'Москва', lines: ['Фейковая, 1']),
        );
        $cart = Sales::carts()->setPickupPoint(new SetCartPickupPoint($cart->id, $unvalidated));

        $quote = Sales::carts()->quote($cart->id);
        expect($quote->delivery)->toBeNull();

        expect(fn () => Sales::checkout()->place(new PlaceOrder(
            $cart->id,
            $quote->total,
            IdempotencyKey::of('cp-b2-unvalidated-pickup'),
        )))->toThrow(ShippingAddressRequired::class);

        expect(fn () => Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id,
            expectedVersion: $cart->version,
            scopeRef: 'site:s1',
            subjectRef: 'guest:g1',
        )))->toThrow(ShippingAddressRequired::class);

        expect(DB::table('cmz_orders')->count())->toBe(0)
            ->and(DB::table('cmz_stock_reservations')->count())->toBe(0);
    } finally {
        config()->set('commerz-sales.checkout.require_delivery', $previousRequireDelivery);
        foreach ([SalesOptions::class, Checkout::class, ConfirmedCheckout::class, SalesRoot::class] as $abstract) {
            app()->forgetInstance($abstract);
        }
    }
});

it('uses the authoritative pickup point address for both delivery pricing and tax calculation when point tax zone changes before quote', function (): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    // Add a regional tax zone RU-SPE with 10% VAT (1000 bp) vs default RU 20% VAT (2000 bp).
    Pricing::taxes()->defineZone(new DefineTaxZone('ru_spe', 'Saint Petersburg', [new TaxZoneMember('RU', 'RU-SPE')]));
    Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru_spe', 1000, 'vat'));

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $world->mug, 1));
    $stalePoint = new PickupPointDestination(
        'p1',
        'local',
        DeliveryMode::LocalPickup,
        new Address('RU', city: 'Москва', lines: ['Проезд Макетов, 1']),
        name: 'Пункт 1',
    );
    $cart = Sales::carts()->selectDelivery(new SelectDelivery($cart->id, 'pickup', DeliveryMode::LocalPickup, $stalePoint));

    $beforeQuote = Sales::carts()->quote($cart->id);
    expect($beforeQuote->taxLines)->not->toBeEmpty()
        ->and($beforeQuote->taxLines[0]->rate->basisPoints)->toBe(2000);

    // Update pickup point p1 in DB to RU-SPE without modifying cmz_carts.pickup_point.
    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'local',
        'p1',
        LocalizedText::of('ru', 'Пункт 1 СПб'),
        new Address('RU', region: 'RU-SPE', city: 'Санкт-Петербург', lines: ['Невский пр., 10']),
        DeliveryMode::LocalPickup,
        openingHours: '10-18',
    ));

    // Legacy Carts::quote reflects authoritative RU-SPE address in both delivery and tax stage.
    $afterQuote = Sales::carts()->quote($cart->id);
    expect($afterQuote->delivery?->pickupPoint?->address->region)->toBe('RU-SPE')
        ->and($afterQuote->taxLines)->not->toBeEmpty()
        ->and($afterQuote->taxLines[0]->rate->basisPoints)->toBe(1000)
        ->and($afterQuote->totals->taxTotal->amountMinor)->toBeLessThan($beforeQuote->totals->taxTotal->amountMinor);

    // ConfirmedCheckout quote & confirm use the same authoritative RU-SPE address and 10% tax.
    $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $cart->version,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
    ));

    /** @var array{pickupPoint: array{address: array{region: ?string}}} $offerDelivery */
    $offerDelivery = $offer->terms['delivery'];
    $offerPickup = $offerDelivery['pickupPoint'];
    /** @var list<array{taxLines: list<array{rateBp: int}>}> $offerLines */
    $offerLines = $offer->terms['lines'];
    expect($offerPickup['address']['region'])->toBe('RU-SPE')
        ->and($offerLines[0]['taxLines'][0]['rateBp'])->toBe(1000);

    // Moving the pickup point back to RU (20% VAT) between quote and confirm must invalidate the offer.
    Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
        'local',
        'p1',
        LocalizedText::of('ru', 'Пункт 1'),
        new Address('RU', city: 'Москва', lines: ['Проезд Макетов, 1']),
        DeliveryMode::LocalPickup,
        openingHours: '10-18',
    ));

    $rejected = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $offer->offerId,
        cartVersion: $cart->version,
        termsHash: $offer->termsHash,
        expectedTotal: $offer->total,
        idempotencyKey: IdempotencyKey::of('cp-b3-tax-zone-moved'),
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
    ));
    expect($rejected->isPlaced())->toBeFalse()
        ->and($rejected->rejectionCode)->toBe('quote_changed')
        ->and(DB::table('cmz_orders')->count())->toBe(0);
});

it('keeps physical sellableRef and sellerRef only in private execution_refs and never leaks them into public OfferView terms', function (): void {
    $world = ShopWorld::build();
    cpSetupPickup($world);

    $pickupRecordId = Shipping::pickupPoints()->findView('local', 'p1')->id->value;
    $physicalRef = (string) $world->small;
    $sellerRef = 'seller:internal-merchant-42';

    $cart = Sales::carts()->create(new CreateCart(CommerceContext::for($world->channel, Currency::of('RUB'), 'ru')));
    $cart = Sales::conditionalCartChanges()->quantity(new ChangeQuantity($cart->id, $cart->version, $world->small, 1));
    $cart = Sales::conditionalCartChanges()->pickup(new ChangePickup(
        $cart->id,
        $cart->version,
        new PickupChoice('pickup', DeliveryMode::LocalPickup, 'local', 'p1'),
    ));

    // 1) With explicit public alias and non-null internal sellerRef.
    $aliasedOffer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $cart->version,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        sellerRef: $sellerRef,
        aliases: [$physicalRef => 'public-tee-s'],
    ));

    /** @var list<array<string, mixed>> $aliasedLines */
    $aliasedLines = $aliasedOffer->terms['lines'];
    $aliasedTermsJson = json_encode($aliasedOffer->terms, JSON_THROW_ON_ERROR);
    $storedExecutionRefsRaw = DB::table('cmz_checkout_offers')->where('id', $aliasedOffer->offerId)->value('execution_refs');
    $storedExecutionRefs = is_string($storedExecutionRefsRaw) ? $storedExecutionRefsRaw : '';

    expect($aliasedLines[0]['alias'])->toBe('public-tee-s')
        ->and(array_key_exists('sellableRef', $aliasedLines[0]))->toBeFalse()
        ->and(array_key_exists('seller', $aliasedOffer->terms))->toBeFalse()
        ->and(array_key_exists('sellerRef', $aliasedOffer->terms))->toBeFalse()
        ->and(str_contains($aliasedTermsJson, $physicalRef))->toBeFalse()
        ->and(str_contains($aliasedTermsJson, $sellerRef))->toBeFalse()
        ->and(str_contains($aliasedTermsJson, $pickupRecordId))->toBeFalse()
        ->and(str_contains($storedExecutionRefs, $physicalRef))->toBeTrue()
        ->and(str_contains($storedExecutionRefs, $sellerRef))->toBeTrue()
        ->and(str_contains($storedExecutionRefs, $pickupRecordId))->toBeTrue();

    // 2) Without aliases: alias falls back to public SKU, never physical sellableRef.
    $defaultAliasOffer = Sales::confirmedCheckout()->quote(new QuoteOffer(
        cart: $cart->id,
        expectedVersion: $cart->version,
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
    ));

    /** @var list<array<string, mixed>> $defaultLines */
    $defaultLines = $defaultAliasOffer->terms['lines'];
    $defaultTermsJson = json_encode($defaultAliasOffer->terms, JSON_THROW_ON_ERROR);

    expect($defaultLines[0]['alias'])->toBe('TEE-S')
        ->and(array_key_exists('sellableRef', $defaultLines[0]))->toBeFalse()
        ->and(array_key_exists('seller', $defaultAliasOffer->terms))->toBeFalse()
        ->and(str_contains($defaultTermsJson, $physicalRef))->toBeFalse();

    // 3) Confirming with a mismatched sellerRef is rejected via private execution_refs check.
    $mismatchedSellerReceipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $aliasedOffer->offerId,
        cartVersion: $cart->version,
        termsHash: $aliasedOffer->termsHash,
        expectedTotal: $aliasedOffer->total,
        idempotencyKey: IdempotencyKey::of('cp-b4-wrong-seller'),
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        sellerRef: 'seller:other-merchant-99',
        aliases: [$physicalRef => 'public-tee-s'],
    ));

    expect($mismatchedSellerReceipt->isPlaced())->toBeFalse()
        ->and($mismatchedSellerReceipt->rejectionCode)->toBe('quote_changed')
        ->and(DB::table('cmz_orders')->count())->toBe(0);

    // 4) Confirmed AcceptedOffer with matching sellerRef succeeds and keeps public terms clean of physical sellableRef and sellerRef.
    $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
        cart: $cart->id,
        offerId: $aliasedOffer->offerId,
        cartVersion: $cart->version,
        termsHash: $aliasedOffer->termsHash,
        expectedTotal: $aliasedOffer->total,
        idempotencyKey: IdempotencyKey::of('cp-b4-confirm'),
        scopeRef: 'site:s1',
        subjectRef: 'guest:g1',
        sellerRef: $sellerRef,
        aliases: [$physicalRef => 'public-tee-s'],
    ));

    expect($receipt->isPlaced())->toBeTrue();
    $orderId = $receipt->orderId;
    if (! $orderId instanceof OrderId) {
        Assert::fail('Expected confirmed order id.');
    }

    $accepted = Sales::confirmedCheckout()->acceptedForOrder($orderId);
    if ($accepted === null) {
        Assert::fail('Expected accepted offer.');
    }
    $acceptedTermsJson = json_encode($accepted->terms, JSON_THROW_ON_ERROR);
    expect(str_contains($acceptedTermsJson, $physicalRef))->toBeFalse()
        ->and(str_contains($acceptedTermsJson, $sellerRef))->toBeFalse()
        ->and(str_contains($acceptedTermsJson, 'sellableRef'))->toBeFalse()
        ->and(str_contains($acceptedTermsJson, 'sellerRef'))->toBeFalse()
        ->and(array_key_exists('seller', $accepted->terms))->toBeFalse()
        ->and(str_contains($acceptedTermsJson, 'public-tee-s'))->toBeTrue();
});
