<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use InvalidArgumentException;
use BadMethodCallException;
use Throwable;
use stdClass;
use LogicException;
use Closure;
use Staatic\Vendor\GuzzleHttp\Exception\RequestException;
use Staatic\Vendor\GuzzleHttp\Multiplexing;
use Staatic\Vendor\GuzzleHttp\Promise as P;
use Staatic\Vendor\GuzzleHttp\Promise\Promise;
use Staatic\Vendor\GuzzleHttp\Promise\PromiseInterface;
use Staatic\Vendor\GuzzleHttp\Psr7;
use Staatic\Vendor\GuzzleHttp\TransportSharing;
use Staatic\Vendor\GuzzleHttp\Utils;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
class CurlMultiHandler
{
    private const KNOWN_CONSTRUCTOR_OPTIONS = ['handle_factory' => \true, 'max_host_connections' => \true, 'max_total_connections' => \true, 'multiplex' => \true, 'options' => \true, 'select_timeout' => \true, 'transport_sharing' => \true];
    private const CONNECTION_CAP_OPTIONS = ['max_host_connections' => 'CURLMOPT_MAX_HOST_CONNECTIONS', 'max_total_connections' => 'CURLMOPT_MAX_TOTAL_CONNECTIONS'];
    private const PROXY_TUNNEL_ISOLATION_OPTIONS = ['CURLOPT_FRESH_CONNECT', 'CURLOPT_FORBID_REUSE'];
    private $factory;
    private $shareHandleState;
    private $selectTimeout;
    private $active = 0;
    private $handles = [];
    private $delays = [];
    private $options = [];
    private $requiredOptions = [];
    private $connectionCapsApplied = \false;
    private $multiplexDisabled = \false;
    private $customHandleFactory = \false;
    private $_mh;
    private $multiExecDepth = 0;
    private $finishingDeferredWork = \false;
    private $deferredCancels = [];
    private $deferredAdds = [];
    private $proxyTunnelOwner;
    private $activeProxyTunnelSignatures = [];
    private $activeProxyTunnelHandles = [];
    private $messageProcessingDepth = 0;
    public function __construct(array $options = [])
    {
        foreach ($options as $name => $_) {
            if (!isset(self::KNOWN_CONSTRUCTOR_OPTIONS[$name])) {
                \trigger_deprecation('guzzlehttp/guzzle', '7.14', \sprintf('The "%s" CurlMultiHandler constructor option is unknown; guzzlehttp/guzzle 8.0 will reject unknown constructor options.', (string) $name));
            }
        }
        $handlerMultiplex = $options['multiplex'] ?? null;
        if (null !== $handlerMultiplex && Multiplexing::NONE !== $handlerMultiplex) {
            if (\in_array($handlerMultiplex, [Multiplexing::EAGER, Multiplexing::WAIT, Multiplexing::REQUIRE_EAGER, Multiplexing::REQUIRE_WAIT], \true)) {
                throw new InvalidArgumentException('The "multiplex" CurlMultiHandler option only accepts Multiplexing::NONE; the eager, wait, and required modes are request options.');
            }
            throw new InvalidArgumentException(\sprintf('The "multiplex" CurlMultiHandler option must be null or Multiplexing::NONE; received %s.', \get_debug_type($handlerMultiplex)));
        }
        $this->multiplexDisabled = null !== $handlerMultiplex;
        if ($this->multiplexDisabled && !\defined('CURLMOPT_PIPELINING')) {
            throw new InvalidArgumentException('The "multiplex" CurlMultiHandler option requires CURLMOPT_PIPELINING, but it is not available in the installed PHP cURL extension.');
        }
        CurlShareHandleState::assertNoRequiredSharingCustomFactoryConflict($options, 'CurlMultiHandler');
        $transportSharing = $options['transport_sharing'] ?? null;
        $sharingMode = CurlShareHandleState::normalizeMode($transportSharing, 'transport_sharing');
        if (\array_key_exists('handle_factory', $options) && $options['handle_factory'] !== null) {
            $this->shareHandleState = null;
            $this->factory = $options['handle_factory'];
            $this->customHandleFactory = \true;
        } else {
            $this->shareHandleState = $sharingMode !== TransportSharing::NONE ? CurlShareHandleState::fromOption($transportSharing) : null;
            $this->factory = $this->shareHandleState !== null ? new CurlFactory(50, $this->shareHandleState->mode, $this->shareHandleState) : new CurlFactory(50);
        }
        if (isset($options['select_timeout'])) {
            $selectTimeout = $options['select_timeout'];
            if (!\is_int($selectTimeout) && !\is_float($selectTimeout) && (!\is_string($selectTimeout) || !\is_numeric($selectTimeout))) {
                \trigger_deprecation('guzzlehttp/guzzle', '7.14', 'Passing a non-numeric "select_timeout" CurlMultiHandler option is deprecated; guzzlehttp/guzzle 8.0 will reject it.');
            } else {
                $seconds = (float) $selectTimeout;
                if (!\is_finite($seconds) || $seconds < 0 || $seconds > 0 && (int) ($seconds * 1000) === 0) {
                    \trigger_deprecation('guzzlehttp/guzzle', '7.14', 'Passing a "select_timeout" CurlMultiHandler option that is not 0 or greater than or equal to 0.001 seconds is deprecated; guzzlehttp/guzzle 8.0 will reject it.');
                }
            }
            $this->selectTimeout = $selectTimeout;
        } elseif ($selectTimeout = Utils::getenv('GUZZLE_CURL_SELECT_TIMEOUT')) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.2', 'The GUZZLE_CURL_SELECT_TIMEOUT environment variable is deprecated; use the "select_timeout" option instead.');
            $this->selectTimeout = (int) $selectTimeout;
        } else {
            $this->selectTimeout = 1;
        }
        $multiOptions = $options['options'] ?? [];
        if (\is_array($multiOptions)) {
            self::rejectConnectionCapOptionConflicts($options, $multiOptions);
            if ($this->multiplexDisabled && \array_key_exists(\CURLMOPT_PIPELINING, $multiOptions)) {
                throw new InvalidArgumentException('multiplex conflicts with a CURLMOPT_PIPELINING entry in the "options" array.');
            }
            self::triggerConflictingCurlMultiOptionDeprecations($multiOptions);
        } elseif (self::hasConnectionCapOption($options)) {
            throw new InvalidArgumentException('options must be an array of cURL multi options when using connection cap options.');
        } elseif ($this->multiplexDisabled) {
            throw new InvalidArgumentException('options must be an array of cURL multi options when using the "multiplex" option.');
        }
        $this->options = $multiOptions;
        if (\is_array($multiOptions)) {
            $this->addConnectionCapOptions($options);
            if ($this->multiplexDisabled) {
                $this->options[\CURLMOPT_PIPELINING] = 0;
                $this->requiredOptions[\CURLMOPT_PIPELINING] = \true;
            }
        }
        unset($this->_mh);
    }
    public function __get($name)
    {
        if ($name !== '_mh') {
            throw new BadMethodCallException("Can not get other property as '_mh'.");
        }
        $multiHandle = \curl_multi_init();
        try {
            foreach ($this->options as $option => $value) {
                if (\true === @curl_multi_setopt($multiHandle, $option, $value)) {
                    continue;
                }
                if (isset($this->requiredOptions[$option])) {
                    throw new InvalidArgumentException(\sprintf('Unable to apply the cURL multi option %s; it was rejected by the runtime libcurl.', self::formatCurlMultiOption($option)));
                }
                \trigger_error(\sprintf('Unable to apply the cURL multi option %s; it was ignored by the runtime libcurl.', self::formatCurlMultiOption($option)), \E_USER_WARNING);
            }
        } catch (Throwable $e) {
            try {
                \curl_multi_close($multiHandle);
            } catch (Throwable $ignored) {
            }
            throw $e;
        }
        $this->_mh = $multiHandle;
        return $this->_mh;
    }
    public function __destruct()
    {
        if (isset($this->_mh)) {
            ++$this->multiExecDepth;
            try {
                \curl_multi_close($this->_mh);
            } catch (Throwable $e) {
            } finally {
                --$this->multiExecDepth;
                unset($this->_mh);
            }
        }
        $this->handles = [];
        $this->delays = [];
        $this->deferredCancels = [];
        $this->deferredAdds = [];
        $this->activeProxyTunnelSignatures = [];
        $this->activeProxyTunnelHandles = [];
        $this->active = 0;
    }
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        HostValidator::assertRequestHost($request);
        if ($this->connectionCapsApplied && \defined('CURLOPT_SHARE') && isset($options['curl']) && \is_array($options['curl']) && \array_key_exists((int) \constant('CURLOPT_SHARE'), $options['curl'])) {
            throw new InvalidArgumentException('The request-level CURLOPT_SHARE cURL option cannot be combined with CurlMultiHandler connection cap options because Guzzle cannot verify that an external shared connection pool honors cURL multi connection caps.');
        }
        $easy = $this->factory->create($request, $options);
        try {
            $this->rejectMultiplexPipeliningConflict($easy, $options);
            $this->applyMultiplexNone($easy, $options);
            $this->applyProxyTunnelOwnership($easy);
        } catch (Throwable $e) {
            try {
                $this->factory->release($easy);
            } catch (Throwable $releaseFailure) {
            }
            throw $e;
        }
        $id = (int) $easy->handle;
        $waitToken = new stdClass();
        $promise = null;
        $promise = new Promise(function () use ($id, $waitToken, $easy, &$promise): void {
            try {
                $idReused = $this->multiExecDepth > 0 ? $this->failNestedWait($id, $waitToken) : $this->executeUntil($id, $waitToken);
            } catch (Throwable $e) {
                throw $this->discardInterruptedRequest($id, $waitToken, $e);
            }
            P\Utils::queue()->run();
            if (!P\State::isPending($promise)) {
                return;
            }
            $stalled = $idReused ? 'its native cURL handle ID was reused by another request' : 'its entry was removed without settling';
            $message = \sprintf('Waiting on cURL multi handler transfer %d cannot make progress (%s).', $id, $stalled);
            $promise->reject(new RequestException($message, $easy->request, $easy->response));
        }, function () use ($id, $waitToken) {
            return $this->cancel($id, $waitToken);
        });
        $entry = ['easy' => $easy, 'deferred' => $promise, 'wait_token' => $waitToken];
        try {
            $this->addRequest($entry);
        } catch (Throwable $e) {
            throw $this->discardPendingRequest($id, $entry, $e);
        }
        return $promise;
    }
    private function rejectMultiplexPipeliningConflict(EasyHandle $easy, array $options): void
    {
        $multiplex = $options['multiplex'] ?? null;
        if (null === $multiplex) {
            return;
        }
        if (\defined('CURLOPT_PIPEWAIT') && isset($options['curl']) && \is_array($options['curl']) && \array_key_exists((int) \constant('CURLOPT_PIPEWAIT'), $options['curl'])) {
            throw new InvalidArgumentException('The "multiplex" request option cannot be combined with the raw CURLOPT_PIPEWAIT cURL option on the cURL multi handler; remove the raw option.');
        }
        if (Multiplexing::WAIT === $multiplex && !$easy->usesPipewait) {
            return;
        }
        if (!\in_array($multiplex, [Multiplexing::WAIT, Multiplexing::REQUIRE_EAGER, Multiplexing::REQUIRE_WAIT], \true)) {
            return;
        }
        if ($this->multiplexDisabled) {
            throw new InvalidArgumentException('The "multiplex" request option cannot be combined with a CurlMultiHandler whose "multiplex" option is Multiplexing::NONE; remove the handler option or set the request option to "eager".');
        }
        if (!\is_array($this->options) || !\array_key_exists(\CURLMOPT_PIPELINING, $this->options)) {
            return;
        }
        $pipelining = $this->options[\CURLMOPT_PIPELINING];
        if (!\is_scalar($pipelining)) {
            throw new InvalidArgumentException('The CurlMultiHandler CURLMOPT_PIPELINING option must be an integer when combined with the "multiplex" request option.');
        }
        $multiplexBit = \defined('CURLPIPE_MULTIPLEX') ? \CURLPIPE_MULTIPLEX : 2;
        if (((int) $pipelining & $multiplexBit) !== 0) {
            return;
        }
        throw new InvalidArgumentException('The "multiplex" request option cannot be combined with a CurlMultiHandler CURLMOPT_PIPELINING option that disables multiplexing; set CURLMOPT_PIPELINING to CURLPIPE_MULTIPLEX, remove the option, or set the "multiplex" option to "eager".');
    }
    private function applyMultiplexNone(EasyHandle $easy, array $options): void
    {
        if (Multiplexing::NONE !== ($options['multiplex'] ?? null) || $this->multiplexDisabled) {
            return;
        }
        if (\defined('CURLMOPT_PIPELINING') && \is_array($this->options) && \array_key_exists(\CURLMOPT_PIPELINING, $this->options)) {
            throw new InvalidArgumentException('The "multiplex" request option cannot be Multiplexing::NONE alongside a raw CURLMOPT_PIPELINING cURL multi option; replace the raw option with the "multiplex" cURL multi handler option.');
        }
        if ($this->customHandleFactory) {
            throw new InvalidArgumentException('The "multiplex" request option can only be Multiplexing::NONE on a CurlMultiHandler with a custom "handle_factory" when the handler\'s own "multiplex" option is Multiplexing::NONE, because the guarantee is enforced against the native easy handle the factory controls.');
        }
        $version = $easy->request->getProtocolVersion();
        if ('2' === $version || '2.0' === $version) {
            throw new InvalidArgumentException('The "multiplex" request option can only be Multiplexing::NONE for an HTTP/1.x request on a CurlMultiHandler that permits multiplexing; set the "multiplex" client or CurlMultiHandler constructor option to Multiplexing::NONE to disable multiplexing for every transfer, or send the request with its "version" option set to "1.1".');
        }
        if (isset($options['curl']) && \is_array($options['curl'])) {
            foreach (['CURLOPT_HTTP_VERSION', 'CURLOPT_HTTPAUTH', 'CURLOPT_PROXYAUTH', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_HTTPHEADER', 'CURLOPT_ALTSVC', 'CURLOPT_ALTSVC_CTRL', 'CURLOPT_PROXYTYPE'] as $constant) {
                if (\defined($constant) && \array_key_exists((int) \constant($constant), $options['curl'])) {
                    throw new InvalidArgumentException(\sprintf('The "multiplex" request option cannot be Multiplexing::NONE combined with the raw %s cURL option on a CurlMultiHandler that permits multiplexing; remove the raw option, or set the "multiplex" client or CurlMultiHandler constructor option to Multiplexing::NONE.', $constant));
                }
            }
        }
        if (Psr7\Utils::caselessContains($easy->request->getHeaderLine('Expect'), '100-continue')) {
            throw new InvalidArgumentException('The "multiplex" request option cannot be Multiplexing::NONE for a request carrying an "Expect: 100-continue" header on a CurlMultiHandler that permits multiplexing; remove the explicitly supplied "Expect" header, set the "expect" request option to false to prevent it being added automatically, or set the "multiplex" client or CurlMultiHandler constructor option to Multiplexing::NONE.');
        }
        if (CurlVersion::supportsHttpVersionReuseMatching()) {
            return;
        }
        if (\true !== curl_setopt($easy->handle, \CURLOPT_FRESH_CONNECT, \true)) {
            throw new InvalidArgumentException('Unable to set cURL option CURLOPT_FRESH_CONNECT.');
        }
    }
    private static function triggerConflictingCurlMultiOptionDeprecations(array $options): void
    {
        if ($options === []) {
            return;
        }
        $conflictingOptions = self::conflictingCurlMultiOptions();
        $sinceOverrides = self::conflictingCurlMultiOptionSinceOverrides();
        foreach ($options as $option => $_) {
            if (\array_key_exists($option, $conflictingOptions)) {
                \trigger_deprecation('guzzlehttp/guzzle', $sinceOverrides[$option] ?? '7.14', \sprintf('Passing %s in the cURL multi handler "options" is deprecated; guzzlehttp/guzzle 8.0 will reject this option. Use %s instead.', self::formatCurlMultiOption($option), $conflictingOptions[$option]));
            }
        }
    }
    private static function conflictingCurlMultiOptionSinceOverrides(): array
    {
        if (!\defined('CURLMOPT_PIPELINING')) {
            return [];
        }
        return [\CURLMOPT_PIPELINING => '7.15'];
    }
    private static function hasConnectionCapOption(array $options): bool
    {
        foreach (self::CONNECTION_CAP_OPTIONS as $name => $_) {
            if (($options[$name] ?? null) !== null) {
                return \true;
            }
        }
        return \false;
    }
    private static function rejectConnectionCapOptionConflicts(array $constructorOptions, array $multiOptions): void
    {
        foreach (self::CONNECTION_CAP_OPTIONS as $name => $constant) {
            if (($constructorOptions[$name] ?? null) === null || !\defined($constant)) {
                continue;
            }
            $option = \constant($constant);
            if (\array_key_exists($option, $multiOptions)) {
                throw new InvalidArgumentException(\sprintf('%s conflicts with a %s entry in the "options" array.', $name, $constant));
            }
        }
    }
    private function addConnectionCapOptions(array $options): void
    {
        foreach (self::CONNECTION_CAP_OPTIONS as $name => $constant) {
            $value = $options[$name] ?? null;
            if ($value === null) {
                continue;
            }
            if (!\is_int($value) || $value < 1) {
                throw new InvalidArgumentException(\sprintf('%s must be a positive integer.', $name));
            }
            CurlVersion::ensureConnectionCapsSupported($name);
            $option = \constant($constant);
            if (\array_key_exists($option, $this->options)) {
                throw new InvalidArgumentException(\sprintf('%s conflicts with a %s entry in the "options" array.', $name, $constant));
            }
            $this->options[$option] = $value;
            $this->requiredOptions[$option] = \true;
            $this->connectionCapsApplied = \true;
        }
    }
    private static function formatCurlMultiOption($option): string
    {
        if (!\is_int($option)) {
            return \sprintf('"%s"', $option);
        }
        static $names = null;
        if (null === $names) {
            $names = [];
            foreach (\get_defined_constants(\true)['curl'] ?? [] as $name => $value) {
                if (\is_int($value) && \strpos($name, 'CURLMOPT_') === 0 && !isset($names[$value])) {
                    $names[$value] = $name;
                }
            }
        }
        if (isset($names[$option])) {
            return \sprintf('%s (%d)', $names[$option], $option);
        }
        return (string) $option;
    }
    private static function conflictingCurlMultiOptions(): array
    {
        static $options = null;
        if ($options !== null) {
            return $options;
        }
        $options = [];
        self::addConflictingCurlMultiOption($options, 'CURLMOPT_MAX_HOST_CONNECTIONS', 'the "max_host_connections" client option or cURL multi handler option');
        self::addConflictingCurlMultiOption($options, 'CURLMOPT_MAX_TOTAL_CONNECTIONS', 'the "max_total_connections" client option or cURL multi handler option');
        self::addConflictingCurlMultiOption($options, 'CURLMOPT_PIPELINING', 'Multiplexing::NONE via the "multiplex" cURL multi handler or client option to disable multiplexing, or remove the raw option for the runtime default (multiplexing defaults on from libcurl 7.62, except 7.65.0 and 7.65.1)');
        return $options;
    }
    private static function addConflictingCurlMultiOption(array &$options, string $constant, string $replacement): void
    {
        if (!\defined($constant)) {
            return;
        }
        $value = \constant($constant);
        if (\is_int($value)) {
            $options[$value] = $replacement;
        }
    }
    private function applyProxyTunnelOwnership(EasyHandle $easy): void
    {
        $signature = $easy->proxyTunnelSignature;
        if ($signature === null || $signature === $this->proxyTunnelOwner) {
            return;
        }
        if ($this->proxyTunnelOwner === null) {
            $this->proxyTunnelOwner = $signature;
            return;
        }
        if ($this->handles === [] && 0 === $this->multiExecDepth && 0 === $this->messageProcessingDepth && $this->deferredCancels === []) {
            if (isset($this->_mh)) {
                \curl_multi_close($this->_mh);
                unset($this->_mh);
            }
            $this->proxyTunnelOwner = $signature;
            return;
        }
        $this->isolateProxyTunnelTransfer($easy);
    }
    private function addCurlHandle(EasyHandle $easy): void
    {
        $this->isolateFromForeignActiveProxyTunnel($easy);
        $result = curl_multi_add_handle($this->_mh, $easy->handle);
        if (\CURLM_OK !== $result) {
            if (\PHP_VERSION_ID < 80226 || \PHP_VERSION_ID >= 80300 && \PHP_VERSION_ID < 80314) {
                \curl_multi_remove_handle($this->_mh, $easy->handle);
            }
            throw new RequestException(\sprintf('Unable to add the cURL handle to the cURL multi handler: %s (%d).', (string) \curl_multi_strerror($result), $result), $easy->request);
        }
        $this->markProxyTunnelActive($easy);
        $id = (int) $easy->handle;
        if (isset($this->handles[$id])) {
            $this->handles[$id]['attached'] = \true;
        }
    }
    private function removeCompletedHandleFromMulti(int $id, $handle): void
    {
        $this->removeHandleFromMulti($handle);
        $this->unmarkProxyTunnelActiveById($id);
    }
    private function removeHandleFromMulti($handle): bool
    {
        ++$this->multiExecDepth;
        try {
            return \CURLM_OK === \curl_multi_remove_handle($this->_mh, $handle);
        } finally {
            --$this->multiExecDepth;
            $this->finishDeferredWork();
        }
    }
    private function isolateFromForeignActiveProxyTunnel(EasyHandle $easy): void
    {
        $signature = $easy->proxyTunnelSignature;
        if ($signature === null || $this->activeProxyTunnelSignatures === []) {
            return;
        }
        if (\count($this->activeProxyTunnelSignatures) === 1 && isset($this->activeProxyTunnelSignatures[$signature])) {
            return;
        }
        $this->isolateProxyTunnelTransfer($easy);
    }
    private function isolateProxyTunnelTransfer(EasyHandle $easy): void
    {
        foreach (self::PROXY_TUNNEL_ISOLATION_OPTIONS as $name) {
            try {
                $applied = curl_setopt($easy->handle, (int) \constant($name), \true);
            } catch (Throwable $e) {
                throw new RequestException(self::proxyTunnelIsolationFailureMessage($name), $easy->request, null, $e);
            }
            if (\true !== $applied) {
                throw new RequestException(self::proxyTunnelIsolationFailureMessage($name), $easy->request);
            }
        }
    }
    private static function proxyTunnelIsolationFailureMessage(string $name): string
    {
        return \sprintf('Unable to apply the %s cURL option required to isolate the transfer from foreign proxy tunnel connections.', $name);
    }
    private function markProxyTunnelActive(EasyHandle $easy): void
    {
        $signature = $easy->proxyTunnelSignature;
        if ($signature === null) {
            return;
        }
        $id = (int) $easy->handle;
        if (isset($this->activeProxyTunnelHandles[$id])) {
            if ($this->activeProxyTunnelHandles[$id] === $signature) {
                return;
            }
            $this->unmarkProxyTunnelActiveById($id);
        }
        $this->activeProxyTunnelHandles[$id] = $signature;
        $this->activeProxyTunnelSignatures[$signature] = ($this->activeProxyTunnelSignatures[$signature] ?? 0) + 1;
    }
    private function unmarkProxyTunnelActive(EasyHandle $easy): void
    {
        $this->unmarkProxyTunnelActiveById((int) $easy->handle);
    }
    private function unmarkProxyTunnelActiveById(int $id): void
    {
        if (!isset($this->activeProxyTunnelHandles[$id])) {
            return;
        }
        $signature = $this->activeProxyTunnelHandles[$id];
        unset($this->activeProxyTunnelHandles[$id]);
        if (!isset($this->activeProxyTunnelSignatures[$signature])) {
            return;
        }
        --$this->activeProxyTunnelSignatures[$signature];
        if ($this->activeProxyTunnelSignatures[$signature] <= 0) {
            unset($this->activeProxyTunnelSignatures[$signature]);
        }
    }
    public function tick(): void
    {
        $this->tickFor(null, null);
    }
    private function tickFor(?int $targetId, $waitToken): void
    {
        if ($this->delays && 0 === $this->multiExecDepth) {
            $currentTime = Utils::currentTime();
            foreach ($this->delays as $id => $delay) {
                if ($currentTime >= $delay) {
                    $entry = $this->handles[$id];
                    unset($this->delays[$id]);
                    try {
                        $this->addCurlHandle($entry['easy']);
                    } catch (Throwable $e) {
                        $rejection = $this->discardPendingRequest($id, $entry, $e);
                        if (P\State::isPending($entry['deferred'])) {
                            $entry['deferred']->reject($rejection);
                        }
                    }
                }
            }
        }
        do {
            P\Utils::queue()->add(Closure::fromCallable([$this, 'tickInQueue']));
            P\Utils::queue()->run();
            if ($this->multiExecDepth > 0) {
                return;
            }
            if (isset($this->_mh)) {
                $this->processMessages();
            }
        } while (!P\Utils::queue()->isEmpty());
        if (!isset($this->_mh)) {
            return;
        }
        if ($targetId !== null && !$this->hasRequest($targetId, $waitToken)) {
            return;
        }
        if ($this->active && \curl_multi_select($this->_mh, $this->effectiveSelectTimeout()) === -1) {
            \usleep(250);
        }
        do {
            $exec = $this->executeMulti();
            if ($exec === \CURLM_CALL_MULTI_PERFORM) {
                \curl_multi_select($this->_mh, $this->effectiveSelectTimeout());
            }
        } while ($exec === \CURLM_CALL_MULTI_PERFORM);
        $this->processMessages();
    }
    private function tickInQueue(): void
    {
        if ($this->multiExecDepth > 0) {
            return;
        }
        if (!isset($this->_mh)) {
            return;
        }
        $exec = $this->executeMulti();
        if ($exec === \CURLM_CALL_MULTI_PERFORM) {
            \curl_multi_select($this->_mh, 0);
            P\Utils::queue()->add(Closure::fromCallable([$this, 'tickInQueue']));
        }
    }
    private function executeMulti(): int
    {
        ++$this->multiExecDepth;
        try {
            return \curl_multi_exec($this->_mh, $this->active);
        } finally {
            --$this->multiExecDepth;
            $this->finishDeferredWork();
        }
    }
    private function finishDeferredWork(): void
    {
        if ($this->multiExecDepth > 0 || $this->finishingDeferredWork) {
            return;
        }
        $this->finishingDeferredWork = \true;
        try {
            $failure = null;
            do {
                $this->cleanupDeferredCancels($failure);
                $this->flushDeferredAdds();
            } while ($this->deferredCancels !== [] || $this->deferredAdds !== []);
            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            $this->finishingDeferredWork = \false;
        }
    }
    public function execute(): void
    {
        if ($this->multiExecDepth > 0) {
            throw new LogicException('Cannot run the cURL multi event loop from inside a cURL callback; the callback must return before transfers can progress.');
        }
        $queue = P\Utils::queue();
        while ($this->handles || !$queue->isEmpty()) {
            if (!$this->active && $this->delays && $queue->isEmpty()) {
                \usleep($this->timeToNext());
            }
            $this->tick();
        }
    }
    /**
     * @param object $waitToken
     */
    private function executeUntil(int $id, $waitToken): bool
    {
        $queue = P\Utils::queue();
        while ($this->hasRequest($id, $waitToken)) {
            if (!$this->active && isset($this->delays[$id]) && $queue->isEmpty()) {
                \usleep($this->timeToNext());
            }
            $this->tickFor($id, $waitToken);
        }
        $idReused = isset($this->handles[$id]);
        if (!$queue->isEmpty()) {
            $queue->run();
        }
        return $idReused;
    }
    private function hasRequest(int $id, $waitToken = null): bool
    {
        if (!isset($this->handles[$id])) {
            return \false;
        }
        return $waitToken === null || ($this->handles[$id]['wait_token'] ?? null) === $waitToken;
    }
    private function addRequest(array $entry): void
    {
        $easy = $entry['easy'];
        $id = (int) $easy->handle;
        $entry['attached'] = \false;
        $displaced = $this->handles[$id] ?? null;
        if ($displaced !== null) {
            unset($this->handles[$id], $this->delays[$id], $this->deferredAdds[$id]);
            if (P\State::isPending($displaced['deferred'])) {
                $message = \sprintf('cURL multi handler transfer %d was displaced by another request that reused its native cURL handle ID.', $id);
                $displaced['deferred']->reject(new RequestException($message, $displaced['easy']->request, $displaced['easy']->response));
            }
        }
        $this->handles[$id] = $entry;
        if (!empty($easy->options['delay'])) {
            $this->delays[$id] = Utils::currentTime() + $easy->options['delay'] / 1000;
        } elseif ($this->multiExecDepth > 0) {
            $this->deferredAdds[$id] = $entry['wait_token'] ?? null;
        } else {
            $this->addCurlHandle($easy);
        }
    }
    private function discardPendingRequest(int $id, array $entry, Throwable $failure): Throwable
    {
        unset($this->handles[$id], $this->delays[$id], $this->deferredAdds[$id]);
        try {
            $this->factory->release($entry['easy']);
        } catch (Throwable $e) {
        }
        return $failure;
    }
    /**
     * @param object $token
     */
    private function failNestedWait(int $id, $token): bool
    {
        if (!$this->hasRequest($id, $token)) {
            return isset($this->handles[$id]);
        }
        $entry = $this->handles[$id];
        $failure = new RequestException('Cannot synchronously wait for a transfer from inside a cURL callback on the same cURL multi handler; the callback must return before the transfer can progress.', $entry['easy']->request, $entry['easy']->response);
        if (!empty($entry['attached'])) {
            unset($this->handles[$id], $this->delays[$id], $this->deferredAdds[$id]);
            $this->deferredCancels[$id] = ['easy' => $entry['easy'], 'attached' => \true];
        } else {
            $this->discardPendingRequest($id, $entry, $failure);
        }
        $entry['deferred']->reject($failure);
        return \false;
    }
    /**
     * @param object $waitToken
     */
    private function discardInterruptedRequest(int $id, $waitToken, Throwable $failure): Throwable
    {
        try {
            $this->cancel($id, $waitToken);
        } catch (Throwable $e) {
        }
        return $failure;
    }
    private function flushDeferredAdds(): void
    {
        if ($this->deferredAdds === []) {
            return;
        }
        $adds = $this->deferredAdds;
        $this->deferredAdds = [];
        foreach ($adds as $id => $token) {
            if (!$this->hasRequest($id, $token)) {
                continue;
            }
            $entry = $this->handles[$id];
            try {
                $this->addCurlHandle($entry['easy']);
            } catch (Throwable $e) {
                $rejection = $this->discardPendingRequest($id, $entry, $e);
                if (P\State::isPending($entry['deferred'])) {
                    $entry['deferred']->reject($rejection);
                }
            }
        }
    }
    private function cancel($id, $waitToken = null): bool
    {
        if (!is_int($id)) {
            \trigger_deprecation('guzzlehttp/guzzle', '7.4', 'Not passing an int to %s::%s() is deprecated and will cause an error in 8.0.', __CLASS__, __FUNCTION__);
        }
        if (!isset($this->handles[$id]) || $waitToken !== null && ($this->handles[$id]['wait_token'] ?? null) !== $waitToken) {
            return \false;
        }
        $entry = $this->handles[$id];
        $easy = $entry['easy'];
        $attached = !empty($entry['attached']);
        unset($this->delays[$id], $this->deferredAdds[$id], $this->handles[$id]);
        if ($this->multiExecDepth > 0) {
            $this->deferredCancels[$id] = ['easy' => $easy, 'attached' => $attached];
            return \true;
        }
        $this->cleanupCancelledHandle($easy, $attached);
        return \true;
    }
    private function cleanupDeferredCancels(?Throwable &$failure): void
    {
        if ($this->deferredCancels === []) {
            return;
        }
        $entries = $this->deferredCancels;
        $this->deferredCancels = [];
        foreach ($entries as $entry) {
            try {
                $this->cleanupCancelledHandle($entry['easy'], $entry['attached']);
            } catch (Throwable $e) {
                if ($failure === null) {
                    $failure = $e;
                }
            }
        }
    }
    private function cleanupCancelledHandle(EasyHandle $easy, bool $attached): void
    {
        $handle = $easy->handle;
        $detached = \true;
        $failure = null;
        if ($attached) {
            try {
                $detached = $this->removeHandleFromMulti($handle);
            } catch (Throwable $e) {
                $failure = $e;
            }
        }
        $failure = $failure ?? $easy->callbackException;
        $this->unmarkProxyTunnelActive($easy);
        if ($detached) {
            \curl_setopt($handle, \CURLOPT_HEADERFUNCTION, null);
            \curl_setopt($handle, \CURLOPT_READFUNCTION, null);
            \curl_setopt($handle, \CURLOPT_WRITEFUNCTION, null);
            \curl_setopt($handle, \CURLOPT_PROGRESSFUNCTION, null);
            if (\defined('CURLOPT_PREREQFUNCTION')) {
                \curl_setopt($handle, (int) \constant('CURLOPT_PREREQFUNCTION'), null);
            }
        }
        if (\PHP_VERSION_ID < 80000) {
            try {
                \curl_close($handle);
            } catch (Throwable $e) {
                if ($failure === null) {
                    $failure = $e;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
    private function processMessages(): void
    {
        ++$this->messageProcessingDepth;
        try {
            while ($done = \curl_multi_info_read($this->_mh)) {
                if ($done['msg'] !== \CURLMSG_DONE) {
                    continue;
                }
                if (!isset($done['handle'])) {
                    continue;
                }
                $id = (int) $done['handle'];
                $this->removeCompletedHandleFromMulti($id, $done['handle']);
                if (!isset($this->handles[$id])) {
                    continue;
                }
                $entry = $this->handles[$id];
                unset($this->handles[$id], $this->delays[$id]);
                $entry['easy']->errno = $done['result'];
                try {
                    $result = CurlFactory::finish($this, $entry['easy'], $this->factory);
                } catch (Throwable $e) {
                    if (P\State::isPending($entry['deferred'])) {
                        $entry['deferred']->reject($e);
                    }
                    continue;
                }
                if (P\State::isPending($entry['deferred'])) {
                    $entry['deferred']->resolve($result);
                }
            }
        } finally {
            --$this->messageProcessingDepth;
        }
    }
    private function effectiveSelectTimeout()
    {
        if ($this->delays === []) {
            return $this->selectTimeout;
        }
        return \min($this->selectTimeout, $this->secondsToNext());
    }
    private function secondsToNext(): float
    {
        $currentTime = Utils::currentTime();
        $nextTime = \PHP_FLOAT_MAX;
        foreach ($this->delays as $time) {
            if ($time < $nextTime) {
                $nextTime = $time;
            }
        }
        return \max(0.0, $nextTime - $currentTime);
    }
    private function timeToNext(): int
    {
        return (int) \min(\PHP_INT_MAX, $this->secondsToNext() * 1000000);
    }
}
