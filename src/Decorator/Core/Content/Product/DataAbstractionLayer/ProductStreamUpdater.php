<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Decorator\Core\Content\Product\DataAbstractionLayer;

use Nosto\NostoIntegration\Model\ProductStream\DynamicCategoryProducts;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\AbstractProductStreamUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamMappingIndexingMessage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Throwable;

/**
 * When the rules of a dynamic product group change, Shopware re-computes the group's products in
 * product_stream_mapping with plain SQL, so no product events are fired. This decorator compares
 * the group's products before and after and queues a sync for the products that joined or left it.
 */
class ProductStreamUpdater extends AbstractProductStreamUpdater
{
    public function __construct(
        private readonly AbstractProductStreamUpdater $decorated,
        private readonly DynamicCategoryProducts $dynamicCategoryProducts,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getName(): string
    {
        return $this->decorated->getName();
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        return $this->decorated->iterate($offset);
    }

    public function update(EntityWrittenContainerEvent $event): ?EntityIndexingMessage
    {
        return $this->decorated->update($event);
    }

    public function handle(EntityIndexingMessage $message): void
    {
        $streamId = $message instanceof ProductStreamMappingIndexingMessage ? $message->getData() : null;
        $before = is_string($streamId) ? $this->loadProductIds($streamId) : null;

        $this->decorated->handle($message);

        if ($before === null || !is_string($streamId)) {
            return;
        }

        try {
            $this->dynamicCategoryProducts->queueMembershipChange(
                $streamId,
                $before,
                $this->dynamicCategoryProducts->getProductIds($streamId),
                $message->getContext(),
            );
        } catch (Throwable $e) {
            $this->logException($streamId, $e);
        }
    }

    public function updateProducts(array $ids, Context $context): void
    {
        $this->decorated->updateProducts($ids, $context);
    }

    public function getTotal(): int
    {
        return $this->decorated->getTotal();
    }

    public function getDecorated(): EntityIndexer
    {
        return $this->decorated;
    }

    /**
     * @return list<string>
     */
    public function getOptions(): array
    {
        return $this->decorated->getOptions();
    }

    /**
     * Products only matter while a dynamic category shows the group. Returns null when nothing
     * needs to be compared, so Shopware's indexing never fails because of Nosto.
     *
     * @return list<string>|null
     */
    private function loadProductIds(string $streamId): ?array
    {
        try {
            if (!$this->dynamicCategoryProducts->isUsedByDynamicCategory($streamId)) {
                return null;
            }

            return $this->dynamicCategoryProducts->getProductIds($streamId);
        } catch (Throwable $e) {
            $this->logException($streamId, $e);

            return null;
        }
    }

    private function logException(string $streamId, Throwable $e): void
    {
        $this->logger->error(
            'Nosto: could not queue products of a changed dynamic product group.',
            [
                'product_stream_id' => $streamId,
                'error' => $e->getMessage(),
            ],
        );
    }
}
