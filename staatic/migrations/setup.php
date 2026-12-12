<?php

declare(strict_types=1);

namespace Staatic\Vendor;

use wpdb;
use Staatic\WordPress\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    /**
     * @param wpdb $wpdb
     */
    public function up($wpdb): void
    {
        // Tables
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_builds (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                entry_url varchar(2083) NOT NULL,\n                destination_url varchar(2083) NOT NULL,\n                parent_uuid binary(16),\n                date_created datetime NOT NULL,\n                date_crawl_started datetime,\n                date_crawl_finished datetime,\n                num_urls_crawlable int(11),\n                num_urls_crawled int(11),\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_crawl_queue (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                url varchar(2083) NOT NULL,\n                origin_url varchar(2083) NOT NULL,\n                transformed_url varchar(2083) NOT NULL,\n                normalized_url varchar(2083) NOT NULL,\n                found_on_url varchar(2083),\n                depth_level smallint(5) unsigned NOT NULL,\n                redirect_level smallint(5) unsigned NOT NULL,\n                tags varchar(255) NOT NULL,\n                priority smallint(5) unsigned NOT NULL,\n                claim char(32) NULL DEFAULT NULL,\n                attempts tinyint unsigned NOT NULL DEFAULT 0,\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid),\n                KEY priority (priority DESC, id)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_deployments (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                build_uuid binary(16) NOT NULL,\n                date_created datetime NOT NULL,\n                date_started datetime,\n                date_finished datetime,\n                num_results_total int(11),\n                num_results_deployable int(11),\n                num_results_deployed int(11),\n                metadata mediumtext,\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_known_urls (\n                hash varchar(32) NOT NULL,\n                crawlable tinyint(1) NOT NULL DEFAULT 1,\n                PRIMARY KEY  (hash)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_log_entries (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                log_date datetime NOT NULL,\n                log_level varchar(40) NOT NULL,\n                message text NOT NULL,\n                context text,\n                publication_uuid binary(16),\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid),\n                KEY publication_uuid (publication_uuid),\n                KEY log_date (log_date)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        // `unsigned` is deliberately lower case here. dbDelta compares the declared column type
        // against SHOW COLUMNS with a case-sensitive comparison, and the server always reports
        // the attribute lower case, so a declared `UNSIGNED` never matches and dbDelta re-issues
        // `ALTER TABLE ... CHANGE COLUMN` on every run. Predates 1.13.0; fixed here alongside the
        // uploads index so the whole schema is dbDelta-stable.
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_publications (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                date_created datetime NOT NULL,\n                build_uuid binary(16) NOT NULL,\n                deployment_uuid binary(16) NOT NULL,\n                is_preview tinyint(1) unsigned NOT NULL DEFAULT 0,\n                user_id bigint(20) unsigned,\n                metadata mediumtext NOT NULL,\n                status varchar(40) NOT NULL,\n                date_finished datetime,\n                current_task varchar(255),\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_results (\n                id bigint(20) unsigned NOT NULL auto_increment,\n                uuid binary(16) NOT NULL,\n                build_uuid binary(16) NOT NULL,\n                url varchar(2083) NOT NULL,\n                url_hash varchar(32) NOT NULL,\n                status_code smallint(3) NOT NULL,\n                md5 varchar(32),\n                sha1 varchar(40),\n                size int(11),\n                mime_type tinytext,\n                charset tinytext,\n                redirect_url varchar(2083),\n                original_url varchar(2083),\n                original_found_on_url varchar(2083),\n                date_created datetime NOT NULL,\n                PRIMARY KEY  (id),\n                UNIQUE KEY uuid (uuid),\n                KEY build_uuid (build_uuid),\n                KEY build_url (build_uuid, url(187)),\n                KEY sha1 (sha1)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        $this->query(
            $wpdb,
            "\n            CREATE TABLE IF NOT EXISTS {$wpdb->prefix}staatic_results_deployment (\n                result_uuid binary(16) NOT NULL,\n                deployment_uuid binary(16) NOT NULL,\n                date_created datetime NOT NULL,\n                date_deployed datetime,\n                PRIMARY KEY  (deployment_uuid, result_uuid)\n            ) {$wpdb->get_charset_collate()};\n        "
        );
        // Capabilities
        $this->addCapabilityToRole('administrator', 'staatic_manage_settings');
        $this->addCapabilityToRole('administrator', 'staatic_publish_subset');
        $this->addCapabilityToRole('administrator', 'staatic_publish');
        $this->addCapabilityToRole('editor', 'staatic_publish');
    }

    /**
     * @param wpdb $wpdb
     */
    public function down($wpdb): void
    {
        // Capabilities
        $this->removeCapabilityFromRole('administrator', 'staatic_manage_settings');
        $this->removeCapabilityFromRole('administrator', 'staatic_publish_subset');
        $this->removeCapabilityFromRole('administrator', 'staatic_publish');
        $this->removeCapabilityFromRole('editor', 'staatic_publish');
        // Tables
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_builds");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_crawl_queue");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_deployments");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_known_urls");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_results");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_results_deployment");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_log_entries");
        $this->query($wpdb, "DROP TABLE IF EXISTS {$wpdb->prefix}staatic_publications");
        // Options
        $this->query($wpdb, "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'staatic_%_publication_id'");
    }
};
