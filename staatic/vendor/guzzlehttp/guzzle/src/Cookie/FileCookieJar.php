<?php

namespace Staatic\Vendor\GuzzleHttp\Cookie;

use RuntimeException;
use Staatic\Vendor\GuzzleHttp\Exception\InvalidArgumentException;
class FileCookieJar extends CookieJar
{
    private $filename;
    private $storeSessionCookies;
    public function __construct(string $cookieFile, bool $storeSessionCookies = \false)
    {
        parent::__construct();
        $this->filename = $cookieFile;
        $this->storeSessionCookies = $storeSessionCookies;
        if (\file_exists($cookieFile)) {
            $this->load($cookieFile);
        }
    }
    public function __destruct()
    {
        $this->save($this->filename);
    }
    /**
     * @param string $filename
     */
    public function save($filename): void
    {
        $json = [];
        foreach ($this as $cookie) {
            if (CookieJar::shouldPersist($cookie, $this->storeSessionCookies)) {
                $data = $cookie->toArray();
                $data['HostOnly'] = $cookie->getHostOnly();
                $json[] = $data;
            }
        }
        $jsonStr = \json_encode($json);
        if (\JSON_ERROR_NONE !== \json_last_error()) {
            throw new InvalidArgumentException('json_encode error: ' . \json_last_error_msg());
        }
        if (\false === \file_put_contents($filename, $jsonStr, \LOCK_EX)) {
            throw new RuntimeException("Unable to save file {$filename}");
        }
    }
    /**
     * @param string $filename
     */
    public function load($filename): void
    {
        $json = \file_get_contents($filename);
        if (\false === $json) {
            throw new RuntimeException("Unable to load file {$filename}");
        }
        if ($json === '') {
            return;
        }
        $data = \json_decode($json, \true);
        if (\JSON_ERROR_NONE !== \json_last_error()) {
            throw new InvalidArgumentException('json_decode error: ' . \json_last_error_msg());
        }
        if (\is_array($data)) {
            $cookies = [];
            foreach ($data as $cookie) {
                if (!\is_array($cookie) || !\array_key_exists('HostOnly', $cookie) || !\is_bool($cookie['HostOnly'])) {
                    throw new RuntimeException("Invalid cookie file: {$filename}");
                }
                $cookies[] = new SetCookie($cookie);
            }
            foreach ($cookies as $cookie) {
                $this->setCookie($cookie);
            }
        } elseif (\is_scalar($data) && !empty($data)) {
            throw new RuntimeException("Invalid cookie file: {$filename}");
        }
    }
}
