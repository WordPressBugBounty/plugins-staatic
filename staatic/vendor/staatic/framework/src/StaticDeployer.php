<?php

namespace Staatic\Framework;

use Generator;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\LoggerInterface;
use Staatic\Vendor\Psr\Log\NullLogger;
use Staatic\Framework\ResultRepository\ResultRepositoryInterface;
use Staatic\Framework\DeploymentRepository\DeploymentRepositoryInterface;
use Staatic\Framework\DeployStrategy\ConfirmingDeployStrategyInterface;
use Staatic\Framework\DeployStrategy\DeployStrategyInterface;
use Staatic\Framework\DeployStrategy\ResumableDeployStrategyInterface;
class StaticDeployer implements LoggerAwareInterface
{
    /**
     * @var DeploymentRepositoryInterface
     */
    private $deploymentRepository;
    /**
     * @var ResultRepositoryInterface
     */
    private $resultRepository;
    /**
     * @var DeployStrategyInterface
     */
    private $deployStrategy;
    use LoggerAwareTrait;
    private const STATS_UPDATE_FREQUENCY = 12;
    /**
     * @var int|null
     */
    private $numResultsLimit;
    /**
     * @var int|null
     */
    private $numResultsDeployed;
    /**
     * @var int|null
     */
    private $numResultsDeployedNow;
    public function __construct(DeploymentRepositoryInterface $deploymentRepository, ResultRepositoryInterface $resultRepository, DeployStrategyInterface $deployStrategy, ?LoggerInterface $logger = null)
    {
        $this->deploymentRepository = $deploymentRepository;
        $this->resultRepository = $resultRepository;
        $this->deployStrategy = $deployStrategy;
        $this->logger = $logger ?: new NullLogger();
    }
    /**
     * @param Deployment $deployment
     */
    public function initiateDeployment($deployment): bool
    {
        $this->logger->notice('Initiating deployment', ['deploymentId' => $deployment->id()]);
        $this->resultRepository->scheduleForDeployment($deployment->buildId(), $deployment->id());
        if ($this->deployStrategy instanceof ResumableDeployStrategyInterface) {
            $isFinished = $this->deployStrategy->initiateResumable($deployment, function (array $deploymentMetadata) use ($deployment): void {
                $deployment->initiationStarted($deploymentMetadata);
                $this->deploymentRepository->update($deployment);
            });
            if (!$isFinished) {
                return \false;
            }
            $deploymentMetadata = $deployment->metadata();
        } else {
            $deploymentMetadata = $this->deployStrategy->initiate($deployment);
        }
        $numResultsTotal = $this->resultRepository->countByBuildId($deployment->buildId());
        $numResultsDeployable = $this->resultRepository->countByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        $deployment->deployStarted($numResultsTotal, $numResultsDeployable, $deploymentMetadata);
        $this->deploymentRepository->update($deployment);
        $this->logger->notice("Deployment initiated ({$numResultsTotal} results total, {$numResultsDeployable} results deployable)", ['deploymentId' => $deployment->id()]);
        return \true;
    }
    /**
     * @param Deployment $deployment
     * @param int|null $numResultsLimit
     */
    public function processResults($deployment, $numResultsLimit = null): bool
    {
        $this->logger->info('Processing results', ['deploymentId' => $deployment->id()]);
        $this->numResultsLimit = $numResultsLimit;
        $this->numResultsDeployed = $deployment->numResultsDeployed();
        $this->numResultsDeployedNow = 0;
        $results = $this->resultsPendingDeployment($deployment->buildId(), $deployment);
        $this->deployStrategy->processResults($deployment, $results);
        $numPending = $this->resultRepository->countByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        $this->numResultsDeployed = max(0, $deployment->numResultsDeployable() - $numPending);
        $this->updateDeployStats($deployment, $this->numResultsDeployed);
        $this->logger->info("Finished processing {$this->numResultsDeployed} results", ['deploymentId' => $deployment->id()]);
        return $numPending === 0;
    }
    private function updateDeployStats(Deployment $deployment, int $numResultsDeployed): void
    {
        $deployment->deployedResults($numResultsDeployed);
        $this->deploymentRepository->update($deployment);
    }
    private function resultsPendingDeployment(string $buildId, Deployment $deployment): Generator
    {
        $confirming = $this->deployStrategy instanceof ConfirmingDeployStrategyInterface;
        foreach ($this->resultRepository->findByBuildIdPendingDeployment($buildId, $deployment->id()) as $result) {
            yield $result;
            if (!$confirming) {
                if (++$this->numResultsDeployed % self::STATS_UPDATE_FREQUENCY === 0) {
                    $this->updateDeployStats($deployment, $this->numResultsDeployed);
                }
                $this->resultRepository->markDeployed($result, $deployment->id());
            }
            if ($this->numResultsLimit !== null && ++$this->numResultsDeployedNow >= $this->numResultsLimit) {
                break;
            }
        }
    }
    /**
     * @param Deployment $deployment
     */
    public function finishDeployment($deployment): bool
    {
        $this->logger->info('Waiting for deployment to finish', ['deploymentId' => $deployment->id()]);
        $metadataBefore = $deployment->metadata();
        $isFinished = $this->deployStrategy->finish($deployment);
        if ($isFinished) {
            $deployment->deployFinished();
            $this->deploymentRepository->update($deployment);
            $this->logger->notice('Finished deployment', ['deploymentId' => $deployment->id()]);
        } elseif ($deployment->metadata() !== $metadataBefore) {
            $this->deploymentRepository->update($deployment);
        }
        return $isFinished;
    }
}
