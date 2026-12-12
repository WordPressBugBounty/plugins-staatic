<?php

namespace Staatic\Framework\DeployStrategy;

use Staatic\Vendor\AsyncAws\Core\Result as AwsResult;
use Staatic\Vendor\AsyncAws\CloudFront\CloudFrontClient;
use Staatic\Vendor\AsyncAws\Core\Exception\Exception as AwsException;
use Staatic\Vendor\AsyncAws\Core\Exception\Http\HttpException;
use Staatic\Vendor\AsyncAws\S3\Result\PutObjectOutput;
use Staatic\Vendor\AsyncAws\S3\S3Client;
use Staatic\Vendor\GuzzleHttp\Psr7\StreamWrapper;
use InvalidArgumentException;
use Staatic\Vendor\Psr\Http\Message\UriInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use RuntimeException;
use Staatic\Vendor\Symfony\Contracts\HttpClient\HttpClientInterface;
use Staatic\Framework\Deployment;
use Staatic\Framework\Resource;
use Staatic\Framework\ResourceRepository\ResourceRepositoryInterface;
use Staatic\Framework\Result;
use Staatic\Framework\ResultRepository\ResultRepositoryInterface;
use Staatic\Framework\Util\PathHelper;
use Staatic\Framework\Util\UnsafePathException;
use Staatic\Framework\Util\StreamConverter;
final class AwsDeployStrategy implements DeployStrategyInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    private const EMPTY_MD5 = 'd41d8cd98f00b204e9800998ecf8427e';
    /**
     * @var ResultRepositoryInterface
     */
    private $resultRepository;
    /**
     * @var ResourceRepositoryInterface
     */
    private $resourceRepository;
    /**
     * @var S3Client
     */
    private $s3Client;
    /**
     * @var CloudFrontClient
     */
    private $cloudFrontClient;
    /**
     * @var HttpClientInterface
     */
    private $httpClient;
    /**
     * @var string
     */
    private $basePath = '';
    /**
     * @var string|null
     */
    private $endpoint;
    /**
     * @var string
     */
    private $region;
    /**
     * @var string|null
     */
    private $profile;
    /**
     * @var string|null
     */
    private $accessKeyId;
    /**
     * @var string|null
     */
    private $secretAccessKey;
    /**
     * @var float
     */
    private $timeout = 30;
    /**
     * @var string
     */
    private $bucket;
    /**
     * @var string
     */
    private $prefix;
    /**
     * @var string|null
     */
    private $objectAcl;
    /**
     * @var mixed[]
     */
    private $retainPaths = [];
    /**
     * @var string|null
     */
    private $distributionId;
    /**
     * @var string
     */
    private $invalidationBasePath = '';
    /**
     * @var int
     */
    private $maxInvalidationPaths = 50;
    /**
     * @var string
     */
    private $invalidateEverythingPath = '/*';
    /**
     * @var mixed[]
     */
    private $loggerContext = [];
    public function __construct(ResultRepositoryInterface $resultRepository, ResourceRepositoryInterface $resourceRepository, HttpClientInterface $httpClient, array $options = [])
    {
        $this->logger = new NullLogger();
        $this->resultRepository = $resultRepository;
        $this->resourceRepository = $resourceRepository;
        $this->httpClient = $httpClient;
        if (!empty($options['basePath'])) {
            $this->basePath = rtrim($options['basePath'], '/');
        }
        if (empty($options['region'])) {
            throw new InvalidArgumentException('Missing required option "region"');
        }
        if (empty($options['bucket'])) {
            throw new InvalidArgumentException('Missing required option "bucket"');
        }
        if (!empty($options['profile']) && !empty($options['accessKeyId']) && !empty($options['secretAccessKey'])) {
            throw new InvalidArgumentException('Option "profile" cannot be used together with option "accessKeyId"');
        }
        $this->endpoint = $options['endpoint'] ?? null;
        $this->region = $options['region'];
        $this->profile = $options['profile'] ?? null;
        $this->accessKeyId = $options['accessKeyId'] ?? null;
        $this->secretAccessKey = $options['secretAccessKey'] ?? null;
        $this->bucket = $options['bucket'];
        $this->prefix = empty($options['prefix']) ? '' : trim($options['prefix'], '/') . '/';
        $this->objectAcl = empty($options['objectAcl']) ? null : $options['objectAcl'];
        if (!empty($options['retainPaths'])) {
            $this->retainPaths = $options['retainPaths'];
        }
        $this->distributionId = $options['distributionId'] ?? null;
        $invalidationBasePath = $options['invalidationBasePath'] ?? (strncmp($this->basePath, '/', strlen('/')) === 0 ? $this->basePath : '');
        $invalidationBasePath = trim($invalidationBasePath, '/');
        $this->invalidationBasePath = $invalidationBasePath === '' ? '' : '/' . $invalidationBasePath;
        if (isset($options['maxInvalidationPaths']) && $options['maxInvalidationPaths'] !== null) {
            $this->maxInvalidationPaths = $options['maxInvalidationPaths'];
        }
        if (isset($options['invalidateEverythingPath']) && $options['invalidateEverythingPath'] !== null) {
            $this->invalidateEverythingPath = $options['invalidateEverythingPath'];
        }
        $this->s3Client = $this->createS3Client();
        $this->cloudFrontClient = $this->createCloudFrontClient();
    }
    private function createS3Client(): S3Client
    {
        $arguments = ['region' => $this->region];
        if ($this->endpoint) {
            $arguments['endpoint'] = $this->endpoint;
        }
        $arguments = $this->applyCredentials($arguments);
        return new S3Client($arguments, null, $this->httpClient);
    }
    private function createCloudFrontClient(): CloudFrontClient
    {
        $arguments = ['region' => $this->region];
        $arguments = $this->applyCredentials($arguments);
        return new CloudFrontClient($arguments, null, $this->httpClient);
    }
    private function applyCredentials(array $arguments): array
    {
        if ($this->accessKeyId && $this->secretAccessKey) {
            $arguments['accessKeyId'] = $this->accessKeyId;
            $arguments['accessKeySecret'] = $this->secretAccessKey;
        } elseif ($this->profile) {
            $arguments['profile'] = $this->profile;
        }
        return $arguments;
    }
    public function testConfiguration(): void
    {
        $bucketExists = $this->s3Client->bucketExists(['Bucket' => $this->bucket]);
        if (!$bucketExists->resolve($this->timeout)) {
            throw new RuntimeException("Unable to determine if bucket {$this->bucket} exists due to timeout.");
        }
        if (!$bucketExists->isSuccess()) {
            throw new RuntimeException("Bucket {$this->bucket} does not exist.");
        }
    }
    /**
     * @param Deployment $deployment
     */
    public function initiate($deployment): array
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $localFileHashes = [];
        $localFileResultIds = [];
        $localRedirectLocations = [];
        $results = $this->resultRepository->findByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        foreach ($results as $result) {
            try {
                $key = $this->pathToKey($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $this->logger->warning("Skipped '{$result->url()}': its path contains a \".\" or \"..\" segment, a backslash or a control character, so it is not deployed", array_merge($this->loggerContext, ['resultId' => $result->id()]));
                continue;
            }
            $localFileHashes[$key] = $result->md5();
            $localFileResultIds[$key] = $result->id();
            if ($result->redirectUrl() !== null || $result->md5() === self::EMPTY_MD5) {
                $localRedirectLocations[$key] = $this->redirectLocation($result);
            } else {
                unset($localRedirectLocations[$key]);
            }
        }
        $objects = $this->s3Client->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $this->prefix]);
        $remoteFileHashes = [];
        foreach ($objects as $object) {
            $remoteFileHashes[$object->getKey()] = trim($object->getETag(), '"');
        }
        if ($this->prefix && isset($remoteFileHashes[$this->prefix])) {
            unset($remoteFileHashes[$this->prefix]);
        }
        $diff = $this->diffDeploymentFiles($localFileHashes, $remoteFileHashes);
        $diff = $this->uploadChangedRedirects($diff, $localRedirectLocations);
        foreach ($this->retainPaths as $retainPath) {
            $diff['delete'] = array_filter($diff['delete'], function ($path) use ($retainPath) {
                return strncmp($path, $retainPath, strlen($retainPath)) !== 0;
            }, \ARRAY_FILTER_USE_KEY);
        }
        $diff['delete'] = $this->excludeBuildKeys($deployment->buildId(), $diff['delete']);
        $resultIds = [];
        foreach ($diff['keep'] as $key => $hash) {
            $resultIds[] = $localFileResultIds[$key];
            if (count($resultIds) >= 100) {
                $this->resultRepository->markManyDeployed($deployment->id(), $resultIds);
                $resultIds = [];
            }
        }
        if (count($resultIds)) {
            $this->resultRepository->markManyDeployed($deployment->id(), $resultIds);
        }
        $this->logger->info(sprintf('Deployment initiated (unmodified files: %d, modified files: "%s", removed files: "%s")', count($diff['keep']), implode('", "', array_keys($diff['upload'])), implode('", "', array_keys($diff['delete']))), $this->loggerContext);
        return ['uploadFiles' => array_keys($diff['upload']), 'deleteFiles' => array_keys($diff['delete'])];
    }
    /**
     * @param Deployment $deployment
     * @param iterable $results
     */
    public function processResults($deployment, $results): void
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->logger->info('Deploying results', $this->loggerContext);
        $awsResults = [];
        $pendingResults = [];
        foreach ($results as $result) {
            try {
                $this->pathToKey($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $this->logger->debug("Skipped result #{$result->id()}: its path cannot be deployed", array_merge($this->loggerContext, ['resultId' => $result->id()]));
                continue;
            }
            $resource = $this->resourceRepository->find($result->sha1());
            if ($resource === null) {
                throw new RuntimeException("Unable to find resource for '{$result->url()->getPath()}' with hash {$result->sha1()}: is the resource repository configured correctly?");
            }
            $awsResults[] = $this->putResultObject($result, $resource);
            $pendingResults[] = $result;
        }
        foreach (AwsResult::wait($awsResults, $this->timeout, \true) as $index => $awsResult) {
            $result = $pendingResults[$index];
            try {
                $awsResult->getETag();
                $this->logger->info("Successfully deployed '{$result->url()->getPath()}'", array_merge($this->loggerContext, ['resultId' => $result->id()]));
            } catch (HttpException $e) {
                $this->logger->warning("Deployment of '{$result->url()->getPath()}' failed: {$e->getMessage()}", array_merge($this->loggerContext, ['resultId' => $result->id()]));
            }
        }
    }
    private function putResultObject(Result $result, Resource $resource): PutObjectOutput
    {
        $arguments = ['Bucket' => $this->bucket, 'Key' => $this->pathToKey($result->url()->getPath()), 'Body' => StreamConverter::streamToResource($resource->content()), 'ContentLength' => $resource->size(), 'ContentMD5' => base64_encode(hex2bin($resource->md5()))];
        if ($result->mimeType()) {
            $contentType = $result->mimeType();
            if ($result->charset()) {
                $contentType = "{$contentType}; charset={$result->charset()}";
            }
            $arguments['ContentType'] = $contentType;
        }
        $redirectLocation = $this->redirectLocation($result);
        if ($redirectLocation !== null) {
            $arguments['WebsiteRedirectLocation'] = $redirectLocation;
        }
        if ($this->objectAcl) {
            $arguments['ACL'] = $this->objectAcl;
        }
        return $this->s3Client->putObject($arguments);
    }
    private function redirectLocation(Result $result): ?string
    {
        $redirectUrl = $result->redirectUrl();
        if ($redirectUrl === null || !$this->isSupportedRedirectLocation($redirectUrl)) {
            return null;
        }
        return (string) $redirectUrl;
    }
    private function uploadChangedRedirects(array $diff, array $localRedirectLocations): array
    {
        $keys = array_keys(array_intersect_key($localRedirectLocations, $diff['keep']));
        if ($keys === []) {
            return $diff;
        }
        $started = microtime(\true);
        $numUnchecked = 0;
        $error = null;
        $denied = \false;
        $chunks = array_merge([array_slice($keys, 0, 1)], array_chunk(array_slice($keys, 1), 50));
        foreach ($chunks as $chunk) {
            if ($denied) {
                $numUnchecked += count($chunk);
                continue;
            }
            $heads = [];
            foreach ($chunk as $key) {
                $heads[$key] = $this->s3Client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
            }
            foreach ($heads as $key => $head) {
                try {
                    $remoteLocation = $head->getWebsiteRedirectLocation();
                    $remoteLocation = $remoteLocation === '' ? null : $remoteLocation;
                } catch (AwsException $e) {
                    $status = $e instanceof HttpException ? $e->getCode() : 0;
                    if ($status === 404) {
                        $diff['upload'][$key] = $diff['keep'][$key];
                        unset($diff['keep'][$key]);
                        continue;
                    }
                    $numUnchecked++;
                    $error = $error ?? ($status ? "HTTP {$status}" : $e->getMessage());
                    $denied = $denied || $status === 401 || $status === 403;
                    continue;
                }
                if ($remoteLocation === $localRedirectLocations[$key]) {
                    continue;
                }
                $diff['upload'][$key] = $diff['keep'][$key];
                unset($diff['keep'][$key]);
            }
        }
        $this->logger->info(sprintf('Checked the redirect target of %d objects in %.1f seconds', count($keys) - $numUnchecked, microtime(\true) - $started), $this->loggerContext);
        if ($numUnchecked > 0) {
            $this->logger->warning(sprintf('Unable to check whether the redirect target of %d objects changed (%s), so they were kept as they are: to publish a changed redirect target, the access key needs the s3:GetObject permission on the bucket', $numUnchecked, $error), $this->loggerContext);
        }
        return $diff;
    }
    private function isSupportedRedirectLocation(UriInterface $url): bool
    {
        if (in_array($url->getScheme(), ['http', 'https'], \true)) {
            return \true;
        }
        if (strncmp($url->getPath(), '/', strlen('/')) === 0) {
            return \true;
        }
        return \false;
    }
    /**
     * @param Deployment $deployment
     */
    public function finish($deployment): bool
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->logger->info('Finishing deployment', $this->loggerContext);
        $metadata = $deployment->metadata();
        if ($metadata) {
            $deleteKeys = [];
            foreach ($metadata['deleteFiles'] ?? [] as $key) {
                $deleteKeys[$key] = $key;
            }
            $metadata['deleteFiles'] = array_values($this->excludeBuildKeys($deployment->buildId(), $deleteKeys));
            $this->deleteStaleFiles($metadata);
            $this->invalidateCache($metadata, $deployment->id());
        }
        return \true;
    }
    private function deleteStaleFiles(array $metadata): void
    {
        $awsResults = [];
        $pendingFiles = [];
        foreach ($metadata['deleteFiles'] ?? [] as $key) {
            $awsResults[] = $this->s3Client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
            $pendingFiles[] = $key;
        }
        foreach (AwsResult::wait($awsResults, $this->timeout, \true) as $index => $awsResult) {
            $key = $pendingFiles[$index];
            try {
                $awsResult->getDeleteMarker();
                $this->logger->info("Deletion of stale file {$key} was successful", $this->loggerContext);
            } catch (HttpException $e) {
                $this->logger->error("Deletion of stale file {$key} failed: {$e->getMessage()}", $this->loggerContext);
            }
        }
    }
    private function invalidateCache(array $metadata, string $deploymentId): void
    {
        if (!$this->distributionId) {
            return;
        }
        $keys = array_merge($metadata['uploadFiles'] ?? [], $metadata['deleteFiles'] ?? []);
        $numKeys = count($keys);
        if ($numKeys === 0) {
            $this->logger->info('No paths to be invalidated in Amazon CloudFront', $this->loggerContext);
            return;
        }
        if ($numKeys > $this->maxInvalidationPaths) {
            $this->logger->notice("Too many paths ({$numKeys}) to be invalidated in Amazon CloudFront, invalidating everything", $this->loggerContext);
            $paths = [$this->invalidateEverythingPath];
        } else {
            $this->logger->info("Invalidating {$numKeys} paths in Amazon CloudFront", $this->loggerContext);
            $paths = array_map(function ($key) {
                return $this->keyToPath($key);
            }, $keys);
        }
        try {
            $this->cloudFrontClient->createInvalidation(['DistributionId' => $this->distributionId, 'InvalidationBatch' => ['CallerReference' => "staatic/{$deploymentId}", 'Paths' => ['Items' => $paths, 'Quantity' => count($paths)]]])->resolve($this->timeout);
        } catch (HttpException $e) {
            $this->logger->warning("Unable to invalidate CloudFront cache: {$e->getMessage()}", $this->loggerContext);
        }
    }
    private function diffDeploymentFiles(array $localFiles, array $remoteFiles): array
    {
        return ['keep' => array_intersect_assoc($localFiles, $remoteFiles), 'upload' => array_diff_assoc($localFiles, $remoteFiles), 'delete' => array_diff_key($remoteFiles, $localFiles)];
    }
    private function pathToKey(string $path): string
    {
        if ($this->basePath && strncmp($path, $this->basePath, strlen($this->basePath)) === 0) {
            $path = mb_substr($path, mb_strlen($this->basePath));
        }
        $path = PathHelper::determineFilePath($path);
        return $this->prefix . ltrim($path, '/');
    }
    private function excludeBuildKeys(string $buildId, array $deleteKeys): array
    {
        if ($deleteKeys === []) {
            return [];
        }
        foreach ($this->resultRepository->findByBuildId($buildId) as $result) {
            try {
                $key = $this->pathToKey($result->url()->getPath());
            } catch (UnsafePathException $e) {
                continue;
            }
            unset($deleteKeys[$key]);
            if ($deleteKeys === []) {
                break;
            }
        }
        return $deleteKeys;
    }
    private function keyToPath(string $key): string
    {
        $path = $this->invalidationBasePath . '/' . substr($key, strlen($this->prefix));
        if ($path !== '/index.html' && substr($path, -11) === '/index.html') {
            $path = substr($path, 0, -10);
        }
        return $path;
    }
}
