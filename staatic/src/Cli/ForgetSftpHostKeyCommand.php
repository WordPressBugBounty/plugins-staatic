<?php

declare(strict_types=1);

namespace Staatic\WordPress\Cli;

use Staatic\WordPress\Module\Deployer\SftpDeployer\SftpHostKeyStore;
use WP_CLI;

class ForgetSftpHostKeyCommand
{
    /**
     * @var SftpHostKeyStore
     */
    protected $hostKeyStore;

    public function __construct(SftpHostKeyStore $hostKeyStore)
    {
        $this->hostKeyStore = $hostKeyStore;
    }

    /**
     * Forgets the stored SFTP host key, so the next connection stores the server's current key.
     *
     * Use this after the host key of the SFTP server was changed on purpose. On multisite it acts on the site
     * given with --url and clears that site's stored keys only.
     *
     * ## EXAMPLES
     *
     *     wp staatic forget-sftp-host-key
     *     wp staatic forget-sftp-host-key --url=https://example.com/site-2/
     *
     * @when after_wp_load
     */
    public function __invoke($args, $assoc_args): void
    {
        $this->hostKeyStore->forget();
        WP_CLI::success(
            __('Forgot the stored SFTP host key; the next connection stores the server\'s current key.', 'staatic')
        );
    }
}
