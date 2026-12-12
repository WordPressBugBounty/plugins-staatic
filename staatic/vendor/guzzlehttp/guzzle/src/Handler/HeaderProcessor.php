<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use RuntimeException;
use Staatic\Vendor\GuzzleHttp\Psr7;
use Staatic\Vendor\GuzzleHttp\Utils;
final class HeaderProcessor
{
    public static function parseHeaders(array $headers): array
    {
        if ($headers === []) {
            throw new RuntimeException('Expected a non-empty array of header data');
        }
        $headers = self::getLastHeaderBlock(\array_values($headers));
        $statusLine = \array_shift($headers);
        if ($statusLine === null) {
            throw new RuntimeException('Expected a non-empty array of header data');
        }
        $parts = \explode(' ', $statusLine, 3);
        $version = \explode('/', $parts[0])[1] ?? null;
        if ($version === null) {
            throw new RuntimeException('HTTP version missing from header data');
        }
        $status = $parts[1] ?? null;
        if ($status === null) {
            throw new RuntimeException('HTTP status code missing from header data');
        }
        if (!\preg_match('/^\d{3}$/D', $status)) {
            throw new RuntimeException('HTTP status code is invalid');
        }
        $lines = [];
        $folds = [];
        $foldable = \false;
        foreach ($headers as $header) {
            if ($header === '' || $header[0] === ' ' || $header[0] === "\t") {
                if (!$foldable) {
                    throw new RuntimeException('HTTP header line is invalid');
                }
                $continuation = \trim($header, " \t");
                if ($continuation !== '') {
                    $folds[\count($lines) - 1][] = $continuation;
                }
                continue;
            }
            if (\preg_match('/^([a-zA-Z0-9\'`#$%&*+.^_|~!-]+)[ \t]*:/', $header, $matches) !== 1) {
                throw new RuntimeException('HTTP header line is invalid');
            }
            $name = Psr7\Utils::asciiToLower($matches[1]);
            $foldable = $name !== 'content-length' && $name !== 'transfer-encoding';
            $lines[] = $header;
        }
        foreach ($folds as $index => $continuations) {
            $lines[$index] = \rtrim($lines[$index], " \t") . ' ' . \implode(' ', $continuations);
        }
        return [$version, (int) $status, $parts[2] ?? null, Utils::headersFromLines($lines)];
    }
    public static function isStatusLineCandidate(string $line): bool
    {
        return \preg_match('/^HTTP\/[0-9]+(?:\.[0-9]+)? [0-9]{3}(?: [^\r\n]*)?(?:\r\n|\r|\n)?$/iD', $line) === 1;
    }
    public static function isValidHeaderFieldLine(string $line): bool
    {
        $parts = \explode(':', $line, 2);
        if (!isset($parts[1])) {
            return \false;
        }
        if (!\preg_match('/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D', $parts[0])) {
            return \false;
        }
        return \preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*(?:\r\n|\r|\n)?$/D', \trim($parts[1], " \t")) === 1;
    }
    private static function getLastHeaderBlock(array $headers): array
    {
        $lastStatusLine = 0;
        foreach ($headers as $index => $line) {
            if ($index > 0 && self::isStatusLineCandidate($line)) {
                if ($headers[$lastStatusLine] !== '' && \preg_match('/^HTTP\/[0-9]+(?:\.[0-9]+)? (?:100|10[2-9]|1[1-9][0-9])(?: |$)/iD', $headers[$lastStatusLine]) !== 1) {
                    throw new RuntimeException('HTTP header line is invalid');
                }
                $lastStatusLine = $index;
            }
        }
        return \array_slice($headers, $lastStatusLine);
    }
}
