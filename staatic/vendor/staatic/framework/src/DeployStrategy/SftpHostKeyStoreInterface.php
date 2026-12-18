<?php

namespace Staatic\Framework\DeployStrategy;

interface SftpHostKeyStoreInterface
{
    /**
     * @param string $server
     */
    public function get($server): ?string;
    /**
     * @param string $server
     * @param string $key
     */
    public function set($server, $key): void;
}
