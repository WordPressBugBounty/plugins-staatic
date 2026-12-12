<?php

namespace Staatic\Vendor\GuzzleHttp\Cookie;

use Staatic\Vendor\GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Staatic\Vendor\GuzzleHttp\Handler\HostValidator;
use Staatic\Vendor\GuzzleHttp\Psr7;
class SetCookie
{
    private static $defaults = ['Name' => null, 'Value' => null, 'Domain' => null, 'Path' => '/', 'Max-Age' => null, 'Expires' => null, 'Secure' => \false, 'Discard' => \false, 'HttpOnly' => \false];
    private $data;
    private $hostOnly = \false;
    /**
     * @param string $cookie
     */
    public static function fromString($cookie): self
    {
        $data = self::$defaults;
        $pieces = \array_filter(\array_map(static function (string $piece): string {
            return \trim($piece, " \n\r\t\x00\v");
        }, \explode(';', $cookie)));
        if (!isset($pieces[0]) || \strpos($pieces[0], '=') === \false) {
            return new self($data);
        }
        foreach ($pieces as $part) {
            $cookieParts = \explode('=', $part, 2);
            $key = \trim($cookieParts[0], " \n\r\t\x00\v");
            $value = isset($cookieParts[1]) ? \trim($cookieParts[1], " \n\r\t\x00\v") : \true;
            if (!isset($data['Name'])) {
                $data['Name'] = $key;
                $data['Value'] = $value;
            } else {
                foreach (\array_keys(self::$defaults) as $search) {
                    if (Utils::caselessEquals($search, $key)) {
                        if ($search === 'Name' || $search === 'Value') {
                            continue 2;
                        }
                        if ($search === 'Max-Age') {
                            if (is_numeric($value)) {
                                $data[$search] = (int) $value;
                            }
                        } elseif ($search === 'Secure' || $search === 'Discard' || $search === 'HttpOnly') {
                            if ($value) {
                                $data[$search] = \true;
                            }
                        } else {
                            $data[$search] = $value;
                        }
                        continue 2;
                    }
                }
                if (Utils::caselessEquals('HostOnly', $key)) {
                    continue;
                }
                $data[$key] = $value;
            }
        }
        return new self($data);
    }
    public function __construct(array $data = [])
    {
        $this->data = self::$defaults;
        if (\array_key_exists('HostOnly', $data)) {
            if (!\is_bool($data['HostOnly'])) {
                throw new InvalidArgumentException('Cookie field "HostOnly" must be a boolean');
            }
            $this->setHostOnly($data['HostOnly']);
            unset($data['HostOnly']);
        }
        if (isset($data['Name'])) {
            $this->setName($data['Name']);
        }
        if (isset($data['Value'])) {
            $this->setValue($data['Value']);
        }
        if (isset($data['Domain'])) {
            $this->setDomain($data['Domain']);
        }
        if (isset($data['Path'])) {
            $this->setPath($data['Path']);
        }
        if (isset($data['Max-Age'])) {
            $this->setMaxAge($data['Max-Age']);
        }
        if (isset($data['Expires'])) {
            $this->setExpires($data['Expires']);
        }
        if (isset($data['Secure'])) {
            $this->setSecure($data['Secure']);
        }
        if (isset($data['Discard'])) {
            $this->setDiscard($data['Discard']);
        }
        if (isset($data['HttpOnly'])) {
            $this->setHttpOnly($data['HttpOnly']);
        }
        foreach (array_diff(array_keys($data), array_keys(self::$defaults)) as $key) {
            $this->data[$key] = $data[$key];
        }
        $maxAge = $this->getMaxAge();
        if (!$this->getExpires() && $maxAge !== null) {
            $this->setExpires(self::maxAgeToExpires($maxAge, \time()));
        } elseif (null !== ($expires = $this->getExpires()) && !\is_numeric($expires)) {
            $this->setExpires($expires);
        }
    }
    private static function maxAgeToExpires(int $maxAge, int $now): int
    {
        if ($maxAge <= 0) {
            return $now - 1;
        }
        if ($maxAge > \PHP_INT_MAX - $now) {
            return \PHP_INT_MAX;
        }
        return $now + $maxAge;
    }
    public function __toString()
    {
        $str = $this->data['Name'] . '=' . ($this->data['Value'] ?? '') . '; ';
        foreach ($this->data as $k => $v) {
            if ($k === 'Domain' && $this->getHostOnly()) {
                continue;
            }
            if ($k !== 'Name' && $k !== 'Value' && $v !== null && $v !== \false) {
                if ($k === 'Expires') {
                    $str .= 'Expires=' . \gmdate('D, d M Y H:i:s \G\M\T', $v) . '; ';
                } else {
                    $str .= ($v === \true ? $k : "{$k}={$v}") . '; ';
                }
            }
        }
        return \rtrim($str, '; ');
    }
    public function toArray(): array
    {
        $data = $this->data;
        if ($this->getHostOnly()) {
            $data['HostOnly'] = \true;
        }
        return $data;
    }
    public function getName()
    {
        return $this->data['Name'];
    }
    public function setName($name): void
    {
        if (!is_string($name)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a string to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Name'] = (string) $name;
    }
    public function getValue()
    {
        return $this->data['Value'];
    }
    public function setValue($value): void
    {
        if (!is_string($value)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a string to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Value'] = (string) $value;
    }
    public function getDomain()
    {
        return $this->data['Domain'];
    }
    public function setDomain($domain): void
    {
        if (!is_string($domain) && null !== $domain) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a string or null to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Domain'] = null === $domain ? null : (string) $domain;
    }
    public function getHostOnly()
    {
        return $this->hostOnly;
    }
    /**
     * @param bool $hostOnly
     */
    public function setHostOnly($hostOnly): void
    {
        $this->hostOnly = $hostOnly;
    }
    public function getPath()
    {
        return $this->data['Path'];
    }
    public function setPath($path): void
    {
        if (!is_string($path)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a string to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Path'] = (string) $path;
    }
    public function getMaxAge()
    {
        return null === $this->data['Max-Age'] ? null : (int) $this->data['Max-Age'];
    }
    public function setMaxAge($maxAge): void
    {
        if (!is_int($maxAge) && null !== $maxAge) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing an int or null to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Max-Age'] = $maxAge === null ? null : (int) $maxAge;
    }
    public function getExpires()
    {
        return $this->data['Expires'];
    }
    public function setExpires($timestamp): void
    {
        if (!is_int($timestamp) && !is_string($timestamp) && null !== $timestamp) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing an int, string or null to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        if (null === $timestamp) {
            $this->data['Expires'] = null;
        } elseif (\is_numeric($timestamp)) {
            $this->data['Expires'] = (int) $timestamp;
        } else {
            $expires = \strtotime((string) $timestamp);
            $this->data['Expires'] = $expires === \false ? null : $expires;
        }
    }
    public function getSecure()
    {
        return $this->data['Secure'];
    }
    public function setSecure($secure): void
    {
        if (!is_bool($secure)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a bool to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Secure'] = (bool) $secure;
    }
    public function getDiscard()
    {
        return $this->data['Discard'];
    }
    public function setDiscard($discard): void
    {
        if (!is_bool($discard)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a bool to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['Discard'] = (bool) $discard;
    }
    public function getHttpOnly()
    {
        return $this->data['HttpOnly'];
    }
    public function setHttpOnly($httpOnly): void
    {
        if (!is_bool($httpOnly)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing a bool to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        $this->data['HttpOnly'] = (bool) $httpOnly;
    }
    /**
     * @param string $requestPath
     */
    public function matchesPath($requestPath): bool
    {
        $cookiePath = $this->getPath();
        if ($cookiePath === '/' || $cookiePath === $requestPath) {
            return \true;
        }
        if (0 !== \strpos($requestPath, $cookiePath)) {
            return \false;
        }
        if (\substr($cookiePath, -1, 1) === '/') {
            return \true;
        }
        return \substr($requestPath, \strlen($cookiePath), 1) === '/';
    }
    /**
     * @param string $domain
     */
    public function matchesDomain($domain): bool
    {
        $cookieDomain = $this->getDomain();
        if (null === $cookieDomain) {
            return !$this->getHostOnly();
        }
        if ($this->getHostOnly()) {
            return Utils::asciiToLower($domain) === Utils::asciiToLower($cookieDomain);
        }
        $cookieDomain = Utils::asciiToLower($cookieDomain);
        if ($cookieDomain !== '' && $cookieDomain[0] === '.') {
            $cookieDomain = \substr($cookieDomain, 1);
        }
        if ('' === $cookieDomain) {
            return \false;
        }
        $domain = Utils::asciiToLower($domain);
        if ($domain === $cookieDomain) {
            return \true;
        }
        if (\strpos($cookieDomain, '%') !== \false) {
            return \false;
        }
        if (self::isIpAddressOrNumericHost($cookieDomain)) {
            return \false;
        }
        if (\filter_var($domain, \FILTER_VALIDATE_IP)) {
            return \false;
        }
        return (bool) \preg_match('/\.' . \preg_quote($cookieDomain, '/') . '$/D', $domain);
    }
    private static function isIpAddressOrNumericHost(string $host): bool
    {
        if ($host !== '' && substr_compare($host, '.', -strlen('.')) === 0) {
            $host = \substr($host, 0, -1);
        }
        if (strncmp($host, '[', strlen('[')) === 0 && substr_compare($host, ']', -strlen(']')) === 0) {
            $host = \substr($host, 1, -1);
        }
        if (\filter_var($host, \FILTER_VALIDATE_IP) !== \false) {
            return \true;
        }
        $labels = \explode('.', $host);
        $last = (string) \end($labels);
        if ($last !== '' && \ctype_digit($last)) {
            return \true;
        }
        return HostValidator::isNumericIpv4Host(\rtrim($host, '.'));
    }
    public function isExpired(): bool
    {
        return $this->getExpires() !== null && \time() > $this->getExpires();
    }
    public function validate()
    {
        $name = $this->getName();
        if ($name === '') {
            return 'The cookie name must not be empty';
        }
        if (\preg_match('/[\x00-\x20\x22\x28-\x29\x2c\x2f\x3a-\x40\x5c\x7b\x7d\x7f]/', $name) !== 0) {
            return 'Cookie name must not contain invalid characters: ASCII ' . 'Control characters (0-31;127), space, tab and the ' . 'following characters: ()<>@,;:\"/?={}';
        }
        $value = $this->getValue();
        if ($value === null) {
            return 'The cookie value must not be empty';
        }
        $domain = $this->getDomain();
        if ($domain === '' || null !== $domain && '' === \ltrim(\trim($domain, " \n\r\t\x00\v"), '.')) {
            return 'The cookie domain must not be empty';
        }
        return \true;
    }
}
