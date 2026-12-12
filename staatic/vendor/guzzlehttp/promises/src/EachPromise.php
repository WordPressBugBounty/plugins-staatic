<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Promise;

use Throwable;

class EachPromise implements PromisorInterface
{
    private $pending = [];
    private $nextPendingIndex = 0;
    private $iterable;
    private $concurrency;
    private $onFulfilled;
    private $onRejected;
    private $aggregate;
    private $mutex;
    private $stepWhileLocked = \false;
    public function __construct($iterable, array $config = [])
    {
        if (!is_iterable($iterable)) {
            \trigger_deprecation('guzzlehttp/promises', '2.5', 'Passing a non-iterable to %s::%s() is deprecated; guzzlehttp/promises 3.0 will require an iterable.', __CLASS__, __FUNCTION__);
            $iterable = [$iterable];
        }
        $this->iterable = Create::iterFor($iterable);
        if (isset($config['concurrency'])) {
            $this->concurrency = $config['concurrency'];
        }
        if (isset($config['fulfilled'])) {
            $this->onFulfilled = $config['fulfilled'];
        }
        if (isset($config['rejected'])) {
            $this->onRejected = $config['rejected'];
        }
    }
    public function promise(): PromiseInterface
    {
        if ($this->aggregate) {
            return $this->aggregate;
        }
        try {
            $this->createPromise();
            $this->iterable->rewind();
            $this->refillPending();
            if (!$this->pending) {
                Utils::queue()->add(function (): void {
                    if (!$this->aggregate || State::isSettled($this->aggregate)) {
                        return;
                    }
                    try {
                        $this->checkIfFinished();
                    } catch (Throwable $e) {
                        $this->aggregate->reject($e);
                    }
                });
            }
        } catch (Throwable $e) {
            $this->aggregate->reject($e);
        }
        return $this->aggregate;
    }
    private function createPromise(): void
    {
        $this->mutex = \false;
        $this->aggregate = new Promise(function (): void {
            while (\true) {
                if ($this->checkIfFinished()) {
                    return;
                }
                reset($this->pending);
                while ($promise = current($this->pending)) {
                    next($this->pending);
                    $promise->wait();
                    if (State::isSettled($this->aggregate)) {
                        return;
                    }
                }
                $this->refillPending();
                if (State::isSettled($this->aggregate) || !$this->pending) {
                    return;
                }
            }
        });
        $clearFn = function (): void {
            $this->iterable = $this->concurrency = $this->pending = null;
            $this->onFulfilled = $this->onRejected = null;
            $this->nextPendingIndex = 0;
        };
        $this->aggregate->then($clearFn, $clearFn);
    }
    private function refillPending(): void
    {
        if (!$this->concurrency) {
            while ($this->addPending() && $this->advanceIterator()) {
            }
            return;
        }
        $concurrency = is_callable($this->concurrency) ? ($this->concurrency)(count($this->pending)) : $this->concurrency;
        if (State::isSettled($this->aggregate)) {
            return;
        }
        $concurrency = max($concurrency - count($this->pending), 0);
        if (!$concurrency) {
            return;
        }
        $this->addPending();
        while (--$concurrency && $this->advanceIterator() && $this->addPending()) {
        }
    }
    private function addPending(): bool
    {
        if (!$this->iterable || !$this->iterable->valid()) {
            return \false;
        }
        $promise = Create::promiseFor($this->iterable->current());
        $key = $this->iterable->key();
        $idx = $this->nextPendingIndex++;
        $this->pending[$idx] = $promise->then(function ($value) use ($idx, $key): void {
            if ($this->onFulfilled) {
                ($this->onFulfilled)($value, $key, $this->aggregate);
            }
            $this->step($idx);
        }, function ($reason) use ($idx, $key): void {
            if ($this->onRejected) {
                ($this->onRejected)($reason, $key, $this->aggregate);
            }
            $this->step($idx);
        });
        return \true;
    }
    private function advanceIterator(): bool
    {
        if ($this->mutex) {
            $this->stepWhileLocked = \true;
            return \false;
        }
        $this->mutex = \true;
        try {
            $this->iterable->next();
            $this->mutex = \false;
        } catch (Throwable $e) {
            $this->aggregate->reject($e);
            $this->mutex = \false;
            return \false;
        }
        if ($this->stepWhileLocked) {
            $this->stepWhileLocked = \false;
            if (!State::isSettled($this->aggregate)) {
                $this->checkIfFinished();
            }
        }
        return \true;
    }
    private function step(int $idx): void
    {
        if (State::isSettled($this->aggregate)) {
            return;
        }
        unset($this->pending[$idx]);
        if ($this->advanceIterator() && !$this->checkIfFinished()) {
            $this->refillPending();
        }
    }
    private function checkIfFinished(): bool
    {
        if (!$this->pending && !$this->iterable->valid()) {
            $this->aggregate->resolve(null);
            return \true;
        }
        return \false;
    }
}
