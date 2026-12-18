<?php

declare(strict_types=1);

namespace Staatic\WordPress\Setting\Build;

use Staatic\Crawler\CrawlUrlProvider\AdditionalPathCrawlUrlProvider\AdditionalPath;
use Staatic\WordPress\Service\AdditionalPaths;
use Staatic\WordPress\Setting\AbstractSetting;
use Staatic\WordPress\Util\CsvUtil;
use Staatic\WordPress\Util\SitePaths;
use Staatic\WordPress\Util\WordpressEnv;

final class AdditionalPathsSetting extends AbstractSetting
{
    public function name(): string
    {
        return 'staatic_additional_paths';
    }

    public function type(): string
    {
        return self::TYPE_STRING;
    }

    public function label(): string
    {
        return __('Additional Paths', 'staatic');
    }

    public function description(): ?string
    {
        return SitePaths::describe(sprintf(
            /* translators: %s: Example additional paths. */
            __('Optionally add (filesystem) paths that need to be included in the build.<br>%s', 'staatic'),
            $this->examplesList([WordpressEnv::getUploadsPath()])
        ), __('On a multisite network, you can only add paths inside this site\'s uploads folder or inside the theme, plugin and wp-includes folders.', 'staatic'));
    }

    public function value()
    {
        return AdditionalPaths::convertLegacyFormat(parent::value());
    }

    public function defaultValue()
    {
        $uploadsPath = WordpressEnv::getUploadsPath();
        $uploadsUrlPath = WordpressEnv::getUploadsUrlPath();
        $resolvedUriPath = AdditionalPath::resolveUriBasePath(
            $uploadsPath,
            WordpressEnv::getWordpressPath(),
            WordpressEnv::getWordpressUrlPath()
        );
        if ($uploadsUrlPath === $resolvedUriPath) {
            return CsvUtil::strPutCsv([$uploadsPath], ' ');
        }

        return CsvUtil::strPutCsv([$uploadsPath, $uploadsUrlPath], ' ');
    }

    /**
     * @param mixed[] $attributes
     */
    public function render($attributes = []): void
    {
        $this->renderer->render('admin/settings/additional_paths.php', [
            'setting' => $this,
            'attributes' => array_merge([
                'rootPath' => WordpressEnv::getWordpressPath(),
                'rootUrlPath' => '/' . trim(WordpressEnv::getWordpressUrlPath(), '/')
            ], $attributes)
        ]);
    }

    public function sanitizeValue($value)
    {
        $result = AdditionalPaths::validateAndResolve($value, \true, $this->value());
        foreach ($result['errors']->get_error_messages() as $message) {
            SitePaths::addError('additional_paths', __('Skipped: ', 'staatic') . $message);
        }

        return $result['newValue'];
    }
}
