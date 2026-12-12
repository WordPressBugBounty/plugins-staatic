<?php

namespace Staatic\Crawler\ResponseHandler;

use Staatic\Vendor\GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use Staatic\Crawler\CrawlerInterface;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\ResponseUtil;
class RedirectResponseHandler extends AbstractResponseHandler implements LoggerAwareInterface
{
    use LoggerAwareTrait;
    public function __construct()
    {
        $this->logger = new NullLogger();
    }
    /**
     * @param CrawlUrl $crawlUrl
     */
    public function handle($crawlUrl): CrawlUrl
    {
        if ($crawlUrl->response() && ResponseUtil::isRedirectResponse($crawlUrl->response())) {
            return $this->handleRedirectResponse($crawlUrl);
        }
        return parent::handle($crawlUrl);
    }
    private function handleRedirectResponse(CrawlUrl $crawlUrl): CrawlUrl
    {
        $redirectUrl = ResponseUtil::getRedirectUrl($crawlUrl->response());
        if (!$redirectUrl) {
            return $crawlUrl->response()->getHeaderLine('Location') === '' ? $crawlUrl : $this->skipInvalidRedirect($crawlUrl);
        }
        try {
            $resolvedUrl = UriResolver::resolve($crawlUrl->url(), $redirectUrl);
        } catch (InvalidArgumentException $exception) {
            return $this->skipInvalidRedirect($crawlUrl);
        }
        if ($crawlUrl->hasTag(CrawlerInterface::TAG_ENTRY_URL)) {
            $this->logger->warning("Entry URL resulted in redirect to '{$resolvedUrl}'");
        }
        if (!$this->crawler->shouldCrawl($resolvedUrl)) {
            return $crawlUrl;
        }
        $urlTransformation = $this->crawler->transformUrl($resolvedUrl, $crawlUrl->url());
        $crawlUrl = $crawlUrl->withResponse($crawlUrl->response()->withHeader('Location', (string) $urlTransformation->effectiveUrl()));
        if ($crawlUrl->hasTag(CrawlerInterface::TAG_DONT_FOLLOW)) {
            return $crawlUrl;
        }
        if ($this->hasExceededMaxRedirects($crawlUrl)) {
            return $crawlUrl;
        }
        $this->crawler->addToCrawlQueue(CrawlUrl::create($resolvedUrl, $crawlUrl, \true, $crawlUrl->tags(), $urlTransformation->transformedUrl()));
        return $crawlUrl;
    }
    private function skipInvalidRedirect(CrawlUrl $crawlUrl): CrawlUrl
    {
        $this->logger->warning("Unable to resolve redirect from '{$crawlUrl->url()}'");
        return $crawlUrl->withTag(CrawlerInterface::TAG_DONT_SAVE);
    }
    private function hasExceededMaxRedirects(CrawlUrl $crawlUrl): bool
    {
        $maxRedirects = $this->crawler->crawlOptions()->maxRedirects();
        return $crawlUrl->redirectLevel() >= $maxRedirects;
    }
}
