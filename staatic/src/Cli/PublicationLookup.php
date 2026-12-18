<?php

declare(strict_types=1);

namespace Staatic\WordPress\Cli;

use Staatic\WordPress\Publication\Publication;
use Staatic\WordPress\Publication\PublicationRepository;

final class PublicationLookup
{
    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    public function __construct(PublicationRepository $publicationRepository)
    {
        $this->publicationRepository = $publicationRepository;
    }

    public function find(string $id): ?Publication
    {
        return $this->publicationRepository->find(
            $id === 'latest' ? (string) get_option('staatic_active_publication_id') : $id
        );
    }

    public function row(Publication $publication): array
    {
        return [
            'id' => $publication->id(),
            'status' => $publication->status()->status(),
            'type' => $publication->type()->type(),
            'preview' => $publication->isPreview() ? 'yes' : 'no',
            'publisher' => ($nullsafeVariable1 = $publication->publisher()) ? $nullsafeVariable1->display_name : null,
            'build_id' => $publication->build()->id(),
            'deployment_id' => $publication->deployment()->id(),
            'date_created' => $publication->dateCreated()->format('Y-m-d H:i:s'),
            'date_finished' => ($nullsafeVariable2 = $publication->dateFinished()) ? $nullsafeVariable2->format(
                'Y-m-d H:i:s'
            ) : null,
            'current_task' => $publication->currentTask(),
            'urls_crawled' => $publication->build()->numUrlsCrawled(),
            'results_deployed' => $publication->deployment()->numResultsDeployed()
        ];
    }
}
