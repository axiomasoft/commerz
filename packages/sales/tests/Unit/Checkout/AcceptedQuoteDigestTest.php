<?php

declare(strict_types=1);

use Commerz\Context\CommerceContext;
use Commerz\Errors\InvalidCommand;
use Commerz\Measures\UnitPrice;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Money\Rate;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\DeliveryCharge;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Data\QuoteTotals;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Exceptions\QuoteCompositionChanged;
use Commerz\Sales\Errors\Enums\SalesErrorCode;
use Commerz\Sales\Errors\SalesProblemDefinitions;
use Commerz\Sellable\SellingPlan;
use Commerz\Stores\Data\ChannelId;
use Commerz\Testkit\Fakes\FakeSellables;
use Packman\Errors\Data\ProblemDefinition;

/**
 * @param  list<Adjustment>  $discounts
 * @param  list<TaxLine>  $taxes
 */
function aqdLine(
    string $id = '1',
    string $currency = 'RUB',
    array $discounts = [],
    array $taxes = [],
    ?UnitPrice $unit = null,
    ?SellingPlan $plan = null,
    ?string $gift = null,
    string $name = 'Item',
): QuotedLine {
    $price = Money::ofMinor(10000, $currency);

    return new QuotedLine(
        $id, FakeSellables::snapshot('sku', $price, name: $name), 1, $price, null, true, 'base', $price,
        $discounts, $taxes, $price, $unit, $gift !== null, $gift, $plan,
    );
}

/**
 * @param  list<QuotedLine>  $lines
 * @param  list<Adjustment>  $orderAdjustments
 * @param  list<Adjustment>  $deliveryAdjustments
 * @param  list<TaxLine>  $taxes
 * @param  list<string>  $codes
 */
function aqdDigest(
    array $lines,
    ?DeliveryCharge $delivery = null,
    array $orderAdjustments = [],
    array $deliveryAdjustments = [],
    array $taxes = [],
    array $codes = [],
    ?Money $dueNow = null,
): string {
    $zero = Money::zero('RUB');
    $total = Money::ofMinor(10000, 'RUB');

    return AcceptedQuoteDigest::fromQuote(new QuoteResult(
        CommerceContext::for(ChannelId::generate(), Currency::of('RUB')), $lines, $orderAdjustments, $delivery, $deliveryAdjustments,
        $taxes, new QuoteTotals($total, $zero, $zero, $zero, $total), [], $codes, hash('sha256', random_bytes(8)),
        dueNowAmount: $dueNow,
    ))->value();
}

it('restores a v1 digest independently of the input fingerprint and calculation time', function (): void {
    $wire = aqdDigest([aqdLine()]);

    expect($wire)->toMatch('/\Av1:[a-f0-9]{64}\z/')
        ->and(AcceptedQuoteDigest::fromString($wire)->value())->toBe(aqdDigest([aqdLine(name: 'Renamed')]));
});

it('rejects malformed or unknown wire digests', function (string $wire): void {
    expect(fn () => AcceptedQuoteDigest::fromString($wire))->toThrow(InvalidCommand::class);
})->with([
    '', 'v1:'.str_repeat('f', 63), 'v1:'.str_repeat('0', 65), 'v1:'.str_repeat('A', 64),
    'v1:'.str_repeat('g', 64), 'v2:'.str_repeat('a', 64), 'v1:'.str_repeat('0', 64)."\n",
]);

it('rejects duplicate line ids', function (): void {
    expect(fn () => aqdDigest([aqdLine(), aqdLine()]))->toThrow(InvalidCommand::class);
});

