<?php

declare(strict_types=1);

use Octomind\Client;

require dirname(__DIR__) . '/vendor/autoload.php';

$prompt = $argv[1] ?? throw new InvalidArgumentException('Usage: php examples/chat.php "your message"');
$client = new Client(getenv('OCTOMIND_URL') ?: 'ws://127.0.0.1:8080', getenv('OCTOMIND_SERVER_TOKEN') ?: null);
try {
    $client->bind(requestId: 'bind');
    $sent = false;
    while (($event = $client->receive()) !== null) {
        if ($event->type === 'error') {
            throw new RuntimeException(json_encode($event, JSON_THROW_ON_ERROR));
        }
        // Only the session greeting carries the allocated ID; the welcome status does not.
        if (!$sent && $event->type === 'status' && is_string($event->session_id ?? null)) {
            $sent = true;
            $session = $event->session_id;
            $client->message($session, $prompt, requestId: 'prompt');
        } elseif ($event->type === 'assistant' && is_string($event->content ?? null)) {
            echo $event->content, PHP_EOL;
        } elseif ($event->type === 'cost' && ($event->request_id ?? null) === 'prompt') {
            // This one-shot example exits after its own turn, not after background work.
            return;
        }
    }
    throw new RuntimeException('Connection closed before the turn completed');
} finally {
    $client->disconnect();
}
