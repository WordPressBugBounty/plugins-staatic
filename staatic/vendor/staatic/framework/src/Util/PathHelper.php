<?php

namespace Staatic\Framework\Util;

final class PathHelper
{
    public static function isDeployablePath(string $uriPath): bool
    {
        $decodedPath = rawurldecode($uriPath);
        if (preg_match('~[\x00-\x1F\x7F\\\\]|\xC2[\x80-\x9F]~', $decodedPath)) {
            return \false;
        }
        foreach (explode('/', $decodedPath) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return \false;
            }
        }
        return \true;
    }
    public static function determineFilePath(string $uriPath, bool $htmlAsDirectories = \false): string
    {
        if (!self::isDeployablePath($uriPath)) {
            throw new UnsafePathException(sprintf('Path "%s" contains a "." or ".." segment, a backslash or a control character', $uriPath));
        }
        $filePath = rawurldecode($uriPath);
        $filePath = preg_replace('~/+~', '/', $filePath);
        $filePath = '/' . ltrim($filePath, '/');
        if (substr_compare($filePath, '/', -strlen('/')) !== 0) {
            $extension = ($pos = strrpos($filePath, '.')) === \false ? null : substr($filePath, $pos + 1);
            if ($extension !== null && (!$htmlAsDirectories || !in_array($extension, ['htm', 'html'], \true))) {
                return $filePath;
            }
        }
        $filePath = rtrim($filePath, '/') . '/';
        return $filePath . 'index.html';
    }
    public static function determineCollapsedPath(string $uriPath): string
    {
        return '/' . trim(rawurldecode($uriPath), '/');
    }
}
