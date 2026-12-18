<?php

declare(strict_types=1);

namespace Staatic\WordPress\Setting\Advanced;

use Staatic\Vendor\GuzzleHttp\Psr7\Exception\MalformedUriException;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\WordPress\Setting\AbstractSetting;
use Staatic\WordPress\Util\SitePaths;

final class OverrideSiteUrlSetting extends AbstractSetting
{
    public function name(): string
    {
        return 'staatic_override_site_url';
    }

    public function type(): string
    {
        return self::TYPE_STRING;
    }

    public function label(): string
    {
        return __('Custom Origin URL', 'staatic');
    }

    public function description(): ?string
    {
        return SitePaths::describe(sprintf(
            /* translators: 1: The default origin URL. */
            __('Optionally specify a custom URL for your dynamic WordPress site.<br>If left blank, <code>%s</code> will be used as the default URL.', 'staatic'),
            esc_html(home_url())
        ), __('On a multisite network, only a network administrator can change the Custom Origin URL.', 'staatic'));
    }

    public function sanitizeValue($value)
    {
        if ((string) $value !== '' && !self::isUsable((string) $value)) {
            SitePaths::addError('invalid_override_site_url', sprintf(
                /* translators: %s: Supplied Custom Origin URL. */
                __('The Custom Origin URL "%s" is not a valid URL and was not saved. Enter a full URL that starts with http:// or https://, such as https://example.com.', 'staatic'),
                esc_html((string) $value)
            ));

            return $this->value();
        }
        if (!SitePaths::isRestricted() || trim((string) $value) === trim((string) $this->value())) {
            return $value;
        }
        SitePaths::addError(
            'invalid_override_site_url',
            __('Only a network administrator can change the Custom Origin URL on a multisite network.', 'staatic')
        );

        return $this->value();
    }

    public function defaultValue()
    {
        return null;
    }

    private static function isUsable(string $value): bool
    {
        try {
            $url = new Uri($value);
        } catch (MalformedUriException $e) {
            return \false;
        }

        return in_array($url->getScheme(), ['http', 'https'], \true) && $url->getHost() !== '';
    }
}
