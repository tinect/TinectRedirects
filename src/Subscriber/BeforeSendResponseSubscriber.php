<?php

declare(strict_types=1);

namespace Tinect\Redirects\Subscriber;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Routing\RequestTransformerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Tinect\Redirects\Content\Redirect\RedirectDefinition;
use Tinect\Redirects\Message\TinectRedirectUpdateMessage;
use Tinect\Redirects\Services\QueryString;
use Tinect\Redirects\Services\RedirectFinderService;

readonly class BeforeSendResponseSubscriber implements EventSubscriberInterface
{
    public const PRIORITY = -95;

    /**
     * @param array<string> $ignoredUrlParameters
     */
    public function __construct(
        private SeoUrlPlaceholderHandlerInterface $seoUrlPlaceholderHandler,
        #[Autowire(service: SalesChannelContextFactory::class)]
        private AbstractSalesChannelContextFactory $salesChannelContextFactory,
        private SystemConfigService $systemConfigService,
        private MessageBusInterface $messageBus,
        private RequestTransformerInterface $requestTransformer,
        private RedirectFinderService $redirectFinderService,
        #[Autowire(param: 'shopware.http_cache.ignored_url_parameters')]
        private array $ignoredUrlParameters
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Run after Shopware's sales channel files (llms.txt, agents.md, ...) at -90 have been served,
            // but before the storefront renders the 404 page at -100
            KernelEvents::EXCEPTION => ['onKernelException', self::PRIORITY],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if ($request->getMethod() !== Request::METHOD_GET) {
            return;
        }

        $exception = $event->getThrowable();

        $is404StatusCode = $exception instanceof HttpException && $exception->getStatusCode() === Response::HTTP_NOT_FOUND;

        if (!$is404StatusCode) {
            return;
        }

        $response = $this->handleRequest($request);

        if ($response instanceof Response) {
            $event->setResponse($response);
        }
    }

    private function handleRequest(Request $request): ?Response
    {
        if (!$request->attributes->has(RequestTransformer::ORIGINAL_REQUEST_URI)) {
            $request = $this->requestTransformer->transform(clone $request);
        }

        $path = $request->attributes->getString(RequestTransformer::ORIGINAL_REQUEST_URI);

        if ($path === '') {
            return null;
        }

        $salesChannelBaseUrl = $request->attributes->getString(RequestTransformer::SALES_CHANNEL_BASE_URL);

        if ($salesChannelBaseUrl !== ''
            && \str_starts_with($path, $salesChannelBaseUrl . '/')) {
            $path = \substr($path, \strlen($salesChannelBaseUrl));
        }

        $salesChannelId = $request->attributes->getString(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        if ($salesChannelId === '') {
            $salesChannelId = null;
        }

        $salesChannelDomainId = $request->attributes->getString(SalesChannelRequest::ATTRIBUTE_DOMAIN_ID);

        if ($salesChannelDomainId === '') {
            $salesChannelDomainId = null;
        }

        $redirect = $this->redirectFinderService->find($path, $salesChannelDomainId);
        [$pathWithoutQueryString, $requestQueryString] = QueryString::split($path);
        $queryString = null;

        // Ignore tracking parameters like utm_source for matching and logging, as they do not change the requested content.
        // They are appended to the target to keep the tracking working.
        if (($redirect === null || !$redirect->isActive())
            && $requestQueryString !== null
            && $this->canIgnoreTrackingParameters($salesChannelId)) {
            [$queryStringWithoutTracking, $trackingQueryString] = QueryString::removeParameters(
                $requestQueryString,
                $this->ignoredUrlParameters
            );

            if ($trackingQueryString !== '') {
                $path = $queryStringWithoutTracking === ''
                    ? $pathWithoutQueryString
                    : $pathWithoutQueryString . '?' . $queryStringWithoutTracking;
                $redirect = $this->redirectFinderService->find($path, $salesChannelDomainId);
                $queryString = $trackingQueryString;
            }
        }

        // Fall back to an active redirect for the path without query string.
        // The request is then logged on the redirect handling it, as it is no unresolved 404 anymore.
        if (($redirect === null || !$redirect->isActive())
            && $requestQueryString !== null
            && $path !== $pathWithoutQueryString
            && $this->canRedirectWithoutQueryString($salesChannelId)) {
            $fallbackRedirect = $this->redirectFinderService->find($pathWithoutQueryString, $salesChannelDomainId);

            if ($fallbackRedirect?->isActive() === true) {
                $redirect = $fallbackRedirect;
                $path = $pathWithoutQueryString;
                $queryString = $requestQueryString;
            }
        }

        // Bots send invalid UTF-8 in the path or headers, which cannot be serialized for async transports
        $source = \mb_scrub($path, 'UTF-8');

        // A source longer than the column can neither be stored nor match a redirect
        if (\mb_strlen($source) > RedirectDefinition::MAX_LENGTH_SOURCE) {
            return null;
        }

        $referer = $request->headers->get('referer');

        $message = new TinectRedirectUpdateMessage(
            source: $source,
            salesChannelDomainId: $salesChannelDomainId,
            ipAddress: $this->getIpAddress($salesChannelId, $request),
            userAgent: \mb_scrub($request->headers->get('User-Agent') ?? '', 'UTF-8'),
            createRedirect: $this->canCreateRedirect($salesChannelId),
            id: $redirect?->getId(),
            referer: $referer === null ? null : \mb_scrub($referer, 'UTF-8'),
            salesChannelId: $salesChannelId
        );

        $this->messageBus->dispatch($message);

        if ($redirect === null || !$redirect->isActive()) {
            return null;
        }

        $httpCode = $redirect->getHttpCode();

        if (\in_array($httpCode, [Response::HTTP_FORBIDDEN, Response::HTTP_GONE], true)) {
            // 403 Forbidden and 410 Gone intentionally have an empty body
            return new Response('', $httpCode);
        }

        $targetURL = $redirect->getTarget();

        $host = $request->attributes->getString(RequestTransformer::SALES_CHANNEL_ABSOLUTE_BASE_URL)
            . $salesChannelBaseUrl;

        $salesChannelContext = $this->getSalesChannelContext($request);

        $targetURL = $this->seoUrlPlaceholderHandler->replace($targetURL, $host, $salesChannelContext);

        if (\in_array(\parse_url($targetURL, \PHP_URL_SCHEME), [false, null], true)) {
            $targetURL = $host . $targetURL;
        }

        if ($queryString !== null) {
            $targetURL = QueryString::append($targetURL, $queryString);
        }

        return new RedirectResponse($targetURL, $httpCode);
    }

    private function getSalesChannelContext(Request $request): SalesChannelContext
    {
        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        if ($salesChannelContext instanceof SalesChannelContext) {
            return $salesChannelContext;
        }

        $salesChannelId = $request->attributes->getString(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        if ($salesChannelId === '') {
            throw new \RuntimeException('No sales channel id found in request.');
        }

        $languageId = $request->headers->get(PlatformRequest::HEADER_LANGUAGE_ID);

        if ($languageId === null) {
            throw new \RuntimeException('No language id found in request.');
        }

        return $this->createSalesChannelContext(
            $salesChannelId,
            $languageId
        );
    }

    private function createSalesChannelContext(string $salesChannelId, string $languageId): SalesChannelContext
    {
        return $this->salesChannelContextFactory->create(
            '',
            $salesChannelId,
            [SalesChannelContextService::LANGUAGE_ID => $languageId]
        );
    }

    private function getIpAddress(?string $salesChannelId, Request $request): string
    {
        if (!$this->canSaveIpAddress($salesChannelId)) {
            return '';
        }

        return $request->getClientIp() ?? '';
    }

    private function canSaveIpAddress(?string $salesChannelId): bool
    {
        return $this->systemConfigService->getBool('TinectRedirects.config.saveIpAddresses', $salesChannelId);
    }

    private function canCreateRedirect(?string $salesChannelId): bool
    {
        return $this->systemConfigService->getBool('TinectRedirects.config.createNewRedirects', $salesChannelId);
    }

    private function canIgnoreTrackingParameters(?string $salesChannelId): bool
    {
        return $this->systemConfigService->getBool('TinectRedirects.config.ignoreTrackingParameters', $salesChannelId);
    }

    private function canRedirectWithoutQueryString(?string $salesChannelId): bool
    {
        return $this->systemConfigService->getBool('TinectRedirects.config.redirectWithoutQueryString', $salesChannelId);
    }
}
