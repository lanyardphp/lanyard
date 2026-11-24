<?php

namespace Lanyard\Connect;

use Closure;
use Psr\Http\Message\StreamInterface;

/**
 * Where curl writes an answer's body for CappedAnswer: it takes at most
 * $maxBytes in all, and a write that would go past them takes nothing, so
 * curl stops the transfer (a short write is CURLE_WRITE_ERROR) and $onOver
 * is called. Otherwise the stream it wraps, which is the answer's body.
 * Its twin is core's CappedSink, in its Security namespace (neither package
 * requires the other): change both.
 *
 * @internal
 */
final class CappedSink implements StreamInterface
{
    private int $written = 0;

    /** @param  Closure(): void  $onOver */
    public function __construct(private readonly StreamInterface $stream, private readonly int $maxBytes, private readonly Closure $onOver) {}

    public function write(string $string): int
    {
        if ($this->written + strlen($string) > $this->maxBytes) {
            ($this->onOver)();

            return 0;
        }

        $written = $this->stream->write($string);
        $this->written += $written;

        return $written;
    }

    public function __toString(): string
    {
        return (string) $this->stream;
    }

    public function close(): void
    {
        $this->stream->close();
    }

    public function detach()
    {
        return $this->stream->detach();
    }

    public function getSize(): ?int
    {
        return $this->stream->getSize();
    }

    public function tell(): int
    {
        return $this->stream->tell();
    }

    public function eof(): bool
    {
        return $this->stream->eof();
    }

    public function isSeekable(): bool
    {
        return $this->stream->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->stream->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->stream->rewind();
    }

    public function isWritable(): bool
    {
        return $this->stream->isWritable();
    }

    public function isReadable(): bool
    {
        return $this->stream->isReadable();
    }

    public function read(int $length): string
    {
        return $this->stream->read($length);
    }

    public function getContents(): string
    {
        return $this->stream->getContents();
    }

    public function getMetadata(?string $key = null)
    {
        return $this->stream->getMetadata($key);
    }
}
