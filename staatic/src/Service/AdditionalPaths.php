<?php

declare(strict_types=1);

namespace Staatic\WordPress\Service;

use Staatic\Crawler\CrawlUrlProvider\AdditionalPathCrawlUrlProvider\AdditionalPath;
use Staatic\WordPress\Util\SitePaths;
use Staatic\WordPress\Util\WordpressEnv;
use WP_Error;

class AdditionalPaths
{
    /**
     * With $restrictToSite, the paths the current user may not choose are skipped, unless they
     * are in $storedValue already.
     * @param string|null $value
     * @param bool $restrictToSite
     * @param string|null $storedValue
     */
    public static function validateAndResolve($value, $restrictToSite = \false, $storedValue = null): array
    {
        $value = self::convertLegacyFormat($value);
        $wordpressPath = wp_normalize_path(WordpressEnv::getWordpressPath());
        $wordpressUrlPath = WordpressEnv::getWordpressUrlPath();
        // Compared as real paths, so ".", "./", "wp-content/..", extra slashes and symbolic links
        // cannot pass the WordPress installation directory off as another path.
        $realWordpressPath = self::comparablePath(realpath($wordpressPath) ?: $wordpressPath);
        $storedPaths = $restrictToSite ? array_map(function (AdditionalPath $path) {
            return untrailingslashit($path->path());
        }, self::resolve($storedValue)) : [];
        $newValue = $resolvedValue = [];
        $errors = new WP_Error();
        foreach (explode("\n", (string) $value) as $line) {
            if (!($line = trim($line)) || strncmp($line, '#', strlen('#')) === 0) {
                $newValue[] = $line;

                continue;
            }
            [$path, $uriBasePath, $flags] = array_pad(str_getcsv($line, ' ', '"', '\\'), 3, null);
            if (!$path) {
                continue;
            }
            $absolutePath = self::isAbsolutePath($path) ? $path : "{$wordpressPath}/{$path}";
            $realPath = realpath($absolutePath);
            if ($realPath === \false) {
                $errors->add('invalid_additional_path', sprintf(
                    /* translators: 1: Additional path. */
                    __('Path "%1$s" is not readable.', 'staatic'),
                    esc_html($path)
                ));
                $newValue[] = "# {$line}";

                continue;
            }
            $normalizedPath = wp_normalize_path($absolutePath);
            if (self::comparablePath($realPath) === $realWordpressPath) {
                $errors->add('invalid_additional_path', sprintf(
                    /* translators: 1: Additional path. */
                    __('Path "%1$s" is the WordPress installation directory.', 'staatic'),
                    esc_html($path)
                ));
                $newValue[] = "# {$line}";

                continue;
            }
            // A stored entry is kept as written; any other spelling of it counts as a new entry.
            if ($restrictToSite && !in_array(
                untrailingslashit($normalizedPath),
                $storedPaths,
                \true
            ) && !SitePaths::allowsBuildPath(
                $realPath
            )) {
                $errors->add('invalid_additional_path', sprintf(
                    /* translators: 1: Additional path. */
                    __('Path "%1$s" is not part of this site\'s own uploads; on a multisite network, only a network administrator can add it.', 'staatic'),
                    esc_html($path)
                ));
                $newValue[] = "# {$line}";

                continue;
            }
            if (!$uriBasePath) {
                $uriBasePath = AdditionalPath::resolveUriBasePath($normalizedPath, $wordpressPath, $wordpressUrlPath);
            }
            if (!$uriBasePath) {
                $errors->add('invalid_additional_path', sprintf(
                    /* translators: 1: Additional path. */
                    __('Path "%1$s" is not convertible to a URL path.', 'staatic'),
                    esc_html($path)
                ));
                $newValue[] = "# {$line}";

                continue;
            }
            $newValue[] = $line;
            $dontTouch = $flags && strpos($flags, 'T') !== false;
            $dontFollow = $flags && strpos($flags, 'F') !== false;
            $dontSave = $flags && strpos($flags, 'S') !== false;
            $nonRecursive = $flags && strpos($flags, 'R') !== false;
            $resolvedValue[$normalizedPath] = new AdditionalPath(
                $normalizedPath,
                $uriBasePath,
                'normal',
                $dontTouch,
                $dontFollow,
                $dontSave,
                !$nonRecursive
            );
        }

        return [
            'newValue' => implode("\n", $newValue),
            'resolvedValue' => array_values($resolvedValue),
            'errors' => $errors
        ];
    }

    private static function comparablePath(string $path): string
    {
        $path = untrailingslashit(wp_normalize_path($path));

        // Windows paths are case-insensitive.
        return \DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return strncmp($path, '/', strlen('/')) === 0 || preg_match('~^[A-Z]:/~', $path) === 1;
    }

    /**
     * @param string|null $value
     */
    public static function validate($value): WP_Error
    {
        return self::validateAndResolve($value, \true)['errors'];
    }

    /** @return AdditionalPath[]
     * @param string|null $value */
    public static function resolve($value): array
    {
        return self::validateAndResolve($value)['resolvedValue'];
    }

    /**
     * @param string|null $value
     */
    public static function convertLegacyFormat($value): ?string
    {
        return $value === null ? null : preg_replace('~^(\s*#\s*)?(\S+)\s+([FSTR]+)\s*$~m', '$1$2  $3', $value);
    }
}
