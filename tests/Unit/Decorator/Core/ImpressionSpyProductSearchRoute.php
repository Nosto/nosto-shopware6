<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Search\ProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Records the page each search impression is sent with.
 */
final class ImpressionSpyProductSearchRoute extends ProductSearchRoute
{
    /**
     * @var list<int>
     */
    public array $impressionPages = [];

    protected function sendImpressionAnalytics(
        SalesChannelContext $context,
        ProductListingResult $productListing,
        Request $request,
    ): void {
        $this->impressionPages[] = $productListing->getPage();

        parent::sendImpressionAnalytics($context, $productListing, $request);
    }
}
