<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Utils;

use Nosto\Model\Analytics\AbTestAttribution;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Utils\SearchHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class SearchHelperTest extends TestCase
{
    #[DataProvider('provideConfigurations')]
    public function testNostoHandlesTheRequestOnlyForAnEnabledAccount(
        bool $accountEnabled,
        bool $searchEnabled,
        bool $navigationEnabled,
        bool $isNavigationPage,
        bool $preview,
        bool $expected,
    ): void {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('getSearchToken')->willReturn('search-token');
        $configProvider->method('getAccountId')->willReturn('account');
        $configProvider->method('isAccountEnabled')
            ->with('channel-1', 'language-1')
            ->willReturn($accountEnabled);
        $configProvider->method('isSearchEnabled')->willReturn($searchEnabled);
        $configProvider->method('isNavigationEnabled')->willReturn($navigationEnabled);
        $configProvider->method('toArray')->willReturn([]);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getSalesChannelId')->willReturn('channel-1');
        $context->method('getLanguageId')->willReturn('language-1');

        $request = new Request(cookies: $preview ? [
            'nosto_preview' => '1',
        ] : []);

        self::assertSame(
            $expected,
            SearchHelper::shouldHandleRequest($context, $configProvider, $isNavigationPage, $request),
        );
        self::assertSame($expected, SearchHelper::isNostoEnabled($context));
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: bool, 5: bool}>
     */
    public static function provideConfigurations(): iterable
    {
        // account, search, navigation, category page, preview cookie, expected
        yield 'enabled account with search' => [true, true, false, false, false, true];
        yield 'disabled account with the search token still set' => [false, true, true, false, false, false];
        yield 'enabled account without search' => [true, false, true, false, false, false];
        yield 'category page with navigation' => [true, false, true, true, false, true];
        yield 'category page without navigation' => [true, true, false, true, false, false];
        yield 'disabled account on a category page' => [false, true, true, true, false, false];
        yield 'preview on an enabled account without search' => [true, false, false, false, true, true];
        yield 'preview on a disabled account' => [false, true, true, false, true, true];
    }

    public function testAbTestsAreReadFromTheCookie(): void
    {
        $request = new Request(cookies: [
            'nosto_ab_tests' => json_encode([
                [
                    'id' => 'test-1',
                    'activeVariation' => [
                        'id' => 'variation-1',
                    ],
                ],
                [
                    'id' => 2,
                    'activeVariation' => [
                        'id' => 3,
                    ],
                ],
            ]),
        ]);

        $attributions = SearchHelper::getABTestsFromCookie($request);

        self::assertSame(
            [['test-1', 'variation-1'], ['2', '3']],
            array_map(
                static fn (AbTestAttribution $attribution) => [$attribution->getKey(), $attribution->getValue()],
                $attributions,
            ),
        );
    }

    #[DataProvider('provideBrokenAbTestCookies')]
    public function testBrokenAbTestCookiesAreIgnored(string $cookie): void
    {
        $request = new Request(cookies: [
            'nosto_ab_tests' => $cookie,
        ]);

        self::assertSame([], SearchHelper::getABTestsFromCookie($request));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideBrokenAbTestCookies(): iterable
    {
        yield 'not JSON' => ['{broken'];
        yield 'a string' => ['"test"'];
        yield 'a list of strings' => ['["a"]'];
        yield 'an id that is a list' => ['[{"id":["a"],"activeVariation":{"id":"b"}}]'];
        yield 'a variation that is a string' => ['[{"id":"a","activeVariation":"b"}]'];
        yield 'no variation' => ['[{"id":"a"}]'];
        yield 'an empty id' => ['[{"id":"","activeVariation":{"id":"b"}}]'];
    }
}
