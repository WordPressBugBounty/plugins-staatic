<?php

declare(strict_types=1);

namespace Staatic\WordPress\Service;

use Staatic\Vendor\Psr\Http\Message\UriInterface;
use Staatic\Crawler\UrlEvaluator\UrlEvaluatorInterface;

/**
 * Keeps WordPress REST API URLs that the crawler finds inside crawled content out of the crawl.
 *
 * WordPress core advertises its REST API on every page (the `https://api.w.org/` discovery
 * link, a `rel="alternate"` JSON link per post, page and term, and oEmbed links). Following
 * them publishes JSON copies of the API: JSON is not URL-rewritten, so those copies expose the
 * WordPress origin hostname and the `/wp-json/` index lists every active plugin's routes.
 *
 * Only URLs discovered in content are skipped; URLs handed to the crawler directly (Additional
 * URLs, subset publications, crawl URL providers) carry no extractor context and are still
 * crawled, which is how a site that needs static REST API responses opts in, provided no Excluded
 * URLs rule (such as the default `/wp-json/*`) matches them.
 *
 * A URL counts as a REST API URL when it uses `?rest_route=` (plain permalinks; WordPress serves
 * the REST API from any path with it), or when its path contains a `wp-json` segment at any
 * depth: WordPress's own prefix, which no page realistically uses as a slug, so language copies
 * such as `/nl/wp-json/` (TranslatePress, Polylang, WPML) and subdirectory installations are
 * covered without knowing their languages. A custom prefix (the rest_url_prefix filter) can
 * equal an ordinary slug such as `api`, so it only counts directly under the site's home path,
 * where rest_url() puts it (`/api/`, or `/blog/api/` for a site served from `/blog/`): a page
 * such as `/docs/api/` is crawled. Language-prefixed copies of a custom prefix are not
 * recognised; an Excluded URLs rule covers those.
 */
final class RestApiUrlEvaluator implements UrlEvaluatorInterface
{
    private const DEFAULT_PREFIX = 'wp-json';

    /** @var string[] */
    private $pathPatterns;

    /**
     * @param string $restPrefix The REST URL prefix, as rest_get_url_prefix() returns it.
     * @param string $homePath   The path of the site's home URL, such as `/` or `/blog/`.
     */
    public function __construct(string $restPrefix = self::DEFAULT_PREFIX, string $homePath = '/')
    {
        $restPrefix = trim($restPrefix, '/');
        $this->pathPatterns = [sprintf('~(^|/)%s(/|$)~i', preg_quote(self::DEFAULT_PREFIX, '~'))];
        if ($restPrefix !== '' && strcasecmp($restPrefix, self::DEFAULT_PREFIX) !== 0) {
            $this->pathPatterns[] = sprintf(
                '~^%s/%s(/|$)~i',
                preg_quote(rtrim(rawurldecode($homePath), '/'), '~'),
                preg_quote($restPrefix, '~')
            );
        }
    }

    /**
     * @param UriInterface $resolvedUrl
     * @param mixed[] $context
     */
    public function shouldCrawl($resolvedUrl, $context = []): bool
    {
        if (!isset($context['extractor'])) {
            return \true;
        }

        return !$this->isRestApiUrl($resolvedUrl);
    }

    /**
     * @param UriInterface $url
     */
    public function isRestApiUrl($url): bool
    {
        $path = rawurldecode($url->getPath());
        foreach ($this->pathPatterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return \true;
            }
        }
        parse_str($url->getQuery(), $query);

        return array_key_exists('rest_route', $query);
    }
}
