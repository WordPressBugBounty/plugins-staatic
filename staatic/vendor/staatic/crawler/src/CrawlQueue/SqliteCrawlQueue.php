<?php

namespace Staatic\Crawler\CrawlQueue;

use Exception;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use RuntimeException;
use SQLite3;
use SQLite3Stmt;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\Exception\CrawlQueueExhaustedException;
final class SqliteCrawlQueue implements CrawlQueueInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    private const TABLE_DEFINITION = '
        CREATE TABLE IF NOT EXISTS %s (
            id TEXT NOT NULL,
            url TEXT NOT NULL,
            origin_url TEXT NOT NULL,
            transformed_url TEXT NOT NULL,
            normalized_url TEXT NOT NULL,
            found_on_url TEXT,
            depth_level INTEGER NOT NULL,
            redirect_level INTEGER NOT NULL,
            tags TEXT NOT NULL,
            priority INTEGER NOT NULL,
            position INTEGER NOT NULL,
            claim TEXT NULL DEFAULT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (id)
        )';
    private const ADDED_COLUMNS = ['claim' => 'TEXT NULL DEFAULT NULL', 'attempts' => 'INTEGER NOT NULL DEFAULT 0'];
    private const MAX_CLAIM_ROUNDS = 3;
    /**
     * @var SQLite3
     */
    private $sqlite;
    /**
     * @var string
     */
    private $tableName;
    /**
     * @var string
     */
    private $claimToken;
    /**
     * @var bool
     */
    private $claimsRecovered = \false;
    public function __construct(string $databasePath, string $tableName = 'staatic_crawl_queue')
    {
        $this->logger = new NullLogger();
        $this->sqlite = new SQLite3($databasePath);
        $this->sqlite->enableExceptions(\true);
        $this->tableName = $tableName;
        $this->claimToken = bin2hex(random_bytes(16));
    }
    public function __destruct()
    {
        $this->sqlite->close();
    }
    public function createTable()
    {
        try {
            $this->sqlite->exec(sprintf(self::TABLE_DEFINITION, $this->tableName));
            $result = $this->sqlite->query("PRAGMA table_info({$this->tableName})");
            $existingColumns = [];
            while (($row = $result->fetchArray(\SQLITE3_ASSOC)) !== \false) {
                $existingColumns[] = $row['name'];
            }
            foreach (self::ADDED_COLUMNS as $column => $definition) {
                if (!in_array($column, $existingColumns, \true)) {
                    $this->sqlite->exec("ALTER TABLE {$this->tableName} ADD COLUMN {$column} {$definition}");
                }
            }
        } catch (Exception $e) {
            throw new RuntimeException("Unable to create crawl queue table: {$e->getMessage()}", 0, $e);
        }
    }
    public function clear(): void
    {
        $this->logger->debug('Clearing crawl queue');
        try {
            $this->sqlite->exec("DELETE FROM {$this->tableName}");
        } catch (Exception $e) {
            throw new RuntimeException("Unable to clear crawl queue: {$e->getMessage()}", 0, $e);
        }
    }
    /**
     * @param CrawlUrl $crawlUrl
     * @param int $priority
     */
    public function enqueue($crawlUrl, $priority): void
    {
        $this->logger->debug("Enqueueing crawl url '{$crawlUrl->url()}' (priority {$priority})", ['crawlUrlId' => $crawlUrl->id()]);
        try {
            $statement = $this->sqlite->prepare("\n                INSERT OR IGNORE INTO {$this->tableName} (\n                    id, url, origin_url, transformed_url, normalized_url, found_on_url,\n                    depth_level, redirect_level, tags, priority,\n                    position\n                ) VALUES (\n                    :id, :url, :originUrl, :transformedUrl, :normalizedUrl, :foundOnUrl,\n                    :depthLevel, :redirectLevel, :tags, :priority,\n                    (SELECT IFNULL(MAX(position), 0) + 1 FROM {$this->tableName})\n                )\n            ");
            $statement->bindValue(':id', $crawlUrl->id(), \SQLITE3_TEXT);
            $statement->bindValue(':url', $crawlUrl->url(), \SQLITE3_TEXT);
            $statement->bindValue(':originUrl', $crawlUrl->originUrl(), \SQLITE3_TEXT);
            $statement->bindValue(':transformedUrl', $crawlUrl->transformedUrl(), \SQLITE3_TEXT);
            $statement->bindValue(':normalizedUrl', $crawlUrl->normalizedUrl(), \SQLITE3_TEXT);
            $statement->bindValue(':foundOnUrl', $crawlUrl->foundOnUrl() ? $crawlUrl->foundOnUrl() : null, \SQLITE3_TEXT);
            $statement->bindValue(':depthLevel', $crawlUrl->depthLevel(), \SQLITE3_INTEGER);
            $statement->bindValue(':redirectLevel', $crawlUrl->redirectLevel(), \SQLITE3_INTEGER);
            $statement->bindValue(':tags', implode(',', $crawlUrl->tags()), \SQLITE3_TEXT);
            $statement->bindValue(':priority', $priority, \SQLITE3_INTEGER);
            $statement->execute();
        } catch (Exception $e) {
            throw new RuntimeException("Unable to enqueue crawl url '{$crawlUrl->url()}': {$e->getMessage()}", 0, $e);
        }
    }
    public function dequeue(): CrawlUrl
    {
        for ($round = 0; $round < self::MAX_CLAIM_ROUNDS; $round++) {
            $crawlUrls = $this->claimNext(1);
            if ($crawlUrls !== []) {
                return $crawlUrls[0];
            }
            if (!$this->hasUnclaimed()) {
                break;
            }
        }
        throw new CrawlQueueExhaustedException('Unable to dequeue; queue was empty');
    }
    /**
     * @param int $limit
     */
    public function dequeueMany($limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        return $this->claimNext($limit);
    }
    private function claimNext(int $limit): array
    {
        try {
            $statement = $this->sqlite->prepare("\n                SELECT *\n                FROM {$this->tableName}\n                WHERE claim IS NULL\n                ORDER BY priority DESC, position ASC\n                LIMIT :limit\n            ");
            $statement->bindValue(':limit', $limit, \SQLITE3_INTEGER);
            $result = $statement->execute();
        } catch (Exception $e) {
            throw new RuntimeException("Unable to dequeue crawl url: {$e->getMessage()}", 0, $e);
        }
        $crawlUrls = [];
        while (($row = $result->fetchArray(\SQLITE3_ASSOC)) !== \false) {
            $crawlUrls[$row['id']] = $this->rowToCrawlUrl($row);
        }
        if ($crawlUrls === []) {
            return [];
        }
        $ids = array_keys($crawlUrls);
        try {
            $statement = $this->prepareWithIds("UPDATE {$this->tableName} SET claim = ? WHERE id IN (%s) AND claim IS NULL", $ids, [$this->claimToken]);
            $statement->execute();
            $numClaimed = $this->sqlite->changes();
            if ($numClaimed < count($ids)) {
                $statement = $this->prepareWithIds("SELECT id FROM {$this->tableName} WHERE id IN (%s) AND claim = ?", $ids, [], [$this->claimToken]);
                $result = $statement->execute();
                $claimedIds = [];
                while (($row = $result->fetchArray(\SQLITE3_ASSOC)) !== \false) {
                    $claimedIds[$row['id']] = \true;
                }
                $crawlUrls = array_intersect_key($crawlUrls, $claimedIds);
            }
        } catch (Exception $e) {
            throw new RuntimeException("Unable to dequeue crawl url: {$e->getMessage()}", 0, $e);
        }
        foreach ($crawlUrls as $crawlUrl) {
            $this->logger->debug("Dequeued crawl url '{$crawlUrl->url()}'", ['crawlUrlId' => $crawlUrl->id()]);
        }
        return array_values($crawlUrls);
    }
    /**
     * @param CrawlUrl $crawlUrl
     * @param callable $record
     */
    public function recordOutcome($crawlUrl, $record): bool
    {
        try {
            $statement = $this->sqlite->prepare("SELECT 1 FROM {$this->tableName} WHERE id = :id AND claim = :claim");
            $statement->bindValue(':id', $crawlUrl->id(), \SQLITE3_TEXT);
            $statement->bindValue(':claim', $this->claimToken, \SQLITE3_TEXT);
            $held = $statement->execute()->fetchArray(\SQLITE3_NUM) !== \false;
        } catch (Exception $e) {
            throw new RuntimeException("Unable to check crawl queue claim: {$e->getMessage()}", 0, $e);
        }
        if (!$held) {
            return \false;
        }
        $record();
        try {
            $statement = $this->sqlite->prepare("DELETE FROM {$this->tableName} WHERE id = :id AND claim = :claim");
            $statement->bindValue(':id', $crawlUrl->id(), \SQLITE3_TEXT);
            $statement->bindValue(':claim', $this->claimToken, \SQLITE3_TEXT);
            $statement->execute();
        } catch (Exception $e) {
            throw new RuntimeException("Unable to remove crawl url '{$crawlUrl->url()}': {$e->getMessage()}", 0, $e);
        }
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
        try {
            $statement = $this->sqlite->prepare("\n                SELECT *\n                FROM {$this->tableName}\n                WHERE claim IS NOT NULL AND claim <> :claim\n                ORDER BY priority DESC, position ASC\n            ");
            $statement->bindValue(':claim', $this->claimToken, \SQLITE3_TEXT);
            $result = $statement->execute();
            $putBack = [];
            $givenUp = [];
            while (($row = $result->fetchArray(\SQLITE3_ASSOC)) !== \false) {
                if ((int) $row['attempts'] + 1 >= $maxRecoveries) {
                    $givenUp[] = $this->rowToCrawlUrl($row);
                } else {
                    $putBack[$row['id']] = $this->rowToCrawlUrl($row);
                }
            }
            if ($putBack !== []) {
                $statement = $this->prepareWithIds("UPDATE {$this->tableName} SET claim = NULL, attempts = attempts + 1\n                     WHERE id IN (%s) AND claim IS NOT NULL AND claim <> ?", array_keys($putBack), [], [$this->claimToken]);
                $statement->execute();
            }
        } catch (Exception $e) {
            throw new RuntimeException("Unable to recover crawl queue claims: {$e->getMessage()}", 0, $e);
        }
        $this->claimsRecovered = \true;
        return [array_values($putBack), $givenUp];
    }
    public function isEmpty(): bool
    {
        try {
            $result = $this->sqlite->query("SELECT 1 FROM {$this->tableName} LIMIT 1");
        } catch (Exception $e) {
            throw new RuntimeException("Unable to check crawl queue: {$e->getMessage()}", 0, $e);
        }
        return $result->fetchArray(\SQLITE3_NUM) === \false;
    }
    public function hasUnclaimed(): bool
    {
        try {
            $result = $this->sqlite->query("SELECT 1 FROM {$this->tableName} WHERE claim IS NULL LIMIT 1");
        } catch (Exception $e) {
            throw new RuntimeException("Unable to check crawl queue: {$e->getMessage()}", 0, $e);
        }
        return $result->fetchArray(\SQLITE3_NUM) !== \false;
    }
    private function prepareWithIds(string $sql, array $ids, array $before = [], array $after = []): SQLite3Stmt
    {
        $statement = $this->sqlite->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
        $index = 1;
        foreach (array_merge($before, $ids, $after) as $value) {
            $statement->bindValue($index++, $value, \SQLITE3_TEXT);
        }
        return $statement;
    }
    private function rowToCrawlUrl(array $row): CrawlUrl
    {
        return new CrawlUrl($row['id'], new Uri($row['url']), new Uri($row['origin_url']), $row['found_on_url'] ? new Uri($row['found_on_url']) : null, $row['depth_level'], $row['redirect_level'], $row['tags'] ? explode(',', $row['tags']) : [], new Uri($row['transformed_url']), new Uri($row['normalized_url']));
    }
    public function count(): int
    {
        try {
            $statement = $this->sqlite->prepare("SELECT COUNT(*) FROM {$this->tableName}");
            $result = $statement->execute();
        } catch (Exception $e) {
            throw new RuntimeException("Unable to count crawl queue: {$e->getMessage()}", 0, $e);
        }
        $row = $result->fetchArray(\SQLITE3_NUM);
        return (int) $row[0];
    }
}
