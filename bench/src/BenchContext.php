<?php

declare(strict_types=1);

namespace Commerz\Bench;

use Commerz\Catalog\ProductTypes\Data\ProductTypeId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Pricing\PriceLists\Data\PriceListId;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\StoreId;
use Illuminate\Database\Connection;

/**
 * Deterministic handles and metadata returned by {@see Seeder} for benchmark profiles.
 */
final readonly class BenchContext
{
    /**
     * @param  list<string>  $productIds
     * @param  list<string>  $variantIds
     * @param  list<string>  $productHandles
     * @param  list<string>  $categoryIds
     * @param  list<string>  $stockItemIds
     * @param  array<string, int|float>  $dataset
     */
    public function __construct(
        public BenchConfig $config,
        public Connection $connection,
        public StoreId $storeId,
        public ChannelId $channelId,
        public ProductTypeId $productTypeId,
        public PriceListId $priceListId,
        public LocationId $locationId,
        public string $colorOptionId,
        public string $materialAttrId,
        public string $weightAttrId,
        public string $featuredAttrId,
        public string $deepHandleCursor,
        public array $productIds,
        public array $variantIds,
        public array $productHandles,
        public array $categoryIds,
        public array $stockItemIds,
        public array $dataset,
    ) {}
}
