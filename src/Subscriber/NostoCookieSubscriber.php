<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Subscriber;

use Nosto\NostoIntegration\Decorator\Storefront\Framework\Cookie\NostoCookieProvider;
use Nosto\NostoIntegration\Service\FilterPayloadService;
use Nosto\NostoIntegration\Service\FilterPayloadStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class NostoCookieSubscriber implements EventSubscriberInterface
{
    private const TOKEN_TTL_SECONDS = 86400;

    private const MAX_INITIAL_FILTER_CONTEXTS = 10;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly FilterPayloadStore $filterPayloadStore,
        private readonly FilterPayloadService $filterPayloadService,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        $updatedAbTests = $this->createAbTestsCookie($request, $response);

        if (!$request->attributes->has('nostoAPIResult')) {
            return;
        }

        $nostoApiResultValue = $request->attributes->get('nostoAPIResult');
        $cookieValue = $nostoApiResultValue;
        if (function_exists('gzcompress')) {
            $compressed = gzcompress($nostoApiResultValue, 9);
            $cookieValue = base64_encode($compressed);
        }

        $existingFilterPayload = $this->filterPayloadService->resolveCookiePayload(
            $request,
            NostoCookieProvider::NOSTO_FILTERS_KEY,
        );
        $token = $request->cookies->get(NostoCookieProvider::NOSTO_FILTERS_KEY);
        if ($existingFilterPayload !== $cookieValue) {
            $token = $this->filterPayloadStore->store(
                $cookieValue,
                self::TOKEN_TTL_SECONDS,
            );
            if (!$token) {
                return;
            }
            $nostoCookieFilter = new Cookie(
                NostoCookieProvider::NOSTO_FILTERS_KEY,
                $token,
                strtotime('+1 day'),
                '/',
                $request->getHost(),
                $request->isSecure(),
                false,
                false,
                Cookie::SAMESITE_LAX,
            );

            $response->headers->setCookie($nostoCookieFilter);
        }

        $this->filterPayloadService->updateInitialFilterContextAbTests(
            $request,
            $updatedAbTests ?? $request->cookies->get('nosto_ab_tests'),
        );
        $initialFilterContext = $request->attributes->get(FilterPayloadService::INITIAL_FILTER_CONTEXT_ATTRIBUTE);
        if (is_string($initialFilterContext) && is_string($token)) {
            $contexts = json_decode(
                (string) $request->cookies->get(NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY),
                true,
            );
            $contexts = is_array($contexts) ? $contexts : [];
            unset($contexts[$initialFilterContext]);
            $contexts[$initialFilterContext] = $token;
            $contexts = array_slice($contexts, -self::MAX_INITIAL_FILTER_CONTEXTS, null, true);

            $response->headers->setCookie(new Cookie(
                NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY,
                json_encode($contexts, JSON_THROW_ON_ERROR),
                strtotime('+1 day'),
                '/',
                $request->getHost(),
                $request->isSecure(),
                false,
                false,
                Cookie::SAMESITE_LAX,
            ));
        }

        if (!$request->attributes->has('setNostoCookie')) {
            return;
        }
        $nostoCookieValue = $request->attributes->get('setNostoCookie');
        $existingMappingPayload = $this->filterPayloadService->resolveCookiePayload(
            $request,
            NostoCookieProvider::NOSTO_FILTERS_MAPPING_KEY,
        );
        if ($existingMappingPayload === $nostoCookieValue) {
            return;
        }
        $token = $this->filterPayloadStore->store(
            (string) $nostoCookieValue,
            self::TOKEN_TTL_SECONDS,
        );
        if (!$token) {
            return;
        }
        $nostoCookieFilterMapping = new Cookie(
            NostoCookieProvider::NOSTO_FILTERS_MAPPING_KEY,
            $token,
            strtotime('+1 day'),
            '/',
            $request->getHost(),
            $request->isSecure(),
            false,
            false,
            Cookie::SAMESITE_LAX,
        );

        $response->headers->setCookie($nostoCookieFilterMapping);
    }

    public function createAbTestsCookie(Request $request, Response $response): ?string
    {
        if (!$request->attributes->has('setNostoAbTestsCookie') || str_contains($request->getRequestUri(), "filter")) {
            return null;
        }

        $nostoCookieValue = $request->attributes->get('setNostoAbTestsCookie');
        if (!is_string($nostoCookieValue)) {
            return null;
        }
        $nostoAbCookie = new Cookie(
            'nosto_ab_tests',
            $nostoCookieValue,
            strtotime('+1 day'),
            '/',
            null,
            $request->isSecure(),
            false,
            false,
            Cookie::SAMESITE_LAX,
        );

        $response->headers->setCookie($nostoAbCookie);

        return $nostoCookieValue;
    }
}
