<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Async;

use Nosto\NostoIntegration\Model\Operation\AffectedCategoryProductsSyncHandler;
use Nosto\Scheduler\Async\ParentAwareMessageInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

class AffectedCategoryProductsSyncMessage extends AbstractMessage implements ParentAwareMessageInterface, AsyncMessageInterface
{
    public const SOURCE_PRODUCT_STREAM = 'product_stream';

    public const SOURCE_CATEGORY_ASSIGNMENT = 'category_assignment';

    protected static string $defaultName = 'Affected Category Products Sync Operation';

    public function __construct(
        string $jobId,
        private readonly string $parentJobId,
        private readonly string $sourceType,
        /** @var string|list<string> */
        private readonly string|array $sourceId,
        private readonly ?int $lastAutoIncrement = null,
        private readonly ?string $lastProductId = null,
        ?Context $context = null,
        ?string $name = null,
    ) {
        parent::__construct($jobId, $context, $name);
    }

    public function getHandlerCode(): string
    {
        return AffectedCategoryProductsSyncHandler::HANDLER_CODE;
    }

    public function getParentJobId(): string
    {
        return $this->parentJobId;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    /**
     * @return string|list<string>
     */
    public function getSourceId(): string|array
    {
        return $this->sourceId;
    }

    public function getLastAutoIncrement(): ?int
    {
        return $this->lastAutoIncrement;
    }

    public function getLastProductId(): ?string
    {
        return $this->lastProductId;
    }
}
