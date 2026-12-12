<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Promise;

final class Each
{
    public static function of($iterable, ?callable $onFulfilled = null, ?callable $onRejected = null): PromiseInterface
    {
        $iterable = self::prepareIterable($iterable, __FUNCTION__);
        return (new EachPromise($iterable, ['fulfilled' => $onFulfilled, 'rejected' => $onRejected]))->promise();
    }
    public static function ofLimit($iterable, $concurrency, ?callable $onFulfilled = null, ?callable $onRejected = null): PromiseInterface
    {
        $iterable = self::prepareIterable($iterable, __FUNCTION__);
        return (new EachPromise($iterable, ['fulfilled' => $onFulfilled, 'rejected' => $onRejected, 'concurrency' => $concurrency]))->promise();
    }
    public static function ofLimitAll($iterable, $concurrency, ?callable $onFulfilled = null): PromiseInterface
    {
        $iterable = self::prepareIterable($iterable, __FUNCTION__);
        return self::ofLimit($iterable, $concurrency, $onFulfilled, function ($reason, $idx, PromiseInterface $aggregate): void {
            $aggregate->reject($reason);
        });
    }
    private static function prepareIterable($iterable, string $method): iterable
    {
        if (is_iterable($iterable)) {
            return $iterable;
        }
        \trigger_deprecation('guzzlehttp/promises', '2.5', 'Passing a non-iterable to %s::%s() is deprecated; guzzlehttp/promises 3.0 will require an iterable.', self::class, $method);
        return [$iterable];
    }
}
