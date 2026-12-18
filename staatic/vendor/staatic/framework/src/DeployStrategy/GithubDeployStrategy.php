<?php

namespace Staatic\Framework\DeployStrategy;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Staatic\Vendor\GuzzleHttp\ClientInterface;
use Staatic\Vendor\GuzzleHttp\Exception\ClientException;
use Staatic\Vendor\GuzzleHttp\Exception\ConnectException;
use Staatic\Vendor\GuzzleHttp\Exception\RequestException;
use Staatic\Vendor\GuzzleHttp\Pool;
use Staatic\Vendor\GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
use Staatic\Vendor\Psr\Http\Message\ResponseInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use RuntimeException;
use Staatic\Framework\Deployment;
use Staatic\Framework\ResourceRepository\ResourceRepositoryInterface;
use Staatic\Framework\Result;
use Staatic\Framework\ResultRepository\ResultRepositoryInterface;
use Staatic\Framework\Util\PathHelper;
use Staatic\Framework\Util\UnsafePathException;
use Throwable;
final class GithubDeployStrategy implements ConfirmingDeployStrategyInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    private const API_URL = 'https://api.github.com';
    private const API_VERSION = '2022-11-28';
    private const PASS_DEADLINE = 30;
    private const UPLOAD_INTERVAL = 0.25;
    private const RETRY_PAUSES = [2, 8, 30, 60];
    private const RATE_LIMIT_PAUSE = 60;
    private const MAX_WAIT = 600;
    private const GIVE_UP_AFTER = 600;
    private const MIN_FAILURES_BEFORE_GIVING_UP = 3;
    private const TREE_STEP_SIZE = 100;
    private const TREE_STEP_FLOOR = 10;
    private const TREE_STATE_KEY = 'treeBuild';
    private const FINISH_REQUEST_ATTEMPTS = 3;
    private const FINISH_RETRY_PAUSES = [2, 8];
    private const UPLOAD_STATE_KEY = 'uploadRetry';
    private const UPLOADS_CONFIRMED_KEY = 'uploadsConfirmed';
    /**
     * @var ResultRepositoryInterface
     */
    private $resultRepository;
    /**
     * @var ResourceRepositoryInterface
     */
    private $resourceRepository;
    /**
     * @var ClientInterface
     */
    private $httpClient;
    /**
     * @var string
     */
    private $basePath;
    /**
     * @var string
     */
    private $repository;
    /**
     * @var string
     */
    private $branch;
    /**
     * @var string
     */
    private $prefix = '';
    /**
     * @var string
     */
    private $commitMessage;
    /**
     * @var string
     */
    private $token;
    /**
     * @var int
     */
    private $concurrency;
    private $sleeper;
    private $clock;
    /**
     * @var mixed[]
     */
    private $retainPaths = [];
    /**
     * @var mixed[]
     */
    private $loggerContext = [];
    /**
     * @var float|null
     */
    private $lastUploadStart;
    /**
     * @var float|null
     */
    private $finishDeadline;
    public function __construct(ResultRepositoryInterface $resultRepository, ResourceRepositoryInterface $resourceRepository, ClientInterface $httpClient, array $options = [])
    {
        $this->logger = new NullLogger();
        $this->resultRepository = $resultRepository;
        $this->resourceRepository = $resourceRepository;
        $this->httpClient = $httpClient;
        if (empty($options['repository'])) {
            throw new InvalidArgumentException('Missing required option "repository"');
        }
        if (empty($options['token'])) {
            throw new InvalidArgumentException('Missing required option "token"');
        }
        if (!empty($options['prefix']) && $prefix = trim($options['prefix'])) {
            $this->prefix = $prefix . '/';
        }
        if (!empty($options['retainPaths'])) {
            $this->retainPaths = $options['retainPaths'];
        }
        $this->basePath = isset($options['basePath']) ? rtrim($options['basePath'], '/') : '';
        $this->repository = $options['repository'];
        $this->branch = $options['branch'] ?? 'main';
        $this->commitMessage = $options['commitMessage'] ?? 'Staatic deployment {shortId}';
        $this->token = $options['token'];
        $this->concurrency = $options['concurrency'] ?? 4;
        $this->sleeper = $options['sleeper'] ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1000000));
        };
        $this->clock = $options['clock'] ?? static function () : float {
            return microtime(\true);
        };
    }
    /**
     * @param Deployment $deployment
     */
    public function initiate($deployment): array
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $localFileHashes = [];
        $localFileResultIds = [];
        $redirectFiles = new RedirectFiles();
        $leftOutResultIds = [];
        $results = $this->resultRepository->findByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        foreach ($results as $result) {
            if ($redirectFiles->leavesOut($result)) {
                $leftOutResultIds[] = $result->id();
                continue;
            }
            try {
                $filePath = $this->determineFilePath($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $this->logger->warning("Skipped '{$result->url()}': its path contains a \".\" or \"..\" segment, a backslash or a control character, so it is not deployed", array_merge($this->loggerContext, ['resultId' => $result->id()]));
                continue;
            }
            $resource = $this->resourceRepository->find($result->sha1());
            if ($resource === null) {
                throw new RuntimeException("Unable to find resource for '{$result->url()->getPath()}' with hash {$result->sha1()}: is the resource repository configured correctly?");
            }
            $header = sprintf("blob %d\x00", $resource->size());
            $content = $resource->content()->getContents();
            $localFileHashes[$filePath] = sha1($header . $content);
            $localFileResultIds[$filePath] = $result->id();
        }
        $latestCommitSha = null;
        $baseTreeSha = null;
        try {
            $response = $this->apiRequest("repos/{$this->repository}/git/ref/heads/{$this->branch}");
            $latestCommitSha = $response['object']['sha'];
        } catch (ClientException $e) {
            if (strpos($e->getMessage(), 'Git Repository is empty.') !== false) {
                $this->logger->warning('Repository empty, initializing repository', $this->loggerContext);
                [$latestCommitSha, $baseTreeSha] = $this->initializeRepository();
            } elseif ($e->getCode() === 404) {
                throw new RuntimeException("Repository or branch does not exist: {$this->repository}/{$this->branch}", 404, $e);
            } else {
                throw $e;
            }
        }
        if ($baseTreeSha === null) {
            $response = $this->apiRequest("repos/{$this->repository}/git/commits/{$latestCommitSha}");
            $baseTreeSha = $response['tree']['sha'];
        }
        $objects = $this->listGithubFiles();
        $remoteFileHashes = [];
        foreach ($objects as $object) {
            $remoteFileHashes[$object['path']] = $object['sha'];
        }
        $diff = $this->diffDeploymentFiles($localFileHashes, $remoteFileHashes);
        foreach ($this->retainPaths as $retainPath) {
            $diff['delete'] = array_filter($diff['delete'], function ($path) use ($retainPath) {
                return strncmp($path, $retainPath, strlen($retainPath)) !== 0;
            }, \ARRAY_FILTER_USE_KEY);
        }
        if ($diff['delete'] !== []) {
            foreach ($this->resultRepository->findByBuildId($deployment->buildId()) as $result) {
                if (!RedirectFiles::isWritten($result)) {
                    continue;
                }
                try {
                    $filePath = $this->determineFilePath($result->url()->getPath());
                } catch (UnsafePathException $e) {
                    continue;
                }
                unset($diff['delete'][$filePath]);
                if ($diff['delete'] === []) {
                    break;
                }
            }
        }
        $resultIds = [];
        foreach (array_merge(array_values(array_intersect_key($localFileResultIds, $diff['keep'])), $leftOutResultIds) as $resultId) {
            $resultIds[] = $resultId;
            if (count($resultIds) >= 100) {
                $this->resultRepository->markManyDeployed($deployment->id(), $resultIds);
                $resultIds = [];
            }
        }
        if (count($resultIds)) {
            $this->resultRepository->markManyDeployed($deployment->id(), $resultIds);
        }
        $redirectFiles->log($this->logger, $this->loggerContext);
        $this->logger->info(sprintf('Deployment initiated (unmodified files: %d, modified files: "%s", removed files: "%s")', count($diff['keep']), implode('", "', array_keys($diff['upload'])), implode('", "', array_keys($diff['delete']))), $this->loggerContext);
        if (empty($diff['upload']) && empty($diff['upload']) && empty($diff['delete'])) {
            return [];
        }
        return ['uploadFiles' => $diff['upload'], 'deleteFiles' => $diff['delete'], 'latestCommitSha' => $latestCommitSha, 'baseTreeSha' => $baseTreeSha, self::UPLOADS_CONFIRMED_KEY => \true];
    }
    private function initializeRepository(): array
    {
        $readmeContent = "# New Repository\nThis is a temporary placeholder.";
        $response = $this->apiRequest("repos/{$this->repository}/contents/README.md", 'PUT', ['json' => ['message' => 'Initial commit', 'content' => base64_encode($readmeContent), 'branch' => $this->branch]]);
        return [$response['commit']['sha'], $response['commit']['tree']['sha']];
    }
    /**
     * @param Deployment $deployment
     * @param iterable $results
     */
    public function processResults($deployment, $results): void
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->logger->info('Deploying results', $this->loggerContext);
        $deadline = $this->clock() + self::PASS_DEADLINE;
        $stateBefore = $this->readUploadState($deployment);
        $state = $stateBefore;
        $this->lastUploadStart = $state['lastUploadStart'];
        $queue = (static function (iterable $results): Generator {
            yield from $results;
        })($results);
        $retry = [];
        $failedIds = array_fill_keys($state['failedIds'], \true);
        $numRecovered = 0;
        try {
            while (\true) {
                if ($state['notBefore'] !== null) {
                    $wait = $state['notBefore'] - $this->clock();
                    if ($wait > 0 && $this->clock() + $wait >= $deadline) {
                        $this->logger->info(sprintf('Waiting %d more seconds before uploading files to GitHub', (int) ceil($wait)), $this->loggerContext);
                        $this->sleep(max(0.0, $deadline - $this->clock()));
                        break;
                    }
                    if ($wait > 0) {
                        $this->sleep($wait);
                    }
                    $state['notBefore'] = null;
                }
                $failures = $this->uploadRound($deployment, $queue, $retry, $deadline, $failedIds, $numRecovered, $state);
                if ($failures === []) {
                    break;
                }
                $refused = array_values(array_filter($failures, static function (array $failure) : bool {
                    return $failure['kind'] === 'refused';
                }));
                if ($refused !== []) {
                    throw new RuntimeException(sprintf('GitHub refused %d %s, for example "%s": %s. The deployment was stopped; the branch was not changed.', count($refused), count($refused) === 1 ? 'file' : 'files', $refused[0]['path'], rtrim($refused[0]['reason'], '.')));
                }
                $retry = array_column($failures, 'result');
                $this->registerTemporaryFailure($deployment, $failures, $state);
                if ($state['notBefore'] >= $deadline) {
                    $numPending = $this->resultRepository->countByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
                    $this->logger->notice(sprintf('%d %s still to be uploaded; the next pass continues after the wait', $numPending, $numPending === 1 ? 'file is' : 'files are'), $this->loggerContext);
                }
            }
        } finally {
            if ($numRecovered > 0) {
                $this->logger->notice(sprintf('Uploaded %d %s to GitHub after a temporary error', $numRecovered, $numRecovered === 1 ? 'file' : 'files'), $this->loggerContext);
            }
            $state['lastUploadStart'] = $this->lastUploadStart;
            $state['failedIds'] = array_map('strval', array_keys($failedIds));
            if ($state !== $stateBefore) {
                $deployment->updateMetadata(array_merge($deployment->metadata() ?? [], [self::UPLOAD_STATE_KEY => $state]));
            }
        }
    }
    private function uploadRound(Deployment $deployment, Generator $queue, array $retry, float $deadline, array &$failedIds, int &$numRecovered, array &$state): array
    {
        $failures = [];
        $inflight = [];
        $halt = \false;
        $pool = new Pool($this->httpClient, $this->getUploadRequests($deployment, $queue, $retry, $deadline, $halt, $inflight), ['concurrency' => $this->concurrency, 'options' => ['retry_enabled' => \false], 'fulfilled' => function (ResponseInterface $response, string $resultId) use ($deployment, &$inflight, &$failures, &$failedIds, &$numRecovered, &$state, &$halt): void {
            $upload = $inflight[$resultId];
            unset($inflight[$resultId]);
            $body = json_decode((string) $response->getBody(), \true);
            $sha = is_array($body) && is_string($body['sha'] ?? null) ? $body['sha'] : null;
            if ($sha !== $upload['sha']) {
                $halt = \true;
                $reason = sprintf('GitHub answered with blob %s instead of %s', $sha ?? '(none)', $upload['sha']);
                $failures[] = $this->failure($upload, 'refused', $reason, new RuntimeException($reason));
                $this->logger->error(sprintf('Upload of "%s" to GitHub was refused: %s', $upload['path'], $reason), array_merge($this->loggerContext, ['resultId' => $resultId]));
                return;
            }
            $this->resultRepository->markDeployed($upload['result'], $deployment->id());
            if (isset($failedIds[$resultId])) {
                $numRecovered++;
                unset($failedIds[$resultId]);
            }
            $state['failures'] = 0;
            $state['failingSince'] = null;
            $state['rateLimitWait'] = null;
            $this->logger->info("Deployment of result #{$resultId} was successful", array_merge($this->loggerContext, ['resultId' => $resultId]));
        }, 'rejected' => function (Throwable $exception, string $resultId) use (&$inflight, &$failures, &$failedIds, &$halt): void {
            $upload = $inflight[$resultId];
            unset($inflight[$resultId]);
            $halt = \true;
            $failedIds[$resultId] = \true;
            $failure = $this->failure($upload, $this->classifyFailure($exception), $this->describeFailure($exception), $exception);
            $failures[] = $failure;
            if ($failure['kind'] === 'refused') {
                $this->logger->error(sprintf('Upload of "%s" to GitHub was refused: %s', $failure['path'], $failure['reason']), array_merge($this->loggerContext, ['resultId' => $resultId]));
            } else {
                $this->logger->info(sprintf('Upload of "%s" failed: %s', $failure['path'], $failure['reason']), array_merge($this->loggerContext, ['resultId' => $resultId]));
            }
        }]);
        $pool->promise()->wait();
        return $failures;
    }
    private function failure(array $upload, string $kind, string $reason, Throwable $exception): array
    {
        return ['result' => $upload['result'], 'path' => $upload['path'], 'kind' => $kind, 'reason' => $reason, 'exception' => $exception];
    }
    private function registerTemporaryFailure(Deployment $deployment, array $failures, array &$state): void
    {
        $now = $this->clock();
        $failure = $failures[0];
        $rateLimited = array_filter($failures, static function (array $f) : bool {
            return $f['kind'] === 'rateLimit';
        });
        $state['failures'] += count($failures);
        $state['failingSince'] = $state['failingSince'] ?? $now;
        $state['lastError'] = $failure['reason'];
        $state['lastPath'] = $this->truncate($failure['path'], 300);
        if ($state['failures'] >= self::MIN_FAILURES_BEFORE_GIVING_UP && $now - $state['failingSince'] >= self::GIVE_UP_AFTER) {
            throw new RuntimeException(sprintf('%s, for example "%s": uploads kept failing for %d minutes (last error: %s). The deployment was stopped; the branch was not changed. Start the publication again later.', $this->describePendingFiles($deployment), $failure['path'], (int) floor(($now - $state['failingSince']) / 60), $failure['reason']));
        }
        $requested = null;
        foreach ($failures as $f) {
            $asked = $this->requestedWait($f['exception'], $now);
            if ($asked !== null) {
                $requested = max($requested ?? 0.0, $asked);
            }
        }
        if ($rateLimited !== []) {
            $wait = $requested ?? (float) self::RATE_LIMIT_PAUSE;
            if ($state['rateLimitWait'] !== null) {
                $wait = max($wait, 2 * $state['rateLimitWait'], (float) self::RATE_LIMIT_PAUSE);
            }
            $state['rateLimitWait'] = $wait;
        } else {
            $wait = max((float) self::RETRY_PAUSES[min($state['failures'], count(self::RETRY_PAUSES)) - 1], $requested ?? 0.0);
        }
        if ($wait > self::MAX_WAIT) {
            throw new RuntimeException(sprintf('%s, for example "%s": GitHub asks to wait %d minutes before more uploads (%s). The deployment was stopped; the branch was not changed. Start the publication again later.', $this->describePendingFiles($deployment), $failure['path'], (int) ceil($wait / 60), $failure['reason']));
        }
        $state['notBefore'] = $now + $wait;
        $this->logger->notice(sprintf('Waiting %d seconds before uploading more files to GitHub: the upload of "%s" failed (%s)', (int) ceil($wait), $failure['path'], $failure['reason']), $this->loggerContext);
    }
    private function describePendingFiles(Deployment $deployment): string
    {
        $numPending = $this->resultRepository->countByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        return sprintf('%d %s not uploaded to GitHub', $numPending, $numPending === 1 ? 'file was' : 'files were');
    }
    private function classifyFailure(Throwable $exception): string
    {
        if ($exception instanceof ConnectException) {
            return 'temporary';
        }
        if (!$exception instanceof RequestException) {
            return 'refused';
        }
        $response = $exception->getResponse();
        if ($response === null) {
            return 'temporary';
        }
        $status = $response->getStatusCode();
        if ($status === 429) {
            return 'rateLimit';
        }
        if ($status === 403 && ($response->hasHeader('Retry-After') || trim($response->getHeaderLine('X-RateLimit-Remaining')) === '0' || $response->getBody()->isSeekable() && preg_match('~secondary[ -]rate[ -]limit~i', (string) $response->getBody()))) {
            return 'rateLimit';
        }
        return in_array($status, [500, 502, 503, 504], \true) ? 'temporary' : 'refused';
    }
    private function requestedWait(Throwable $exception, float $now): ?float
    {
        $response = $exception instanceof RequestException ? $exception->getResponse() : null;
        if ($response === null) {
            return null;
        }
        $retryAfter = trim($response->getHeaderLine('Retry-After'));
        if ($retryAfter !== '') {
            if (is_numeric($retryAfter)) {
                return max(0.0, (float) $retryAfter);
            }
            $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $retryAfter, new DateTimeZone('UTC'));
            if ($date !== \false) {
                return max(0.0, $date->getTimestamp() - $now);
            }
        }
        $reset = trim($response->getHeaderLine('X-RateLimit-Reset'));
        if (trim($response->getHeaderLine('X-RateLimit-Remaining')) === '0' && ctype_digit($reset)) {
            return max(0.0, (float) $reset - $now + 1);
        }
        return null;
    }
    private function describeFailure(Throwable $exception): string
    {
        $response = $exception instanceof RequestException ? $exception->getResponse() : null;
        if ($response === null) {
            return $this->truncate($exception->getMessage(), 300);
        }
        $description = trim(sprintf('HTTP %d %s', $response->getStatusCode(), $response->getReasonPhrase()));
        $message = $this->githubMessage($response);
        $description .= $message !== null ? ': ' . preg_replace('~\s+~', ' ', $message) : $this->describeAnswerOrigin($response);
        return $this->truncate($description, 300);
    }
    private function githubMessage(ResponseInterface $response): ?string
    {
        $json = json_decode((string) $response->getBody(), \true);
        return is_array($json) && is_string($json['message'] ?? null) && trim($json['message']) !== '' ? $json['message'] : null;
    }
    private function describeAnswerOrigin(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        $excerpt = $this->cleanText(strip_tags($body), 80);
        if (trim($body) !== '' && (stripos($response->getHeaderLine('Content-Type'), 'text/html') !== \false || preg_match('~^\s*<(!doctype|html)~i', $body))) {
            $title = preg_match('~<title[^>]*>(.*?)</title>~is', $body, $match) ? $this->cleanText(html_entity_decode(strip_tags($match[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), 80) : '';
            $excerpt = 'an HTML page instead of an API answer' . ($title !== '' ? ": \"{$title}\"" : '');
        }
        $requestId = $this->cleanText($response->getHeaderLine('X-GitHub-Request-Id'), 80);
        $server = $this->cleanText($response->getHeaderLine('Server'), 60);
        return sprintf('%s (%s; %s)', $excerpt !== '' ? ': ' . $excerpt : ', empty body', $requestId !== '' ? 'x-github-request-id: ' . $requestId : 'no x-github-request-id, which GitHub sends with every answer: something in between may have answered', $server !== '' ? 'Server: ' . $server : 'no Server header');
    }
    private function cleanText(string $text, int $length): string
    {
        $text = (string) preg_replace('~[\p{Cc}\s]+~u', ' ', $this->toUtf8($text));
        return $this->truncate(trim($text), $length);
    }
    private function truncate(string $text, int $length): string
    {
        $text = htmlspecialchars_decode(htmlspecialchars($text, \ENT_NOQUOTES | \ENT_SUBSTITUTE, 'UTF-8'), \ENT_NOQUOTES);
        if (strlen($text) <= $length) {
            return $text;
        }
        $cut = substr($text, 0, $length);
        for ($i = 0; $i < 3 && preg_match('//u', $cut) !== 1; $i++) {
            $cut = substr($cut, 0, -1);
        }
        return $cut . '…';
    }
    private function readUploadState(Deployment $deployment): array
    {
        $state = $deployment->metadata()[self::UPLOAD_STATE_KEY] ?? null;
        $state = is_array($state) ? $state : [];
        return ['failures' => (int) ($state['failures'] ?? 0), 'failingSince' => isset($state['failingSince']) ? (float) $state['failingSince'] : null, 'notBefore' => isset($state['notBefore']) ? (float) $state['notBefore'] : null, 'rateLimitWait' => isset($state['rateLimitWait']) ? (float) $state['rateLimitWait'] : null, 'lastError' => isset($state['lastError']) ? (string) $state['lastError'] : null, 'lastPath' => isset($state['lastPath']) ? (string) $state['lastPath'] : null, 'lastUploadStart' => isset($state['lastUploadStart']) ? (float) $state['lastUploadStart'] : null, 'failedIds' => isset($state['failedIds']) && is_array($state['failedIds']) ? array_map('strval', $state['failedIds']) : []];
    }
    private function clock(): float
    {
        return (float) ($this->clock)();
    }
    private function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleeper)($seconds);
        }
    }
    /**
     * @param Deployment $deployment
     */
    public function finish($deployment): bool
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->finishDeadline = $this->clock() + self::PASS_DEADLINE;
        $metadata = $deployment->metadata();
        if (empty($metadata['baseTreeSha'])) {
            return \true;
        }
        if (($metadata[self::UPLOADS_CONFIRMED_KEY] ?? \false) !== \true) {
            throw new RuntimeException('This publication was started by an earlier version of Staatic, which did not check that GitHub accepted every file. The branch was not changed. Start the publication again.');
        }
        $this->assertEveryFileUploaded($deployment);
        $tree = $this->treeEntries($metadata);
        $treeSha = $this->buildTree($deployment, $metadata, $tree);
        if ($treeSha === null) {
            return \false;
        }
        if ($treeSha === $metadata['baseTreeSha']) {
            $this->logger->warning('New tree did not result in changes', $this->loggerContext);
            return \true;
        }
        try {
            $response = $this->finishRequest('create the commit', "repos/{$this->repository}/git/commits", 'POST', ['json' => ['message' => strtr($this->commitMessage, ['{id}' => $deployment->id(), '{shortId}' => substr($deployment->id(), strrpos($deployment->id(), '-') + 1)]), 'parents' => [$metadata['latestCommitSha']], 'tree' => $treeSha]]);
        } catch (RequestException $e) {
            throw $this->finishFailure('Creating the commit on GitHub failed', $e, count($tree));
        }
        $commitSha = $response['sha'];
        try {
            $this->finishRequest('update the branch', "repos/{$this->repository}/git/refs/heads/{$this->branch}", 'PATCH', ['json' => ['sha' => $commitSha, 'force' => \false]]);
        } catch (ClientException $e) {
            $head = $this->branchHead();
            if ($head === null || $head === $metadata['latestCommitSha']) {
                throw $this->finishFailure('Updating the branch on GitHub failed', $e, count($tree));
            }
            if ($this->isCommitOf($head, $treeSha, $metadata['latestCommitSha'])) {
                $this->logger->notice('The branch already holds this deployment from an earlier attempt', $this->loggerContext);
                return \true;
            }
            throw new RuntimeException('The branch changed while the publication was running. Start the publication again.', 0, $e);
        } catch (RequestException $e) {
            throw $this->finishFailure('Updating the branch on GitHub failed', $e, count($tree));
        }
        return \true;
    }
    private function treeEntries(array $metadata): array
    {
        $tree = [];
        foreach ($metadata['uploadFiles'] as $path => $sha) {
            $tree[] = ['path' => (string) $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $sha];
        }
        foreach ($metadata['deleteFiles'] as $path => $sha) {
            $tree[] = ['path' => (string) $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        return $tree;
    }
    private function buildTree(Deployment $deployment, array $metadata, array $tree): ?string
    {
        $total = count($tree);
        $state = $metadata[self::TREE_STATE_KEY] ?? null;
        if (!is_array($state) || ($state['total'] ?? null) !== $total || !is_string($state['tree'] ?? null)) {
            $state = ['total' => $total, 'done' => 0, 'tree' => $metadata['baseTreeSha'], 'size' => self::TREE_STEP_SIZE];
        }
        $inSteps = array_merge(array_values(array_filter($tree, static function (array $entry) : bool {
            return $entry['sha'] === null;
        })), array_values(array_filter($tree, static function (array $entry) : bool {
            return $entry['sha'] !== null;
        })));
        if ($state['done'] === 0 && $total > $state['size']) {
            $this->logger->notice(sprintf('Creating the file tree on GitHub in steps of up to %d of the %d changed files', $state['size'], $total), $this->loggerContext);
        }
        $steps = 0;
        while ($state['done'] < $total) {
            if ($steps > 0 && $this->clock() >= ($this->finishDeadline ?? \INF)) {
                $this->saveTreeState($deployment, $state);
                $this->logger->notice(sprintf('Created the file tree on GitHub for %d of %d changed files; the next pass continues', $state['done'], $total), $this->loggerContext);
                return null;
            }
            $entries = array_slice($total > $state['size'] ? $inSteps : $tree, $state['done'], $state['size']);
            $steps++;
            try {
                $response = $this->finishRequest('create the tree', "repos/{$this->repository}/git/trees", 'POST', ['json' => ['base_tree' => $state['tree'], 'tree' => $entries]]);
            } catch (RequestException $e) {
                if ($this->isTreeTimeout($e) && count($entries) > self::TREE_STEP_FLOOR) {
                    $state['size'] = max(self::TREE_STEP_FLOOR, intdiv(count($entries), 2));
                    $this->logger->notice(sprintf('GitHub timed out creating the file tree (%s); trying again with up to %d files per step', $this->describeFailure($e), $state['size']), $this->loggerContext);
                    continue;
                }
                throw $this->finishFailure($total > count($entries) ? sprintf('Creating the file tree on GitHub failed after %d of %d files', $state['done'], $total) : 'Creating the file tree on GitHub failed', $e, $total);
            }
            $state['tree'] = (string) $response['sha'];
            $state['done'] += count($entries);
        }
        return $state['tree'];
    }
    private function saveTreeState(Deployment $deployment, array $state): void
    {
        $deployment->updateMetadata(array_merge($deployment->metadata() ?? [], [self::TREE_STATE_KEY => $state]));
    }
    private function isTimedOutAnswer(Throwable $exception): bool
    {
        $response = $exception instanceof RequestException ? $exception->getResponse() : null;
        return $response !== null && $response->getStatusCode() === 422 && stripos($this->responseMessage($response), 'timed out') !== \false;
    }
    private function isTreeTimeout(RequestException $exception): bool
    {
        $response = $exception->getResponse();
        if ($response === null) {
            return \false;
        }
        $status = $response->getStatusCode();
        return $status === 502 || $status === 504 || $this->isTimedOutAnswer($exception);
    }
    private function finishFailure(string $what, RequestException $exception, int $numFiles): RuntimeException
    {
        $response = $exception->getResponse();
        $reason = $response !== null ? trim(sprintf('HTTP %d %s', $response->getStatusCode(), $response->getReasonPhrase())) . ($this->githubMessage($response) !== null ? ': ' . $this->responseMessage($response) : $this->describeAnswerOrigin($response)) : $exception->getMessage();
        return new RuntimeException(sprintf('%s (%s). This publication changes %d %s on GitHub; the branch was not changed. Start the publication again; if it keeps failing for a very large change, publish to a local directory and push it with git.', $what, rtrim($this->toUtf8($reason), '.'), $numFiles, $numFiles === 1 ? 'file' : 'files'), 0, $exception);
    }
    private function responseMessage(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        $json = json_decode($body, \true);
        $message = is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : trim($body);
        return trim((string) preg_replace('~\s+~', ' ', $message));
    }
    private function toUtf8(string $text): string
    {
        return htmlspecialchars_decode(htmlspecialchars($text, \ENT_NOQUOTES | \ENT_SUBSTITUTE, 'UTF-8'), \ENT_NOQUOTES);
    }
    private function branchHead(): ?string
    {
        try {
            $response = $this->apiRequest("repos/{$this->repository}/git/ref/heads/{$this->branch}");
        } catch (Throwable $e) {
            return null;
        }
        return $response['object']['sha'] ?? null;
    }
    private function isCommitOf(string $commitSha, string $treeSha, string $parentSha): bool
    {
        try {
            $response = $this->apiRequest("repos/{$this->repository}/git/commits/{$commitSha}");
        } catch (Throwable $e) {
            return \false;
        }
        return ($response['tree']['sha'] ?? null) === $treeSha && array_column($response['parents'] ?? [], 'sha') === [$parentSha];
    }
    private function assertEveryFileUploaded(Deployment $deployment): void
    {
        $numPending = $this->resultRepository->countByBuildIdPendingDeployment($deployment->buildId(), $deployment->id());
        if ($numPending === 0) {
            return;
        }
        $example = null;
        foreach ($this->resultRepository->findByBuildIdPendingDeployment($deployment->buildId(), $deployment->id()) as $result) {
            try {
                $example = $this->determineFilePath($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $example = (string) $result->url();
            }
            break;
        }
        $lastError = $this->readUploadState($deployment)['lastError'];
        throw new RuntimeException(sprintf('%d %s not uploaded to GitHub, for example "%s"%s. The branch was not changed.', $numPending, $numPending === 1 ? 'file was' : 'files were', $example, $lastError !== null ? " (last error: {$lastError})" : ''));
    }
    private function determineFilePath(string $path): string
    {
        if ($this->basePath && strncmp($path, $this->basePath, strlen($this->basePath)) === 0) {
            $path = mb_substr($path, mb_strlen($this->basePath));
        }
        return $this->prefix . substr(PathHelper::determineFilePath($path), 1);
    }
    private function diffDeploymentFiles(array $localFiles, array $remoteFiles): array
    {
        return ['keep' => array_intersect_assoc($localFiles, $remoteFiles), 'upload' => array_diff_assoc($localFiles, $remoteFiles), 'delete' => array_diff_key($remoteFiles, $localFiles)];
    }
    private function listGithubFiles(): array
    {
        $response = $this->apiRequest("repos/{$this->repository}/git/trees/{$this->branch}", 'GET', ['query' => ['recursive' => '1']]);
        if (!isset($response['tree']) || !is_array($response['tree'])) {
            throw new RuntimeException("Unable to list files from GitHub: missing tree");
        }
        if ($response['truncated']) {
            throw new RuntimeException("Unable to list files from GitHub: repository too large");
        }
        $result = [];
        foreach ($response['tree'] as $object) {
            if ($object['type'] !== 'blob') {
                continue;
            }
            if ($this->prefix && strncmp($object['path'], $this->prefix, strlen($this->prefix)) !== 0) {
                continue;
            }
            $result[] = $object;
        }
        return $result;
    }
    private function finishRequest(string $what, string $path, string $method, array $options): array
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->apiRequest($path, $method, array_merge($options, ['retry_enabled' => \false]));
            } catch (Throwable $e) {
                if ($attempt >= self::FINISH_REQUEST_ATTEMPTS || $this->classifyFailure($e) !== 'temporary' && !$this->isTimedOutAnswer($e)) {
                    throw $e;
                }
                $wait = max((float) self::FINISH_RETRY_PAUSES[$attempt - 1], min(60.0, $this->requestedWait($e, $this->clock()) ?? 0.0));
                if ($this->clock() + $wait >= ($this->finishDeadline ?? \INF)) {
                    throw $e;
                }
                $this->logger->notice(sprintf('Trying again in %d seconds to %s on GitHub after a temporary error (%s)', (int) ceil($wait), $what, $this->describeFailure($e)), $this->loggerContext);
                $this->sleep($wait);
            }
        }
    }
    private function apiRequest(string $path, string $method = 'GET', array $options = []): array
    {
        $url = sprintf('%s/%s', self::API_URL, $path);
        $options = array_merge_recursive(['headers' => ['Accept' => 'application/vnd.github+json', 'Authorization' => 'token ' . $this->token, 'X-GitHub-Api-Version' => self::API_VERSION]], $options);
        $response = $this->httpClient->request($method, $url, $options);
        $body = $response->getBody()->getContents();
        return json_decode($body, \true);
    }
    private function getUploadRequests(Deployment $deployment, Generator $queue, array $retry, float $deadline, bool &$halt, array &$inflight): Generator
    {
        while (!$halt) {
            $gap = $this->lastUploadStart === null ? 0.0 : $this->lastUploadStart + self::UPLOAD_INTERVAL - $this->clock();
            if ($this->clock() + max(0.0, $gap) >= $deadline) {
                return;
            }
            if ($retry !== []) {
                $result = array_shift($retry);
            } elseif ($queue->valid()) {
                $result = $queue->current();
                $queue->next();
            } else {
                return;
            }
            try {
                $path = $this->determineFilePath($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $this->resultRepository->markDeployed($result, $deployment->id());
                continue;
            }
            $resource = $this->resourceRepository->find($result->sha1());
            if ($resource === null) {
                throw new RuntimeException("Unable to find resource for result {$result->sha1()}: is the resource repository configured correctly?");
            }
            $stream = $resource->content();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $content = $stream->getContents();
            $inflight[$result->id()] = ['result' => $result, 'path' => $path, 'sha' => sha1(sprintf("blob %d\x00", strlen($content)) . $content)];
            $this->sleep($gap);
            $this->lastUploadStart = $this->clock();
            yield $result->id() => $this->createUploadRequest($content);
        }
    }
    private function createUploadRequest(string $content): RequestInterface
    {
        return new Request('POST', self::API_URL . "/repos/{$this->repository}/git/blobs", ['Accept' => 'application/vnd.github+json', 'Authorization' => 'token ' . $this->token, 'X-GitHub-Api-Version' => self::API_VERSION], json_encode(['content' => base64_encode($content), 'encoding' => 'base64'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }
}
