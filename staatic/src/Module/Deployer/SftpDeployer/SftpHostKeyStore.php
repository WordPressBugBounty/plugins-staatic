<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Deployer\SftpDeployer;

use Staatic\Framework\DeployStrategy\SftpHostKeyStoreInterface;
use Staatic\Framework\DeployStrategy\SftpHostKeyVerifier;

final class SftpHostKeyStore implements SftpHostKeyStoreInterface
{
    public const OPTION_NAME = 'staatic_sftp_host_keys';

    /**
     * @param string $server
     */
    public function get($server): ?string
    {
        $key = $this->keys()[$server] ?? null;

        return is_string($key) ? $key : null;
    }

    /**
     * @param string $server
     * @param string $key
     */
    public function set($server, $key): void
    {
        $keys = $this->keys();
        $keys[$server] = $key;
        update_option(self::OPTION_NAME, $keys, \false);
    }

    /** Every server's key, not only the configured one's. */
    public function forget(): void
    {
        delete_option(self::OPTION_NAME);
    }

    /**
     * @param string $host
     * @param int $port
     */
    public function storedKey($host, $port): ?string
    {
        return $this->get(SftpHostKeyVerifier::serverId($host, $port));
    }

    public function verifier(): SftpHostKeyVerifier
    {
        return new SftpHostKeyVerifier(
            $this,
            // The publication log shows the message up to its first " in ", so it must not contain one.
            'check the new fingerprint with the administrator of the server, then click "Forget stored host key" ' . 'under Staatic\'s SFTP settings or run `wp staatic forget-sftp-host-key`, and try again'
        );
    }

    private function keys(): array
    {
        $keys = get_option(self::OPTION_NAME, []);

        return is_array($keys) ? $keys : [];
    }
}
