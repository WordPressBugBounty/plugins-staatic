<?php

namespace Staatic\Crawler\CrawlQueue;

use SplPriorityQueue;
use Staatic\Crawler\CrawlUrl;
final class InMemoryCrawlQueueStore
{
    /**
     * @var SplPriorityQueue
     */
    private $unclaimed;
    /**
     * @var mixed[]
     */
    private $entries = [];
    /**
     * @var mixed[]
     */
    private $claims = [];
    /**
     * @var mixed[]
     */
    private $attempts = [];
    /**
     * @var int
     */
    private $nextOrder = 0;
    public function __construct()
    {
        $this->unclaimed = new SplPriorityQueue();
    }
    public function clear(): void
    {
        $this->unclaimed = new SplPriorityQueue();
        $this->entries = [];
        $this->claims = [];
        $this->attempts = [];
    }
    public function enqueue(CrawlUrl $crawlUrl, int $priority): bool
    {
        $id = $crawlUrl->id();
        if (isset($this->entries[$id])) {
            return \false;
        }
        $this->entries[$id] = [$crawlUrl, $priority, $this->nextOrder++];
        $this->insertUnclaimed($id);
        return \true;
    }
    public function claim(string $token): ?CrawlUrl
    {
        if (!$this->unclaimed->valid()) {
            return null;
        }
        $id = $this->unclaimed->extract();
        $this->claims[$id] = $token;
        return $this->entries[$id][0];
    }
    public function complete(string $id, string $token): bool
    {
        if (!$this->holdsClaim($id, $token)) {
            return \false;
        }
        unset($this->entries[$id], $this->claims[$id], $this->attempts[$id]);
        return \true;
    }
    public function holdsClaim(string $id, string $token): bool
    {
        return ($this->claims[$id] ?? null) === $token;
    }
    public function recover(string $token, int $maxRecoveries): array
    {
        $foreignIds = array_keys(array_filter($this->claims, function (string $claim) use ($token) {
            return $claim !== $token;
        }));
        usort($foreignIds, function (string $a, string $b) {
            return [$this->entries[$b][1], $this->entries[$a][2]] <=> [$this->entries[$a][1], $this->entries[$b][2]];
        });
        $putBack = [];
        $givenUp = [];
        foreach ($foreignIds as $id) {
            $attempts = $this->attempts[$id] ?? 0;
            if ($attempts + 1 >= $maxRecoveries) {
                $givenUp[] = $this->entries[$id][0];
                continue;
            }
            $this->attempts[$id] = $attempts + 1;
            unset($this->claims[$id]);
            $this->insertUnclaimed($id);
            $putBack[] = $this->entries[$id][0];
        }
        return [$putBack, $givenUp];
    }
    public function hasUnclaimed(): bool
    {
        return $this->unclaimed->valid();
    }
    public function count(): int
    {
        return count($this->entries);
    }
    private function insertUnclaimed(string $id): void
    {
        [, $priority, $order] = $this->entries[$id];
        $this->unclaimed->insert($id, [$priority, -$order]);
    }
}
