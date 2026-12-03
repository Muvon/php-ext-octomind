<?php

declare(strict_types=1);

namespace Octomind;

/** Analysis/IDE declarations for ext-octomind's I/O-free WebSocket client. */
final class NativeCodec
{
    public function __construct(string $url)
    {
    }

    public function handshake(): bool
    {
    }

    public function feed(string $bytes): void
    {
    }

    public function drain(): string
    {
    }

    public function send(string $bytes, bool $binary): void
    {
    }

    /** @return array{int,string}|null */
    public function receive(): ?array
    {
    }
}
