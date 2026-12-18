<?php

declare(strict_types=1);

namespace Staatic\WordPress\Bridge;

use Staatic\Crawler\CrawlQueue\CrawlQueueInterface;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\Exception\CrawlQueueExhaustedException;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use Staatic\Vendor\Ramsey\Uuid\Uuid;
use RuntimeException;
use Staatic\WordPress\Migrations\MigrationInterface;
use Throwable;
use wpdb;

/**
 * The crawl queue shared by the crawl processes (background requests or a CLI run) of one
 * publication. Taking a url claims its row for this instance - one per PHP process - instead of
 * deleting it; recordOutcome() deletes the row in the transaction that records the outcome. The
 * first crawl of a new process puts back the claims an earlier process left behind when it
 * stopped (recoverClaims()), so a url whose request was in flight is crawled again instead of
 * lost.
 */
final class CrawlQueue implements CrawlQueueInterface, LoggerAwareInterface
{
    /**
     * @var wpdb
     */
    private $wpdb;

    use LoggerAwareTrait;

    /** @var int */
    private const MAX_URL_LENGTH = 2083;

    /**
     * The migration that adds the claim columns. The queue runs it itself when they are missing:
     * WP-CLI does not migrate, and an admin migration can fail or not have run yet.
     *
     * @var string
     */
    private const CLAIMS_MIGRATION = __DIR__ . '/../../migrations/v1.15.2-beta1-1-add-claims-to-crawl-queue.php';

    /**
     * @var string
     */
    private $tableName;

    /**
     * @var string
     */
    private $claimToken;

    /**
     * What a claim is set to while this instance records the url's outcome, inside the
     * transaction (see recordOutcome()). Never this instance's claim token, so it also never
     * passes for this instance's claim if it is ever left behind.
     * @var string
     */
    private $recordingToken;

    /**
     * @var bool
     */
    private $claimsRecovered = \false;

    /**
     * @var bool
     */
    private $claimColumnsChecked = \false;

    public function __construct(wpdb $wpdb, string $tableName = 'staatic_crawl_queue')
    {
        $this->wpdb = $wpdb;
        $this->logger = new NullLogger();
        $this->tableName = $wpdb->prefix . $tableName;
        $this->claimToken = bin2hex(random_bytes(16));
        do {
            $this->recordingToken = bin2hex(random_bytes(16));
        } while ($this->recordingToken === $this->claimToken);
    }

    public function clear(): void
    {
        $this->logger->debug('Clearing crawl queue');
        $result = $this->wpdb->query("DELETE FROM {$this->tableName}");
        if ($result === \false) {
            throw new RuntimeException("Unable to clear crawl queue: {$this->wpdb->last_error}");
        }
    }

    /**
     * Enqueueing a url whose id is already queued or claimed does nothing (INSERT IGNORE on the
     * unique uuid key).
     * @param CrawlUrl $crawlUrl
     * @param int $priority
     */
    public function enqueue($crawlUrl, $priority): void
    {
        // wpdb::prepare() has no NULL placeholder, so a url found on no page gets a literal NULL.
        $foundOnUrl = $crawlUrl->foundOnUrl() ? substr(
            (string) $crawlUrl->foundOnUrl(),
            0,
            self::MAX_URL_LENGTH
        ) : null;
        $values = [
            $crawlUrl->id(),
            substr((string) $crawlUrl->url(), 0, self::MAX_URL_LENGTH),
            substr((string) $crawlUrl->originUrl(), 0, self::MAX_URL_LENGTH),
            substr((string) $crawlUrl->transformedUrl(), 0, self::MAX_URL_LENGTH),
            substr((string) $crawlUrl->normalizedUrl(), 0, self::MAX_URL_LENGTH)
        ];
        if ($foundOnUrl !== null) {
            $values[] = $foundOnUrl;
        }
        array_push(
            $values,
            $crawlUrl->depthLevel(),
            $crawlUrl->redirectLevel(),
            implode(',', $crawlUrl->tags()),
            $priority
        );
        $foundOnPlaceholder = $foundOnUrl !== null ? '%s' : 'NULL';
        $result = $this->wpdb->query(
            $this->wpdb->prepare("INSERT IGNORE INTO {$this->tableName}\n                (uuid, url, origin_url, transformed_url, normalized_url, found_on_url, depth_level, redirect_level, tags, priority)\n                VALUES (UNHEX(REPLACE(%s, '-', '')), %s, %s, %s, %s, {$foundOnPlaceholder}, %d, %d, %s, %d)", $values)
        );
        if ($result === \false) {
            throw new RuntimeException("Unable to enqueue crawl url '{$crawlUrl->url()}: {$this->wpdb->last_error}");
        }
    }

