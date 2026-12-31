<?php

declare(strict_types=1);

namespace Rasuvaeff\Payments\Tests\Support\Sim;

use Psr\Http\Message\StreamInterface;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * A body whose rewind and reads are fault points: PSR-7 lets both throw a
 * `\RuntimeException`.
 */
final readonly class FaultyStream implements StreamInterface
{
    public function __construct(
        private StreamInterface $inner,
        private Faults $faults,
    ) {}

    #[\Override]
    public function __toString(): string
    {
        return $this->getContents();
    }

    #[\Override]
    public function close(): void
    {
        $this->inner->close();
    }

    #[\Override]
    public function detach()
    {
        return $this->inner->detach();
    }

    #[\Override]
    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    #[\Override]
    public function tell(): int
    {
        return $this->inner->tell();
    }

    #[\Override]
    public function eof(): bool
    {
        return $this->inner->eof();
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    #[\Override]
    public function rewind(): void
    {
        $this->faults->around('body.rewind', function (): void {
            $this->inner->rewind();
        });
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new \RuntimeException('Not writable');
    }

    #[\Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function read(int $length): string
    {
        return $this->faults->around('body.read', fn(): string => $this->inner->read($length));
    }

    #[\Override]
    public function getContents(): string
    {
        return $this->faults->around('body.read', fn(): string => $this->inner->getContents());
    }

    #[\Override]
    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
