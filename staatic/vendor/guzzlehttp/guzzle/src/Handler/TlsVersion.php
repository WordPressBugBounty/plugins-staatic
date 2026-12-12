<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use InvalidArgumentException;

final class TlsVersion
{
    private static $streamSupportsTls13;
    public static function ordinal(string $option, $value): int
    {
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT) {
            return 10;
        }
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) {
            return 11;
        }
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT) {
            return 12;
        }
        if (\defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') && $value === \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) {
            return 13;
        }
        throw new InvalidArgumentException(\sprintf('Invalid %s request option: unknown version provided', $option));
    }
    public static function assertRange($min, $max): void
    {
        if ($min === null || $max === null) {
            return;
        }
        if (self::ordinal('crypto_method_max', $max) < self::ordinal('crypto_method', $min)) {
            throw new InvalidArgumentException('Invalid crypto_method_max request option: maximum TLS version must be greater than or equal to crypto_method');
        }
    }
    public static function streamSupportsTls13(): bool
    {
        if (null === self::$streamSupportsTls13) {
            self::$streamSupportsTls13 = (!\function_exists('stream_get_transports') || \in_array('tlsv1.3', \stream_get_transports(), \true)) && (!\function_exists('stream_socket_client') || \false !== @\stream_socket_client('tlsv1.3://127.0.0.1:0', $errno, $errstr, 0.0, 0));
        }
        return self::$streamSupportsTls13;
    }
    public static function streamProtocolVersion(string $option, $value): int
    {
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT) {
            return self::requireStreamProto('STREAM_CRYPTO_PROTO_TLSv1_0', $option);
        }
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) {
            return self::requireStreamProto('STREAM_CRYPTO_PROTO_TLSv1_1', $option);
        }
        if ($value === \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT) {
            return self::requireStreamProto('STREAM_CRYPTO_PROTO_TLSv1_2', $option);
        }
        if (\defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') && $value === \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) {
            return self::requireStreamProto('STREAM_CRYPTO_PROTO_TLSv1_3', $option);
        }
        throw new InvalidArgumentException(\sprintf('Invalid %s request option: unknown version provided', $option));
    }
    public static function streamMinimumMethod(string $option, $value): int
    {
        $minimum = self::ordinal($option, $value);
        $method = 1 << 6 | \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if ($minimum <= 11) {
            $method |= \STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
        }
        if ($minimum <= 10) {
            $method |= \STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT;
        }
        return $method;
    }
    public static function withStreamMinimum(string $option, $value, array $ssl): array
    {
        if (\defined('STREAM_CRYPTO_PROTO_TLSv1_2')) {
            $minimum = self::streamProtocolVersion($option, $value);
            $method = (int) ($ssl['crypto_method'] ?? 0) & \STREAM_CRYPTO_METHOD_TLS_CLIENT & ~1;
            $maximum = (int) ($ssl['max_proto_version'] ?? 0) ?: $method;
            $allowed = $maximum === 0 || $maximum >= $minimum;
            $ssl['min_proto_version'] = \max($minimum, (int) ($ssl['min_proto_version'] ?? 0) ?: $method & -$method);
        } else {
            $minimum = self::streamMinimumMethod($option, $value);
            $method = (int) ($ssl['crypto_method'] ?? $minimum) & ~1;
            $allowed = ($method & $minimum & ~(1 << 6)) !== 0;
            if (($method & $method - 1) !== 0) {
                $ssl['crypto_method'] = $method & $minimum | 1 << 6 | 1;
            }
        }
        if (!$allowed) {
            throw new InvalidArgumentException(\sprintf('Invalid %s request option: minimum TLS version must be less than or equal to the maximum TLS version allowed by stream_context', $option));
        }
        return $ssl;
    }
    private static function requireStreamProto(string $constant, string $option): int
    {
        if (\defined($constant)) {
            return \constant($constant);
        }
        throw new InvalidArgumentException(\sprintf('Invalid %s request option: maximum TLS version control is not supported by your version of PHP', $option));
    }
}
