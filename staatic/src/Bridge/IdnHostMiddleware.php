<?php

declare(strict_types=1);

namespace Staatic\WordPress\Bridge;

use WpOrg\Requests\IdnaEncoder;
use Requests_IDNAEncoder;
use Closure;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Sends a request whose host contains non-ASCII characters (an internationalized domain such as
 * "bücher.example") to its ASCII form ("xn--bcher-kva.example"), the name DNS knows. Guzzle 7.18
 * and later refuse a non-ASCII host, so without this a site whose URL uses a Unicode domain could
 * not be crawled. Only the transport changes: the Host header follows the converted host, while
 * the site URL used to recognise and rewrite links stays as configured.
 *
 * If the host cannot be converted, the request is left alone, so Guzzle reports its own error.
 */
final class IdnHostMiddleware
{
    /**
     * WordPress's bundled pure-PHP encoders, used when the intl extension is missing: 6.2 and
     * later first, where the older name is only a deprecated alias.
     *
     * Written as ::class references (no autoloading): PHP-Scoper leaves those unprefixed for
     * excluded WordPress classes, but prefixes a namespaced class name in a plain string.
     *
     * @var string[]
     */
    public const WORDPRESS_ENCODERS = [IdnaEncoder::class, Requests_IDNAEncoder::class];

    public static function factory(?callable $toAscii = null): Closure
    {
        $toAscii = $toAscii ?? [self::class, 'toAscii'];

        return static function (callable $handler) use ($toAscii): Closure {
            return static function (RequestInterface $request, array $options) use ($handler, $toAscii) {
                return $handler(self::convert($request, $toAscii), $options);
            };
        };
    }

    public static function convert(RequestInterface $request, callable $toAscii): RequestInterface
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        if (self::isAscii($host)) {
            return $request;
        }
        $asciiHost = $toAscii($host);
        if (!is_string($asciiHost) || $asciiHost === '' || !self::isAscii($asciiHost)) {
            return $request;
        }

        // Without $preserveHost, the Host header follows the new host (and keeps the port).
        return $request->withUri($uri->withHost($asciiHost));
    }

    /**
     * Returns the ASCII form of the host, or null when it cannot be converted.
     *
     * @param string[] $encoders
     */
    public static function toAscii(
        string $host,
        bool $useIntl = \true,
        array $encoders = self::WORDPRESS_ENCODERS
    ): ?string
    {
        // Non-transitional UTS #46 processing, as libcurl (libidn2) and browsers use.
        if ($useIntl && function_exists('idn_to_ascii') && defined('INTL_IDNA_VARIANT_UTS46')) {
            $flags = defined('IDNA_NONTRANSITIONAL_TO_ASCII') ? \IDNA_NONTRANSITIONAL_TO_ASCII : \IDNA_DEFAULT;
            $asciiHost = idn_to_ascii($host, $flags, \INTL_IDNA_VARIANT_UTS46);

            return is_string($asciiHost) ? $asciiHost : null;
        }
        // The WordPress encoders only encode, so map the case first as UTS #46 would.
        if (function_exists('mb_strtolower')) {
            $host = mb_strtolower($host, 'UTF-8');
        }
        foreach ($encoders as $encoder) {
            if (!class_exists($encoder)) {
                continue;
            }

            try {
                return (string) $encoder::encode($host);
            } catch (Throwable $e) {
                return null;
            }
        }

        return null;
    }

    private static function isAscii(string $value): bool
    {
        return !preg_match('/[^\x00-\x7F]/', $value);
    }
}
