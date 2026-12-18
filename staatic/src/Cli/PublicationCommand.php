<?php

declare(strict_types=1);

namespace Staatic\WordPress\Cli;

use Staatic\WordPress\Publication\PublicationRepository;
use WP_CLI;
use WP_CLI\Formatter;
use function WP_CLI\Utils\format_items;

final class PublicationCommand
{
    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    /**
     * @var PublicationLookup
     */
    private $publicationLookup;

    public function __construct(PublicationRepository $publicationRepository, PublicationLookup $publicationLookup)
    {
        $this->publicationRepository = $publicationRepository;
        $this->publicationLookup = $publicationLookup;
    }

    /**
     * Lists publications, newest first.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only publications with this status.
     * ---
     * options:
     *   - pending
     *   - in_progress
     *   - finished
     *   - canceled
     *   - failed
     * ---
     *
     * [--limit=<limit>]
     * : The maximum number of publications.
     * ---
     * default: 20
     * ---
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
     *     wp staatic publication list --status=finished --format=json
     *
     * @when after_wp_load
     */
    public function list($args, $assoc_args): void
    {
        $publications = $this->publicationRepository->findWhereMatching(
            $assoc_args['status'] ?? null,
            null,
            (int) $assoc_args['limit'],
            0,
            'date_created',
            'desc'
        );
        format_items(
            $assoc_args['format'],
            array_map([$this->publicationLookup, 'row'], $publications),
            ['id', 'status', 'type', 'preview', 'publisher', 'date_created', 'date_finished', 'current_task']
        );
    }

    /**
     * Shows a publication.
     *
     * ## OPTIONS
     *
     * <id>
     * : Id of the publication, or "latest" for the live publication.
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
     *     wp staatic publication get latest --format=json
     *
     * @when after_wp_load
     */
    public function get($args, $assoc_args): void
    {
        if (!$publication = $this->publicationLookup->find($args[0])) {
            WP_CLI::error(sprintf(
                /* translators: 1: Publication identifier. */
                __('Unable to find publication "%1$s"', 'staatic'),
                $args[0]
            ));
        }
        $row = $this->publicationLookup->row($publication);
        (new Formatter($assoc_args, array_keys($row)))->display_item($row);
    }
}
