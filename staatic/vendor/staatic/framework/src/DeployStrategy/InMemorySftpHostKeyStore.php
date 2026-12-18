<?php

namespace Staatic\Framework\DeployStrategy;

final class InMemorySftpHostKeyStore implements SftpHostKeyStoreInterface
{
    /**
     * @var mixed[]
     */
    private $keys;
    public function __construct(array $keys = [])
    {
        $this->keys = $keys;
    }
    /**
     * @param string $server
     */
    public function get($server): ?string
    {
        return $this->keys[$server] ?? null;
    }
    /**
     * @param string $server
     * @param string $key
     */
    public function set($server, $key): void
    {
        $this->keys[$server] = $key;
    }
}
