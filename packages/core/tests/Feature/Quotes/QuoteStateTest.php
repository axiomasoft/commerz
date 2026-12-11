<?php

declare(strict_types=1);

use Commerz\Context\CommerceContext;
use Commerz\Errors\InvalidCommand;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\DeliveryCharge;
use Commerz\Quotes\Data\QuoteInput;
use Commerz\Quotes\Data\QuoteLine;
use Commerz\Quotes\Data\QuoteLineInput;
use Commerz\Quotes\Data\QuoteState;
use Commerz\Stores\Data\ChannelId;
use Commerz\Testkit\Fakes\FakeSellables;

/**
 * @param  array<int|string, string>  $lines  line id => unit price (quantity 1)
 */
function qsState(array $lines): QuoteState
{
    $context = CommerceContext::for(
        ChannelId::fromString('0190a000-0000-7000-8000-000000000001'),
        Currency::of('RUB'),
        'ru',
        new DateTimeImmutable('2026-10-08T12:00:00Z'),
    );
    $inputs = [];

    foreach ($lines as $id => $price) {
        $inputs[] = new QuoteLineInput((string) $id, FakeSellables::snapshot("item-{$id}", Money::of($price, 'RUB')), 1);
    }

    $state = QuoteState::start(new QuoteInput($context, $inputs));

    foreach ($inputs as $input) {
        $unitPrice = $input->sellable->basePrice;
        if (! $unitPrice instanceof Money) {
            throw new RuntimeException('Expected a base price.');
        }

        $state = $state->withLine(new QuoteLine($input->lineId, $input->sellable, 1, $unitPrice, null, false, 'test'));
    }

    return $state;
}

function qsOrder(string $amount, string $explanation = 'promo'): Adjustment
{
    return Adjustment::order(Money::of($amount, 'RUB')->negate(), 'test', $explanation);
}

/**
 * @param  list<Adjustment>  $shares
 * @return list<string>
 */
function qsShares(array $shares): array
{
    return array_map(static fn (Adjustment $share): string => $share->lineId.'='.$share->amount->toDecimal(), $shares);
}

it('spreads an order adjustment over the lines to the kopeck, largest remainder first', function (): void {
    $state = qsState(['a' => '100.00', 'b' => '100.00', 'c' => '100.00'])->withAdjustment(qsOrder('100.00'));

    expect(qsShares($state->allocatedOrderAdjustments()))->toBe(['a=-33.34', 'b=-33.33', 'c=-33.33']);
});

it('spreads order adjustments one after another over what is left', function (): void {
    $state = qsState(['a' => '100.00', 'b' => '50.00'])
        ->withAdjustment(qsOrder('90.00', 'first'))
        ->withAdjustment(qsOrder('30.00', 'second'));
    $shares = $state->allocatedOrderAdjustments();

    expect(qsShares($shares))->toBe(['a=-60.00', 'b=-30.00', 'a=-20.00', 'b=-10.00'])
        ->and(array_map(static fn (Adjustment $share): string => $share->explanation, $shares))->toBe(['first', 'first', 'second', 'second']);
});

it('weights shares by the line net after line adjustments and keeps numeric-looking ids', function (): void {
    $state = qsState(['1' => '100.00', '2' => '100.00'])
        ->withAdjustment(Adjustment::line('1', Money::of('50.00', 'RUB')->negate(), 'test', 'line'))
        ->withAdjustment(qsOrder('30.00'));

    expect(qsShares($state->allocatedOrderAdjustments()))->toBe(['1=-10.00', '2=-20.00']);
});

it('omits zero shares and ignores line and delivery adjustments', function (): void {
    $state = qsState(['a' => '0.00', 'b' => '10.00'])
        ->withAdjustment(Adjustment::line('b', Money::of('1.00', 'RUB')->negate(), 'test', 'line'))
        ->withAdjustment(qsOrder('5.00'));

    expect(qsShares($state->allocatedOrderAdjustments()))->toBe(['b=-5.00'])
        ->and(qsState(['a' => '10.00'])->allocatedOrderAdjustments())->toBe([]);
});

