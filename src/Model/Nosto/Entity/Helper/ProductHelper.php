<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Nosto\Entity\Helper;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Enums\StockFieldOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\Event\ProductLoadExistingCriteriaEvent;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\Event\ProductLoadExistingParentCriteriaEvent;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\Event\ProductReloadCriteriaEvent;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProduct;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProductConverter;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\ProductFieldSets;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\LabelTextFilter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\RangeSliderFilter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\Values\FilterValue;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\Values\FilterVisual;
use Nosto\NostoIntegration\Struct\FiltersExtension;
use Nosto\NostoIntegration\Struct\IdToFieldMapping;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\RepositoryIterator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

class ProductHelper implements ResetInterface
{
    /**
     * @var array<string, CalculatedPrice|null>
     */
    private array $calculatedPriceCache = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $productRepository,
        private readonly EntityRepository $reviewRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ConfigProvider $configProvider,
        private readonly SeoUrlPlaceholderHandlerInterface $seoUrlReplacer,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly RouterInterface $router,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @var array<string, bool>
     */
    private array $loggingCache = [];

    public static function convertJsonToFilterMapping(?string $json): IdToFieldMapping
    {
        $mapping = new IdToFieldMapping();

        if (!$json) {
            return $mapping;
        }

        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            return $mapping;
        }

        foreach ($decoded as $filterId => $field) {
            $mapping->addMapping($filterId, $field);
        }

