<?php

declare(strict_types=1);

namespace Staatic\WordPress\Cli;

use Staatic\WordPress\Migrations\MigrationCoordinatorFactory;
use Staatic\WordPress\Publication\PublicationRepository;
use WP_CLI\Formatter;

final class StatusCommand
{
    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    /**
     * @var MigrationCoordinatorFactory
     */
    private $coordinatorFactory;

    public function __construct(
        PublicationRepository $publicationRepository,
        MigrationCoordinatorFactory $coordinatorFactory
    )
    {
        $this->publicationRepository = $publicationRepository;
        $this->coordinatorFactory = $coordinatorFactory;
    }

    /**
     * Shows the plugin and database versions, the publication in progress and the active publications.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Render output in a particular format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     wp staatic status --format=json
     *
     * @when after_wp_load
     */
    public function __invoke($args, $assoc_args): void
    {
        $item = [
            'plugin_version' => \STAATIC_VERSION
        ];
        foreach ($this->coordinatorFactory->namespaces() as $namespace) {
            $item["{$namespace}_database_version"] = ($this->coordinatorFactory)($namespace)->status('version');
        }
        $currentId = get_option('staatic_current_publication_id') ?: null;
        $current = $currentId ? $this->publicationRepository->find($currentId) : null;
        $item += [
            'current_publication' => $currentId,
            'current_publication_status' => $current ? $current->status()->status() : null,
            'current_publication_since' => $current ? $current->dateCreated()->format('Y-m-d H:i:s') : null,
            'active_publication' => get_option('staatic_active_publication_id') ?: null,
            'active_preview_publication' => get_option('staatic_active_preview_publication_id') ?: null,
            'deployment_method' => get_option('staatic_deployment_method') ?: null
        ];
        (new Formatter($assoc_args, array_keys($item)))->display_item($item);
    }
}
