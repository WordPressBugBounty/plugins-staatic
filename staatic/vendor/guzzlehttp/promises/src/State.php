<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Promise;

final class State
{
    private function __construct()
    {
    }
    public static function isPending(PromiseInterface $promise): bool
    {
        return $promise->getState() === PromiseInterface::PENDING;
    }
    public static function isSettled(PromiseInterface $promise): bool
    {
        return $promise->getState() !== PromiseInterface::PENDING;
    }
    public static function isFulfilled(PromiseInterface $promise): bool
    {
        return $promise->getState() === PromiseInterface::FULFILLED;
    }
    public static function isRejected(PromiseInterface $promise): bool
    {
        return $promise->getState() === PromiseInterface::REJECTED;
    }
}
