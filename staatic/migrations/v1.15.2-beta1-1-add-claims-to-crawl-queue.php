<?php

declare(strict_types=1);

namespace Staatic\Vendor;

use wpdb;
use Staatic\WordPress\Migrations\AbstractMigration;

/**
 * A crawl process claims the queue rows it takes instead of deleting them, and deletes a row
 * once the outcome of its request was recorded. The next process puts back the claims of a
 * process that stopped, so a url whose request was in flight is crawled again instead of lost;
 * attempts counts how often that happened to the url.
 *
 * Also run by Bridge\CrawlQueue itself when the columns are missing (WP-CLI does not migrate), so
 * up() only adds what is not there yet. Rows present during an upgrade become unclaimed with
 * attempts 0.
 */
return new class extends AbstractMigration {
    /** @var array<string, string> */
    private const COLUMNS = [
        'claim' => 'char(32) NULL DEFAULT NULL',
        'attempts' => 'tinyint unsigned NOT NULL DEFAULT 0'
    ];

    /**
     * @param wpdb $wpdb
     */
    public function up($wpdb): void
    {
        $tableName = "{$wpdb->prefix}staatic_crawl_queue";
        $alter = $this->alterStatement($wpdb, $tableName);
        if ($alter === null) {
            return;
        }
        // Without a table copy and without blocking writes where the server can; a server that
        // refuses that algorithm gets the plain statement.
        $suppressErrors = $wpdb->suppress_errors(\true);
        $result = $wpdb->query("{$alter}, ALGORITHM=INPLACE, LOCK=NONE");
        $wpdb->suppress_errors($suppressErrors);
        if ($result !== \false) {
            return;
        }
        // It also fails when a crawl added the columns in the meantime, so look again.
        $alter = $this->alterStatement($wpdb, $tableName);
        if ($alter !== null) {
            $this->query($wpdb, $alter);
        }
    }

    private function alterStatement(wpdb $wpdb, string $tableName): ?string
    {
        $additions = [];
        foreach (self::COLUMNS as $column => $definition) {
            if (!$this->columnExists($wpdb, $tableName, $column)) {
                $additions[] = "ADD COLUMN {$column} {$definition}";
            }
        }

        return $additions === [] ? null : "ALTER TABLE {$tableName} " . \implode(', ', $additions);
    }

    /**
     * @param wpdb $wpdb
     */
    public function down($wpdb): void
    {
        $tableName = "{$wpdb->prefix}staatic_crawl_queue";
        $drops = [];
        foreach (\array_keys(self::COLUMNS) as $column) {
            if ($this->columnExists($wpdb, $tableName, $column)) {
                $drops[] = "DROP COLUMN {$column}";
            }
        }
        if ($drops === []) {
            return;
        }
        $this->query($wpdb, "ALTER TABLE {$tableName} " . \implode(', ', $drops));
    }

    private function columnExists(wpdb $wpdb, string $tableName, string $column): bool
    {
        $rows = $wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM {$tableName} LIKE %s", $column));

        return \is_array($rows) && $rows !== [];
    }
};
