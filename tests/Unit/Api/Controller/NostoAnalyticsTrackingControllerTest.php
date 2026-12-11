<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Api\Controller;

use Nosto\NostoIntegration\Api\Controller\NostoAnalyticsTrackingController;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider;
use Nosto\NostoIntegration\Struct\NostoService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class NostoAnalyticsTrackingControllerTest extends TestCase
{
    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideInvalidRequests')]
    public function testInvalidRequestIsABadRequest(array $data, string $error): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $response = $this->createController($repository)
            ->trackAnalytics($this->createRequest($data), $this->createContext(true));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame([
            'error' => $error,
        ], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function provideInvalidRequests(): iterable
    {
        yield 'missing productId' => [[
            'productId' => null,
        ], 'Missing or invalid productId'];
        yield 'missing sessionId' => [[
            'sessionId' => null,
        ], 'Missing or invalid sessionId'];
        yield 'empty sessionId' => [[
            'sessionId' => ' ',
        ], 'Missing or invalid sessionId'];
        yield 'unknown dataSource' => [[
            'dataSource' => '<b>other</b>',
        ], 'Missing or invalid dataSource'];
        yield 'dataSource that is not a string' => [[
            'dataSource' => ['category'],
        ], 'Missing or invalid dataSource'];
        yield 'category that is not a string' => [[
            'category' => ['/Clothing/'],
        ], 'Missing or invalid category'];
        yield 'productNumber that is not a string' => [[
            'productNumber' => 10,
        ], 'Missing or invalid productNumber'];
        yield 'flag that is not a boolean' => [[
            'isOrganic' => 'yes',
        ], 'Missing or invalid isOrganic'];
        yield 'categoryId that is not an id' => [[
            'categoryId' => '../Clothing',
        ], 'Missing or invalid categoryId'];
        yield 'search without a query' => [[
            'dataSource' => 'search',
            'trackingType' => 'search',
        ], 'Missing or invalid query'];
    }

    #[DataProvider('provideSearchTypes')]
    public function testSearchTypesThatDoNotLookLikeOneAreSentAsUnknown(string $value, ?string $expected): void
    {
        $method = new \ReflectionMethod(NostoAnalyticsTrackingController::class, 'getSearchTypeValue');

        self::assertSame(
            $expected,
            $method->invoke($this->createController($this->createMock(SalesChannelRepository::class)), $value),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function provideSearchTypes(): iterable
    {
        yield 'a search type' => ['semantic_search', 'semantic_search'];
        yield 'a reason with a colon' => ['fallback:no-results', 'fallback:no-results'];
        yield 'markup' => ['<b>semantic</b>', null];
        yield 'text with spaces' => ['buy cheap shoes', null];
        yield 'a very long value' => [str_repeat('a', 65), null];
    }

    public function testBodyThatIsNotAnObjectIsABadRequest(): void
    {
        $response = $this->createController($this->createMock(SalesChannelRepository::class))
            ->trackAnalytics(new Request(content: '"text"'), $this->createContext(true));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testNothingIsLoadedWhenNostoIsDisabled(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');
        $accountProvider = $this->createMock(Provider::class);
        $accountProvider->expects(self::never())->method('get');
        $configProvider = $this->createConfigProvider();
        $configProvider->expects(self::never())->method('getAppToken');
        // Without a search token, Nosto handles neither search nor categories
        $configProvider->method('getSearchToken')->willReturn('');

        $controller = new NostoAnalyticsTrackingController(
            $accountProvider,
            $configProvider,
            $repository,
            new NullLogger(),
        );
        $response = $controller->trackAnalytics($this->createRequest(), $this->createContext(false));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testNothingIsLoadedWhenTheNostoAccountIsDisabled(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isAccountEnabled')->willReturn(false);
        $configProvider->expects(self::never())->method('getAppToken');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $controller = new NostoAnalyticsTrackingController(
            $this->createMock(Provider::class),
            $configProvider,
            $repository,
            $logger,
        );
        // The context says Nosto handles the listing, but a disabled account still sends nothing
        $response = $controller->trackAnalytics($this->createRequest(), $this->createContext(true));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testCategoryClickWithASearchTermNeedsNoCategory(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::once())
            ->method('search')
            ->willReturn($this->createEmptyResult());

        // The script sends the search term instead of the category when the URL has one
        $request = new Request(content: (string) json_encode([
            'dataSource' => 'category',
            'trackingType' => 'search',
            'query' => 'shirt',
            'sessionId' => 'session',
            'productId' => Uuid::randomHex(),
            'productNumber' => null,
        ]));
        $response = $this->createController($repository)->trackAnalytics($request, $this->createContext(true));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testProductThatIsNotInTheSalesChannelIsNotTracked(): void
    {
        $context = $this->createContext(true);
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::once())
            ->method('search')
            ->with(self::isInstanceOf(Criteria::class), $context)
            ->willReturn($this->createEmptyResult());

        $response = $this->createController($repository)->trackAnalytics($this->createRequest(), $context);

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testInvalidProductIdIsNotLookedUp(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $response = $this->createController($repository)
            ->trackAnalytics($this->createRequest([
                'productId' => 'not-a-uuid',
            ]), $this->createContext(true));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testErrorIsLoggedWithoutDetailsInTheResponse(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('Nosto: could not send the click to Nosto.', self::arrayHasKey('exception'));

        // The account provider mock finds no account
        $controller = new NostoAnalyticsTrackingController(
            $this->createMock(Provider::class),
            $this->createConfigProvider(),
            $this->createMock(SalesChannelRepository::class),
            $logger,
        );
        $response = $controller->trackAnalytics($this->createRequest([
            'productNumber' => 'SW10001',
        ]), $this->createContext(true));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame([
            'error' => 'Error sending data to Nosto',
        ], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return EntitySearchResult<ProductCollection>
     */
    private function createEmptyResult(): EntitySearchResult
    {
        return new EntitySearchResult(
            'product',
            0,
            new ProductCollection(),
            new AggregationResultCollection(),
            new Criteria(),
            Context::createDefaultContext(),
        );
    }

    private function createController(SalesChannelRepository $repository): NostoAnalyticsTrackingController
    {
        return new NostoAnalyticsTrackingController(
            $this->createMock(Provider::class),
            $this->createConfigProvider(),
            $repository,
            new NullLogger(),
        );
    }

    private function createConfigProvider(): ConfigProvider&MockObject
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isAccountEnabled')->willReturn(true);
        $configProvider->method('getAccountId')->willReturn('account');
        $configProvider->method('getAppToken')->willReturn('token');
        $configProvider->method('getProductIdentifier')->willReturn(ProductIdentifierOptions::PRODUCT_NUMBER);

        return $configProvider;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createRequest(array $data = []): Request
    {
        return new Request(content: (string) json_encode($data + [
            'dataSource' => 'category',
            'trackingType' => 'category',
            'category' => '/Clothing/',
            'sessionId' => 'session',
            'productId' => Uuid::randomHex(),
            'productNumber' => null,
        ]));
    }

    private function createContext(bool $nostoEnabled): SalesChannelContext
    {
        $nostoService = new NostoService();
        $nostoEnabled ? $nostoService->enable() : $nostoService->disable();

        $context = Context::createDefaultContext();
        $context->addExtension('nostoService', $nostoService);

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn($context);
        $salesChannelContext->method('getSalesChannelId')->willReturn(Uuid::randomHex());
        $salesChannelContext->method('getLanguageId')->willReturn(Uuid::randomHex());

        return $salesChannelContext;
    }
}
