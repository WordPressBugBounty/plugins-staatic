<?php

namespace Staatic\Vendor\GuzzleHttp\Cookie;

use RuntimeException;

class SessionCookieJar extends CookieJar
{
    private $sessionKey;
    private $storeSessionCookies;
    public function __construct(string $sessionKey, bool $storeSessionCookies = \false)
    {
        parent::__construct();
        $this->sessionKey = $sessionKey;
        $this->storeSessionCookies = $storeSessionCookies;
        $this->load();
    }
    public function __destruct()
    {
        $this->save();
    }
    public function save(): void
    {
        $json = [];
        foreach ($this as $cookie) {
            if (CookieJar::shouldPersist($cookie, $this->storeSessionCookies)) {
                $data = $cookie->toArray();
                $data['HostOnly'] = $cookie->getHostOnly();
                $json[] = $data;
            }
        }
        $json = \json_encode($json);
        if (\false === $json) {
            throw new RuntimeException('Unable to encode cookie data');
        }
        $_SESSION[$this->sessionKey] = $json;
    }
    protected function load(): void
    {
        if (!isset($_SESSION[$this->sessionKey])) {
            return;
        }
        $json = $_SESSION[$this->sessionKey];
        if (!\is_string($json)) {
            throw new RuntimeException('Invalid cookie data');
        }
        $data = \json_decode($json, \true);
        if (\is_array($data)) {
            $cookies = [];
            foreach ($data as $cookie) {
                if (!\is_array($cookie) || !\array_key_exists('HostOnly', $cookie) || !\is_bool($cookie['HostOnly'])) {
                    throw new RuntimeException('Invalid cookie data');
                }
                $cookies[] = new SetCookie($cookie);
            }
            foreach ($cookies as $cookie) {
                $this->setCookie($cookie);
            }
        } elseif (\is_scalar($data) && \strlen((string) $data)) {
            throw new RuntimeException('Invalid cookie data');
        }
    }
}
