<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Struct;

use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Framework\Struct\Struct;

/**
 * Added by the Nosto listing route to its result, and sent by CategoryImpressionSubscriber.
 *
 * The properties are private on purpose: Struct's JSON serialization and clone can't see them. So a JSON response
 * never contains them, and cloning doesn't reassign the readonly properties. If the extension is still on the result
 * when the Store API encodes it (e.g. a listener stopped the result event), only its name and apiAlias are in the
 * response.
 */
class CategoryImpression extends Struct
{
    public const EXTENSION_NAME = 'nostoCategoryImpression';

    /**
     * @param list<string> $productIds
     */
    public function __construct(
        private readonly CategoryEntity $category,
        private readonly int $page,
        private readonly array $productIds,
    ) {
    }

    /**
     * Takes the product ids now: subscribers may change the listing before the impression is sent.
     */
    public static function fromListing(
        ProductListingResult $productListing,
        CategoryEntity $category,
        int $page,
    ): self {
        return new self(
            $category,
            $page,
            array_map(
                static fn (ProductEntity $product): string => $product->getId(),
                self::getProducts($productListing),
            ),
        );
    }

    /**
     * Only full product entities: the impression needs their id or product number. Other elements (e.g. partial
     * entities) are skipped instead of failing the listing.
     *
     * @return list<ProductEntity>
     */
    public static function getProducts(ProductListingResult $productListing): array
    {
        return array_values(array_filter(
            $productListing->getElements(),
            static fn (mixed $product): bool => $product instanceof ProductEntity,
        ));
    }

    public function getCategory(): CategoryEntity
    {
        return $this->category;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    /**
     * @return list<string>
     */
    public function getProductIds(): array
    {
        return $this->productIds;
    }
}
