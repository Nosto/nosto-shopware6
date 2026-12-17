<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEvents;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class ProductWrittenDeletedEvent implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventsWriter $eventsWriter,
        private readonly ProductHelper $productHelper,
        private readonly ConfigProvider $configProvider,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ProductEvents::PRODUCT_WRITTEN_EVENT => 'onProductWritten',
            EntityDeleteEvent::class => 'beforeDelete',
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $isEnabledCache = false;
        $isNavigationEnabled = false;
        $context = null;

        if ($request->attributes->has('sw-sales-channel-context')) {
            /** @var SalesChannelContext $salesChannelContext */
            $context = $request->attributes->get('sw-sales-channel-context');
            $isEnabledCache = $this->configProvider->isCacheEnabled(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            $isNavigationEnabled = $this->configProvider->isNavigationEnabled(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
        }

        if ((str_starts_with($request->getPathInfo(), '/navigation/') || $request->attributes->get(
            '_route',
        ) === 'frontend.navigation.page') && $isNavigationEnabled) {
            $response = $event->getResponse();

            if ($isEnabledCache) {
                $cacheTtl = $this->configProvider->getCacheTtl(
                    $context->getSalesChannelId(),
                    $context->getLanguageId(),
                );
                $cacheTtlSeconds = $cacheTtl * 60;
                $response->setPublic();
                $response->setMaxAge($cacheTtlSeconds);
                $response->setSharedMaxAge($cacheTtlSeconds);
                $response->setStaleWhileRevalidate($cacheTtlSeconds);
                // Category results can vary by Nosto's visitor and experiment cookies. Ensure
                // that shared HTTP caches keep a separate representation for each cookie header.
                $response->setVary(['Cookie'], false);
                $expiryTime = new \DateTimeImmutable(sprintf('+%d seconds', $cacheTtlSeconds));
                $response->setExpires($expiryTime);
            } else {
                $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
                $response->headers->set('Pragma', 'no-cache');
            }
        }
    }

    public function onProductWritten(EntityWrittenEvent $event): void
    {
        $context = $event->getContext();
        $parentIds = $this->getWrittenProductCurrentParentIds($event);

        // A sync always rebuilds a variant's parent with all of its variants. Queuing the parent
        // instead keeps one pending row per parent, which changes to sibling variants share.
        $ids = array_values(array_unique(array_map(
            static fn (string $id): string => $parentIds[$id] ?? $id,
            $event->getIds(),
        )));
        // A variant moved to another parent leaves the old parent's payload, so that parent is rebuilt too.
        // The moved variant is queued as well, so its old Nosto product is removed in an account whose sync
        // excludes its new parent.
        $ids = array_values(array_unique([
            ...$ids,
            ...$this->getWrittenProductPreviousParentIds($event),
            ...$this->getMovedVariantIds($event),
        ]));
        $orderNumberMapping = $this->productHelper->loadOrderNumberMapping($ids, $context);

        $this->writeEvents($ids, $event->getEntityName(), $context, $orderNumberMapping);
    }

    public function beforeDelete(EntityDeleteEvent $event): void
    {
        $ids = $event->getIds(ProductDefinition::ENTITY_NAME);

        if (count($ids)) {
            // The deleted variant keeps its own row so its Nosto product can be removed, and its surviving
            // parent is rebuilt so the variant leaves the parent's payload.
            $ids = array_values(array_unique([...$ids, ...$this->getDeletedProductParentIds($event)]));
            $orderNumberMapping = $this->productHelper->loadOrderNumberMapping($ids, $event->getContext());

            $event->addSuccess(function () use ($ids, $event, $orderNumberMapping): void {
                $this->writeEvents($ids, ProductDefinition::ENTITY_NAME, $event->getContext(), $orderNumberMapping);
            });
        }
    }

    /**
     * @return array<string, string> variant id => current parent id
     */
    private function getWrittenProductCurrentParentIds(EntityWrittenEvent $event): array
    {
        $parentIds = [];
        foreach ($event->getWriteResults() as $writeResult) {
            // A parentId in the payload wins, including an explicit null that turns a variant into a
            // standalone product. Otherwise the existence state holds the unchanged parent.
            $payload = $writeResult->getPayload();
            $parentId = array_key_exists('parentId', $payload)
                ? $this->normalizeProductId($payload['parentId'])
                : $this->getPreviousParentId($writeResult);

            if ($parentId !== null) {
                $parentIds[$writeResult->getPrimaryKey()] = $parentId;
            }
        }

        return $parentIds;
    }

    /**
     * @return array<string>
     */
    private function getWrittenProductPreviousParentIds(EntityWrittenEvent $event): array
    {
        $parentIds = [];
        foreach ($event->getWriteResults() as $writeResult) {
            $previousParentId = $this->getPreviousParentId($writeResult);
            if ($previousParentId !== null) {
                $parentIds[] = $previousParentId;
            }
        }

        return array_values(array_unique($parentIds));
    }

    /**
     * @return array<string> ids of variants whose parent changed to another parent
     */
    private function getMovedVariantIds(EntityWrittenEvent $event): array
    {
        $variantIds = [];
        foreach ($event->getWriteResults() as $writeResult) {
            $payload = $writeResult->getPayload();
            if (!array_key_exists('parentId', $payload)) {
                continue;
            }

            $previousParentId = $this->getPreviousParentId($writeResult);
            $parentId = $this->normalizeProductId($payload['parentId']);
            // A variant that became standalone is already queued as itself.
            if ($previousParentId !== null && $parentId !== null && $parentId !== $previousParentId) {
                $variantIds[] = $writeResult->getPrimaryKey();
            }
        }

        return $variantIds;
    }

    private function getPreviousParentId(EntityWriteResult $writeResult): ?string
    {
        // The existence state supplies the unchanged or previous parent without another query.
        return $this->normalizeProductId($writeResult->getExistence()?->getState()['parent_id'] ?? null);
    }

    /**
     * @return array<string>
     */
    private function getDeletedProductParentIds(EntityDeleteEvent $event): array
    {
        $parentIds = [];
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() !== ProductDefinition::ENTITY_NAME) {
                continue;
            }

            $parentId = $this->normalizeProductId($command->getEntityExistence()->getState()['parent_id'] ?? null);
            if ($parentId !== null) {
                $parentIds[] = $parentId;
            }
        }

        return array_values(array_unique($parentIds));
    }

    private function normalizeProductId(mixed $productId): ?string
    {
        if (!is_string($productId) || $productId === '') {
            return null;
        }

        if (Uuid::isValid($productId)) {
            return $productId;
        }

        return strlen($productId) === 16 ? Uuid::fromBytesToHex($productId) : null;
    }

    private function writeEvents(array $ids, string $entityName, Context $context, array $orderNumberMapping): void
    {
        foreach ($ids as $productId) {
            if (!empty($orderNumberMapping[$productId])) {
                $this->eventsWriter->writeEvent(
                    $entityName,
                    $productId,
                    $context,
                    $orderNumberMapping[$productId],
                );
            }
        }
    }
}
