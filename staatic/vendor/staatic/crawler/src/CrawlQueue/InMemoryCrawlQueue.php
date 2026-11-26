<?php

namespace Staatic\Crawler\CrawlQueue;

use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\Exception\CrawlQueueExhaustedException;
class InMemoryCrawlQueue implements CrawlQueueInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    /**
     * @var InMemoryCrawlQueueStore
     */
    private $store;
    /**
     * @var string
     */
    private $claimToken;
    /**
     * @var bool
     */
    private $claimsRecovered = \false;
    public function __construct(?InMemoryCrawlQueueStore $store = null)
    {
        $this->logger = new NullLogger();
        $this->store = $store ?? new InMemoryCrawlQueueStore();
        $this->claimToken = bin2hex(random_bytes(16));
    }
    public function clear(): void
    {
        $this->logger->debug('Clearing crawl queue');
        $this->store->clear();
    }
    /**
     * @param CrawlUrl $crawlUrl
     * @param int $priority
     */
    public function enqueue($crawlUrl, $priority): void
    {
        $this->logger->debug("Enqueueing crawl url '{$crawlUrl->url()}' (priority {$priority})", ['crawlUrlId' => $crawlUrl->id()]);
        $this->store->enqueue($crawlUrl, $priority);
    }
    public function dequeue(): CrawlUrl
    {
        $crawlUrl = $this->store->claim($this->claimToken);
        if ($crawlUrl === null) {
            throw new CrawlQueueExhaustedException('Unable to dequeue; queue was empty');
        }
        $this->logger->debug("Dequeued crawl url '{$crawlUrl->url()}'", ['crawlUrlId' => $crawlUrl->id()]);
        return $crawlUrl;
    }
    /**
     * @param int $limit
     */
    public function dequeueMany($limit): array
    {
        $crawlUrls = [];
        while ($limit > 0 && $this->store->hasUnclaimed()) {
            $crawlUrls[] = $this->dequeue();
            $limit--;
        }
        return $crawlUrls;
    }
    public function isEmpty(): bool
    {
        return $this->store->count() === 0;
    }
    /**
     * @param CrawlUrl $crawlUrl
     * @param callable $record
     */
    public function recordOutcome($crawlUrl, $record): bool
    {
        if (!$this->store->holdsClaim($crawlUrl->id(), $this->claimToken)) {
            return \false;
        }
        $record();
        $this->store->complete($crawlUrl->id(), $this->claimToken);
        return \true;
    }
    /**
     * @param int $maxRecoveries
     */
    public function recoverClaims($maxRecoveries): array
    {
        if ($this->claimsRecovered) {
            return [[], []];
        }
        $this->claimsRecovered = \true;
        return $this->store->recover($this->claimToken, $maxRecoveries);
    }
    public function hasUnclaimed(): bool
    {
        return $this->store->hasUnclaimed();
    }
    public function count(): int
    {
        return $this->store->count();
    }
}
