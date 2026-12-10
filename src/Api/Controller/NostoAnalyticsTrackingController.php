<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Api\Controller;

use Nosto\Model\Analytics\AnalyticsCategoryMetadata;
use Nosto\Model\Analytics\AnalyticsSearchMetadataForGraphql;
use Nosto\Model\Analytics\DataSource;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Utils\SearchHelper;
use Nosto\Operation\Category\AnalyticsCategoryTrackingGraphql;
use Nosto\Operation\Search\AnalyticsSearchTrackingGraphql;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

#[Route(
    defaults: [
        '_routeScope' => ['storefront'],
    ],
)]
class NostoAnalyticsTrackingController extends AbstractController
{
    private const REQUIRED_FIELDS = ['dataSource', 'productId', 'sessionId'];

    private const STRING_FIELDS = [
        'productNumber',
        'trackingType',
        'category',
        'categoryId',
        'query',
        'resultId',
        'searchType',
        'searchTypeReason',
    ];

    private const BOOLEAN_FIELDS = [
        'isOrganic',
        'isAutoCorrect',
        'isAutoComplete',
        'isKeyword',
        'isSorted',
        'hasResults',
        'isRefined',
    ];

    // Nosto's search response decides the search type, so only the shape of the value is checked
    private const SEARCH_TYPE_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    public function __construct(
        private readonly Account\Provider $accountProvider,
        private readonly ConfigProvider $configProvider,
        private readonly SalesChannelRepository $productRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: "/nosto/analytics-tracking",
        name: "frontend.nosto.analytics-tracking",
        defaults: [
            'XmlHttpRequest' => true,
        ],
        methods: ["POST"],
    )]
    public function trackAnalytics(Request $request, SalesChannelContext $context): JsonResponse
    {
        $channelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();

        $data = json_decode($request->getContent(), true);

        if (!is_array($data)) {
            return $this->badRequest('Invalid request body');
        }

        $invalidField = $this->getInvalidField($data);
        if ($invalidField !== null) {
            return $this->badRequest('Missing or invalid ' . $invalidField);
        }

        // A category page can have a search term in its URL, so the category itself is optional
        if ($data['dataSource'] === DataSource::SEARCH && !isset($data['query'])) {
            return $this->badRequest('Missing query');
        }

        try {
            if (!$this->configProvider->isAccountEnabled($channelId, $languageId)) {
                return new JsonResponse(null, Response::HTTP_NO_CONTENT);
            }

            $dataSource = DataSource::fromString($data['dataSource']);
            $shouldHandleRequest = SearchHelper::shouldHandleRequest(
                $context,
                $this->configProvider,
                $dataSource->getType() === DataSource::CATEGORY,
            );
            if (!$shouldHandleRequest) {
                //it's not an issue at all so lets just give 204 no content
                return new JsonResponse(null, Response::HTTP_NO_CONTENT);
            }

            $productId = $data['productId'];
            $productIdentifier = $this->configProvider->getProductIdentifier($channelId, $languageId);
            if ($productIdentifier === ProductIdentifierOptions::PRODUCT_NUMBER) {
                // Clicks on product boxes without Nosto's tracking wrapper only send the id
                $productId = $data['productNumber'] ?? $this->getProductNumber($productId, $context);
                if ($productId === null) {
                    // The product is not visible in this sales channel, so there is nothing to track
                    return new JsonResponse(null, Response::HTTP_NO_CONTENT);
                }
            }

            $userAgent = $request->headers->get('User-Agent');
            $merchantId = $this->configProvider->getAccountId($channelId, $languageId);
            $appToken = $this->configProvider->getAppToken($channelId, $languageId);
            if (!$appToken) {
                throw new \RuntimeException('No app token found for the current sales channel and language.');
            }
            $account = $this->accountProvider->get($context->getContext(), $channelId, $languageId);
            if ($account === null) {
                throw new \RuntimeException('No Nosto account found for the current sales channel and language.');
            }

            $abTests = SearchHelper::getABTestsFromCookie($request);
            if ($dataSource->getType() === DataSource::CATEGORY) {
                $tracker = new AnalyticsCategoryTrackingGraphql(
                    $merchantId,
                    $data['sessionId'],
                    $userAgent,
                    $appToken,
                    $account->getNostoAccount(),
                    $request->getHost(),
                );
                $metadata = new AnalyticsCategoryMetadata(
                    isset($data['category']) ? rtrim($data['category'], '/') : null,
                    // Listings without a category render an empty id
                    ($data['categoryId'] ?? '') !== '' ? $data['categoryId'] : null,
                );
                $tracker->click($metadata, $productId, $abTests);
            } elseif ($dataSource->getType() === DataSource::SEARCH) {
                $tracker = new AnalyticsSearchTrackingGraphql(
                    $merchantId,
                    $data['sessionId'],
                    $userAgent,
                    $appToken,
                    $account->getNostoAccount(),
                    $request->getHost(),
                );
                $searchType = $this->getSearchTypeValue($data['searchType'] ?? null);
                $searchTypeReason = $this->getSearchTypeValue($data['searchTypeReason'] ?? null);

                $metadata = new AnalyticsSearchMetadataForGraphql(
                    $data['query'] ?? null,
                    $data['resultId'] ?? vsprintf(
                        '%s%s%s%s-%s%s-%s%s-%s%s-%s%s%s%s%s%s',
                        str_split(Uuid::randomHex(), 2),
                    ),
                    $data['isOrganic'] ?? true,
                    $data['isAutoCorrect'] ?? true,
                    $data['isAutoComplete'] ?? false,
                    $data['isKeyword'] ?? false,
                    $data['isSorted'] ?? true,
                    $data['hasResults'] ?? true,
                    $data['isRefined'] ?? false,
                    $searchType,
                    $searchTypeReason,
                );
                $tracker->click($metadata, $productId, $abTests);
            } else {
                throw new \InvalidArgumentException('Invalid dataSource');
            }

            return new JsonResponse([
                'status' => 'success',
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Nosto: could not send the click to Nosto.', [
                'exception' => $e,
            ]);

            return new JsonResponse([
                'error' => 'Error sending data to Nosto',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function getInvalidField(array $data): ?string
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                return $field;
            }
        }

        if (!in_array($data['dataSource'], [DataSource::SEARCH, DataSource::CATEGORY], true)) {
            return 'dataSource';
        }

        foreach (self::STRING_FIELDS as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return $field;
            }
        }

        foreach (self::BOOLEAN_FIELDS as $field) {
            if (isset($data[$field]) && !is_bool($data[$field])) {
                return $field;
            }
        }

        // Listings without a category send an empty id
        if (($data['categoryId'] ?? '') !== '' && !Uuid::isValid($data['categoryId'])) {
            return 'categoryId';
        }

        return null;
    }

    /**
     * Values that do not look like a search type are sent as unknown
     */
    private function getSearchTypeValue(?string $value): ?string
    {
        return $value !== null && preg_match(self::SEARCH_TYPE_PATTERN, $value) === 1 ? $value : null;
    }

    private function badRequest(string $error): JsonResponse
    {
        return new JsonResponse([
            'error' => $error,
        ], Response::HTTP_BAD_REQUEST);
    }

    private function getProductNumber(string $productId, SalesChannelContext $context): ?string
    {
        if (!Uuid::isValid($productId)) {
            return null;
        }

        $criteria = new Criteria([$productId]);
        $criteria->setLimit(1);

        // The sales channel repository only finds products that are active and visible in this sales channel
        return $this->productRepository->search($criteria, $context)->first()?->getProductNumber();
    }
}
