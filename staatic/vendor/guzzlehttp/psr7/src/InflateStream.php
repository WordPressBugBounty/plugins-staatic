<?php

declare (strict_types=1);
namespace Staatic\Vendor\GuzzleHttp\Psr7;

use Staatic\Vendor\Psr\Http\Message\StreamInterface;
final class InflateStream implements StreamInterface
{
    use StreamDecoratorTrait;
    private $stream;
    private $source;
    public function __construct(StreamInterface $stream)
    {
        $this->source = $stream;
        $inflated = self::inflate($stream);
        $this->stream = $stream->isSeekable() ? $inflated : new NoSeekStream($inflated);
    }
    public function close(): void
    {
        $this->source = null;
        $this->stream->close();
    }
    public function detach()
    {
        $this->source = null;
        return $this->stream->detach();
    }
    public function seek($offset, $whence = \SEEK_SET): void
    {
        if (!\is_int($offset)) {
            \trigger_deprecation('guzzlehttp/psr7', '2.11', 'Passing %s to StreamInterface::seek() is deprecated; guzzlehttp/psr7 3.0 requires int for $offset.', \get_debug_type($offset));
        }
        if (!\is_int($whence)) {
            \trigger_deprecation('guzzlehttp/psr7', '2.11', 'Passing %s to StreamInterface::seek() is deprecated; guzzlehttp/psr7 3.0 requires int for $whence.', \get_debug_type($whence));
        }
        $this->stream->seek($offset, $whence);
        if ($offset === 0 && $whence === \SEEK_SET && $this->source !== null) {
            $this->stream = self::inflate($this->source);
        }
    }
    private static function inflate(StreamInterface $stream): Stream
    {
        $resource = StreamWrapper::getResource($stream);
        stream_filter_append($resource, 'zlib.inflate', \STREAM_FILTER_READ, ['window' => 15 + 32]);
        return new Stream($resource);
    }
}
