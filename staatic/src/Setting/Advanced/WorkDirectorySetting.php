<?php

declare(strict_types=1);

namespace Staatic\WordPress\Setting\Advanced;

use Staatic\WordPress\Setting\AbstractSetting;
use Staatic\WordPress\Util\SitePaths;
use Staatic\WordPress\Util\WordpressEnv;

final class WorkDirectorySetting extends AbstractSetting
{
    public function name(): string
    {
        return 'staatic_work_directory';
    }

    public function type(): string
    {
        return self::TYPE_STRING;
    }

    public function label(): string
    {
        return __('Work Directory', 'staatic');
    }

    public function description(): ?string
    {
        return SitePaths::describe(
            __('Temporary files created during publications are stored in this directory.', 'staatic'),
            __('On a multisite network, you can only choose a directory inside this site\'s uploads folder.', 'staatic')
        );
    }

    public function sanitizeValue($value)
    {
        if (($directory = SitePaths::allowedDirectory((string) $value, $this->value())) !== null) {
            return $directory;
        }
        SitePaths::refuseDirectory('invalid_work_directory', $this->label());

        return $this->value();
    }

    public function defaultValue()
    {
        return WordpressEnv::getUploadsPath() . '/staatic';
    }
}
