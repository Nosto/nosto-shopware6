<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Analytics;

use Nosto\NostoIntegration\Enums\CustomerDataMode;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\Analytics\ImpressionTrackingEligibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class ImpressionTrackingEligibilityTest extends TestCase
{
    /**
     * @return iterable<string, array{0: CustomerDataMode, 1: array<string, string>, 2: bool}>
     */
    public static function eligibilityCases(): iterable
    {
        yield 'consenting marketing visitor' => [CustomerDataMode::RELY_ON_COOKIE, [
            'nosto-integration-allowed' => '1',
            'nosto-track' => '1',
            '2c_cId' => 'visitor',
        ], true];
        yield 'missing Nosto consent' => [CustomerDataMode::RELY_ON_COOKIE, [
            'nosto-track' => '1',
            '2c_cId' => 'visitor',
        ], false];
        yield 'legacy Nosto consent' => [CustomerDataMode::RELY_ON_COOKIE, [
            'nosto-integration-track-allow' => '1',
            'nosto-track' => '1',
            '2c_cId' => 'visitor',
        ], true];
        yield 'customer-data opt-out' => [CustomerDataMode::RELY_ON_COOKIE, [
            'nosto-integration-allowed' => '1',
            '2c_cId' => 'visitor',
        ], false];
        yield 'never sends customer data' => [CustomerDataMode::NEVER, [
            'nosto-integration-allowed' => '1',
            'nosto-track' => '1',
            '2c_cId' => 'visitor',
        ], false];
        yield 'always still requires Nosto consent' => [CustomerDataMode::ALWAYS, [
            '2c_cId' => 'visitor',
        ], false];
        yield 'always with Nosto consent' => [CustomerDataMode::ALWAYS, [
            'nosto-integration-allowed' => '1',
            '2c_cId' => 'visitor',
        ], true];
    }

    /**
     * @param array<string, string> $cookies
     */
    #[DataProvider('eligibilityCases')]
    public function testAllowsOnlyConsentingNonDntVisitors(
        CustomerDataMode $mode,
        array $cookies,
        bool $expected,
    ): void {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('getCustomerDataMode')->with('channel-id', 'language-id')->willReturn($mode);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('channel-id');
        $context->method('getLanguageId')->willReturn('language-id');

        self::assertSame(
            $expected,
            ImpressionTrackingEligibility::allows($configProvider, $context, Request::create('/', 'GET', [], $cookies)),
        );
    }
}