    public function dequeue(): CrawlUrl
    {
        $crawlUrls = $this->dequeueMany(1);
        if ($crawlUrls === []) {
            throw new CrawlQueueExhaustedException('Unable to dequeue; queue was empty');
        }

        return $crawlUrls[0];
    }

    /**
     * Claims up to $limit unclaimed urls for this instance, in dequeue order: one SELECT and one
     * UPDATE for the whole batch. Returns fewer when another process claimed some of the
     * selected rows between the two; only then a second SELECT reads which ones this instance
     * got.
     * @param int $limit
     */
    public function dequeueMany($limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        $this->ensureClaimColumns();
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT * FROM {$this->tableName} WHERE claim IS NULL ORDER BY priority DESC, id ASC LIMIT %d",
                $limit
            ),
            \ARRAY_A
        );
        // wpdb answers a failed read with an empty list and sets last_error.
        if (!is_array($rows) || $this->wpdb->last_error !== '') {
            throw new RuntimeException("Unable to dequeue crawl urls: {$this->wpdb->last_error}");
        }
        if (!$rows) {
            return [];
        }
        $crawlUrls = [];
        foreach ($rows as $row) {
            $crawlUrl = $this->rowToCrawlUrl($row);
            $crawlUrls[$crawlUrl->id()] = $crawlUrl;
        }
        $ids = array_keys($crawlUrls);
        $placeholders = $this->uuidPlaceholders($ids);
        $result = $this->wpdb->query(
            $this->wpdb->prepare("UPDATE {$this->tableName} SET claim = %s WHERE uuid IN ({$placeholders}) AND claim IS NULL", array_merge([
                $this->claimToken
            ],
                $ids
            ))
        );
        if ($result === \false) {
            throw new RuntimeException("Unable to dequeue crawl urls: {$this->wpdb->last_error}");
        }
        if ((int) $result < count($ids)) {
            // Another process claimed some of these rows between the select and the update.
            $claimedIds = $this->wpdb->get_col(
                $this->wpdb->prepare("SELECT uuid FROM {$this->tableName} WHERE uuid IN ({$placeholders}) AND claim = %s", array_merge(
                    $ids,
                    [$this->claimToken
                ]))
            );
            if (!is_array($claimedIds) || $this->wpdb->last_error !== '') {
                throw new RuntimeException("Unable to dequeue crawl urls: {$this->wpdb->last_error}");
            }
            $claimedIds = array_map(function ($bytes) {
                return (string) Uuid::fromBytes((string) $bytes);
            }, $claimedIds);
            $crawlUrls = array_intersect_key($crawlUrls, array_flip($claimedIds));
        }

        return array_values($crawlUrls);
    }

    /**
     * Checks the claim, lets $record save the outcome and removes the url, in one transaction:
     * the removal is committed together with what $record writes through $wpdb (the result row),
     * so it adds no commit of its own, and a stop or an exception between the save and the
     * removal keeps neither.
     *
     * The claim check marks the row (claim = this instance's recording token) instead of only
     * reading it. That locks the row until the commit, so a process putting claims back waits
     * instead of taking the url in between, and it lets the removal prove the transaction is
     * still the one that was started: when the server ended it early (a deadlock rolls back the
     * whole transaction, and a component that ignores a failed write carries on; wpdb reconnects
     * after a lost connection and runs the next statements on their own), the mark is rolled
     * back with it, the removal finds no row, and the outcome fails instead of removing the url
     * without its result.
     *
     * On tables without transactions (MyISAM) the same statements run in the same order without
     * atomicity, as check, save and remove ran before: START TRANSACTION, COMMIT and ROLLBACK are
     * accepted and do nothing there. A row a stopped process left marked is put back like any
     * other foreign claim.
     * @param CrawlUrl $crawlUrl
     * @param callable $record
     */
    public function recordOutcome($crawlUrl, $record): bool
    {
        // Adding the columns is DDL, which would commit an open transaction: before it starts.
        $this->ensureClaimColumns();
        if ($this->wpdb->query('START TRANSACTION') === \false) {
            throw new RuntimeException(
                "Unable to record the outcome of crawl url '{$crawlUrl->url()}': {$this->wpdb->last_error}"
            );
        }

        try {
            $marked = $this->wpdb->query(
                $this->wpdb->prepare("UPDATE {$this->tableName} SET claim = %s WHERE uuid = UNHEX(REPLACE(%s, '-', '')) AND claim = %s", $this->recordingToken, $crawlUrl->id(), $this->claimToken)
            );
            if ($marked === \false) {
                throw new RuntimeException(
                    "Unable to check crawl queue claim of '{$crawlUrl->url()}': {$this->wpdb->last_error}"
                );
            }
            if ((int) $marked !== 1) {
                if ($this->wpdb->query('ROLLBACK') === \false) {
                    throw new RuntimeException(
                        "Unable to end the transaction for crawl url '{$crawlUrl->url()}': {$this->wpdb->last_error}"
                    );
                }

                return \false;
            }
            $record();
            $removed = $this->wpdb->query(
                $this->wpdb->prepare("DELETE FROM {$this->tableName} WHERE uuid = UNHEX(REPLACE(%s, '-', '')) AND claim = %s", $crawlUrl->id(), $this->recordingToken)
            );
            if ($removed === \false) {
                throw new RuntimeException(
                    "Unable to remove crawl url '{$crawlUrl->url()}': {$this->wpdb->last_error}"
                );
            }
            if ((int) $removed !== 1) {
                throw new RuntimeException(
                    "The outcome of crawl url '{$crawlUrl->url()}' was not recorded: the database ended the transaction early"
                );
            }
            if ($this->wpdb->query('COMMIT') === \false) {
                throw new RuntimeException(
                    "Unable to record the outcome of crawl url '{$crawlUrl->url()}': {$this->wpdb->last_error}"
                );
            }
        } catch (Throwable $exception) {
            // Whatever failed is reported, not a failing rollback; the server rolls back an open
            // transaction when the connection closes anyway.
            $this->wpdb->query('ROLLBACK');

            throw $exception;
        }

        return \true;
    }

    /**
     * On the first call per instance, so once per process, puts back every claim another
     * instance made and counts it. The full rows are read because the urls are reported by
     * address; this runs once per process, and a stopped process leaves at most one batch of
     * claims, so each is put back by its own statement.
     * @param int $maxRecoveries
     */
    public function recoverClaims($maxRecoveries): array
    {
        if ($this->claimsRecovered) {
            return [[], []];
        }
        $this->ensureClaimColumns();
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "SELECT * FROM {$this->tableName} WHERE claim IS NOT NULL AND claim <> %s ORDER BY priority DESC, id ASC",
                $this->claimToken
            ),
            \ARRAY_A
        );
        if (!is_array($rows) || $this->wpdb->last_error !== '') {
            throw new RuntimeException("Unable to recover crawl queue claims: {$this->wpdb->last_error}");
        }
        $putBack = [];
        $givenUp = [];
        foreach ($rows as $row) {
            $crawlUrl = $this->rowToCrawlUrl($row);
            if ((int) $row['attempts'] + 1 >= $maxRecoveries) {
                $givenUp[] = $crawlUrl;

                continue;
            }
            // Only the claim that was read is put back: a row another process recovered or
            // claimed in the meantime is left to that process.
            $result = $this->wpdb->query(
                $this->wpdb->prepare("UPDATE {$this->tableName} SET claim = NULL, attempts = attempts + 1\n                    WHERE uuid = UNHEX(REPLACE(%s, '-', '')) AND claim = %s AND attempts = %d", $crawlUrl->id(), $row['claim'], (int) $row['attempts'])
            );
            if ($result === \false) {
                throw new RuntimeException("Unable to recover crawl queue claims: {$this->wpdb->last_error}");
            }
            if ((int) $result === 1) {
                $putBack[] = $crawlUrl;
            }
        }
        $this->claimsRecovered = \true;

        return [$putBack, $givenUp];
    }

    public function hasUnclaimed(): bool
    {
        $this->ensureClaimColumns();
        $value = $this->wpdb->get_var("SELECT 1 FROM {$this->tableName} WHERE claim IS NULL LIMIT 1");
        if ($value === null && $this->wpdb->last_error !== '') {
            throw new RuntimeException("Unable to check crawl queue: {$this->wpdb->last_error}");
        }

        return $value !== null;
    }

    /**
     * Includes claimed urls. A failed check throws instead of reading as an empty queue: the
     * crawl and "Finishing crawler" decide on it whether the crawl is done.
     */
    public function isEmpty(): bool
    {
        $value = $this->wpdb->get_var("SELECT 1 FROM {$this->tableName} LIMIT 1");
        if ($value === null && $this->wpdb->last_error !== '') {
            throw new RuntimeException("Unable to check crawl queue: {$this->wpdb->last_error}");
        }

        return $value === null;
    }

    /**
     * Up to $limit queued urls (claimed or not), oldest first, to name in a message.
     *
     * @return string[]
     * @param int $limit
     */
    public function sampleUrls($limit): array
    {
        $urls = $this->wpdb->get_col(
            $this->wpdb->prepare("SELECT url FROM {$this->tableName} ORDER BY id LIMIT %d", $limit)
        );

        return is_array($urls) ? array_map('strval', $urls) : [];
    }

    /**
     * Adds the claim columns when they are missing, once per instance: on a site whose admin
     * migration has not run (WP-CLI does not migrate) or failed.
     */
    private function ensureClaimColumns(): void
    {
        if ($this->claimColumnsChecked) {
            return;
        }
        if (!$this->hasClaimColumns()) {
            try {
                $migration = require self::CLAIMS_MIGRATION;
                if (!$migration instanceof MigrationInterface) {
                    throw new RuntimeException('the migration that adds the claim columns could not be loaded');
                }
                $migration->up($this->wpdb);
            } catch (Throwable $exception) {
                // Another process may have added them in the meantime.
                if (!$this->hasClaimColumns()) {
                    // Not chained to $exception: a failure is shown by its first exception, which
                    // would then be the database error instead of this advice (it quotes it).
                    throw new RuntimeException(sprintf(
                        'The Staatic database could not be upgraded for this version (%s). Open the WordPress admin or run "wp staatic migration run", then start the publication again.',
                        $exception->getMessage()
                    ));
                }
            }
            $this->logger->info('Added the claim columns to the crawl queue table');
        }
        $this->claimColumnsChecked = \true;
    }

    /**
     * The migration adds both columns in one statement, so the first one stands for both.
     */
    private function hasClaimColumns(): bool
    {
        $columns = $this->wpdb->get_results(
            $this->wpdb->prepare("SHOW COLUMNS FROM {$this->tableName} LIKE %s", 'claim')
        );

        return is_array($columns) && $columns !== [];
    }

    /**
     * One UNHEX(REPLACE(%s, '-', '')) placeholder per id: the uuid column is binary(16), and a
     * plain %s compares the 36-char string against it and matches nothing.
     *
     * @param string[] $ids
     */
    private function uuidPlaceholders(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), "UNHEX(REPLACE(%s, '-', ''))"));
    }

    private function rowToCrawlUrl(array $row): CrawlUrl
    {
        return new CrawlUrl((string) Uuid::fromBytes($row['uuid']), new Uri($row['url']), new Uri(
            $row['origin_url']
        ), $row['found_on_url'] ? new Uri(
            $row['found_on_url']
        ) : null, (int) $row['depth_level'], (int) $row['redirect_level'], $row['tags'] ? explode(
            ',',
            $row['tags']
        ) : [], new Uri(
            $row['transformed_url']
        ), new Uri(
            $row['normalized_url']
        ));
    }

    /**
     * Includes claimed urls: a crawl is finished only when nothing is queued or claimed. A
     * failed count throws instead of reading as an empty queue.
     */
    public function count(): int
    {
        $value = $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->tableName}");
        if ($value === null) {
            throw new RuntimeException("Unable to count crawl queue: {$this->wpdb->last_error}");
        }

        return (int) $value;
    }
}
