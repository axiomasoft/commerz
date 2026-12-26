<?php

declare(strict_types=1);

namespace Commerz\Tests\Feature\Quotes;

use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Identity\SellableRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Ports\Sellables\Exceptions\SellableUnavailable;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Stock\Data\AvailabilityLine;
use Commerz\Ports\Stock\Data\CheckAvailability;
use Commerz\Ports\Stock\Data\ReserveLine;
use Commerz\Ports\Stock\Data\ReserveStock;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteInput;
use Commerz\Quotes\Data\QuoteLineInput;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Commerz\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Exceptions\Registry\UnsupportedContribution;
use Packman\Plugins\Laravel\PluginRegistrar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/** A host CRM's services, priced from its own tariffs: the scenario of api-blueprint §9. */
final readonly class CrmServiceSellables implements SellableProvider
{
    /** @var array<int, array{0: string, 1: string}> */
    private const array SERVICES = [77 => ['Монтаж', '1500.00'], 78 => ['Выезд', '700.00']];

    public function key(): string
    {
        return 'crm.service';
    }

    public function resolve(array $refs, CommerceContext $context): array
    {
        $found = [];

        foreach ($refs as $ref) {
            $service = match ($ref->id) {
                '77' => self::SERVICES[77],
                '78' => self::SERVICES[78],
                default => null,
            };

            if ($service === null) {
                continue;
            }

            [$name, $tariff] = $service;
            $found[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: "SRV-{$ref->id}",
                name: $name,
                kind: SellableKind::Service,
                requiresShipping: false,
                basePrice: Money::of($tariff, 'RUB'),
            );
        }

        return $found;
    }
}

final class CrmPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('flex.crm-commerce', '1.0.0', ['commerz.core']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contribute(SellableProvider::KIND, CrmServiceSellables::class);
    }
}

/** Installs only the core, configured the way a CRM host's config/commerz.php would be. */
#[Group('pg')]
final class CrmScenarioTest extends TestCase
{
    use RefreshDatabase;

    private ?CommerceContext $context = null;

    private function context(): CommerceContext
    {
        return $this->context ?? throw new LogicException('CommerceContext not initialized.');
    }

    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('commerz.stock', 'unlimited');
        $app['config']->set('commerz.plugins', [CrmPlugin::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $store = Commerz::stores()->create(new CreateStore(code: 'crm', name: 'CRM', defaultCurrency: Currency::of('RUB')));
        $channel = Commerz::channels()->create(new CreateChannel(
            store: $store->id, code: 'manager', name: 'Менеджер', currencies: [Currency::of('RUB')], locales: ['ru'], pricesIncludeTax: true,
        ));
        $this->context = CommerceContext::for($channel->id, Currency::of('RUB'), 'ru');
    }

    #[Test]
    public function it_quotes_host_services_with_only_the_core_installed(): void
    {
        $sellables = Commerz::sellables()->resolveMany([SellableRef::of('crm.service', '77'), SellableRef::of('crm.service', '78')], $this->context());

        $quote = Commerz::quotes()->run(new QuoteInput($this->context(), [
            new QuoteLineInput('1', $sellables['crm.service:77'], 2),
            new QuoteLineInput('2', $sellables['crm.service:78'], 1),
        ]));

        self::assertEquals(Money::of('3700.00', 'RUB'), $quote->total);
        self::assertSame(
            [['SRV-77', '3000.00', 'sellable', true], ['SRV-78', '700.00', 'sellable', true]],
            array_map(static fn (QuotedLine $line): array => [$line->sellable->sku, $line->subtotal->toDecimal(), $line->priceSource, $line->taxIncluded], $quote->lines),
        );
        self::assertSame([], $quote->taxLines);
        self::assertNull($quote->delivery);
    }

    #[Test]
    public function it_treats_stock_as_unlimited_when_the_host_chose_it(): void
    {
        $service = SellableRef::of('crm.service', '77');

        $answer = app(StockAvailability::class)->check(new CheckAvailability($this->context()->channel, [new AvailabilityLine($service, 1000)]));
        $reserved = app(StockReservations::class)->reserve(new ReserveStock('order:1', $this->context()->channel, [new ReserveLine($service, 3)]));

        self::assertTrue($answer->isSatisfiable());
        self::assertNull($answer->line($service)?->available);
        self::assertSame(3, $reserved->lines[0]->quantity);
        self::assertSame([], $reserved->lines[0]->allocations);
    }

    #[Test]
    public function it_reports_unknown_services_and_types_without_a_provider(): void
    {
        try {
            Commerz::sellables()->resolve(SellableRef::of('crm.service', '404'), $this->context());
            self::fail('expected SellableUnavailable');
        } catch (SellableUnavailable $e) {
            self::assertSame('crm.service:404', $e->sellable);
        }

        $this->expectException(UnsupportedContribution::class);
        $this->expectExceptionMessage('sellable_provider/variant');
        Commerz::sellables()->resolve(SellableRef::of('variant', '1'), $this->context());
    }
}
