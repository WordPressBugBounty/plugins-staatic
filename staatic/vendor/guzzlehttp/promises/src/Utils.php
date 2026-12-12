<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Promise;

use Throwable;
use Generator;

final class Utils
{
    public static function queue(?TaskQueueInterface $assign = null): TaskQueueInterface
    {
        static $queue;
        if ($assign) {
            $queue = $assign;
        } elseif (!$queue) {
            $queue = new TaskQueue();
        }
        return $queue;
    }
    public static function task(callable $task): PromiseInterface
    {
        $queue = self::queue();
        $promise = new Promise([$queue, 'run']);
        $queue->add(function () use ($task, $promise): void {
            try {
                if (State::isPending($promise)) {
                    $promise->resolve($task());
                }
            } catch (Throwable $e) {
                if (State::isPending($promise)) {
                    $promise->reject($e);
                }
            }
        });
        return $promise;
    }
    public static function inspect(PromiseInterface $promise): array
    {
        try {
            return ['state' => PromiseInterface::FULFILLED, 'value' => $promise->wait()];
        } catch (Throwable $e) {
            if ($e instanceof AggregateException) {
                return ['state' => PromiseInterface::REJECTED, 'reason' => $e];
            }
            if ($e instanceof RejectionException) {
                return ['state' => PromiseInterface::REJECTED, 'reason' => $e->getReason()];
            }
            return ['state' => PromiseInterface::REJECTED, 'reason' => $e];
        }
    }
    public static function inspectAll($promises): array
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        $results = [];
        foreach ($promises as $key => $promise) {
            $results[$key] = self::inspect($promise);
        }
        return $results;
    }
    public static function unwrap($promises): array
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        $results = [];
        foreach ($promises as $key => $promise) {
            $results[$key] = $promise->wait();
        }
        return $results;
    }
    public static function all($promises, bool $recursive = \false): PromiseInterface
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        $results = [];
        $promise = Each::of($promises, function ($value, $idx) use (&$results): void {
            $results[$idx] = $value;
        }, function ($reason, $idx, Promise $aggregate): void {
            if (State::isPending($aggregate)) {
                $aggregate->reject($reason);
            }
        })->then(function () use (&$results) {
            ksort($results);
            return $results;
        });
        if (\true === $recursive) {
            $promise = $promise->then(function ($results) use ($recursive, &$promises) {
                if ($promises instanceof Generator) {
                    return $results;
                }
                foreach ($promises as $promise) {
                    if (State::isPending($promise)) {
                        return self::all($promises, $recursive);
                    }
                }
                return $results;
            });
        }
        return $promise;
    }
    public static function some(int $count, $promises): PromiseInterface
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        $results = [];
        $rejections = [];
        return Each::of($promises, function ($value, $idx, PromiseInterface $p) use (&$results, $count): void {
            if (State::isSettled($p)) {
                return;
            }
            $results[$idx] = $value;
            if (count($results) >= $count) {
                $p->resolve(null);
            }
        }, function ($reason) use (&$rejections): void {
            $rejections[] = $reason;
        })->then(function () use (&$results, &$rejections, $count) {
            if (count($results) !== $count) {
                throw new AggregateException('Not enough promises to fulfill count', $rejections);
            }
            ksort($results);
            return array_values($results);
        });
    }
    public static function any($promises): PromiseInterface
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        return self::some(1, $promises)->then(function ($values) {
            return $values[0];
        });
    }
    public static function settle($promises): PromiseInterface
    {
        $promises = self::prepareIterable($promises, __FUNCTION__);
        $results = [];
        return Each::of($promises, function ($value, $idx) use (&$results): void {
            $results[$idx] = ['state' => PromiseInterface::FULFILLED, 'value' => $value];
        }, function ($reason, $idx) use (&$results): void {
            $results[$idx] = ['state' => PromiseInterface::REJECTED, 'reason' => $reason];
        })->then(function () use (&$results) {
            ksort($results);
            return $results;
        });
    }
    private static function prepareIterable($promises, string $method): iterable
    {
        if (is_iterable($promises)) {
            return $promises;
        }
        self::triggerNonIterableDeprecation($promises, $method);
        return [$promises];
    }
    private static function triggerNonIterableDeprecation($promises, string $method): void
    {
        if (is_iterable($promises)) {
            return;
        }
        \trigger_deprecation('guzzlehttp/promises', '2.5', 'Passing a non-iterable to %s::%s() is deprecated; guzzlehttp/promises 3.0 will require an iterable.', self::class, $method);
    }
}
