<?php

declare(strict_types=1);

namespace Octomind;

/** Analysis/IDE declarations only. Never autoload: implemented by ext-octomind. */
final class NativeSocket
{
    private function __construct()
    {
    }

    public static function connect(string $url, int $timeout, #[\SensitiveParameter] ?string $token = null): self
    {
    }

    public function send(string $text): void
    {
    }

    public function receive(): ?string
    {
    }

    public function disconnect(): void
    {
    }
}
