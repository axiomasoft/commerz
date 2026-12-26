<?php

declare(strict_types=1);

namespace Commerz\Bench\Profiles;

use Commerz\Bench\BenchContext;
use Commerz\Bench\BenchProfile;
use Commerz\Bench\BenchRunner;
use Commerz\Bench\QueryCounter;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\UpsertProductItem;
use Commerz\Catalog\Products\Data\UpsertProducts;
use Commerz\Catalog\Variants\Data\UpsertVariantItem;
use Commerz\Catalog\Variants\Data\UpsertVariants;
use Commerz\Measures\LocalizedText;

/**
 * Benchmarks batched catalog ingest (`upsertMany` for products and variants) with constant query count.
 */
final class CatalogBulkIngestProfile implements BenchProfile
{
    public function id(): string
    {
        return 'catalog-bulk-ingest';
    }

    public function run(BenchContext $context, QueryCounter $counter): array
    {
        $batchSize = $context->config->tier === 'smoke' ? 20 : 100;
        $label = static fn (string $text): LocalizedText => LocalizedText::of('en', $text);
        $nonce = bin2hex(random_bytes(3));
        $createdProducts = [];

        $ops = [];
        $ops[] = BenchRunner::measure($context->config, $counter, $this->id(), 'upsert_products_batch', function (int $i) use ($context, $batchSize, $label, $nonce, &$createdProducts): void {
            $items = [];
            for ($k = 0; $k < $batchSize; $k++) {
                $items[] = new UpsertProductItem(
                    type: $context->productTypeId,
                    handle: "ingest-{$nonce}-{$i}-{$k}",
                    name: $label("Ingest {$i}-{$k}"),
                    attributes: ['material' => 'cotton', 'gram_weight' => 250, 'featured' => false],
                );
            }
            $result = Catalog::products()->upsertMany(new UpsertProducts($items));
            $createdProducts = array_map(static fn ($p) => $p->id, $result->products);
        }, iterations: $context->config->tier === 'smoke' ? 1 : 3);

        $variantUpserted = 0;
        $ops[] = BenchRunner::measure($context->config, $counter, $this->id(), 'upsert_variants_batch', function () use (&$createdProducts, $nonce, &$variantUpserted): void {
            $items = [];
            foreach ($createdProducts as $k => $productId) {
                $items[] = new UpsertVariantItem(
                    product: $productId,
                    sku: "ING-{$nonce}-{$k}",
                    axes: ['color' => 'red'],
                );
            }
            $result = Catalog::variants()->upsertMany(new UpsertVariants($items));
            $variantUpserted = $result->createdCount + $result->updatedCount;
        }, iterations: 1);

        return [
            'operations' => $ops,
            'explain_checks' => [],
            'correctness_checks' => [
                [
                    'profile' => $this->id(),
                    'name' => 'batch_ingested',
                    'passed' => $variantUpserted === count($createdProducts) && $variantUpserted > 0,
                    'detail' => "variantsUpserted={$variantUpserted}",
                ],
            ],
        ];
    }
}
