<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Listing\ProductListingRoute;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Records the page each category impression is sent with.
 */
final class ImpressionSpyProductListingRoute extends ProductListingRoute
{
    /**
     * @var list<int>
     */
    public array $impressionPages = [];

    protected function sendImpressionAnalytics(
        SalesChannelContext $context,
        ProductListingResult $productListing,
        CategoryEntity $category,
        Request $request,
    ): void {
        $this->impressionPages[] = $productListing->getPage();

        parent::sendImpressionAnalytics($context, $productListing, $category, $request);
    }
}
