<?php

declare(strict_types=1);

namespace Spooled\Realtime;

use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Makes the streams as Guzzle would and keeps the connection they are made from,
 * so that its read timeout can be changed after the answer has arrived.
 *
 * @internal
 */
final class TransportCapture implements StreamFactoryInterface
{
    /** @var resource|null */
    private $connection;

    public function setReadTimeout(float $seconds): void
    {
        if (is_resource($this->connection)) {
            stream_set_timeout($this->connection, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000));
        }
    }

    public function createStream(string $content = ''): StreamInterface
    {
        return (new HttpFactory())->createStream($content);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return (new HttpFactory())->createStreamFromFile($filename, $mode);
    }

    public function createStreamFromResource($resource): StreamInterface
    {
        $this->connection = $resource;

        return (new HttpFactory())->createStreamFromResource($resource);
    }
}
