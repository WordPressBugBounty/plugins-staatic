<?php

namespace Staatic\Framework\DeployStrategy;

use InvalidArgumentException;
use Staatic\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use Staatic\Vendor\phpseclib3\Net\SFTP;
use Staatic\Vendor\Psr\Log\LoggerAwareInterface;
use Staatic\Vendor\Psr\Log\LoggerAwareTrait;
use Staatic\Vendor\Psr\Log\NullLogger;
use RuntimeException;
use Staatic\Framework\Deployment;
use Staatic\Framework\ResourceRepository\ResourceRepositoryInterface;
use Staatic\Framework\Result;
use Staatic\Framework\ResultRepository\ResultRepositoryInterface;
use Staatic\Framework\Util\PathHelper;
use Staatic\Framework\Util\StreamConverter;
use Staatic\Framework\Util\UnsafePathException;
use Staatic\Vendor\Symfony\Component\Filesystem\Path;
final class SftpDeployStrategy implements DeployStrategyInterface, LoggerAwareInterface
{
    private const META_FILENAME = '.staatic_meta.json';
    use LoggerAwareTrait;
    /**
     * @var ResultRepositoryInterface
     */
    private $resultRepository;
    /**
     * @var ResourceRepositoryInterface
     */
    private $resourceRepository;
    /**
     * @var string
     */
    private $basePath;
    /**
     * @var string
     */
    private $host;
    /**
     * @var int
     */
    private $port;
    /**
     * @var string
     */
    private $targetDirectory = '.';
    /**
     * @var string
     */
    private $username;
    /**
     * @var string|null
     */
    private $password;
    /**
     * @var string|null
     */
    private $sshKey;
    /**
     * @var string|null
     */
    private $sshKeyPassword;
    /**
     * @var int
     */
    private $timeout;
    /**
     * @var mixed[]
     */
    private $loggerContext = [];
    /**
     * @var SFTP
     */
    private $sftp;
    /**
     * @var SftpHostKeyVerifier
     */
    private $hostKeyVerifier;
    public function __construct(ResultRepositoryInterface $resultRepository, ResourceRepositoryInterface $resourceRepository, array $options, SftpHostKeyVerifier $hostKeyVerifier)
    {
        $this->logger = new NullLogger();
        $this->resultRepository = $resultRepository;
        $this->resourceRepository = $resourceRepository;
        $this->hostKeyVerifier = $hostKeyVerifier;
        if (empty($options['host'])) {
            throw new InvalidArgumentException('Missing required option "host"');
        }
        if (empty($options['username'])) {
            throw new InvalidArgumentException('Missing required option "username"');
        }
        if (empty($options['password']) && empty($options['sshKey'])) {
            throw new InvalidArgumentException('Missing required option "password" or "sshKey"');
        }
        if (!empty($options['targetDirectory']) && $targetDirectory = trim($options['targetDirectory'])) {
            $this->targetDirectory = $targetDirectory === '/' ? '/' : rtrim($targetDirectory, '/');
        }
        $this->basePath = isset($options['basePath']) ? rtrim($options['basePath'], '/') : '';
        $this->host = $options['host'];
        $this->port = $options['port'] ?? 22;
        $this->username = $options['username'];
        $this->password = $options['password'] ?? null;
        $this->sshKey = $options['sshKey'] ?? null;
        $this->sshKeyPassword = $options['sshKeyPassword'] ?? null;
        $this->timeout = $options['timeout'] ?? 10;
        $this->sftp = new SFTP($this->host, $this->port, $this->timeout);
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
        $results = $this->resultRepository->findByBuildId($deployment->buildId());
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
            if (!$this->isInsideTargetDirectory($filePath)) {
                $this->logger->warning("Skipped '{$result->url()}': '{$filePath}' does not lie inside {$this->targetDirectory}, so it is not deployed", array_merge($this->loggerContext, ['resultId' => $result->id()]));
                continue;
            }
            $localFileHashes[$filePath] = $result->sha1();
            $localFileResultIds[$filePath] = $result->id();
        }
        $this->ensureSftpIsConnected();
        $this->ensureRemoteDirectory($this->targetDirectory);
        $metaFile = $this->metaFilePath();
        $remoteFileHashes = $this->readManifest($metaFile) ?? $this->readManifest("{$metaFile}.old");
        if ($remoteFileHashes === null) {
            $this->logger->notice('Remote file list does not yet exist, assuming new empty target.');
            $remoteFileHashes = [];
        }
        $pending = $this->readManifest("{$metaFile}.tmp", \true);
        if ($pending !== null) {
            $this->deleteStaleFiles(['deleteFiles' => array_keys(array_diff_key($pending, $localFileHashes, $remoteFileHashes))]);
            $remoteFileHashes = array_fill_keys(array_keys($remoteFileHashes), null);
        }
        $diff = $this->diffDeploymentFiles($localFileHashes, $remoteFileHashes);
        if (!$this->sftp->put("{$metaFile}.tmp", json_encode($localFileHashes, \JSON_UNESCAPED_SLASHES))) {
            throw new RuntimeException("Unable to upload temporary SFTP metadata file '{$metaFile}.tmp'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError()));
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
        return ['deleteFiles' => array_keys($diff['delete'])];
    }
    private function readManifest(string $path, bool $pending = \false): ?array
    {
        $previousErrors = count($this->sftp->getSFTPErrors());
        $meta = $this->sftp->get($path);
        if ($meta === \false) {
            $error = $this->sftpErrorSince($previousErrors);
            if ($this->isMissingFileError($error)) {
                return null;
            }
            throw new RuntimeException("Unable to read SFTP metadata file '{$path}'" . $this->serverErrorSuffix($error));
        }
        $manifest = json_decode($meta, \true);
        if (!is_array($manifest)) {
            if ($pending) {
                $this->logger->warning("The SFTP metadata file '{$path}' of an interrupted deployment is incomplete or invalid, so every file is uploaded again; files only that deployment uploaded are left on the server", $this->loggerContext);
                return [];
            }
            throw new RuntimeException("Invalid SFTP metadata file '{$path}'");
        }
        return $manifest;
    }
    private function isDotFile(string $path): bool
    {
        return $path === '.' || $path === '..' || substr_compare($path, '/.', -strlen('/.')) === 0 || substr_compare($path, '/..', -strlen('/..')) === 0;
    }
    /**
     * @param Deployment $deployment
     * @param iterable $results
     */
    public function processResults($deployment, $results): void
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->logger->info('Deploying results', $this->loggerContext);
        $this->ensureSftpIsConnected();
        foreach ($results as $result) {
            try {
                $filePath = $this->determineFilePath($result->url()->getPath());
            } catch (UnsafePathException $e) {
                $this->logger->debug("Skipped result #{$result->id()}: its path cannot be deployed", array_merge($this->loggerContext, ['resultId' => $result->id()]));
                continue;
            }
            assert(strncmp($filePath, '/', strlen('/')) === 0);
            if (!$this->isInsideTargetDirectory($filePath)) {
                continue;
            }
            $resource = $this->resourceRepository->find($result->sha1());
            if ($resource === null) {
                throw new RuntimeException("Unable to find resource for result {$result->sha1()}: is the resource repository configured correctly?");
            }
            $this->ensureRemoteDirectory(dirname($filePath));
            if (!$this->sftp->put($filePath, StreamConverter::streamToResource($resource->content()))) {
                throw new RuntimeException("Unable to upload SFTP file '{$filePath}'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError()));
            }
            $this->logger->info("Deployment of result #{$result->id()} was successful", array_merge($this->loggerContext, ['resultId' => $result->id()]));
        }
    }
    /**
     * @param Deployment $deployment
     */
    public function finish($deployment): bool
    {
        $this->loggerContext = ['deploymentId' => $deployment->id()];
        $this->logger->info('Finishing deployment', $this->loggerContext);
        $this->ensureSftpIsConnected();
        if ($deployment->metadata()) {
            $this->deleteStaleFiles($deployment->metadata());
        }
        $this->swapMetaFile();
        return \true;
    }
    private function deleteStaleFiles(array $metadata): void
    {
        foreach ($metadata['deleteFiles'] ?? [] as $filePath) {
            if (!$this->isInsideTargetDirectory((string) $filePath)) {
                $this->logger->warning("Not removing '{$filePath}' from the server: it does not lie inside {$this->targetDirectory}", $this->loggerContext);
                continue;
            }
            $this->deleteFileIfPresent($filePath);
        }
    }
    private function swapMetaFile(): void
    {
        $metaFile = $this->metaFilePath();
        $backup = "{$metaFile}.old";
        $hasBackup = $this->sftp->file_exists($backup);
        if ($this->sftp->file_exists($metaFile)) {
            if ($hasBackup) {
                $this->deleteFileIfPresent($backup);
            }
            if (!$this->sftp->rename($metaFile, $backup)) {
                throw new RuntimeException("Unable to back up SFTP metadata file '{$metaFile}'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError()));
            }
            $hasBackup = \true;
        }
        if (!$this->sftp->rename("{$metaFile}.tmp", $metaFile)) {
            $message = "Unable to publish SFTP metadata file '{$metaFile}'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError());
            if ($hasBackup && !$this->sftp->rename($backup, $metaFile)) {
                $message .= ". Unable to restore its backup '{$backup}'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError());
            }
            throw new RuntimeException($message);
        }
        if ($hasBackup) {
            $this->deleteFileIfPresent($backup);
        }
    }
    private function deleteFileIfPresent(string $path): void
    {
        $previousErrors = count($this->sftp->getSFTPErrors());
        if ($this->sftp->delete($path, \false)) {
            return;
        }
        $error = $this->sftpErrorSince($previousErrors);
        if (!$this->isMissingFileError($error)) {
            throw new RuntimeException("Unable to delete SFTP file '{$path}'" . $this->serverErrorSuffix($error));
        }
    }
    private function sftpErrorSince(int $previousErrors): ?string
    {
        return count($this->sftp->getSFTPErrors()) > $previousErrors ? $this->sftp->getLastSFTPError() : null;
    }
    private function isMissingFileError(?string $error): bool
    {
        $status = explode(':', $error ?? '', 2)[0];
        $qualifiedName = strrchr($status, '\\');
        return ($qualifiedName === \false ? $status : substr($qualifiedName, 1)) === 'NET_SFTP_STATUS_NO_SUCH_FILE';
    }
    private function ensureRemoteDirectory(string $path): void
    {
        if (!$this->sftp->is_dir($path) && !$this->sftp->mkdir($path, -1, \true)) {
            $this->logger->warning("Unable to create SFTP directory '{$path}'" . $this->serverErrorSuffix($this->sftp->getLastSFTPError()), $this->loggerContext);
        }
    }
    private function serverErrorSuffix(?string $error): string
    {
        if ($error === null || trim($error) === '') {
            return '';
        }
        $secrets = array_filter(array_merge([$this->username, $this->password, $this->sshKeyPassword, $this->sshKey], is_array(preg_split('/\R/', $this->sshKey ?? '')) ? preg_split('/\R/', $this->sshKey ?? '') : iterator_to_array(preg_split('/\R/', $this->sshKey ?? ''))), static function (?string $value) : bool {
            return $value !== null && $value !== '';
        });
        return ': ' . trim(strtr($error, array_fill_keys($secrets, '[redacted]')));
    }
    private function determineFilePath(string $path): string
    {
        if ($this->basePath && strncmp($path, $this->basePath, strlen($this->basePath)) === 0) {
            $path = mb_substr($path, mb_strlen($this->basePath));
        }
        return $this->targetDirectory . PathHelper::determineFilePath($path);
    }
    private function isInsideTargetDirectory(string $remotePath): bool
    {
        if (strncmp($remotePath, $this->targetDirectory . '/', strlen($this->targetDirectory . '/')) !== 0) {
            return \false;
        }
        $relativePath = substr($remotePath, strlen($this->targetDirectory));
        return $relativePath !== '/' && strpos($relativePath, "\x00") === false && Path::canonicalize($relativePath) === $relativePath;
    }
    private function diffDeploymentFiles(array $localFiles, array $remoteFiles): array
    {
        return ['keep' => array_intersect_assoc($localFiles, $remoteFiles), 'upload' => array_diff_assoc($localFiles, $remoteFiles), 'delete' => array_diff_key($remoteFiles, $localFiles)];
    }
    private function metaFilePath(): string
    {
        return sprintf('%s/%s', $this->targetDirectory, self::META_FILENAME);
    }
    private function ensureSftpIsConnected(): void
    {
        if ($this->sftp->isConnected() && $this->sftp->isAuthenticated()) {
            return;
        }
        if (!$this->hostKeyVerifier->login($this->sftp, $this->host, $this->port, $this->username, $this->sshKey ? PublicKeyLoader::load($this->sshKey, $this->sshKeyPassword ?: \false) : $this->password)) {
            $error = $this->sftp->getLastError();
            if (trim($error ?? '') === '' && $this->sftp->getAuthMethodsToContinue() !== null) {
                $error = 'SSH_MSG_USERAUTH_FAILURE';
            }
            throw new RuntimeException('Unable to authenticate with the SFTP server' . $this->serverErrorSuffix($error));
        }
        if ($this->hostKeyVerifier->storedAtLogin()) {
            $this->logger->notice(sprintf('Remembered the host key of %s: %s', SftpHostKeyVerifier::serverId($this->host, $this->port), SftpHostKeyVerifier::describe((string) $this->hostKeyVerifier->presentedKey())), $this->loggerContext);
        }
    }
}
