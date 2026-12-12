<?php

namespace Staatic\Vendor\GuzzleHttp\Handler;

use BadMethodCallException;
use Staatic\Vendor\GuzzleHttp\Psr7;
use Staatic\Vendor\GuzzleHttp\Psr7\Response;
use Staatic\Vendor\GuzzleHttp\Utils;
use Staatic\Vendor\Psr\Http\Message\RequestInterface;
use Staatic\Vendor\Psr\Http\Message\ResponseInterface;
use Staatic\Vendor\Psr\Http\Message\StreamInterface;
final class EasyHandle
{
    public $handle;
    public $sink;
    public $headers = [];
    public $trailers = [];
    public $usesPipewait = \false;
    public $sendsBody = \false;
    public $response;
    public $clearedResponse;
    public $responseStartCode = 0;
    public $request;
    public $options = [];
    public $errno = 0;
    public $bodyRewindPending = \false;
    public $bodyRewindSkipped = \false;
    public $effectiveProxy;
    public $proxyTunnelSignature;
    public $onHeadersException;
    public $callbackException;
    public $createResponseException;
    public function createResponse(): void
    {
        $this->response = null;
        [$ver, $status, $reason, $headers] = HeaderProcessor::parseHeaders($this->headers);
        $normalizedKeys = Utils::normalizeHeaderKeys($headers);
        if (isset($this->options['decode_content']) && $this->options['decode_content'] !== \false && isset($normalizedKeys['content-encoding'])) {
            $headers['x-encoded-content-encoding'] = $headers[$normalizedKeys['content-encoding']];
            unset($headers[$normalizedKeys['content-encoding']]);
            if (isset($normalizedKeys['content-length'])) {
                $headers['x-encoded-content-length'] = $headers[$normalizedKeys['content-length']];
                foreach (\array_keys($headers) as $name) {
                    if (Psr7\Utils::caselessEquals((string) $name, 'Content-Length')) {
                        unset($headers[$name]);
                    }
                }
            }
        }
        $this->response = new Response($status, $headers, $this->sink, $ver, $reason);
    }
    public function __get($name)
    {
        $msg = $name === 'handle' ? 'The EasyHandle has been released' : 'Invalid property: ' . $name;
        throw new BadMethodCallException($msg);
    }
}
