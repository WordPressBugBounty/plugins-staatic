<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication\Task;

use Staatic\Vendor\Psr\Log\LoggerInterface;
use RuntimeException;
use Staatic\WordPress\Bridge\CrawlQueue;
use Staatic\WordPress\Bridge\ResultRepository;
use Staatic\WordPress\Factory\StaticGeneratorFactory;
use Staatic\WordPress\Publication\Publication;

final class FinishCrawlerTask implements TaskInterface
{
    /**
     * @var StaticGeneratorFactory
     */
    private $factory;

    /**
     * @var CrawlQueue
     */
    private $crawlQueue;

    /**
     * @var ResultRepository
     */
    private $resultRepository;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * How many urls a message names before it says "and N more".
     *
     * @var int
     */
    private const MAX_URLS_NAMED = 5;

    public function __construct(
        StaticGeneratorFactory $factory,
        CrawlQueue $crawlQueue,
        ResultRepository $resultRepository,
        LoggerInterface $logger
    )
    {
        $this->factory = $factory;
        $this->crawlQueue = $crawlQueue;
        $this->resultRepository = $resultRepository;
        $this->logger = $logger;
    }

    public static function name(): string
    {
        return 'finish_crawler';
    }

    public function description(): string
    {
        return __('Finishing crawler', 'staatic');
    }

    /**
     * @param Publication $publication
     */
    public function supports($publication): bool
    {
        if ($publication->metadataByKey('sourcePublicationId')) {
            // Skip in case an existing publication was this publication's source.
            return \false;
        }

        return \true;
    }

    /**
     * @param Publication $publication
     * @param bool $limitedResources
     */
    public function execute($publication, $limitedResources): bool
    {
        $this->assertNothingIsQueued();
        $this->deleteDuplicateResults($publication);
        $staticGenerator = ($this->factory)($publication, $limitedResources);
        $staticGenerator->finish($publication->build());

        return \true;
    }

    /**
     * A crawl is finished only when no url is queued or claimed. If any is left, the publication
     * stops here: a deployment that keeps the destination in sync would remove those pages.
     */
    private function assertNothingIsQueued(): void
    {
        if ($this->crawlQueue->isEmpty()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Crawling ended while %d URL(s) were still queued, for example: %s. The publication was stopped so that the deployment does not remove these pages from the destination. Start the publication again.',
            count($this->crawlQueue),
            implode(', ', $this->crawlQueue->sampleUrls(self::MAX_URLS_NAMED))
        ));
    }

    /**
     * A url crawled twice after a crawl process stopped keeps only its newest result, before the
     * build is finished (and a selective publication merges its parent's results).
     */
    private function deleteDuplicateResults(Publication $publication): void
    {
        $deletedUrls = $this->resultRepository->deleteDuplicatesInBuild($publication->build()->id());
        if ($deletedUrls === []) {
            return;
        }
        $urls = array_values(array_unique($deletedUrls));
        $named = implode(', ', array_slice($urls, 0, self::MAX_URLS_NAMED));
        if (count($urls) > self::MAX_URLS_NAMED) {
            $named .= sprintf(' and %d more', count($urls) - self::MAX_URLS_NAMED);
        }
        $this->logger->notice(
            sprintf('Removed %d older result(s) of URL(s) that were crawled twice after a crawl process stopped: %s', count(
                $deletedUrls
            ), $named)
        );
    }
}
