<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Deployer\SftpDeployer;

use Staatic\Vendor\Symfony\Component\DependencyInjection\ServiceLocator;
use Staatic\Framework\DeployStrategy\DeployStrategyInterface;
use Staatic\Framework\Transformer\MetaRedirectTransformer;
use Staatic\WordPress\Module\Admin\Page\SettingsPage;
use Staatic\WordPress\Module\ModuleInterface;
use Staatic\WordPress\Publication\Publication;
use Staatic\WordPress\Service\Settings;

final class SftpDeployerModule implements ModuleInterface
{
    /**
     * @var Settings
     */
    private $settings;

    /**
     * @var ServiceLocator
     */
    private $settingLocator;

    /**
     * @var SftpDeployStrategyFactory
     */
    private $deployStrategyFactory;

    /**
     * @var SftpHostKeyStore
     */
    private $hostKeyStore;

    public const DEPLOYMENT_METHOD_NAME = 'sftp';

    public const FORGET_HOST_KEY_ACTION = 'staatic_sftp_forget_host_key';

    public function __construct(
        Settings $settings,
        ServiceLocator $settingLocator,
        SftpDeployStrategyFactory $deployStrategyFactory,
        SftpHostKeyStore $hostKeyStore
    )
    {
        $this->settings = $settings;
        $this->settingLocator = $settingLocator;
        $this->deployStrategyFactory = $deployStrategyFactory;
        $this->hostKeyStore = $hostKeyStore;
    }

    public function hooks(): void
    {
        add_action('init', [$this, 'registerSettings']);
        add_action('wp_loaded', [$this, 'enableDeploymentMethod'], 20);
        if (!is_admin()) {
            return;
        }
        add_filter('staatic_deployment_methods', [$this, 'registerDeploymentMethod']);
        add_action('admin_post_' . self::FORGET_HOST_KEY_ACTION, [$this, 'forgetHostKey']);
    }

    public static function forgetHostKeyUrl(): string
    {
        return wp_nonce_url(
            admin_url('admin-post.php?action=' . self::FORGET_HOST_KEY_ACTION),
            self::FORGET_HOST_KEY_ACTION
        );
    }

    public function forgetHostKey(): void
    {
        if (!current_user_can('staatic_manage_settings')) {
            wp_die(__('Sorry, you are not allowed to forget the stored host key.', 'staatic'), 403);
        }
        check_admin_referer(self::FORGET_HOST_KEY_ACTION);
        $this->hostKeyStore->forget();
        wp_redirect(admin_url(sprintf('admin.php?page=%s&group=staatic-deployment', SettingsPage::PAGE_SLUG)));
        exit;
    }

    public function registerSettings(): void
    {
        $deployerSettings = [
            $this->settingLocator->get(SftpSetting::class),
            $this->settingLocator->get(AuthSetting::class),
            $this->settingLocator->get(NetworkSetting::class)
        ];
        foreach ($deployerSettings as $setting) {
            $this->settings->addSetting('staatic-deployment', $setting);
        }
    }

    public function enableDeploymentMethod(): void
    {
        if (!$this->isSelectedDeploymentMethod()) {
            return;
        }
        add_filter('staatic_transformers', [$this, 'overrideTransformers']);
        add_filter('staatic_deployment_strategy', [$this, 'createDeploymentStrategy'], 10, 2);
    }

    private function isSelectedDeploymentMethod(): bool
    {
        return get_option('staatic_deployment_method') === self::DEPLOYMENT_METHOD_NAME;
    }

    /**
     * @param mixed[] $deploymentMethods
     */
    public function registerDeploymentMethod($deploymentMethods): array
    {
        $deploymentMethods[self::DEPLOYMENT_METHOD_NAME] = __('SFTP Server', 'staatic');

        return $deploymentMethods;
    }

    /**
     * @param mixed[] $transformers
     */
    public function overrideTransformers($transformers): array
    {
        $metaRedirectTemplate = apply_filters('staatic_meta_redirect_template', null);
        array_unshift($transformers, new MetaRedirectTransformer($metaRedirectTemplate));

        return $transformers;
    }

    /**
     * @param Publication $publication
     */
    public function createDeploymentStrategy($deploymentStrategy, $publication): DeployStrategyInterface
    {
        return ($this->deployStrategyFactory)($publication);
    }
}