        return $mapping;
    }

    public static function convertJsonToFilter(string $filters): FiltersExtension
    {
        $filtersExtension = new FiltersExtension();

        $jsonString = $filters;
        if (function_exists('gzuncompress')) {
            $compressed = base64_decode($filters);
            $jsonString = gzuncompress($compressed);
        }

        $parsed = json_decode($jsonString, true);

        $facets = $parsed['data']['search']['products']['facets'] ?? [];

        foreach ($facets as $facet) {
            $id = $facet['id'];
            $name = $facet['name'];
            $field = $facet['field'];
            $type = $facet['type'];

            if ($type === 'stats') {
                $min = $facet['min'] ?? 0;
                $max = $facet['max'] ?? 0;

                $filter = new RangeSliderFilter($id, $name, $field, $min, $max);
            } elseif ($type === 'terms') {
                $filter = new LabelTextFilter($id, $name, $field);

                foreach ($facet['data'] as $item) {
                    $value = $item['value'];
                    $visual = isset($item['visual']) && is_array($item['visual']) ? $item['visual'] : null;
                    $filterValue = new FilterValue(
                        $value,
                        $value,
                        isset($item['count']) ? (int) $item['count'] : null,
                        $item['selected'] ?? null,
                        $visual ? new FilterVisual(
                            $visual['type'] ?? null,
                            $visual['value'] ?? null,
                        ) : null,
                    );
                    $filter->addValue($filterValue);
                }
            } else {
                continue;
            }

            $filtersExtension->addFilter($filter);
        }

        return $filtersExtension;
    }

    public function getReviewsCount(
        SalesChannelProductEntity|PartialEntity|PartialProduct $product,
        SalesChannelContext $context,
    ): int {
        if ($product instanceof PartialEntity && !$product instanceof PartialProduct) {
            $product = PartialProductConverter::toPartialProduct($product);
        }


        $familyId = $product->getParentId() ?? $product->getId();
        $reviewCriteria = NostoCriteriaFactory::create('product_sync.productHelper.getReviewsCount');
        $reviewCriteria->addFilter(
            new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('product.id', $familyId),
                new EqualsFilter('product.parentId', $familyId),
            ]),
        );
        $reviewCriteria->addFilter(new EqualsFilter('status', true));
        $reviewCriteria->addAggregation(new CountAggregation('review-count', 'id'));
        $aggregation = $this->reviewRepository->aggregate($reviewCriteria, $context->getContext())->get('review-count');

        return $aggregation instanceof CountResult ? $aggregation->getCount() : 0;
    }

    public function reloadProduct(string $productId, SalesChannelContext $context): ?PartialProduct
    {
        $criteria = $this->getCommonCriteria();
        $criteria->addFilter(new EqualsFilter('id', $productId));
        $this->eventDispatcher->dispatch(new ProductReloadCriteriaEvent($criteria, $context));
        // TODO ADS-5610: Apply the event criteria to the partial reload query after BFCM 2026.
        $shopwareProduct = $this->getShopwareProductsPartial([$productId], $context, false);

        $product = $shopwareProduct->get($productId);

        return $product instanceof PartialEntity ? PartialProductConverter::toPartialProduct($product) : null;
    }

    public function getSalesChannelCalculatedPrice(string $productId, SalesChannelContext $context): ?CalculatedPrice
    {
        $cacheKey = $this->getCalculatedPriceCacheKey($productId, $context);

        if (array_key_exists($cacheKey, $this->calculatedPriceCache)) {
            return $this->calculatedPriceCache[$cacheKey];
        }

        $this->getSalesChannelCalculatedPrices([$productId], $context);

        return $this->calculatedPriceCache[$cacheKey] ?? null;
    }

    /**
     * @param string[] $productIds
     * @return array<string, CalculatedPrice|null>
     */
    public function getSalesChannelCalculatedPrices(array $productIds, SalesChannelContext $context): array
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        $missingProductIds = array_values(array_filter(
            $productIds,
            fn (string $productId): bool => !array_key_exists(
                $this->getCalculatedPriceCacheKey($productId, $context),
                $this->calculatedPriceCache,
            ),
        ));

        if ($missingProductIds !== []) {
            $criteria = NostoCriteriaFactory::createWithIds(
                $missingProductIds,
                'product_sync.productHelper.getSalesChannelCalculatedPrices',
            );

            $products = $this->salesChannelProductRepository->search($criteria, $context)->getEntities();

            foreach ($missingProductIds as $productId) {
                $this->calculatedPriceCache[$this->getCalculatedPriceCacheKey($productId, $context)] = null;
            }

            foreach ($products as $product) {
                if (!$product instanceof SalesChannelProductEntity) {
                    continue;
                }

                $price = $product->getCalculatedPrices()->first() ?: $product->getCalculatedPrice();
                $this->calculatedPriceCache[$this->getCalculatedPriceCacheKey($product->getId(), $context)] =
                    $price instanceof CalculatedPrice ? $price : null;
            }
        }

        $prices = [];
        foreach ($productIds as $productId) {
            $prices[$productId] = $this->calculatedPriceCache[
                $this->getCalculatedPriceCacheKey($productId, $context)
            ] ?? null;
        }

        return $prices;
    }

    public function clearCalculatedPriceCache(): void
    {
        $this->calculatedPriceCache = [];
    }

    public function reset(): void
    {
        $this->clearCalculatedPriceCache();
        $this->loggingCache = [];
    }

    private function getCalculatedPriceCacheKey(string $productId, SalesChannelContext $context): string
    {
        return implode('|', [
            $context->getSalesChannelId(),
            $context->getLanguageId(),
            $context->getCurrencyId(),
            $productId,
        ]);
    }

    private function getCommonCriteria(?string $title = null): Criteria
    {
        $criteria = NostoCriteriaFactory::create($title);
        $criteria->addAssociation('media');
        $criteria->addAssociation('cover');
        $criteria->addAssociation('options.group');
        $criteria->addAssociation('properties.group');
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('manufacturer.media');
        $criteria->addAssociation('categoriesRo');
        $criteria->addAssociation('visibilities');

        return $criteria;
    }

    private function getSyncCriteria(?string $title, SalesChannelContext $context): Criteria
    {
        $criteria = NostoCriteriaFactory::create($title);
        $criteria->addAssociation('cover');
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('manufacturer.media');
        $criteria->addAssociation('categoriesRo');
        $criteria->addAssociation('visibilities');

        if ($this->configProvider->isEnabledAlternateImages(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        )) {
            $criteria->addAssociation('media');
        }

        if ($this->configProvider->isEnabledProductProperties(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        )) {
            $criteria->addAssociation('options.group');
            $criteria->addAssociation('properties.group');
        }

        return $criteria;
    }

    private function getCommonCriteriaChildren($criteria): void
    {
        $criteria->addFields(ProductFieldSets::COMMON_CHILDREN_FIELDS);
    }

    public function loadExistingParentProducts(
        array $existentParentProductIds,
        SalesChannelContext $context,
    ): RepositoryIterator {
        $shouldLog = $this->shouldLogExtra($context);
        $startedAt = $shouldLog ? microtime(true) : null;
        $salesChannelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();

        $criteria = $this->getCommonCriteria('product_sync.productHelper.loadExistingParentProducts');
        // Here we are loading only parents, children will be added in next steps
        $criteria->addFields(ProductFieldSets::PARENT_SYNC_FIELDS);
        $criteria->setLimit(100);

        if (!$this->configProvider->isEnabledSyncInactiveProducts($salesChannelId, $languageId)) {
            $criteria->addFilter(new EqualsFilter('active', true));
        }

        $categoryBlocklist = $this->configProvider->getCategoryBlocklist($salesChannelId, $languageId);
        if (count($categoryBlocklist)) {
            $criteria->addFilter(
                new NotFilter(
                    NotFilter::CONNECTION_AND,
                    [new EqualsAnyFilter('product.categoriesRo.id', $categoryBlocklist)],
                ),
            );
        }

        $criteria->addFilter(new EqualsFilter('visibilities.salesChannelId', $salesChannelId));

        $criteria->addFilter(new EqualsAnyFilter('id', array_unique(array_values($existentParentProductIds))));
        $this->eventDispatcher->dispatch(new ProductLoadExistingParentCriteriaEvent($criteria, $context));

        $iterator = new RepositoryIterator($this->productRepository, $context->getContext(), $criteria);

        if ($shouldLog && $startedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.productHelper.loadExistingParentProducts.criteria',
                $startedAt,
                [
                    'parent_ids' => count($existentParentProductIds),
                ],
            );
        }

        return $iterator;
    }

    public function getProductsIterator(
        array $productIds,
        SalesChannelContext $context,
    ): RepositoryIterator {
        $salesChannelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();

        $criteria = NostoCriteriaFactory::create('product_sync.productHelper.getProductsIterator');
        $criteria->setLimit(100);
        $criteria->addFilter(new EqualsAnyFilter('id', $productIds));

        if (!$this->configProvider->isEnabledSyncInactiveProducts($salesChannelId, $languageId)) {
            $criteria->addFilter(new EqualsFilter('active', true));
        }

        $categoryBlocklist = $this->configProvider->getCategoryBlocklist($salesChannelId, $languageId);
        if (count($categoryBlocklist)) {
            $criteria->addFilter(
                new NotFilter(
                    NotFilter::CONNECTION_AND,
                    [new EqualsAnyFilter('product.categoriesRo.id', $categoryBlocklist)],
                ),
            );
        }

        $criteria->addFilter(new EqualsFilter('visibilities.salesChannelId', $salesChannelId));

        $this->eventDispatcher->dispatch(new ProductLoadExistingCriteriaEvent($criteria, $context));

        return new RepositoryIterator($this->productRepository, $context->getContext(), $criteria);
    }

    /**
     * Maps products to their parent, or to themselves without one, and loads the numbers of those.
     *
     * @param string[] $ids
     *
     * @return array<string, string> parent id => parent product number
     */
    public function loadParentOrderNumberMapping(array $ids, Context $context): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<string> $parentIds */
        $parentIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(COALESCE(`parent_id`, `id`)))
             FROM `product`
             WHERE `id` IN (:ids) AND `version_id` = :versionId',
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'versionId' => Uuid::fromHexToBytes($context->getVersionId()),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ],
        );

        return $this->loadOrderNumberMapping($parentIds, $context);
    }

    /**
     * @param string[] $productNumbers
     *
     * @return array<string, list<string>> product number => ids of the products that use it
     */
    public function loadProductIdsByNumber(array $productNumbers, Context $context): array
    {
        if ($productNumbers === []) {
            return [];
        }

        $rows = $this->connection->executeQuery(
            'SELECT LOWER(HEX(`id`)) AS id, `product_number` AS productNumber
             FROM `product`
             WHERE `product_number` IN (:productNumbers) AND `version_id` = :versionId',
            [
                'productNumbers' => array_values(array_unique($productNumbers)),
                'versionId' => Uuid::fromHexToBytes($context->getVersionId()),
            ],
            [
                'productNumbers' => ArrayParameterType::STRING,
            ],
        )->fetchAllAssociative();

        $owners = [];
        foreach ($rows as $row) {
            if (is_string($row['id'] ?? null) && is_string($row['productNumber'] ?? null)) {
                $owners[$row['productNumber']][] = $row['id'];
            }
        }

        return $owners;
    }

    /**
     * @param array<string> $ids
     * @return array<string, string>
     */
    public function loadOrderNumberMapping(array $ids, Context $context): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->executeQuery(
            'SELECT LOWER(HEX(`id`)) AS id, `product_number` AS productNumber
             FROM `product`
             WHERE `id` IN (:ids) AND `version_id` = :versionId',
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'versionId' => Uuid::fromHexToBytes($context->getVersionId()),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ],
        )->fetchAllAssociative();

        $orderNumberMapping = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $productNumber = $row['productNumber'] ?? null;
            if (!is_string($id) || !is_string($productNumber)) {
                continue;
            }

            $orderNumberMapping[$id] = $productNumber;
        }

        return $orderNumberMapping;
    }

    public function getProductUrl(
        ProductEntity|PartialEntity|PartialProduct $product,
        SalesChannelContext $context,
    ): ?string {
        if ($product instanceof PartialEntity && !$product instanceof PartialProduct) {
            $product = PartialProductConverter::toPartialProduct($product);
        }

        if ($domains = $context->getSalesChannel()->getDomains()) {
            $domainId = (string) $this->configProvider->getDomainId(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            $domain = $domains->has($domainId) ? $domains->get($domainId) : $domains->first();
            $raw = $this->seoUrlReplacer->generate('frontend.detail.page', [
                'productId' => $product->getId(),
            ]);
            return $this->seoUrlReplacer->replace($raw, $domain?->getUrl() ?? '', $context);
        }

        return null;
    }

    public function createRepositoryIterator(Criteria $criteria, Context $context): RepositoryIterator
    {
        return new RepositoryIterator($this->productRepository, $context, $criteria);
    }

    private function shouldLogExtra(SalesChannelContext $context): bool
    {
        $cacheKey = sprintf('%s-%s', $context->getSalesChannelId(), $context->getLanguageId());
        if (!array_key_exists($cacheKey, $this->loggingCache)) {
            $this->loggingCache[$cacheKey] = $this->configProvider->isEnabledProductSyncExtraLogging(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
        }

        return $this->loggingCache[$cacheKey];
    }

    private function logDuration(
        SalesChannelContext $context,
        string $message,
        float $startedAt,
        array $additionalContext = [],
    ): void {
        $durationMs = (microtime(true) - $startedAt) * 1000;
        $this->logger->info($message, array_merge(
            $additionalContext,
            [
                'duration_ms' => round($durationMs, 2),
                'sales_channel_id' => $context->getSalesChannelId(),
                'language_id' => $context->getLanguageId(),
            ],
        ));
    }

    /**
     * @return EntityCollection<PartialEntity>
     */
    public function getShopwareProducts(
        array $productIds,
        SalesChannelContext $context,
        bool $isProductTagging = false,
    ): EntityCollection {
        $shouldLog = $this->shouldLogExtra($context);
        $startedAt = $shouldLog ? microtime(true) : null;
        $criteria = $this->getSyncPartialCriteria('product_sync.productHelper.getShopwareProducts', $context);
        if (!$isProductTagging) {
            $this->getCommonCriteriaChildren($criteria);
        }
        $criteria->setIds($productIds);

        $result = $this->salesChannelProductRepository->search(
            $criteria,
            $context,
        )->getEntities();

        if ($shouldLog && $startedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.productHelper.getShopwareProducts',
                $startedAt,
                [
                    'product_count' => count($productIds),
                ],
            );
        }

        return $result;
    }

    public function getShopwareProductsPartial(
        array $productIds,
        SalesChannelContext $context,
        bool $includeChildren = true,
    ): EntityCollection {
        $shouldLog = $this->shouldLogExtra($context);
        $startedAt = $shouldLog ? microtime(true) : null;
        $criteria = $this->getSyncPartialCriteria('product_sync.productHelper.getShopwareProducts.partial', $context);
        if ($includeChildren) {
            $this->addSyncPartialChildren($criteria, $context);
        }
        $criteria->setIds($productIds);

        if (!$this->configProvider->isEnabledSyncInactiveProducts(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        )) {
            $criteria->addFilter(new EqualsFilter('active', true));
        }

        $categoryBlocklist = $this->configProvider->getCategoryBlocklist(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );
        if (count($categoryBlocklist)) {
            $criteria->addFilter(
                new NotFilter(
                    NotFilter::CONNECTION_AND,
                    [new EqualsAnyFilter('categoriesRo.id', $categoryBlocklist)],
                ),
            );
        }

        $salesChannelId = $context->getSalesChannelId();
        $criteria->addFilter(new EqualsFilter('visibilities.salesChannelId', $salesChannelId));

        if ($includeChildren && $criteria->hasAssociation('children')) {
            $criteria->getAssociation('children')
                ->addFilter(new EqualsFilter('visibilities.salesChannelId', $salesChannelId));
        }

        $result = $this->productRepository->search(
            $criteria,
            $context->getContext(),
        )->getEntities();

        if ($shouldLog && $startedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.productHelper.getShopwareProducts.partial',
                $startedAt,
                [
                    'product_count' => count($productIds),
                ],
            );
        }

        return $result;
    }

    private function getSyncPartialCriteria(?string $title, SalesChannelContext $context): Criteria
    {
        $criteria = NostoCriteriaFactory::create($title);

        $criteria->addFields(ProductFieldSets::productFields());

        return $criteria;
    }

    private function addSyncPartialChildren(Criteria $criteria, SalesChannelContext $context): void
    {
        $childrenCriteria = $criteria->getAssociation('children');

        if (!$this->configProvider->isEnabledSyncInactiveProducts(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        )) {
            $childrenCriteria->addFilter(new EqualsFilter('active', true));
        }

        $categoryBlocklist = $this->configProvider->getCategoryBlocklist(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );
        if (count($categoryBlocklist)) {
            $childrenCriteria->addFilter(
                new NotFilter(
                    NotFilter::CONNECTION_AND,
                    [new EqualsAnyFilter('categoriesRo.id', $categoryBlocklist)],
                ),
            );
        }

        $criteria->addFields(ProductFieldSets::CHILDREN_FIELDS);
    }

    protected function buildFallbackImage(SalesChannelContext $context, RequestContext $requestContext): string
    {
        $configuredUrl = $this->configProvider->getFallbackImageUrl(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );

        if ($configuredUrl) {
            return $configuredUrl;
        }

        $schemaAuthority = null;

        if ($domains = $context->getSalesChannel()->getDomains()) {
            $domainId = (string) $this->configProvider->getDomainId(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );

            if ($domainId && $domains->has($domainId)) {
                $domain = $domains->get($domainId);
                $schemaAuthority = $domain?->getUrl();
            }
        }

        if (!$schemaAuthority) {
            $schemaAuthority = $requestContext->getScheme() . '://' . $requestContext->getHost();
            if ($requestContext->getHttpPort() !== 80) {
                $schemaAuthority .= ':' . $requestContext->getHttpPort();
            } elseif ($requestContext->getHttpsPort() !== 443) {
                $schemaAuthority .= ':' . $requestContext->getHttpsPort();
            }
        }

        return sprintf(
            '%s/%s',
            $schemaAuthority,
            'bundles/storefront/assets/icon/default/placeholder.svg',
        );
    }

    public function getFallbackImageUrl(SalesChannelContext $context): string
    {
        return $this->buildFallbackImage($context, $this->router->getContext());
    }

    public function getProductStock(
        ProductEntity|SalesChannelProductEntity|PartialProduct $product,
        SalesChannelContext $context,
    ): int {
        $stock = $this->getDirectProductStock($product, $context);
        if (!$this->isParentStockCalculatedFromVariants($product, $context)) {
            return $stock;
        }

        // The parent is only a grouping product in this mode; its own stock must not affect the total.
        $calculatedStock = 0;
        foreach ($product->getChildren() ?? [] as $child) {
            if (!$child->getActive()) {
                continue;
            }

            $calculatedStock += max(0, $this->getDirectProductStock($child, $context));
        }

        return $calculatedStock;
    }

    public function isProductInStock(
        ProductEntity|SalesChannelProductEntity|PartialProduct $product,
        SalesChannelContext $context,
        ?int $stock = null,
    ): bool {
        $stock ??= $this->getProductStock($product, $context);
        if (!$this->isParentStockCalculatedFromVariants($product, $context)) {
            // Preserve the existing Shopware rule: zero stock is still purchasable unless the product is closeout.
            return $stock > 0 || !$product->getIsCloseout();
        }

        // A calculated parent is available when at least one active variant is purchasable by the same rule.
        foreach ($product->getChildren() ?? [] as $child) {
            if (!$child->getActive()) {
                continue;
            }

            if ($this->getDirectProductStock($child, $context) > 0 || !$child->getIsCloseout()) {
                return true;
            }
        }

        return false;
    }

    private function getProductChildCount(
        ProductEntity|SalesChannelProductEntity|PartialProduct $product,
    ): ?int {
        return $product->getChildCount();
    }

    private function isParentStockCalculatedFromVariants(
        ProductEntity|SalesChannelProductEntity|PartialProduct $product,
        SalesChannelContext $context,
    ): bool {
        // Product sync, storefront tagging, and monitoring preload children for this feature.
        // Keep direct parent stock for any other caller that supplies an incomplete association.
        return $product->getParentId() === null
            && $product->getChildren() !== null
            && ($this->getProductChildCount($product) ?? 0) > 0
            && $this->configProvider->isEnabledCalculateParentStockFromVariants(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
    }

    private function getDirectProductStock(
        ProductEntity|SalesChannelProductEntity|PartialProduct $product,
        SalesChannelContext $context,
    ): int {
        return $this->configProvider->getStockField(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        ) === StockFieldOptions::ACTUAL_STOCK
            ? $product->getStock()
            : $product->getAvailableStock();
    }

    /**
     * @return array<string, mixed>
     */
    public function preparePropertiesOrOptions(PropertyGroupOptionCollection $array): array
    {
        $properties = [];

        foreach ($array as $property) {
            $group = $property->getGroup();
            if (!$group) {
                continue;
            }

            $groupName = $this->getEntityName($group);
            $propertyName = $this->getEntityName($property);
            if (!$groupName || !$propertyName) {
                continue;
            }

            $properties[$groupName] = isset($properties[$groupName])
                ? $properties[$groupName] . ', ' . $propertyName
                : $propertyName;
        }

        return $properties;
    }

    /**
     * @param iterable<object|array> $items
     * @return array<string, mixed>
     */
    public function preparePropertiesOrOptionsGeneric(iterable $items): array
    {
        $properties = [];

        foreach ($items as $property) {
            $group = null;
            if (is_object($property) && method_exists($property, 'getGroup')) {
                $group = $property->getGroup();
            } elseif (is_object($property) && method_exists($property, 'get')) {
                $group = $property->get('group');
            } elseif (is_array($property)) {
                $group = $property['group'] ?? null;
            }

            if (!$group) {
                continue;
            }

            $groupName = $this->getEntityName($group);
            $propertyName = $this->getEntityName($property);
            if (!$groupName || !$propertyName) {
                continue;
            }

            $properties[$groupName] = isset($properties[$groupName])
                ? $properties[$groupName] . ', ' . $propertyName
                : $propertyName;
        }

        return $properties;
    }

    private function getEntityName(object|array $entity): ?string
    {
        if (method_exists($entity, 'getTranslation')) {
            $translated = $entity->getTranslation('name');
            if (!empty($translated)) {
                return $translated;
            }
        }
        if (method_exists($entity, 'getName')) {
            $name = $entity->getName();
            if (!empty($name)) {
                return $name;
            }
        }
        if (method_exists($entity, 'get')) {
            $name = $entity->get('name');
            if (!empty($name)) {
                return $name;
            }
        }
        if (is_array($entity)) {
            $translated = $entity['translated']['name'] ?? null;
            if (!empty($translated)) {
                return $translated;
            }
            $name = $entity['name'] ?? null;
            if (!empty($name)) {
                return $name;
            }
        }
        return null;
    }
}