it('resolves numeric line ids independently and totals them without a full adjustment scan', function (): void {
    $state = qsState(['1' => '10.00', '10' => '3.00', '2' => '1.00'])
        ->withAdjustment(Adjustment::line('1', Money::of('2.00', 'RUB')->negate(), 'test', 'line'))
        ->withAdjustment(Adjustment::line('10', Money::of('1.00', 'RUB')->negate(), 'test', 'line'));

    expect($state->line('1')?->unitPrice->toDecimal())->toBe('10.00')
        ->and($state->line('10')?->unitPrice->toDecimal())->toBe('3.00')
        ->and($state->line('2')?->unitPrice->toDecimal())->toBe('1.00')
        ->and($state->line('11'))->toBeNull()
        ->and($state->lineNet('1')->toDecimal())->toBe('8.00')
        ->and($state->lineNet('10')->toDecimal())->toBe('2.00')
        ->and($state->itemsNet()->toDecimal())->toBe('11.00');
});

it('folds line adjustments onto the subtotal when their own sum does not fit int64', function (): void {
    $half = intdiv(PHP_INT_MIN, 2) - 1;
    $unit = Money::ofMinor(PHP_INT_MAX, 'JPY');
    $context = CommerceContext::for(
        ChannelId::fromString('0190a000-0000-7000-8000-000000000001'),
        Currency::of('JPY'),
        'ja',
        new DateTimeImmutable('2026-10-08T12:00:00Z'),
    );
    $input = new QuoteLineInput('a', FakeSellables::snapshot('a', $unit), 1);
    $state = QuoteState::start(new QuoteInput($context, [$input]))
        ->withLine(new QuoteLine($input->lineId, $input->sellable, 1, $unit, null, false, 'test'))
        ->withAdjustment(Adjustment::line('a', Money::ofMinor($half, 'JPY'), 'test', 'a'))
        ->withAdjustment(Adjustment::line('a', Money::ofMinor($half, 'JPY'), 'test', 'b'));

    // PHP_INT_MAX + (PHP_INT_MIN - 2) = -3. The adjustment sum itself does not fit int64.
    expect($state->lineNet('a')->amountMinor)->toBe(-3);
});

it('reports an overflowing line net from the read, after the adjustment is accepted', function (): void {
    $unit = Money::ofMinor(PHP_INT_MIN, 'JPY');
    $context = CommerceContext::for(
        ChannelId::fromString('0190a000-0000-7000-8000-000000000001'),
        Currency::of('JPY'),
        'ja',
        new DateTimeImmutable('2026-10-08T12:00:00Z'),
    );
    $input = new QuoteLineInput('a', FakeSellables::snapshot('a'), 1);
    $state = QuoteState::start(new QuoteInput($context, [$input]))
        ->withLine(new QuoteLine($input->lineId, $input->sellable, 1, $unit, null, false, 'test'))
        ->withAdjustment(Adjustment::line('a', Money::ofMinor(-1, 'JPY'), 'test', 'a'));

    expect(fn () => $state->lineNet('a'))->toThrow(
        fn (InvalidCommand $e): bool => $e->code() === 'money.overflow',
    );
});

it('refuses order adjustments above the items total', function (): void {
    $state = qsState(['a' => '10.00'])->withAdjustment(qsOrder('6.00'))->withAdjustment(qsOrder('5.00'));

    expect(fn () => $state->allocatedOrderAdjustments())->toThrow(
        fn (InvalidCommand $e): bool => $e->code() === 'quotes.negative_total',
    );
});

it('reports the delivery price after delivery adjustments', function (): void {
    $charge = new DeliveryCharge('courier', 'Courier', 'acme', Money::of('300.00', 'RUB'));
    $state = qsState(['a' => '10.00']);

    expect($state->deliveryNet())->toBeNull()
        ->and($state->withDelivery($charge)->deliveryNet()?->toDecimal())->toBe('300.00')
        ->and($state->withDelivery($charge)
            ->withAdjustment(Adjustment::delivery(Money::of('120.00', 'RUB')->negate(), 'test', 'free part'))
            ->withAdjustment(qsOrder('1.00'))
            ->deliveryNet()?->toDecimal())->toBe('180.00');
});
