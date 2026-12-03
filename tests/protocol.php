<?php

declare(strict_types=1);

use Octomind\Client;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers.php';

$peer = proc_open(
    ['cargo', 'run', '--locked', '--quiet', '--example', 'test-peer'],
    [1 => ['pipe', 'w'], 2 => STDERR],
    $pipes,
    dirname(__DIR__),
);
if (!is_resource($peer)) {
    throw new RuntimeException('Cannot launch test peer');
}
try {
    $url = trim((string) fgets($pipes[1]));
    check(str_starts_with($url, 'ws://'), 'Missing peer address');
    $client = new Client($url, timeoutSeconds: 10);
    $events = file(__DIR__ . '/events.jsonl', FILE_IGNORE_NEW_LINES);
    if ($events === false) {
        throw new RuntimeException('Missing event fixtures');
    }
    foreach ($events as $json) {
        $expected = json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        check(serialize($client->receive()) === serialize($expected), "Event mismatch: $json");
    }

    expectFailure(fn () => $client->message('s', str_repeat('a', 10 * 1024 * 1024)), Exception::class, '10 MiB');
    expectFailure(fn () => $client->message('s', "\xff"), JsonException::class);
    $client->bind();
    $cursor = ['stream' => 'epoch', 'after' => 0];
    $client->bind('s', '/work', 'assistant', $cursor, ['commands_v1', 'elicitation_v1'], 'b');
    $client->message('s', '', [[
        'id' => '0123456789ABCDEFGHIJKLMN',
        'kind' => 'audio',
        'media_type' => 'audio/wav',
        'name' => 'test.wav',
        'size' => 42,
    ]], 'm');
    $client->message('s', 'hello 🌍');
    $client->command('s', 'model', ['list'], 'cmd');
    $client->cancel('s', 'c');
    $client->closeSession('s', 'end');
    $client->runLog('s', 'r');
    $client->runLog('s', 'r', true, 'log');
    $client->answer('s', 'question', ['action' => 'accept', 'content' => []], 'answer');
    $client->answer('s', 'question', ['action' => 'decline']);
    $client->observe();
    $client->observe([['session_id' => 's', 'stream' => 'epoch', 'after' => 4]]);

    expectFailure($client->receive(...), JsonException::class);
    expectFailure($client->receive(...), UnexpectedValueException::class);
    expectFailure($client->receive(...), UnexpectedValueException::class);
    check($client->receive() === null, 'Peer close was not reported');
    expectFailure(fn () => $client->bind(), Exception::class, 'closed');
    $client->disconnect();

    $binary = new Client($url);
    expectFailure($binary->receive(...), Exception::class, 'text');
    $oversize = new Client($url);
    expectFailure($oversize->receive(...), Exception::class, 'too long');
    $last = new Client($url);
    $last->disconnect();
    $last->disconnect();
    expectFailure(fn () => new Client('https://localhost'), Exception::class, 'ws://');
    expectFailure(fn () => new Client($url, timeoutSeconds: 0), Exception::class, 'positive');
    fclose($pipes[1]);
} catch (Throwable $e) {
    proc_terminate($peer);
    proc_close($peer);
    throw $e;
}
check(proc_close($peer) === 0, 'Peer rejected the client transcript');
echo "Protocol and transport tests passed\n";
