<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Promise;

final class Is
{
    public static function pending(PromiseInterface $promise): bool
    {
        \trigger_deprecation('guzzlehttp/promises', '2.6', '%s() is deprecated and will be removed in 4.0. Use %s::isPending() instead.', __METHOD__, State::class);
        return State::isPending($promise);
    }
    public static function settled(PromiseInterface $promise): bool
    {
        \trigger_deprecation('guzzlehttp/promises', '2.6', '%s() is deprecated and will be removed in 4.0. Use %s::isSettled() instead.', __METHOD__, State::class);
        return State::isSettled($promise);
    }
    public static function fulfilled(PromiseInterface $promise): bool
    {
        \trigger_deprecation('guzzlehttp/promises', '2.6', '%s() is deprecated and will be removed in 4.0. Use %s::isFulfilled() instead.', __METHOD__, State::class);
        return State::isFulfilled($promise);
    }
    public static function rejected(PromiseInterface $promise): bool
    {
        \trigger_deprecation('guzzlehttp/promises', '2.6', '%s() is deprecated and will be removed in 4.0. Use %s::isRejected() instead.', __METHOD__, State::class);
        return State::isRejected($promise);
    }
}
