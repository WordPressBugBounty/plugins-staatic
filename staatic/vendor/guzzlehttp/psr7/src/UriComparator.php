<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Psr7;

use Staatic\Vendor\Psr\Http\Message\UriInterface;
final class UriComparator
{
    public static function isCrossOrigin(UriInterface $original, UriInterface $modified): bool
    {
        if (!Utils::caselessEquals($original->getHost(), $modified->getHost())) {
            return \true;
        }
        if ($original->getScheme() !== $modified->getScheme()) {
            return \true;
        }
        if (self::computePort($original) !== self::computePort($modified)) {
            return \true;
        }
        return \false;
    }
    private static function computePort(UriInterface $uri): ?int
    {
        $port = $uri->getPort();
        if (null !== $port) {
            return $port;
        }
        if ('http' === $uri->getScheme()) {
            return 80;
        }
        if ('https' === $uri->getScheme()) {
            return 443;
        }
        return null;
    }
    private function __construct()
    {
    }
}
