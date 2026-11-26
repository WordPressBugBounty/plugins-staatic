<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Deployer\S3Deployer;

use Staatic\Framework\DeployStrategy\AwsDeployStrategy;
use Staatic\Framework\DeployStrategy\DeployStrategyInterface;
use Staatic\Framework\ResourceRepository\ResourceRepositoryInterface;
use Staatic\Framework\ResultRepository\ResultRepositoryInterface;
use Staatic\WordPress\Factory\HttpClientFactory;
use Staatic\WordPress\Publication\Publication;

final class AwsDeployStrategyFactory
{
    /**
     * @var ResultRepositoryInterface
     */
    private $resultRepository;

    /**
     * @var ResourceRepositoryInterface
     */
    private $resourceRepository;

    /**
     * @var HttpClientFactory
     */
    private $httpClientFactory;

    public function __construct(
        ResultRepositoryInterface $resultRepository,
        ResourceRepositoryInterface $resourceRepository,
        HttpClientFactory $httpClientFactory
    )
    {
        $this->resultRepository = $resultRepository;
        $this->resourceRepository = $resourceRepository;
        $this->httpClientFactory = $httpClientFactory;
    }

    public function __invoke(Publication $publication): DeployStrategyInterface
    {
        return new AwsDeployStrategy(
            $this->resultRepository,
            $this->resourceRepository,
            $this->httpClientFactory->createSymfonyClient(),
            $this->options(
            $publication
        )
        );
    }

    private function options(Publication $publication): array
    {
        $bucketPrefix = get_option('staatic_aws_s3_prefix') ?: null;
        $retainPaths = RetainPaths::resolve(get_option('staatic_aws_retain_paths') ?: null, $bucketPrefix);
        $retainPaths = apply_filters('staatic_aws_retain_paths', $retainPaths);
        $basePath = $publication->build()->destinationUrl()->getPath();
        /**
         * Filters the path that Amazon CloudFront invalidation paths start with.
         *
         * Defaults to the path of the destination URL, where the site is served
         * on the CloudFront distribution in most setups. Return an empty string
         * when something in front of CloudFront removes that path before the
         * request reaches the distribution.
         *
         * @since 1.15.2
         *
         * @param string      $invalidationBasePath The path invalidation paths start with.
         * @param Publication $publication          The publication being deployed.
         */
        $invalidationBasePath = apply_filters('staatic_aws_cloudfront_invalidation_base_path', $basePath, $publication);

        return [
            'basePath' => $basePath,
            'endpoint' => get_option('staatic_aws_endpoint') ?: null,
            'region' => get_option('staatic_aws_s3_region') ?: 'us-east-1',
            'concurrency' => get_option('staatic_http_concurrency'),
            'profile' => get_option('staatic_aws_auth_profile') ?: null,
            'accessKeyId' => get_option('staatic_aws_auth_access_key_id') ?: null,
            'secretAccessKey' => get_option('staatic_aws_auth_secret_access_key') ?: null,
            'bucket' => get_option('staatic_aws_s3_bucket'),
            'prefix' => $bucketPrefix,
            'objectAcl' => get_option('staatic_aws_s3_object_acl') ?: null,
            'retainPaths' => $retainPaths,
            'distributionId' => get_option('staatic_aws_cloudfront_distribution_id') ?: null,
            'maxInvalidationPaths' => get_option('staatic_aws_cloudfront_max_invalidation_paths') ?: null,
            'invalidateEverythingPath' => get_option('staatic_aws_cloudfront_invalidate_everything_path') ?: null,
            'invalidationBasePath' => $invalidationBasePath
        ];
    }
}
