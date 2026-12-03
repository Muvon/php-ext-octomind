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
