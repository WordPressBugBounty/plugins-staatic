<?php

declare(strict_types=1);

namespace Staatic\WordPress\Service;

use DateTime;
use DateTimeInterface;
use Staatic\Vendor\Psr\Log\LoggerInterface;
use RuntimeException;
use Staatic\Framework\DeployStrategy\RedirectFiles;
use Staatic\Framework\ResourceRepository\ResourceRepositoryInterface;
use Staatic\Framework\Result;
use Staatic\Framework\Util\PathHelper;
use Staatic\Framework\Util\UnsafePathException;
use Staatic\WordPress\Bridge\ResultRepository;
use Staatic\WordPress\Publication\Publication;
use Staatic\WordPress\Publication\PublicationRepository;
use Staatic\WordPress\Util\HttpUtil;
use Staatic\Vendor\ZipStream\ZipStream;
use Staatic\Vendor\ZipStream\Option\Archive as ArchiveOptions;
use Staatic\Vendor\ZipStream\Option\File as FileOptions;

final class PublicationArchiver
{
    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    /**
     * @var ResultRepository
     */
    private $resultRepository;

    /**
     * @var ResourceRepositoryInterface
     */
    private $resourceRepository;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        PublicationRepository $publicationRepository,
        ResultRepository $resultRepository,
        ResourceRepositoryInterface $resourceRepository,
        LoggerInterface $logger
    )
    {
        $this->publicationRepository = $publicationRepository;
        $this->resultRepository = $resultRepository;
        $this->resourceRepository = $resourceRepository;
        $this->logger = $logger;
    }

    public function __invoke(string $publicationId): void
    {
        if (!$publication = $this->publicationRepository->find($publicationId)) {
            throw new RuntimeException('Unable to find publication.');
        }
        $fileName = sprintf('publication-%s.zip', substr($publication->id(), -6));
        $options = new ArchiveOptions();
        $options->setComment(sprintf('Generated on %s by %s', (new DateTime())->format('c'), HttpUtil::userAgent()));
        $options->setSendHttpHeaders(\true);
        $this->writeArchive(
            $publication,
            $this->resultRepository->findByBuildId($publication->build()->id()),
            new ZipStream($fileName, $options)
        );
        die;
    }

    /**
     * Adds a file for each result to the archive and finishes it. A result whose path cannot
     * name a file (see PathHelper::isDeployablePath()) is left out, with a warning in the
     * publication's log, and so is a redirect that RedirectFiles leaves out.
     *
     * @param iterable<Result> $results
     */
    public function writeArchive(Publication $publication, iterable $results, ZipStream $zipStream): void
    {
        $redirectFiles = new RedirectFiles();
        foreach ($results as $result) {
            if ($redirectFiles->leavesOut($result)) {
                continue;
            }

            try {
                $filePath = $this->determineFilePath(
                    $result->url()->getPath(),
                    $publication->build()->destinationUrl()->getPath()
                );
            } catch (UnsafePathException $e) {
                $this->logger->warning(
                    "Left '{$result->url()}' out of the ZIP file: its path contains a \".\" or \"..\" segment, a backslash or a control character",
                    [
                    'publicationId' => $publication->id()
                ]
                );

                continue;
            }
            $resource = $this->resourceRepository->find($result->sha1());
            $fileOptions = new FileOptions();
            $fileOptions->setTime($this->toDateTime($result->dateCreated()));
            $zipStream->addFileFromPsr7Stream($filePath, $resource->content(), $fileOptions);
        }
        $redirectFiles->log($this->logger, [
            'publicationId' => $publication->id()
        ]);
        $zipStream->finish();
    }

    private function determineFilePath(string $uriPath, string $basePath): string
    {
        $path = $uriPath;
        if ($basePath && $basePath !== '/' && strncmp($uriPath, $basePath, strlen($basePath)) === 0) {
            $path = mb_substr($path, mb_strlen(rtrim($basePath, '/')));
        }

        return PathHelper::determineFilePath($path);
    }

    private function toDateTime(DateTimeInterface $date): DateTime
    {
        return (new DateTime())->setTimestamp($date->getTimestamp());
    }
}