it('sorts lines, codes, taxes and full adjustment tuples without dropping duplicates', function (): void {
    $off = Money::ofMinor(-1, 'RUB');
    $discounts = [Adjustment::line('1', $off, 'promo', 'One', '01'), Adjustment::line('1', $off, 'promo', 'Two', '1')];
    $taxes = [
        new TaxLine(AdjustmentTarget::Line, '1', 'vat', Rate::bp(2000), Money::ofMinor(50, 'RUB'), true),
        new TaxLine(AdjustmentTarget::Line, '1', 'vat', Rate::bp(2000), Money::ofMinor(51, 'RUB'), true),
    ];
    $order = [Adjustment::order($off, 'a', 'First'), Adjustment::order($off, 'b', 'Second')];
    $shipping = [Adjustment::delivery($off, 'a', 'First'), Adjustment::delivery($off, 'b', 'Second')];
    $lines = [aqdLine(discounts: $discounts, taxes: $taxes), aqdLine('01')];
    $digest = aqdDigest($lines, null, $order, $shipping, $taxes, ['1', '01']);
    $reordered = [aqdLine('01'), aqdLine(discounts: array_reverse($discounts), taxes: array_reverse($taxes))];

    expect(aqdDigest($reordered, null, array_reverse($order), array_reverse($shipping), array_reverse($taxes), ['01', '1']))->toBe($digest)
        ->and(aqdDigest($lines, null, $order, [...$shipping, $shipping[0]], $taxes, ['1', '01']))->not->toBe($digest);
});

it('distinguishes included tax rates, currencies, measurements, gifts and plans at the same total', function (): void {
    $vat = static fn (int $bp): TaxLine => new TaxLine(AdjustmentTarget::Line, '1', 'vat', Rate::bp($bp), Money::ofMinor(50, 'RUB'), true);
    $price = Money::ofMinor(10000, 'RUB');
    $digest = aqdDigest([aqdLine()]);

    expect(aqdDigest([aqdLine(taxes: [$vat(1000)])]))->not->toBe(aqdDigest([aqdLine(taxes: [$vat(2000)])]))
        ->and(aqdDigest([aqdLine()], taxes: [$vat(1000)]))->not->toBe(aqdDigest([aqdLine()], taxes: [$vat(2000)]))
        ->and(aqdDigest([aqdLine(currency: 'USD')]))->not->toBe($digest)
        ->and(aqdDigest([aqdLine(unit: UnitPrice::perLiter($price))]))->not->toBe(aqdDigest([aqdLine(unit: UnitPrice::perKilogram($price))]))
        ->and(aqdDigest([aqdLine(gift: 'a')]))->not->toBe(aqdDigest([aqdLine(gift: 'b')]))
        ->and(aqdDigest([aqdLine(plan: SellingPlan::recurring('plan', 'Plan'))]))
        ->not->toBe(aqdDigest([aqdLine(plan: SellingPlan::recurring('plan', 'Plan', intervalCount: 2))]));
});

it('distinguishes no delivery from free delivery and binds carrier, codes, discounts and payment split', function (): void {
    $lines = [aqdLine()];
    $digest = aqdDigest($lines);
    $free = new DeliveryCharge('standard', 'Free', 'first', Money::zero('RUB'));
    $off = Money::ofMinor(-1, 'RUB');

    expect(aqdDigest($lines, $free))->not->toBe($digest)
        ->and(aqdDigest($lines, $free))->not->toBe(aqdDigest($lines, new DeliveryCharge('standard', 'Free', 'second', Money::zero('RUB'))))
        ->and(aqdDigest($lines, codes: ['1']))->not->toBe($digest)
        ->and(aqdDigest($lines, orderAdjustments: [Adjustment::order($off, 'first', 'Discount')]))
        ->not->toBe(aqdDigest($lines, orderAdjustments: [Adjustment::order($off, 'second', 'Discount')]))
        ->and(aqdDigest($lines, dueNow: Money::ofMinor(5000, 'RUB')))->not->toBe($digest);
});

it('exposes a nonretryable 409 without disclosing quote details', function (): void {
    $error = new QuoteCompositionChanged;
    $definitions = array_filter((new SalesProblemDefinitions)->definitions(), static fn (ProblemDefinition $definition): bool => $definition->code === SalesErrorCode::QuoteCompositionChanged);

    expect($error->code())->toBe('sales.quote_composition_changed')
        ->and($error->errorDescriptor()->retryable)->toBeFalse()
        ->and($error->errorDescriptor()->details)->toBe([])
        ->and($error->context())->toBe([])
        ->and(array_first($definitions)?->defaultStatus)->toBe(409);
});
