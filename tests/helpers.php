<?php

declare(strict_types=1);

/** @phpstan-assert true $ok */
function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @param class-string<Throwable> $class */
function expectFailure(callable $action, string $class, string $contains = ''): void
{
    try {
        $action();
    } catch (Throwable $e) {
        if ($e instanceof $class && str_contains($e->getMessage(), $contains)) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $class containing '$contains'");
}

/** Consume one message; receiving advances the native parser. */
function checkMessage(\Octomind\NativeCodec $codec, int $opcode, string $payload): void
{
    check($codec->receive() === [$opcode, $payload], 'Wrong message from codec');
}

/** Decode one short client frame, checking the opcode, FIN, mask bit and payload. */
function checkFrame(string $wire, int $opcode, string $expected): void
{
    check(strlen($wire) === 6 + strlen($expected), 'Wrong frame size');
    check(ord($wire[0]) === (128 | $opcode) && ord($wire[1]) === (128 | strlen($expected)), 'Wrong frame header');
    $mask = substr($wire, 2, 4);
    check((substr($wire, 6) ^ str_repeat($mask, 1 + intdiv(strlen($expected), 4))) === $expected, 'Bad payload');
}
