<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Deployer\SftpDeployer;

use Staatic\Vendor\Symfony\Component\DependencyInjection\ServiceLocator;
use Staatic\Framework\DeployStrategy\SftpHostKeyVerifier;
use Staatic\WordPress\Setting\AbstractSetting;
use Staatic\WordPress\Setting\ComposedSettingInterface;

final class SftpSetting extends AbstractSetting implements ComposedSettingInterface
{
    /**
     * @var ServiceLocator
     */
    private $settingLocator;

    /**
     * @var SftpHostKeyStore
     */
    private $hostKeyStore;

    public function __construct(ServiceLocator $settingLocator, SftpHostKeyStore $hostKeyStore)
    {
        $this->settingLocator = $settingLocator;
        $this->hostKeyStore = $hostKeyStore;
    }

    public function name(): string
    {
        return 'staatic_sftp_server';
    }

    public function type(): string
    {
        return self::TYPE_COMPOSED;
    }

    public function label(): string
    {
        return __('SFTP Server', 'staatic');
    }

    /**
     * @param mixed[] $attributes
     */
    public function render($attributes = []): void
    {
        parent::render($attributes);
        $host = $this->settingLocator->get(HostSetting::class)->value();
        $port = $this->settingLocator->get(PortSetting::class)->value();
        $key = $host ? $this->hostKeyStore->storedKey($host, $port ?: 22) : null;
        if ($key === null) {
            return;
        }
        printf('<p class="description">%s <a href="%s">%s</a></p>', sprintf(
            /* translators: 1: Fingerprint and type of the host key. */
            esc_html__('Stored host key: %1$s.', 'staatic'),
            '<code>' . esc_html(SftpHostKeyVerifier::describe($key)) . '</code>'
        ), esc_url(SftpDeployerModule::forgetHostKeyUrl()), esc_html__('Forget stored host key', 'staatic'));
    }

    public function settings(): array
    {
        return [
            $this->settingLocator->get(HostSetting::class),
            $this->settingLocator->get(PortSetting::class),
            $this->settingLocator->get(TargetDirectorySetting::class)
        ];
    }
}
