<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use Staatic\Vendor\GuzzleHttp\Psr7\Utils;
use RuntimeException;
use Staatic\Vendor\GuzzleHttp\Psr7;
final class ProxyEnvironment
{
    private function __construct()
    {
    }
    public static function getProxyForScheme(string $scheme): ?string
    {
        $scheme = Utils::asciiToLower($scheme);
        $candidates = [$scheme . '_proxy'];
        if ($scheme !== 'http') {
            $candidates[] = Utils::asciiToUpper($scheme) . '_PROXY';
        }
        $candidates[] = 'all_proxy';
        $candidates[] = 'ALL_PROXY';
        foreach ($candidates as $name) {
            $value = self::getenv($name);
            if ($value !== null) {
                return $value;
            }
        }
        return null;
    }
    public static function getNoProxy(): ?string
    {
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            $value = self::getenv($name);
            if ($value !== null) {
                return $value;
            }
        }
        return null;
    }
    public static function splitNoProxy(string $noProxy): array
    {
        $entries = [];
        $split = \preg_split('/[\s,]+/', $noProxy);
        if ($split === \false) {
            throw new RuntimeException('Unable to split the no_proxy value: ' . \preg_last_error_msg());
        }
        foreach ($split as $entry) {
            if ($entry !== '' && $entry[0] === '.') {
                $entry = \substr($entry, 1);
            }
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }
        return $entries;
    }
    private static function getenv(string $name): ?string
    {
        if (\PHP_OS_FAMILY === 'Windows' && \PHP_SAPI !== 'cli') {
            return null;
        }
        $value = \getenv($name, \true);
        return $value === \false || $value === '' ? null : $value;
    }
}
