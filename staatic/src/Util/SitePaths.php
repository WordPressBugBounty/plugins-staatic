<?php

declare(strict_types=1);

namespace Staatic\WordPress\Util;

use WP_CLI;

/**
 * 1. On a network a site administrator may only choose directories inside the site's own uploads (Additional Paths: also the theme, plugin and wp-includes folders) and may not change the Custom Origin URL (OverrideSiteUrlSetting); the value is stored as checked; stored values stay.
 * 2. The main site never publishes sites/: not in the scan (Module\Integration\Wordpress, packages StandardDirectoryScanner), not in the uploads index (Premium IndexUploadsTask), not in the uploads links (FilesystemDeployStrategyFactory).
 * 3. A deployment never writes through a kept link that leads out of the target (packages FilesystemDeployStrategy::mirror()).
 */
final class SitePaths
{
    /**
     * Returns the absolute path with symbolic links resolved, also when (part of) it does not
     * exist yet, or null for a relative path or one that climbs above the root.
     */
    public static function canonical(string $path): ?string
    {
        if (!self::isAbsolute($path = wp_normalize_path($path))) {
            return null;
        }
        $missing = [];
        $existing = $path;
        while (($realPath = realpath($existing)) === \false) {
            $parent = dirname($existing);
            if ($parent === $existing) {
                return null;
            }
            array_unshift($missing, basename($existing));
            $existing = $parent;
        }

        return self::asWritten(implode('/', array_merge([wp_normalize_path($realPath)], $missing)));
    }

    private static function asWritten(string $path): ?string
    {
        if (!self::isAbsolute($path = wp_normalize_path($path))) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $path) as $index => $segment) {
            if ($index > 0 && ($segment === '' || $segment === '.')) {
                continue;
            }
            if ($segment !== '..') {
                $segments[] = $segment;
            } elseif (count($segments) > 1) {
                array_pop($segments);
            } else {
                return null;
            }
        }

        return count($segments) === 1 ? $segments[0] . '/' : implode('/', $segments);
    }

    /** Whether $path is $directory or lies inside it, compared as canonical paths. */
    public static function isInside(string $path, string $directory): bool
    {
        return self::contains(self::comparable(self::canonical($directory)), self::comparable(self::canonical($path)));
    }

    public static function isSame(string $path, string $otherPath): bool
    {
        if (untrailingslashit(wp_normalize_path($path)) === untrailingslashit(wp_normalize_path($otherPath))) {
            return \true;
        }
        $path = self::comparable(self::canonical($path));

        return $path !== null && $path === self::comparable(self::canonical($otherPath));
    }

    public static function isRestricted(): bool
    {
        return is_multisite() && !current_user_can('manage_network_options') && !(defined('WP_CLI') && constant(
            'WP_CLI'
        ) && get_current_user_id() === 0);
    }

    /**
     * Returns the value to store when the current user changes a directory setting from
     * $storedValue to $value, or null when the user may not choose that directory.
     */
    public static function allowedDirectory(string $value, ?string $storedValue): ?string
    {
        if (!self::isRestricted()) {
            return $value;
        }
        if ($storedValue !== null && self::isSame($value, $storedValue)) {
            return $storedValue;
        }

        return self::isInsideSiteUploads($value) ? self::canonical($value) : null;
    }

    /** Whether the current user may include $path in the build, as an additional path. */
    public static function allowsBuildPath(string $path): bool
    {
        if (!self::isRestricted() || self::isInsideSiteUploads($path)) {
            return \true;
        }
        foreach (self::buildRoots() as $buildRoot) {
            if (self::isInside($path, $buildRoot)) {
                return \true;
            }
        }

        return \false;
    }

    /** The folder holding the other sites' uploads inside this site's uploads folder, on the main site of a network. */
    public static function otherSitesUploadsPath(): ?string
    {
        if (!is_multisite()) {
            return null;
        }
        $uploadsPath = WordpressEnv::getUploadsPath();

        return self::isSame($uploadsPath, self::networkUploadsPath()) ? "{$uploadsPath}/sites" : null;
    }

    /** Adds $restriction to $description for a user who is limited to the site's own uploads folder. */
    public static function describe(string $description, string $restriction): string
    {
        return self::isRestricted() ? "{$description}<br>{$restriction}" : $description;
    }

    public static function refuseDirectory(string $code, string $label): void
    {
        self::addError($code, sprintf(
            /* translators: %s: Setting label. */
            __('%s was not changed: on a multisite network, only a network administrator can choose a directory that is not part of this site\'s own uploads.', 'staatic'),
            $label
        ));
    }

    /** Whether $path is, holds or lies in the other sites' uploads inside the main site's uploads folder. */
    public static function holdsOtherSitesUploads(string $path): bool
    {
        $otherSitesPath = self::otherSitesUploadsPath();

        return $otherSitesPath !== null && (self::isInside($path, $otherSitesPath) || self::isInside(
            $otherSitesPath,
            $path
        ));
    }

    /** Settings are also saved through WP-CLI, where add_settings_error() may not exist. */
    public static function addError(string $code, string $message): void
    {
        if (function_exists('add_settings_error')) {
            add_settings_error('staatic-settings', $code, $message);
        } elseif (defined('WP_CLI') && constant('WP_CLI')) {
            WP_CLI::warning($message);
        }
    }

    private static function isInsideSiteUploads(string $path): bool
    {
        return self::isInside($path, WordpressEnv::getUploadsPath()) && !self::holdsOtherSitesUploads($path);
    }

    /** @return string[] */
    private static function buildRoots(): array
    {
        $buildRoots = array_merge([get_theme_root()], array_values((array) ($GLOBALS['wp_theme_directories'] ?? [])));
        foreach (['WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR'] as $constant) {
            if (defined($constant)) {
                $buildRoots[] = constant($constant);
            }
        }
        if (defined('WPINC')) {
            $buildRoots[] = \ABSPATH . constant('WPINC');
        }

        return $buildRoots;
    }

    private static function networkUploadsPath(): string
    {
        $mainSiteId = get_main_site_id(get_main_network_id());
        if ($mainSiteId === get_current_blog_id()) {
            return WordpressEnv::getUploadsPath();
        }
        switch_to_blog($mainSiteId);

        try {
            return WordpressEnv::getUploadsPath();
        } finally {
            restore_current_blog();
        }
    }

    // PHP 7.1 OPcache (php bug #77743) miscompiles a runtime test followed by a constant false operand, as in "$path !== null && DIRECTORY_SEPARATOR === '\\'": wrong paths, then segfaults; test the constant first.
    private static function isAbsolute(string $path): bool
    {
        if (\DIRECTORY_SEPARATOR === '\\' && preg_match('~^[A-Za-z]:/~', $path) === 1) {
            return \true;
        }

        return strncmp($path, '/', strlen('/')) === 0;
    }

    private static function contains(?string $directory, ?string $path): bool
    {
        if ($path === null || $directory === null) {
            return \false;
        }

        return $path === $directory || strncmp(
            $path,
            rtrim($directory, '/') . '/',
            strlen(rtrim($directory, '/') . '/')
        ) === 0;
    }

    private static function comparable(?string $path): ?string
    {
        // Windows paths are case-insensitive.
        return \DIRECTORY_SEPARATOR === '\\' && $path !== null ? strtolower($path) : $path;
    }
}
