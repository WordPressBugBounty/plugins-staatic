<?php

namespace Staatic\Vendor\GuzzleHttp\Cookie;

use Staatic\Vendor\GuzzleHttp\Psr7\Utils;
use RuntimeException;
use ArrayIterator;
use Staatic\Vendor\GuzzleHttp\Psr7;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
use Staatic\Vendor\Psr\Http\Message\ResponseInterface;
class CookieJar implements CookieJarInterface
{
    private const MAX_SET_COOKIE_FIELD_LENGTH = 8190;
    private const MAX_SET_COOKIE_FIELDS = 50;
    private const MAX_REQUEST_COOKIES = 150;
    private const MAX_COOKIE_HEADER_LENGTH = 8190;
    private $cookies = [];
    private $strictMode;
    public function __construct(bool $strictMode = \false, array $cookieArray = [])
    {
        $this->strictMode = $strictMode;
        foreach ($cookieArray as $cookie) {
            if (!$cookie instanceof SetCookie) {
                $cookie = new SetCookie($cookie);
            }
            $this->setCookie($cookie);
        }
    }
    /**
     * @param mixed[] $cookies
     * @param string $domain
     */
    public static function fromArray($cookies, $domain): self
    {
        $cookieJar = new self();
        foreach ($cookies as $name => $value) {
            $cookieJar->setCookie(new SetCookie(['Domain' => $domain, 'Name' => $name, 'Value' => $value, 'Discard' => \true]));
        }
        return $cookieJar;
    }
    /**
     * @param SetCookie $cookie
     * @param bool $allowSessionCookies
     */
    public static function shouldPersist($cookie, $allowSessionCookies = \false): bool
    {
        if ($cookie->getExpires() || $allowSessionCookies) {
            if (!$cookie->getDiscard()) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * @param string $name
     */
    public function getCookieByName($name): ?SetCookie
    {
        foreach ($this->cookies as $cookie) {
            if ($cookie->getName() !== null && Utils::caselessEquals($cookie->getName(), $name)) {
                return $cookie;
            }
        }
        return null;
    }
    public function toArray(): array
    {
        return \array_map(static function (SetCookie $cookie): array {
            return $cookie->toArray();
        }, $this->getIterator()->getArrayCopy());
    }
    /**
     * @param string|null $domain
     * @param string|null $path
     * @param string|null $name
     */
    public function clear($domain = null, $path = null, $name = null): void
    {
        if ($domain === null) {
            $this->cookies = [];
            return;
        } elseif ($path === null) {
            $this->cookies = \array_filter($this->cookies, static function (SetCookie $cookie) use ($domain): bool {
                return $cookie->getDomain() === null || !$cookie->matchesDomain($domain);
            });
        } elseif ($name === null) {
            $this->cookies = \array_filter($this->cookies, static function (SetCookie $cookie) use ($path, $domain): bool {
                return !($cookie->getDomain() !== null && $cookie->matchesPath($path) && $cookie->matchesDomain($domain));
            });
        } else {
            $this->cookies = \array_filter($this->cookies, static function (SetCookie $cookie) use ($path, $domain, $name) {
                return !($cookie->getDomain() !== null && $cookie->getName() === $name && $cookie->matchesPath($path) && $cookie->matchesDomain($domain));
            });
        }
    }
    public function clearSessionCookies(): void
    {
        $this->cookies = \array_filter($this->cookies, static function (SetCookie $cookie): bool {
            return !$cookie->getDiscard() && $cookie->getExpires();
        });
    }
    /**
     * @param SetCookie $cookie
     */
    public function setCookie($cookie): bool
    {
        $name = $cookie->getName();
        if (!$name && $name !== '0') {
            return \false;
        }
        $result = $cookie->validate();
        if ($result !== \true) {
            if ($this->strictMode) {
                throw new RuntimeException('Invalid cookie: ' . $result);
            }
            $this->removeCookieIfEmpty($cookie);
            return \false;
        }
        $maxAge = $cookie->getMaxAge();
        if ($maxAge !== null && $maxAge <= 0 || $cookie->isExpired()) {
            if ($cookie->getDomain() !== null) {
                $this->removeCookie($cookie);
            }
            return \false;
        }
        foreach ($this->cookies as $i => $c) {
            if ($c->getPath() !== $cookie->getPath() || $c->getDomain() !== $cookie->getDomain() || $c->getHostOnly() !== $cookie->getHostOnly() || $c->getName() !== $cookie->getName()) {
                continue;
            }
            if ($cookie->getValue() !== $c->getValue() || $cookie->getExpires() !== $c->getExpires() || $cookie->getDiscard() !== $c->getDiscard() || $cookie->getSecure() !== $c->getSecure() || $cookie->getHttpOnly() !== $c->getHttpOnly()) {
                unset($this->cookies[$i]);
                continue;
            }
            return \false;
        }
        $this->cookies[] = $cookie;
        return \true;
    }
    public function count(): int
    {
        return \count($this->cookies);
    }
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator(\array_values($this->cookies));
    }
    /**
     * @param RequestInterface $request
     * @param ResponseInterface $response
     */
    public function extractCookies($request, $response): void
    {
        if ($cookieHeader = $response->getHeader('Set-Cookie')) {
            $accepted = 0;
            foreach ($cookieHeader as $cookie) {
                if (\strlen($cookie) > self::MAX_SET_COOKIE_FIELD_LENGTH) {
                    continue;
                }
                $sc = SetCookie::fromString($cookie);
                $domain = $sc->getDomain();
                if ($domain === null || $domain === '') {
                    $sc->setDomain($request->getUri()->getHost());
                    $sc->setHostOnly(\true);
                } elseif (\substr($domain, -1) === '.' && '' !== \trim($domain, '.')) {
                    $sc->setDomain($request->getUri()->getHost());
                    $sc->setHostOnly(\true);
                } else {
                    $sc->setHostOnly(\false);
                }
                if (0 !== \strpos($sc->getPath(), '/')) {
                    $sc->setPath($this->getCookiePathFromRequest($request));
                }
                if (!$sc->matchesDomain($request->getUri()->getHost())) {
                    continue;
                }
                if ($this->setCookie($sc) && ++$accepted === self::MAX_SET_COOKIE_FIELDS) {
                    break;
                }
            }
        }
    }
    private function getCookiePathFromRequest(RequestInterface $request): string
    {
        $uriPath = $request->getUri()->getPath();
        if ('' === $uriPath) {
            return '/';
        }
        if (0 !== \strpos($uriPath, '/')) {
            return '/';
        }
        if ('/' === $uriPath) {
            return '/';
        }
        $lastSlashPos = \strrpos($uriPath, '/');
        if (0 === $lastSlashPos || \false === $lastSlashPos) {
            return '/';
        }
        return \substr($uriPath, 0, $lastSlashPos);
    }
    /**
     * @param RequestInterface $request
     */
    public function withCookieHeader($request): RequestInterface
    {
        $values = [];
        $headerLength = 8;
        $uri = $request->getUri();
        $scheme = $uri->getScheme();
        $host = $uri->getHost();
        $path = $uri->getPath() ?: '/';
        foreach ($this->cookies as $cookie) {
            if ($cookie->getDomain() !== null && $cookie->matchesPath($path) && $cookie->matchesDomain($host) && !$cookie->isExpired() && (!$cookie->getSecure() || $scheme === 'https')) {
                $name = (string) $cookie->getName();
                $value = (string) $cookie->getValue();
                $separatorLength = $values === [] ? 0 : 2;
                $valueLength = \strlen($name) + 1 + \strlen($value);
                if ($headerLength + $separatorLength + $valueLength > self::MAX_COOKIE_HEADER_LENGTH) {
                    break;
                }
                $values[] = $name . '=' . $value;
                $headerLength += $separatorLength + $valueLength;
                if (\count($values) === self::MAX_REQUEST_COOKIES) {
                    break;
                }
            }
        }
        return $values ? $request->withHeader('Cookie', \implode('; ', $values)) : $request;
    }
    private function removeCookieIfEmpty(SetCookie $cookie): void
    {
        $cookieValue = $cookie->getValue();
        if (($cookieValue === null || $cookieValue === '') && $cookie->getDomain() !== null) {
            $this->removeCookie($cookie);
        }
    }
    private function removeCookie(SetCookie $cookie): void
    {
        $this->cookies = \array_filter($this->cookies, static function (SetCookie $stored) use ($cookie): bool {
            return !($stored->getName() === $cookie->getName() && $stored->getPath() === $cookie->getPath() && self::cookieDomainsEqual($stored->getDomain(), $cookie->getDomain()) && $stored->getHostOnly() === $cookie->getHostOnly());
        });
    }
    private static function cookieDomainsEqual(?string $first, ?string $second): bool
    {
        if ($first === null || $second === null) {
            return $first === $second;
        }
        if (isset($first[0]) && $first[0] === '.') {
            $first = \substr($first, 1);
        }
        if (isset($second[0]) && $second[0] === '.') {
            $second = \substr($second, 1);
        }
        return Utils::caselessEquals($first, $second);
    }
}
