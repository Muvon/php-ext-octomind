<?php

declare(strict_types=1);

namespace Octomind;

use stdClass;
use UnexpectedValueException;

/**
 * One ordered, full-duplex connection. Sending never consumes replies.
 *
 * @phpstan-type Cursor array{stream: string, after: int}
 * @phpstan-type Mark array{session_id: string, stream: string, after: int}
 * @phpstan-type Attachment array{
 *     id: string, kind: 'image'|'audio'|'video', media_type: string, name: string, size: int
 * }
 */
final readonly class Client
{
    private NativeSocket $socket;

    public function __construct(string $url, #[\SensitiveParameter] ?string $token = null, int $timeoutSeconds = 90)
    {
        $this->socket = NativeSocket::connect($url, $timeoutSeconds, $token);
    }

    /**
     * Create or resume a session. Opt into commands_v1 / elicitation_v1 on each bind as needed.
     *
     * @param Cursor|null $resume
     * @param list<string> $capabilities
     */
    public function bind(
        ?string $sessionId = null,
        ?string $cwd = null,
        ?string $role = null,
        ?array $resume = null,
        array $capabilities = [],
        ?string $requestId = null,
    ): void {
        $this->send('session', [
            'session_id' => $sessionId,
            'cwd' => $cwd,
            'role' => $role,
            'resume' => $resume,
            'capabilities' => $capabilities ?: null,
        ], $requestId);
    }

    /** @param list<Attachment> $attachments References to media already staged on the server. */
    public function message(
        string $sessionId,
        string $content,
        array $attachments = [],
        ?string $requestId = null,
    ): void {
        $this->send('message', [
            'session_id' => $sessionId,
            'content' => $content,
            'attachments' => $attachments ?: null,
        ], $requestId);
    }

    /** @param list<string> $args */
    public function command(string $sessionId, string $command, array $args = [], ?string $requestId = null): void
    {
        $this->send('command', [
            'session_id' => $sessionId,
            'command' => $command,
            'args' => $args ?: null,
        ], $requestId);
    }

    public function cancel(string $sessionId, ?string $requestId = null): void
    {
        $this->send('cancel', ['session_id' => $sessionId], $requestId);
    }

    /** Unload a server session, not the WebSocket. */
    public function closeSession(string $sessionId, ?string $requestId = null): void
    {
        $this->send('close', ['session_id' => $sessionId], $requestId);
    }

    public function runLog(string $sessionId, string $runId, bool $summary = false, ?string $requestId = null): void
    {
        $this->send('run_log', [
            'session_id' => $sessionId,
            'run_id' => $runId,
            'summary' => $summary,
        ], $requestId);
    }

    /** @param array{action: 'accept'|'decline'|'cancel', content?: stdClass|array<string, mixed>, _meta?: mixed} $result */
    public function answer(string $sessionId, string $id, array $result, ?string $requestId = null): void
    {
        if (isset($result['content'])) {
            $result['content'] = (object) $result['content'];
        }
        $this->send('elicitation_response', [
            'session_id' => $sessionId,
            'id' => $id,
            'result' => $result,
        ], $requestId);
    }

    /** @param list<Mark> $sessions Replay marks, not a session filter. Use a dedicated connection. */
    public function observe(array $sessions = []): void
    {
        $this->send('observe', ['sessions' => $sessions ?: null], null);
    }

    /**
     * Read one JSON object, including errors and observer envelopes. Null means closed.
     * Keep objects distinct from lists and oversized JSON integers exact (as strings).
     *
     * @return (stdClass&object{type: string})|null
     */
    public function receive(): ?stdClass
    {
        $text = $this->socket->receive();
        if ($text === null) {
            return null;
        }
        $event = json_decode($text, false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$event instanceof stdClass || !isset($event->type) || !is_string($event->type)) {
            throw new UnexpectedValueException('Expected an Octomind object with a string type');
        }
        /** @var stdClass&object{type: string} $event Validated above. */
        return $event;
    }

    public function disconnect(): void
    {
        $this->socket->disconnect();
    }

    /** @param array<string, mixed> $fields */
    private function send(string $type, array $fields, ?string $requestId): void
    {
        $frame = ['type' => $type] + $fields + ['request_id' => $requestId];
        $this->socket->send(json_encode(
            array_filter($frame, static fn (mixed $value): bool => $value !== null),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }
}
