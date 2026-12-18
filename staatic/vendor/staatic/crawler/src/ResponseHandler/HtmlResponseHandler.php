<?php

namespace Staatic\Crawler\ResponseHandler;

use Staatic\Crawler\DomParser\DomWrapDomParser;
use Staatic\Crawler\DomParser\Html5DomParser;
use Staatic\Crawler\DomParser\SimpleHtmlDomParser;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\GuzzleHttp\Psr7\UriResolver;
use Staatic\Vendor\GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Staatic\Vendor\Psr\Http\Message\ResponseInterface;
use Staatic\Vendor\Psr\Http\Message\UriInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use Staatic\Crawler\CrawlerInterface;
use Staatic\Crawler\CrawlOptions;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\DomParser;
use Staatic\Crawler\ResponseUtil;
use Staatic\Crawler\UrlEvaluator\ExcludeRulesUrlEvaluator;
use Staatic\Crawler\UrlExtractor\HtmlUrlExtractor;
use Staatic\Crawler\UrlExtractor\UrlExtractorInterface;
class HtmlResponseHandler extends AbstractResponseHandler implements LoggerAwareInterface
{
    /**
     * @var UrlExtractorInterface|null
     */
    private $extractor;
    use LoggerAwareTrait;
    /**
     * @var ExcludeRulesUrlEvaluator|null
     */
    private $canonicalExcludeRules;
    public function __construct(?UrlExtractorInterface $extractor = null)
    {
        $this->extractor = $extractor;
        $this->logger = new NullLogger();
    }
    /**
     * @param CrawlUrl $crawlUrl
     */
    public function handle($crawlUrl): CrawlUrl
    {
        if ($crawlUrl->response() && $this->isHtmlResponse($crawlUrl->response())) {
            return $this->handleHtmlResponse($crawlUrl);
        }
        return parent::handle($crawlUrl);
    }
    private function isHtmlResponse(ResponseInterface $response): bool
    {
        return ResponseUtil::getMimeType($response) === 'text/html';
    }
    private function handleHtmlResponse(CrawlUrl $crawlUrl): CrawlUrl
    {
        $readMaximumBytes = $this->crawler->crawlOptions()->maxResponseBodyInBytes();
        $responseBody = ResponseUtil::convertBodyToString($crawlUrl->response()->getBody(), $readMaximumBytes);
        if ($canonicalUrl = $this->excludedCanonicalUrl($crawlUrl, $responseBody)) {
            $this->logger->notice("Not saving '{$crawlUrl->url()}': its canonical URL '{$canonicalUrl}' is excluded by the Excluded URLs setting");
            return $crawlUrl->withTags(array_merge($crawlUrl->tags(), [CrawlerInterface::TAG_DONT_SAVE]));
        }
        $generator = $this->extractor()->extract($responseBody, $crawlUrl->url());
        $this->processExtractedUrls($crawlUrl, $generator);
        $responseBody = Utils::streamFor($generator->getReturn());
        return $crawlUrl->withResponse($crawlUrl->response()->withBody($responseBody));
    }
    private function excludedCanonicalUrl(CrawlUrl $crawlUrl, string $html): ?UriInterface
    {
        $rules = $this->crawler->crawlOptions()->canonicalExcludeUrls();
        $status = $crawlUrl->response()->getStatusCode();
        if ($rules === [] || $status < 200 || $status > 299 || $crawlUrl->hasTag(CrawlerInterface::TAG_ENTRY_URL) || $crawlUrl->hasTag(CrawlerInterface::TAG_PAGE_NOT_FOUND)) {
            return null;
        }
        $end = stripos($html, '</head');
        $end = $end === \false ? stripos($html, '<body') : $end;
        $head = $end === \false ? $html : substr($html, 0, $end);
        $head = (string) preg_replace('~<!--.*?-->|<script\b.*?</script\s*>~is', '', $head);
        preg_match_all('~<link\s[^>]*>~i', $head, $links);
        foreach ($links[0] ?? [] as $link) {
            if (!in_array('canonical', preg_split('~\s+~', strtolower(self::attribute($link, 'rel'))), \true)) {
                continue;
            }
            $url = $crawlUrl->url()->withFragment('');
            try {
                $href = trim(html_entity_decode(self::attribute($link, 'href'), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
                $canonicalUrl = UriResolver::resolve($url, new Uri($href))->withFragment('');
            } catch (InvalidArgumentException $exception) {
                return null;
            }
            $this->canonicalExcludeRules = $this->canonicalExcludeRules ?? new ExcludeRulesUrlEvaluator($rules);
            return $href !== '' && (string) $canonicalUrl !== (string) $url && $canonicalUrl->getAuthority() === $url->getAuthority() && !$this->canonicalExcludeRules->shouldCrawl($canonicalUrl) ? $canonicalUrl : null;
        }
        return null;
    }
    private static function attribute(string $tag, string $name): string
    {
        return preg_match('~\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $match) ? implode('', array_slice($match, 1)) : '';
    }
    private function extractor(): UrlExtractorInterface
    {
        if (!$this->extractor) {
            $crawlOptions = $this->crawler->crawlOptions();
            switch ($crawlOptions->domParser()) {
                case CrawlOptions::DOM_PARSER_DOM_WRAP:
                    $domParser = new DomWrapDomParser();
                    break;
                case CrawlOptions::DOM_PARSER_HTML5:
                    $domParser = new Html5DomParser();
                    break;
                case CrawlOptions::DOM_PARSER_SIMPLE_HTML:
                    $domParser = new SimpleHtmlDomParser();
                    break;
                default:
                    $domParser = new DomWrapDomParser();
                    break;
            }
            $this->extractor = new HtmlUrlExtractor($domParser, $crawlOptions->htmlUrlExtractorMapping(), $this->urlFilterCallback(), $this->urlTransformCallback(), $crawlOptions->extendedUrlContext());
        }
        return $this->extractor;
    }
}
