<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\GuzzleHttp\Psr7\Utils;
use Staatic\Vendor\GuzzleHttp\Exception\RequestException;
use Staatic\Vendor\GuzzleHttp\Psr7;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
use Staatic\Vendor\Psr\Http\Message\UriInterface;
final class HostValidator
{
    private function __construct()
    {
    }
    public static function assertRequestHost(RequestInterface $request): void
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        self::assertUriHostValue($host, $request);
        self::assertNoAuthorityDelimiter($host, $request);
        self::assertNotADottedAddress($host, $request);
        self::assertUriString($uri, $request);
        foreach ($request->getHeader('Host') as $value) {
            self::assertHostHeaderValue((string) $value, $request);
        }
    }
    private static function assertUriHostValue(string $value, RequestInterface $request): void
    {
        if (!self::isPrintableAscii($value)) {
            throw new RequestException(\sprintf('The request URI host "%s" must contain only printable ASCII characters, because a handler can otherwise connect to a host that differs from the one the request names. An internationalized host name has an A-label form that this rule accepts.', self::escape($value)), $request);
        }
        if (\strpos($value, '%') !== \false) {
            throw new RequestException(\sprintf('The request URI host "%s" must not contain a percent escape, because a handler can decode it and then connect to a host that differs from the one the request names.', self::escape($value)), $request);
        }
    }
    private static function assertHostHeaderValue(string $value, RequestInterface $request): void
    {
        if (!self::isPrintableAscii($value)) {
            throw new RequestException(\sprintf('The request Host header "%s" must contain only printable ASCII characters, because an intermediary or an origin server can otherwise read it as an authority that differs from the one the request names. An internationalized host name has an A-label form that this rule accepts.', self::escape($value)), $request);
        }
        if (\strpos($value, '%') !== \false) {
            throw new RequestException(\sprintf('The request Host header "%s" must not contain a percent escape, because an intermediary or an origin server can decode it and then read it as an authority that differs from the one the request names.', self::escape($value)), $request);
        }
    }
    private static function isPrintableAscii(string $value): bool
    {
        return \preg_match('/\A[\x21-\x7E]*\z/D', $value) === 1;
    }
    private static function assertNoAuthorityDelimiter(string $host, RequestInterface $request): void
    {
        $message = 'The request URI host "%s" must not contain a URI authority delimiter, because a handler reparses the URI and can then connect to a host that differs from the one the request names.';
        if (\preg_match('/\A[^\/?#@\\\\]*\z/D', $host) !== 1) {
            throw new RequestException(\sprintf($message, self::escape($host)), $request);
        }
        if (\strpos($host, '[') !== \false || \strpos($host, ']') !== \false) {
            if (!self::isIpLiteral($host)) {
                throw new RequestException(\sprintf($message, self::escape($host)), $request);
            }
            return;
        }
        if (\strpos($host, ':') !== \false) {
            throw new RequestException(\sprintf($message, self::escape($host)), $request);
        }
    }
    private static function isIpLiteral(string $host): bool
    {
        if (\strpos($host, '[') !== 0 || \substr($host, -1) !== ']') {
            return \false;
        }
        $address = (string) \substr($host, 1, -1);
        if (\filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== \false) {
            return \true;
        }
        return \preg_match('/\Av[0-9a-f]+\.[A-Za-z0-9\-._~!$&\'()*+,;=:]+\z/iD', $address) === 1;
    }
    private static function assertNotADottedAddress(string $host, RequestInterface $request): void
    {
        if (\substr($host, -1) !== '.') {
            return;
        }
        if (!self::isNumericIpv4Host(\rtrim($host, '.'))) {
            return;
        }
        throw new RequestException(\sprintf('The request URI host "%s" must not be written as one to four decimal, octal or hexadecimal parts followed by one or more trailing dots, because a handler can read that spelling as an IPv4 address and connect to that address while the rest of the process reads a name.', self::escape($host)), $request);
    }
    private static function assertUriString(UriInterface $uri, RequestInterface $request): void
    {
        $host = $uri->getHost();
        if ($host === '' || \get_class($uri) === Uri::class) {
            return;
        }
        $string = (string) $uri;
        if (\preg_match('/\A[^\x00-\x1F\x7F]*\z/D', $string) !== 1) {
            throw new RequestException('The request URI must have a string form free of control characters, because a handler writes the string form into the request line and can otherwise send a request line that differs from the one the request names.', $request);
        }
        if (!self::namesOrigin($string, $uri->getScheme(), $host, $uri->getPort())) {
            throw new RequestException('The request URI must have a string form with the scheme, host and port that its components report, because a handler connects to the string form and can otherwise connect to an origin that differs from the one the request names.', $request);
        }
    }
    private static function namesOrigin(string $string, string $scheme, string $host, ?int $port): bool
    {
        $prefix = ($scheme === '' ? '' : $scheme . ':') . '//';
        $start = \strlen($prefix);
        if (\strncmp($string, $prefix, $start) !== 0) {
            return \false;
        }
        $authority = \substr($string, $start, \strcspn($string, '/?#', $start));
        $at = \strpos($authority, '@');
        if ($at !== \false) {
            $authority = \substr($authority, $at + 1);
        }
        if (!Utils::caselessEquals(\substr($authority, 0, \strlen($host)), $host)) {
            return \false;
        }
        $written = \substr($authority, \strlen($host));
        $default = ['http' => 80, 'https' => 443][$scheme] ?? null;
        if ($written === '' || $written === ':') {
            return $port === null || $port === $default;
        }
        return $written[0] === ':' && \strspn($written, '0123456789', 1) === \strlen($written) - 1 && (int) \substr($written, 1) === ($port ?? $default);
    }
    public static function isNumericIpv4Host(string $host): bool
    {
        if ($host === '') {
            return \false;
        }
        $parts = \explode('.', $host);
        if (\count($parts) > 4) {
            return \false;
        }
        foreach ($parts as $part) {
            if (!self::isNumericIpv4Part($part)) {
                return \false;
            }
        }
        return \true;
    }
    private static function isNumericIpv4Part(string $part): bool
    {
        if ($part === '') {
            return \false;
        }
        if ($part[0] === '0' && isset($part[1]) && ($part[1] === 'x' || $part[1] === 'X')) {
            return \strlen($part) > 2 && \strspn($part, '0123456789abcdefABCDEF', 2) === \strlen($part) - 2;
        }
        $digits = $part[0] === '0' ? '01234567' : '0123456789';
        return \strspn($part, $digits) === \strlen($part);
    }
    private static function escape(string $value): string
    {
        $escaped = '';
        for ($offset = 0, $length = \strlen($value); $offset < $length; ++$offset) {
            $byte = \ord($value[$offset]);
            $escaped .= $byte >= 0x21 && $byte <= 0x7e ? $value[$offset] : \sprintf('\x%02X', $byte);
        }
        return $escaped;
    }
}
