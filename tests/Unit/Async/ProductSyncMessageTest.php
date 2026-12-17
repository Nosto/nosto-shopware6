<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Async;

use Nosto\NostoIntegration\Async\ProductSyncMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The message queue stores messages as JSON through Symfony's ObjectNormalizer, which only reads
 * get/is/has/can accessors and rebuilds the message through its constructor. The job scheduler keeps
 * another copy made with PHP serialize().
 */
final class ProductSyncMessageTest extends TestCase
{
    public function testDeleteVariantsOfExcludedParentsSurvivesTheQueue(): void
    {
        $message = new ProductSyncMessage(
            'job-id',
            'parent-job-id',
            [
                'variant-id' => 'SW-VARIANT',
            ],
            null,
            null,
            'channel-id',
            'language-id',
            deleteVariantsOfExcludedParents: true,
        );

        $decoded = $this->decode($this->encode($message));

        self::assertTrue($decoded->isDeleteVariantsOfExcludedParents());
        self::assertSame([
            'variant-id' => 'SW-VARIANT',
        ], $decoded->getProductIds());
        self::assertSame('channel-id', $decoded->getChannelId());
    }

    public function testAMessageQueuedWithoutTheFlagKeepsVariantsOfExcludedParents(): void
    {
        $data = $this->encode(new ProductSyncMessage('job-id', 'parent-job-id', [], null, null, 'channel-id'));
        unset($data['deleteVariantsOfExcludedParents']);

        self::assertFalse($this->decode($data)->isDeleteVariantsOfExcludedParents());
    }

    /**
     * The job scheduler stores messages with serialize() and reschedules a failed job with unserialize(),
     * which skips the constructor.
     */
    public function testAJobStoredWithoutTheFlagKeepsVariantsOfExcludedParentsWhenRescheduled(): void
    {
        $serialized = serialize(new ProductSyncMessage('job-id', 'parent-job-id', [], null, null, 'channel-id'));
        $property = "\0" . ProductSyncMessage::class . "\0deleteVariantsOfExcludedParents";
        $storedField = 's:' . strlen($property) . ':"' . $property . '";b:0;';
        self::assertStringContainsString($storedField, $serialized);

        // Remove the property, as in a message stored before it existed, and lower the property count.
        $stored = (string) preg_replace_callback(
            '/^O:(\d+):"([^"]+)":(\d+):/',
            static fn (array $match): string => sprintf('O:%s:"%s":%d:', $match[1], $match[2], (int) $match[3] - 1),
            str_replace($storedField, '', $serialized),
        );

        $message = unserialize($stored);

        self::assertInstanceOf(ProductSyncMessage::class, $message);
        self::assertFalse($message->isDeleteVariantsOfExcludedParents());
        self::assertSame('channel-id', $message->getChannelId());
    }

    /**
     * @return array<string, mixed>
     */
    private function encode(ProductSyncMessage $message): array
    {
        $data = json_decode($this->serializer()->serialize($message, 'json'), true, 512, JSON_THROW_ON_ERROR);
        // Shopware's own normalizers rebuild the context; that is not under test here.
        unset($data['context']);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function decode(array $data): ProductSyncMessage
    {
        $message = $this->serializer()->deserialize(
            json_encode($data, JSON_THROW_ON_ERROR),
            ProductSyncMessage::class,
            'json',
        );
        self::assertInstanceOf(ProductSyncMessage::class, $message);

        return $message;
    }

    private function serializer(): Serializer
    {
        return new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
    }
}
