<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Operation;

use Nosto\Helper\SerializationHelper;
use Nosto\Model\Product\Product as NostoProduct;
use Nosto\NostoException;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Decorator\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProduct;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProductCollection;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProductConverter;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\PartialProvider;
use Nosto\NostoIntegration\Model\Operation\Event\BeforeDeleteProductsEvent;
use Nosto\NostoIntegration\Model\Operation\Event\BeforeUpsertProductsEvent;
use Nosto\NostoIntegration\Utils\ProductTaggingHelper;
use Nosto\Operation\DeleteProduct;
use Nosto\Operation\UpsertProduct;
use Nosto\Request\Http\Exception\AbstractHttpException;
use Nosto\Scheduler\Model\Job;
use Nosto\Scheduler\Model\Job\Message\WarningMessage;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\AbstractRuleLoader;
use Shopware\Core\Checkout\CheckoutRuleScope;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ProductSyncHandler implements Job\JobHandlerInterface
{
    public const HANDLER_CODE = 'nosto-integration-product-sync';

    private const PRODUCT_LOAD_BATCH_SIZE = 50;

    /**
     * The current message's ProductSyncMessage::isDeleteVariantsOfExcludedParents(). Kept here instead of
     * being passed to doOperation(), so subclasses that override doOperation() keep its signature.
     */
    private bool $deleteVariantsOfExcludedParents = false;

    public function __construct(
        private readonly AbstractSalesChannelContextFactory $channelContextFactory,
        private readonly PartialProvider $partialProductProvider,
        private readonly Account\Provider $accountProvider,
        private readonly EntityRepository $domainRepository,
        private readonly ConfigProvider $configProvider,
        private readonly AbstractRuleLoader $ruleLoader,
        private readonly ProductHelper $productHelper,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @var array<string, bool>
     */
    private array $extraLoggingCache = [];

    /**
     * @param ProductSyncMessage $message
     */
    public function execute(object $message): Job\JobResult
    {
        // Reset job-scoped caches even when the worker's kernel reset is disabled or unavailable.
        $this->partialProductProvider->reset();

        $operationResult = new Job\JobResult();
        $shouldLogExtra = null;
        $jobStartedAt = null;

        $accounts = $this->resolveAccounts($message);

        // Restored afterwards instead of reset, so an execute() nested in this one, e.g. from an event
        // subscriber, leaves this message's flag in place.
        $previousDeleteVariantsOfExcludedParents = $this->deleteVariantsOfExcludedParents;
        $this->deleteVariantsOfExcludedParents = $message->isDeleteVariantsOfExcludedParents();
        try {
            foreach ($accounts as $account) {
                $channelContext = $this->createAccountContext($account, $message->getContext());
                $channelContext->setRuleIds($this->loadRuleIds($channelContext));

                if ($shouldLogExtra === null) {
                    $shouldLogExtra = $this->shouldLogExtra($channelContext);
                    $jobStartedAt = $shouldLogExtra ? microtime(true) : null;
                }
                $accountOperationResult = $this->doOperation($account, $channelContext, $message->getProductIds());

                foreach ($accountOperationResult->getMessages() as $error) {
                    $operationResult->addMessage($error);
                }
            }
        } finally {
            // The handler is a shared service: the next message, or a direct doOperation() call, starts without it.
            $this->deleteVariantsOfExcludedParents = $previousDeleteVariantsOfExcludedParents;
        }

        if ($shouldLogExtra && $jobStartedAt !== null && $accounts !== []) {
            $this->logDuration(
                $channelContext,
                'product_sync.execute.job',
                $jobStartedAt,
                [
                    'account_count' => count($accounts),
                    'product_count' => count($message->getProductIds()),
                ],
            );
        }

        return $operationResult;
    }

    /**
     * @return Account[]
     */
    private function resolveAccounts(ProductSyncMessage $message): array
    {
        $context = $message->getContext();
        $channelId = $message->getChannelId();
        $languageId = $message->getLanguageId();

        if ($channelId && $languageId) {
            $account = $this->accountProvider->get($context, $channelId, $languageId);
            return $account ? [$account] : [];
        }

        return $this->accountProvider->all($context);
    }

    protected function createAccountContext(Account $account, Context $context): SalesChannelContext
    {
        $channelId = $account->getChannelId();
        $languageId = $account->getLanguageId();

        $parameters = [
            SalesChannelContextService::LANGUAGE_ID => $languageId,
        ];

        if (!$this->configProvider->isEnabledMultiCurrency($channelId, $languageId)) {
            $domainId = $this->configProvider->getDomainId($channelId, $languageId);
            if ($domainId !== null && Uuid::isValid($domainId)) {
                $parameters[SalesChannelContextService::DOMAIN_ID] = $domainId;
            }

            $currencyId = $this->getDomainCurrencyId($channelId, $languageId, $context);
            if ($currencyId !== null && Uuid::isValid($currencyId)) {
                $parameters[SalesChannelContextService::CURRENCY_ID] = $currencyId;
            }
        }

        return $this->channelContextFactory->create(
            Uuid::randomHex(),
            $channelId,
            $parameters,
        );
    }

    protected function getDomainCurrencyId(?string $channelId, ?string $languageId, Context $context): ?string
    {
        $domainId = $this->configProvider->getDomainId($channelId, $languageId);
        if ($domainId === null || !Uuid::isValid($domainId)) {
            return null;
        }

        $domain = $this->domainRepository->search(new Criteria([$domainId]), $context)->first();

        return $domain instanceof SalesChannelDomainEntity ? $domain->getCurrencyId() : null;
    }

    /**
     * @return string[]
     */
    protected function loadRuleIds(SalesChannelContext $channelContext): array
    {
        $shouldLogExtra = $this->shouldLogExtra($channelContext);
        $loadRulesStartedAt = $shouldLogExtra ? microtime(true) : null;
        $ruleIds = $this->ruleLoader->load($channelContext->getContext())->filter(
            static fn (RuleEntity $rule) => $rule->getPayload()->match(new CheckoutRuleScope($channelContext)),
        )->getIds();
        if ($shouldLogExtra && $loadRulesStartedAt !== null) {
            $this->logDuration(
                $channelContext,
                'product_sync.loadRuleIds',
                $loadRulesStartedAt,
                [
                    'rule_count' => count($ruleIds),
                ],
            );
        }

        return $ruleIds;
    }

    protected function doOperation(Account $account, SalesChannelContext $context, array $ids): Job\JobResult
    {
        $shouldLogExtra = $this->shouldLogExtra($context);
        $operationStartedAt = $shouldLogExtra ? microtime(true) : null;
        $productIds = array_keys($ids);
        $result = new Job\JobResult();
        $productsFetchStartedAt = $shouldLogExtra ? microtime(true) : null;
        $existingProductsIterator = $this->productHelper->getProductsIterator($productIds, $context);
        $existentProducts = [];
        while (($existingProducts = $existingProductsIterator->fetch()) !== null) {
            foreach ($existingProducts->getElements() as $key => $product) {
                $existentProducts[$key] = $product->getParentId() ?: $product->getId();
            }
        }
        if ($shouldLogExtra && $productsFetchStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.getProductsIterator.fetch',
                $productsFetchStartedAt,
                [
                    'requested_count' => count($productIds),
                    'existing_count' => count($existentProducts),
                ],
            );
        }

        $deletedProductIds = array_diff($productIds, array_keys($existentProducts));

        $parentProductIterator = $this->productHelper->loadExistingParentProducts($existentProducts, $context);
        $parentFetchStartedAt = $shouldLogExtra ? microtime(true) : null;
        $processedParentCount = 0;
        $loadedParentIds = [];

        while (($products = $parentProductIterator->fetch()) !== null) {
            $partialProductsCollection = PartialProductConverter::toPartialProductCollection($products->getEntities());
            foreach ($partialProductsCollection->getIds() as $loadedParentId) {
                $loadedParentIds[$loadedParentId] = true;
            }
            try {
                $this->doUpsertOperation($account, $context, $partialProductsCollection, $result, $ids);
            } finally {
                $this->productHelper->clearCalculatedPriceCache();
            }
            $processedParentCount += $partialProductsCollection->count();
        }

        if ($shouldLogExtra && $parentFetchStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.loadExistingParentProducts.fetch',
                $parentFetchStartedAt,
                [
                    'parent_count' => $processedParentCount,
                ],
            );
        }

        if ($this->deleteVariantsOfExcludedParents) {
            $deletedProductIds = [
                ...$deletedProductIds,
                ...$this->getVariantIdsOfExcludedParents($existentProducts, $loadedParentIds),
            ];
        }

        if (!empty($deletedProductIds)) {
            try {
                $this->doDeleteOperation($account, $context, $deletedProductIds, $ids);
            } catch (\Throwable $e) {
                $wrappedException = new \RuntimeException(
                    'Error during product deletion: ' . $e->getMessage(),
                    0,
                    $e,
                );
                $result->addError($wrappedException);
            }
        }

        if ($shouldLogExtra && $operationStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.doOperation',
                $operationStartedAt,
                [
                    'product_count' => count($productIds),
                    'deleted_count' => count($deletedProductIds),
                ],
            );
        }

        return $result;
    }

    /**
     * @throws NostoException
     * @throws AbstractHttpException
     */
    protected function doUpsertOperation(
        Account $account,
        SalesChannelContext $context,
        PartialProductCollection $productCollection,
        Job\JobResult $result,
        array $ids,
    ): void {
        $channelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();
        $domainUrl = $this->getDomainUrl(
            $context->getSalesChannel()->getDomains(),
            $channelId,
            $languageId,
        );
        $domain = parse_url($domainUrl, PHP_URL_HOST);
        $shouldLogExtra = $this->shouldLogExtra($context);

        $hideProductsAfterClearance = $this->systemConfigService->getBool(
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            $channelId,
        );

        $productTaggingHelper = new ProductTaggingHelper(
            $this->systemConfigService,
            $this->configProvider,
            $this->partialProductProvider,
            $this->productHelper,
            $this->logger,
        );

        // up to 2MB payload!
        $maxPayloadBytes = 2 * 1024 * 1024;
        $operationPayloadBytes = 2;
        $operationProductCount = 0;
        $operationProducts = [];
        /** @var array<string, bool> */
        $queuedDeleteIds = [];

        // === Pass 1: Collect handled products (in-memory, no DB calls) ===
        /** @var array<string, PartialProductCollection> */
        $handledMap = [];
        $allUniqueIds = [];
        $failedProductIds = [];
        $collectStartedAt = $shouldLogExtra ? microtime(true) : null;

        $this->ensureChildrenLoadedForVariantProducts($productCollection, $context, $shouldLogExtra);

        /** @var PartialProduct $product */
        foreach ($productCollection as $product) {
            try {
                $findProductIdStartedAt = $shouldLogExtra ? microtime(true) : null;
                $handledProducts = $productTaggingHelper->findProductId(
                    $context,
                    $product,
                    null,
                    true,
                    true,
                );

                if ($shouldLogExtra && $findProductIdStartedAt !== null) {
                    $this->logDuration(
                        $context,
                        'product_sync.productTaggingHelper.findProductId',
                        $findProductIdStartedAt,
                        [
                            'product_id' => $product->getId(),
                            'handled_count' => $handledProducts->count(),
                        ],
                    );
                }

                $handledMap[$product->getId()] = $handledProducts;

                if (!$handledProducts->count()) {
                    $this->deleteVariantProducts($product, $queuedDeleteIds);
                    $this->queueDeleteProductIds($queuedDeleteIds, [$product->getId(), $product->getParentId()]);
                } else {
                    foreach ($handledProducts as $handledProduct) {
                        $handledProductId = $handledProduct->getId();
                        if ($handledProductId !== null) {
                            $allUniqueIds[$handledProductId] = true;
                        }

                        if ($handledProduct instanceof PartialEntity && !$handledProduct instanceof PartialProduct) {
                            $handledProduct = PartialProductConverter::toPartialProduct($handledProduct);
                        }

                        $handledChildren = $handledProduct->getChildren();
                        if ($handledChildren === null) {
                            continue;
                        }

                        foreach ($handledChildren->getIds() as $childId) {
                            $allUniqueIds[$childId] = true;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $failedProductIds[$product->getId()] = true;
                $productId = $product->getId();
                $productNumber = method_exists($product, 'getProductNumber') ? $product->getProductNumber() : 'unknown';
                $message = sprintf(
                    'Error while processing product ID: %s (Product Number: %s): %s',
                    $productId,
                    $productNumber,
                    $e->getMessage(),
                );

                $wrappedException = new \RuntimeException($message, 0, $e);
                $result->addError($wrappedException);
            }
        }

        if ($shouldLogExtra && $collectStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.collectHandledProducts',
                $collectStartedAt,
                [
                    'product_count' => $productCollection->count(),
                    'unique_handled_ids' => count($allUniqueIds),
                    'failed_count' => count($failedProductIds),
                ],
            );
        }

        // === Pass 2: Batched DB queries ===
        $shopwareProductsFetchStartedAt = $shouldLogExtra ? microtime(true) : null;
        $allUniqueProductIds = array_keys($allUniqueIds);
        $this->preloadSalesChannelCalculatedPricesBatched($allUniqueProductIds, $context);
        $allShopwareProducts = $allUniqueProductIds !== []
            ? $this->getShopwareProductsPartialBatched($allUniqueProductIds, $context)
            : new PartialProductCollection();
        /** @var array<string, PartialProduct> $allShopwareProductsById */
        $allShopwareProductsById = [];
        foreach ($allShopwareProducts as $shopwareProduct) {
            $allShopwareProductsById[$shopwareProduct->getId()] = $shopwareProduct;
        }
        if ($shouldLogExtra && $shopwareProductsFetchStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.getShopwareProducts.batch',
                $shopwareProductsFetchStartedAt,
                [
                    'requested_count' => count($allUniqueIds),
                    'loaded_count' => $allShopwareProducts->count(),
                ],
            );
        }

        // === Pass 3: Process using pre-loaded data ===
        /** @var PartialProduct $product */
        foreach ($productCollection as $product) {
            if (isset($failedProductIds[$product->getId()])) {
                continue;
            }

            try {
                $nostoProducts = [];
                $handledProducts = $handledMap[$product->getId()];
                if ($handledProducts instanceof EntityCollection && !$handledProducts instanceof PartialProductCollection) {
                    $handledProducts = PartialProductConverter::toPartialProductCollection($handledProducts);
                }

                foreach ($handledProducts as $handledProduct) {
                    if ($handledProduct instanceof PartialEntity && !$product instanceof PartialProduct) {
                        $handledProduct = PartialProductConverter::toPartialProduct($handledProduct);
                    }

                    $shopwareProduct = $allShopwareProductsById[$handledProduct->getId()] ?? null;
                    $productStartedAt = $shouldLogExtra ? microtime(true) : null;
                    $handledResult = 'skipped';

                    if ($shopwareProduct) {
                        $handledChildren = $handledProduct->getChildren();
                        if ($handledChildren !== null) {
                            if ($handledChildren->count() > 0) {
                                $hydratedChildren = new PartialProductCollection();
                                foreach ($handledChildren as $handledChild) {
                                    $handledChildId = $handledChild->getId();
                                    $hydratedChildren->add(
                                        $handledChildId && isset($allShopwareProductsById[$handledChildId])
                                            ? $allShopwareProductsById[$handledChildId]
                                            : $handledChild,
                                    );
                                }
                                $shopwareProduct->setChildren($hydratedChildren);
                            } else {
                                $shopwareProduct->setChildren(new PartialProductCollection());
                            }
                        }

                        $nostoProduct = $this->handleProduct(
                            $shopwareProduct,
                            $context,
                            $hideProductsAfterClearance,
                            $queuedDeleteIds,
                        );

                        if ($nostoProduct) {
                            $nostoProducts[] = $nostoProduct;
                            $handledResult = 'prepared';
                        }
                    } else {
                        $this->deleteVariantProducts($handledProduct, $queuedDeleteIds);
                        $this->queueDeleteProductIds(
                            $queuedDeleteIds,
                            [$handledProduct->getId(), $handledProduct->getParentId()],
                        );
                        $handledResult = 'deleted';
                    }

                    if ($shouldLogExtra && $productStartedAt !== null) {
                        $this->logDuration(
                            $context,
                            'product_sync.product_handle',
                            $productStartedAt,
                            [
                                'product_id' => $handledProduct->getId(),
                                'result' => $handledResult,
                            ],
                        );
                    }
                }

                foreach ($nostoProducts as $preparedProductForSync) {
                    $invalidMessage = $this->validateProduct(
                        $preparedProductForSync->getProductId(),
                        $preparedProductForSync,
                    );

                    if ($invalidMessage) {
                        $result->addMessage($invalidMessage);
                        continue;
                    }

                    $productPayloadJson = SerializationHelper::serialize($preparedProductForSync);
                    $productPayloadSize = strlen($productPayloadJson);
                    $nextPayloadBytes = $operationPayloadBytes
                        + ($operationProductCount > 0 ? 1 : 0)
                        + $productPayloadSize;
                    if ($operationProductCount > 0 && $nextPayloadBytes > $maxPayloadBytes) {
                        $this->flushDeleteOperation($queuedDeleteIds, $account, $context, $ids);
                        $this->flushUpsertOperation(
                            $operationProducts,
                            $operationPayloadBytes,
                            $operationProductCount,
                            $account,
                            $context,
                            $domain,
                            $shouldLogExtra,
                            $maxPayloadBytes,
                        );
                        $nextPayloadBytes = 2 + $productPayloadSize;
                    }

                    $operationProducts[] = [
                        'product' => $preparedProductForSync,
                        'json' => $productPayloadJson,
                    ];
                    $operationPayloadBytes = $nextPayloadBytes;
                    $operationProductCount++;
                }
            } catch (\Throwable $e) {
                $productId = $product->getId();
                $productNumber = method_exists($product, 'getProductNumber') ? $product->getProductNumber() : 'unknown';
                $message = sprintf(
                    'Error while processing product ID: %s (Product Number: %s): %s',
                    $productId,
                    $productNumber,
                    $e->getMessage(),
                );

                $wrappedException = new \RuntimeException($message, 0, $e);
                $result->addError($wrappedException);
            }
        }

        $this->flushDeleteOperation($queuedDeleteIds, $account, $context, $ids);
        $this->flushUpsertOperation(
            $operationProducts,
            $operationPayloadBytes,
            $operationProductCount,
            $account,
            $context,
            $domain,
            $shouldLogExtra,
            $maxPayloadBytes,
        );
    }

    protected function handleProduct(
        PartialProduct $product,
        SalesChannelContext $context,
        bool $hideProductsAfterClearance,
        array &$queuedDeleteIds,
    ): ?NostoProduct {
        $stock = $this->productHelper->getProductStock($product, $context);

        if ($product->getChildren()?->count()) {
            $this->deleteVariantProducts($product, $queuedDeleteIds);
        }

        if ($product->getParentId()) {
            $this->queueDeleteProductIds($queuedDeleteIds, [$product->getParentId()]);
        }

        if (
            $hideProductsAfterClearance
            && !$this->productHelper->isProductInStock($product, $context, $stock)
        ) {
            $this->queueDeleteProductIds($queuedDeleteIds, [$product->getId()]);
            return null;
        }

        return $this->partialProductProvider->get($product, $context);
    }

    /**
     * @param array<string, bool> $queuedDeleteIds
     * @param array<string|null> $productIds
     */
    private function queueDeleteProductIds(array &$queuedDeleteIds, array $productIds): void
    {
        foreach ($productIds as $productId) {
            if ($productId) {
                $queuedDeleteIds[$productId] = true;
            }
        }
    }

    private function ensureChildrenLoadedForVariantProducts(
        PartialProductCollection $productCollection,
        SalesChannelContext $context,
        bool $shouldLogExtra,
    ): void {
        $parentIdsNeedingChildren = [];
        $shouldHandleFirstAvailable = $this->systemConfigService->getBool(
            'core.listing.hideCloseoutProductsWhenOutOfStock',
            $context->getSalesChannelId(),
        ) && $this->configProvider->isEnabledSyncFirstAvailableVariant(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );

        /** @var PartialProduct $product */
        foreach ($productCollection as $product) {
            $variantConfig = $product->getVariantListingConfig();
            if (
                !$product->getChildCount()
                || !$variantConfig instanceof VariantListingConfig
                || $product->getChildren() !== null
            ) {
                continue;
            }
            if (
                !$this->requiresChildrenForVariantSelection(
                    $product,
                    $variantConfig,
                    $context,
                    $shouldHandleFirstAvailable,
                )
            ) {
                continue;
            }

            $productId = $product->getId();
            if ($productId !== null) {
                $parentIdsNeedingChildren[$productId] = true;
            }
        }

        if ($parentIdsNeedingChildren === []) {
            return;
        }

        $startedAt = $shouldLogExtra ? microtime(true) : null;
        $productsWithLoadedChildren = $this->getShopwareProductsPartialBatched(
            array_keys($parentIdsNeedingChildren),
            $context,
        );
        $productsWithLoadedChildrenById = [];
        /** @var PartialProduct $productWithLoadedChildren */
        foreach ($productsWithLoadedChildren as $productWithLoadedChildren) {
            $productsWithLoadedChildrenById[$productWithLoadedChildren->getId()] = $productWithLoadedChildren;
        }

        /** @var PartialProduct $product */
        foreach ($productCollection as $product) {
            $productId = $product->getId();
            if (!$productId || !isset($productsWithLoadedChildrenById[$productId])) {
                continue;
            }

            $loadedChildren = $productsWithLoadedChildrenById[$productId]->getChildren();
            $product->setChildren($loadedChildren ?? new PartialProductCollection());
        }

        if ($shouldLogExtra && $startedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.ensureChildrenLoadedForVariantProducts',
                $startedAt,
                [
                    'parent_count' => count($parentIdsNeedingChildren),
                    'loaded_count' => $productsWithLoadedChildren->count(),
                ],
            );
        }
    }

    /**
     * Loading SalesChannelProductEntity graphs in bulk is expensive in both memory and database
     * temporary-table space; large child sets push those temporary tables onto disk. Smaller
     * batches keep them in memory.
     *
     * Children are always included. They are not merely convenient here: the child field set is
     * requested through the parent criteria, so skipping it leaves the SKU builder without the
     * child data it reads, and products sync to Nosto with no SKUs at all.
     *
     * @param list<string> $productIds
     */
    private function getShopwareProductsPartialBatched(
        array $productIds,
        SalesChannelContext $context,
    ): PartialProductCollection {
        $products = new PartialProductCollection();
        foreach (array_chunk($productIds, self::PRODUCT_LOAD_BATCH_SIZE) as $productIdBatch) {
            $batch = PartialProductConverter::toPartialProductCollection(
                $this->productHelper->getShopwareProductsPartial($productIdBatch, $context),
            );
            foreach ($batch as $product) {
                $products->add($product);
            }
        }

        return $products;
    }

    /**
     * @param list<string> $productIds
     */
    private function preloadSalesChannelCalculatedPricesBatched(
        array $productIds,
        SalesChannelContext $context,
    ): void {
        foreach (array_chunk($productIds, self::PRODUCT_LOAD_BATCH_SIZE) as $productIdBatch) {
            $this->productHelper->getSalesChannelCalculatedPrices($productIdBatch, $context);
        }
    }

    private function requiresChildrenForVariantSelection(
        PartialProduct $product,
        VariantListingConfig $variantConfig,
        SalesChannelContext $context,
        bool $shouldHandleFirstAvailable,
    ): bool {
        if ($variantConfig->getDisplayCheapestVariant()) {
            return true;
        }
        if ($variantConfig->getMainVariantId()) {
            return true;
        }

        $configuratorGroups = array_filter(
            $variantConfig->getConfiguratorGroupConfig() ?? [],
            static fn (array $config): bool => !empty($config['expressionForListings']),
        );
        if ($configuratorGroups !== []) {
            return true;
        }

        if ($variantConfig->getDisplayParent()) {
            if ($this->configProvider->isEnabledCalculateParentStockFromVariants(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            )) {
                return true;
            }

            if (!$product->getActive()) {
                return true;
            }
            if (!$shouldHandleFirstAvailable || !$product->getIsCloseout()) {
                return false;
            }

            return $this->productHelper->getProductStock($product, $context) < 1;
        }

        return true;
    }

    /**
     * @param array<string, bool> $queuedDeleteIds
     * @param array<string, string> $mapping
     */
    private function flushDeleteOperation(
        array &$queuedDeleteIds,
        Account $account,
        SalesChannelContext $context,
        array $mapping,
    ): void {
        if (!$queuedDeleteIds) {
            return;
        }

        $deleteIds = array_keys($queuedDeleteIds);
        $mapping += $this->productHelper->loadOrderNumberMapping($deleteIds, $context->getContext());

        $this->doDeleteOperation($account, $context, $deleteIds, $mapping);
        $queuedDeleteIds = [];
    }

    /**
     * @param array<int, array{product: NostoProduct, json: string}> $operationProducts
     */
    private function flushUpsertOperation(
        array &$operationProducts,
        int &$operationPayloadBytes,
        int &$operationProductCount,
        Account $account,
        SalesChannelContext $context,
        string $domain,
        bool $shouldLogExtra,
        int $maxPayloadBytes,
    ): void {
        if (!$operationProducts) {
            return;
        }

        $this->sendUpsertBatch(
            $operationProducts,
            $account,
            $context,
            $domain,
            $shouldLogExtra,
            $maxPayloadBytes,
        );
        $operationProducts = [];
        $operationPayloadBytes = 2;
        $operationProductCount = 0;
    }

    /**
     * @param array<int, array{product: NostoProduct, json: string}> $products
     */
    private function sendUpsertBatch(
        array $products,
        Account $account,
        SalesChannelContext $context,
        string $domain,
        bool $shouldLogExtra,
        int $maxPayloadBytes,
    ): void {
        if (!$products) {
            return;
        }

        $operation = new UpsertProduct($account->getNostoAccount(), $domain);
        $operationProductIds = [];
        $payloadChunks = [];

        foreach ($products as $entry) {
            $product = $entry['product'];
            $operation->addProduct($product);
            $operationProductIds[] = $product->getProductId();
            $payloadChunks[] = $entry['json'];
        }

        $payloadJson = '[' . implode(',', $payloadChunks) . ']';
        $payloadSize = strlen($payloadJson);
        if ($payloadSize > $maxPayloadBytes && count($products) > 1) {
            $splitIndex = intdiv(count($products), 2);
            $this->sendUpsertBatch(
                array_slice($products, 0, $splitIndex),
                $account,
                $context,
                $domain,
                $shouldLogExtra,
                $maxPayloadBytes,
            );
            $this->sendUpsertBatch(
                array_slice($products, $splitIndex),
                $account,
                $context,
                $domain,
                $shouldLogExtra,
                $maxPayloadBytes,
            );
            return;
        }

        $dispatchStartedAt = $shouldLogExtra ? microtime(true) : null;
        $this->eventDispatcher->dispatch(new BeforeUpsertProductsEvent($operation, $context->getContext()));
        if ($shouldLogExtra && $dispatchStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.beforeUpsertProductsEvent',
                $dispatchStartedAt,
            );
        }

        if ($shouldLogExtra) {
            $this->logger->info('product_sync.upsert.request', [
                'product_count' => count($operationProductIds),
                'product_ids' => $operationProductIds,
                'payload_size_bytes' => $payloadSize,
                'sales_channel_id' => $context->getSalesChannelId(),
                'language_id' => $context->getLanguageId(),
                'domain' => $domain,
            ]);
        }

        $upsertStartedAt = $shouldLogExtra ? microtime(true) : null;
        try {
            $upsertResult = $operation->upsert();
        } catch (\Throwable $e) {
            if ($shouldLogExtra) {
                $this->logger->error('product_sync.upsert.response', [
                    'success' => false,
                    'error' => $e->getMessage(),
                    'product_count' => count($operationProductIds),
                    'sales_channel_id' => $context->getSalesChannelId(),
                    'language_id' => $context->getLanguageId(),
                    'domain' => $domain,
                    'payload' => $payloadJson,
                    'payload_size_bytes' => $payloadSize,
                ]);
            }
            throw $e;
        }
        if ($shouldLogExtra) {
            $this->logger->info('product_sync.upsert.response', [
                'success' => $upsertResult,
                'product_count' => count($operationProductIds),
                'sales_channel_id' => $context->getSalesChannelId(),
                'language_id' => $context->getLanguageId(),
                'domain' => $domain,
            ]);
        }
        if ($shouldLogExtra && $upsertStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.upsert',
                $upsertStartedAt,
            );
        }
    }

    private function shouldLogExtra(SalesChannelContext $context): bool
    {
        $cacheKey = sprintf('%s-%s', $context->getSalesChannelId(), $context->getLanguageId());
        if (!array_key_exists($cacheKey, $this->extraLoggingCache)) {
            $this->extraLoggingCache[$cacheKey] = $this->configProvider->isEnabledProductSyncExtraLogging(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
        }

        return $this->extraLoggingCache[$cacheKey];
    }

    private function logDuration(
        SalesChannelContext $context,
        string $message,
        float $startTime,
        array $additionalContext = [],
    ): void {
        $durationMs = (microtime(true) - $startTime) * 1000;

        $this->logger->info($message, array_merge(
            $additionalContext,
            [
                'duration_ms' => round($durationMs, 2),
                'sales_channel_id' => $context->getSalesChannelId(),
                'language_id' => $context->getLanguageId(),
            ],
        ));
    }

    protected function deleteVariantProducts(
        SalesChannelProductEntity|ProductEntity|PartialProduct $product,
        array &$queuedDeleteIds,
    ): void {
        $children = $product->getChildren();
        if (!$children || !$children->count()) {
            return;
        }

        foreach ($children as $prod) {
            $id = $prod->getId();
            if ($id) {
                $queuedDeleteIds[$id] = true;
            }
        }
    }

    protected function validateProduct(string $productNumber, NostoProduct $product): ?Job\JobRuntimeMessageInterface
    {
        $message = '';

        if (!$product->getImageUrl()) {
            $message .= 'Product image url is empty, ';
        }

        if (!$product->getUrl()) {
            $message .= 'Product url is empty, ';
        }

        if (!$product->getName()) {
            $message .= 'Product name is empty, ';
        }

        return empty($message) ? null : new WarningMessage(
            $message . 'ignoring upsert for product with number. ' . $productNumber,
        );
    }

    /**
     * Requested variants whose parent is excluded from this account's sync, e.g. inactive, in a
     * blocklisted category or not visible in the sales channel. Nothing of such a parent is in Nosto
     * for this account, so a variant that moved to it loses the Nosto product it had under its old
     * parent.
     *
     * @param array<string, string> $existentProducts requested id => id of the parent that is synced
     * @param array<string, bool> $loadedParentIds parents this account's sync loaded
     *
     * @return list<string>
     */
    private function getVariantIdsOfExcludedParents(array $existentProducts, array $loadedParentIds): array
    {
        $variantIds = [];
        foreach ($existentProducts as $productId => $parentId) {
            $productId = (string) $productId;
            if ($productId !== $parentId && !isset($loadedParentIds[$parentId])) {
                $variantIds[] = $productId;
            }
        }

        return $variantIds;
    }

    protected function doDeleteOperation(
        Account $account,
        SalesChannelContext $context,
        array $productIds,
        array $mapping,
    ): void {
        $shouldLogExtra = $this->shouldLogExtra($context);
        $identifiersStartedAt = $shouldLogExtra ? microtime(true) : null;
        $productIds = $this->withoutReusedProductNumbers($context, $productIds, $mapping);
        $identifiers = $this->getIdentifiers($context, $productIds, $mapping);
        if ($shouldLogExtra && $identifiersStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.getIdentifiers',
                $identifiersStartedAt,
                [
                    'product_count' => count($productIds),
                    'identifier_count' => count($identifiers),
                ],
            );
        }
        $domainUrl = $this->getDomainUrl(
            $context->getSalesChannel()->getDomains(),
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );
        $domain = parse_url($domainUrl, PHP_URL_HOST);

        $operation = new DeleteProduct($account->getNostoAccount(), $domain);
        $operation->setProductIds($identifiers);
        $dispatchStartedAt = $shouldLogExtra ? microtime(true) : null;
        $this->eventDispatcher->dispatch(new BeforeDeleteProductsEvent($operation, $context->getContext()));
        if ($shouldLogExtra && $dispatchStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.beforeDeleteProductsEvent',
                $dispatchStartedAt,
            );
        }

        $deleteStartedAt = $shouldLogExtra ? microtime(true) : null;
        $operation->delete();
        if ($shouldLogExtra && $deleteStartedAt !== null) {
            $this->logDuration(
                $context,
                'product_sync.delete',
                $deleteStartedAt,
            );
        }
    }

    /**
     * With product numbers as identifiers, a deleted product's number may already belong to another
     * product, e.g. a replacement created with the same number. Its Nosto product is that other
     * product's now, so the delete is skipped.
     *
     * @param string[] $productIds
     * @param array<string, string> $mapping
     *
     * @return string[]
     */
    private function withoutReusedProductNumbers(SalesChannelContext $context, array $productIds, array $mapping): array
    {
        $identifierType = $this->configProvider->getProductIdentifier(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );
        if ($identifierType !== ProductIdentifierOptions::PRODUCT_NUMBER || $productIds === []) {
            return $productIds;
        }

        $productNumbers = array_values(array_filter(array_map(
            static fn (string $productId): ?string => $mapping[$productId] ?? null,
            $productIds,
        )));
        $owners = $this->productHelper->loadProductIdsByNumber($productNumbers, $context->getContext());

        return array_values(array_filter(
            $productIds,
            static function (string $productId) use ($mapping, $owners): bool {
                $productNumber = $mapping[$productId] ?? null;

                return $productNumber === null
                    || array_diff($owners[$productNumber] ?? [], [$productId]) === [];
            },
        ));
    }

    /**
     * @param string[] $productIds
     * @param array<string, string> $mapping
     *
     * @return string[]
     */
    protected function getIdentifiers(SalesChannelContext $context, array $productIds, array $mapping): array
    {
        $identifierType = $this->configProvider->getProductIdentifier(
            $context->getSalesChannelId(),
            $context->getLanguageId(),
        );
        if ($identifierType === ProductIdentifierOptions::PRODUCT_NUMBER) {
            return $this->getProductNumbers($productIds, $mapping);
        }

        return $productIds;
    }

    /**
     * @param string[] $productIds
     * @param array<string, string> $mapping
     * @return string[]
     */
    protected function getProductNumbers(array $productIds, array $mapping): array
    {
        $productNumbers = [];

        foreach ($productIds as $productId) {
            if (!empty($mapping[$productId])) {
                $productNumbers[] = $mapping[$productId];
            }
        }

        return $productNumbers;
    }

    protected function getDomainUrl(
        ?SalesChannelDomainCollection $domains,
        ?string $channelId,
        ?string $languageId,
    ): string {
        if ($domains == null || $domains->count() < 1) {
            return '';
        }

        $domainId = (string) $this->configProvider->getDomainId($channelId, $languageId);

        return $domains->has($domainId) ? $domains->get($domainId)->getUrl() : $domains->first()->getUrl();
    }
}
