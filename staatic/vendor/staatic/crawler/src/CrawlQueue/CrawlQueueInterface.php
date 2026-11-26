<?php

namespace Staatic\Crawler\CrawlQueue;

use Countable;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\Exception\CrawlQueueExhaustedException;
interface CrawlQueueInterface extends Countable
{
    public function clear(): void;
    /**
     * @param CrawlUrl $crawlUrl
     * @param int $priority
     */
    public function enqueue($crawlUrl, $priority): void;
    public function dequeue(): CrawlUrl;
    /**
     * @param int $limit
     */
    public function dequeueMany($limit): array;
    public function isEmpty(): bool;
    /**
     * @param CrawlUrl $crawlUrl
     * @param callable $record
     */
    public function recordOutcome($crawlUrl, $record): bool;
    /**
     * @param int $maxRecoveries
     */
    public function recoverClaims($maxRecoveries): array;
    public function hasUnclaimed(): bool;
}
