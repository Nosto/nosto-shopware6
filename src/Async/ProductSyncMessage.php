<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Async;

use Nosto\NostoIntegration\Model\Operation\ProductSyncHandler;
use Nosto\Scheduler\Async\ParentAwareMessageInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

class ProductSyncMessage extends AbstractMessage implements ParentAwareMessageInterface, AsyncMessageInterface
{
    protected static string $defaultName = 'Product Sync Operation';

    /**
     * Not a promoted property: the job scheduler also stores the message with PHP serialize() and reschedules
     * it with unserialize(), which skips the constructor. A message stored before this property existed then
     * still gets the default. On the queue it is JSON, read back through isDeleteVariantsOfExcludedParents().
     */
    private bool $deleteVariantsOfExcludedParents = false;

    public function __construct(
        string $jobId,
        private readonly string $parentJobId,
        private readonly array $productIds,
        ?Context $context = null,
        ?string $name = null,
        private readonly ?string $channelId = null,
        private readonly ?string $languageId = null,
        bool $deleteVariantsOfExcludedParents = false,
    ) {
        parent::__construct($jobId, $context, $name);
        $this->deleteVariantsOfExcludedParents = $deleteVariantsOfExcludedParents;
    }

    public function getHandlerCode(): string
    {
        return ProductSyncHandler::HANDLER_CODE;
    }

    /**
     * @return string[]
     */
    public function getProductIds(): array
    {
        return $this->productIds;
    }

    public function getParentJobId(): string
    {
        return $this->parentJobId;
    }

    public function getChannelId(): ?string
    {
        return $this->channelId;
    }

    public function getLanguageId(): ?string
    {
        return $this->languageId;
    }

    /**
     * Whether a requested variant whose parent this account's sync excludes is deleted from Nosto. Changelog
     * syncs, which request a variant itself when it moved to another parent, and the debug product sync set
     * it. The full catalog sync requests every variant and would delete them on every run.
     */
    public function isDeleteVariantsOfExcludedParents(): bool
    {
        return $this->deleteVariantsOfExcludedParents;
    }
}
