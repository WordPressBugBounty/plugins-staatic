<?php

namespace Staatic\Framework\DeployStrategy;

use Staatic\Vendor\phpseclib3\Net\SSH2;
use RuntimeException;
final class SftpHostKeyVerifier
{
    /**
     * @var SftpHostKeyStoreInterface
     */
    private $store;
    /**
     * @var string
     */
    private $acceptInstructions;
    /**
     * @var string|null
     */
    private $presentedKey;
    /**
     * @var bool
     */
    private $storedAtLogin = \false;
    public function __construct(SftpHostKeyStoreInterface $store, string $acceptInstructions = 'forget the stored host key and connect again')
    {
        $this->store = $store;
        $this->acceptInstructions = $acceptInstructions;
    }
    public function login(SSH2 $ssh, string $host, int $port, string $username, $credential): bool
    {
        $server = self::serverId($host, $port);
        $this->storedAtLogin = \false;
        $stored = $this->store->get($server);
        $storedKey = $stored === null ? null : self::parse($stored);
        if ($stored !== null && $storedKey === null) {
            throw new SftpHostKeyChangedException("The host key stored for the SFTP server {$server} is not valid, so Staatic did not log in. " . "To accept the server's current key, {$this->acceptInstructions}.");
        }
        if ($storedKey !== null) {
            $ssh->setPreferredAlgorithms(['hostkey' => self::hostKeyAlgorithms($storedKey[0])]);
        }
        $identification = self::identification($ssh->getServerIdentification());
        $presented = $ssh->getServerPublicHostKey();
        $presentedKey = is_string($presented) ? self::parse($presented) : null;
        if ($presentedKey === null) {
            throw new RuntimeException("The SFTP server {$server} could not prove that it holds the host key it presented, so Staatic did not log in." . ($identification === '' ? '' : " The server identifies itself as \"{$identification}\"."));
        }
        $this->presentedKey = self::format($presentedKey);
        if ($storedKey !== null && !hash_equals($storedKey[1], $presentedKey[1])) {
            throw new SftpHostKeyChangedException(sprintf('The host key of the SFTP server %s has changed, so Staatic did not log in. ' . 'Stored at the first connection: %s. Presented now: %s. ' . "If the server's key was changed on purpose, %s.", $server, self::describe($stored), self::describe($this->presentedKey), $this->acceptInstructions));
        }
        if (!$ssh->login($username, $credential)) {
            return \false;
        }
        if ($storedKey === null) {
            $this->store->set($server, $this->presentedKey);
            $this->storedAtLogin = \true;
        }
        return \true;
    }
    public function presentedKey(): ?string
    {
        return $this->presentedKey;
    }
    public function storedAtLogin(): bool
    {
        return $this->storedAtLogin;
    }
    public static function serverId(string $host, int $port): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if (strlen($host) > 1 && $host[0] === '[' && substr($host, -1) === ']') {
            $host = substr($host, 1, -1);
        }
        return strpos($host, ':') !== \false ? "[{$host}]:{$port}" : "{$host}:{$port}";
    }
    public static function fingerprint(string $key): ?string
    {
        $parsed = self::parse($key);
        return $parsed === null ? null : 'SHA256:' . rtrim(base64_encode(hash('sha256', $parsed[1], \true)), '=');
    }
    public static function describe(string $key): string
    {
        $parsed = self::parse($key);
        return $parsed === null ? 'invalid key' : sprintf('%s (%s)', self::fingerprint($key), $parsed[0]);
    }
    public static function hostKeyAlgorithms(string $keyType): array
    {
        $first = $rest = [];
        foreach (SSH2::getSupportedHostKeyAlgorithms() as $algorithm) {
            $type = $algorithm === 'rsa-sha2-256' || $algorithm === 'rsa-sha2-512' ? 'ssh-rsa' : $algorithm;
            if ($type === $keyType) {
                $first[] = $algorithm;
            } else {
                $rest[] = $algorithm;
            }
        }
        return array_merge($first, $rest);
    }
    private static function identification($identification): string
    {
        if (!is_string($identification)) {
            return '';
        }
        $identification = substr(trim((string) preg_replace('/[^\x20-\x7e]/', '', $identification)), 0, 100);
        return str_replace(' in ', ' in_', $identification);
    }
    private static function parse(string $key): ?array
    {
        $parts = explode(' ', trim($key));
        $blob = base64_decode($parts[1] ?? '', \true);
        if ($blob === \false || strlen($blob) < 4) {
            return null;
        }
        $length = unpack('N', $blob)[1];
        if ($length < 1 || $length > strlen($blob) - 4) {
            return null;
        }
        return [substr($blob, 4, $length), $blob];
    }
    private static function format(array $key): string
    {
        return $key[0] . ' ' . base64_encode($key[1]);
    }
}
