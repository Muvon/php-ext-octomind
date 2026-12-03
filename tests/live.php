<?php

declare(strict_types=1);

use Octomind\Client;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/helpers.php';

/** Read through asynchronous events, but never swallow an unexpected server error. */
$until = static function (Client $client, string $type, ?string $id = null): stdClass {
    while (($event = $client->receive()) !== null) {
        if ($event->type === $type && ($id === null || ($event->request_id ?? null) === $id)) {
            return $event;
        }
        if ($event->type === 'error') {
            throw new RuntimeException(json_encode($event, JSON_THROW_ON_ERROR));
        }
    }
    throw new RuntimeException("Unexpected EOF waiting for $type");
};

$url = $argv[1] ?? throw new InvalidArgumentException('Expected a test URL');
$cwd = $argv[2] ?? throw new InvalidArgumentException('Expected a test directory');
$token = (string) getenv('OCTOMIND_SERVER_TOKEN');
expectFailure(fn () => new Client($url, 'incorrect'), Exception::class, '401');
expectFailure(fn () => new Client(str_replace('127.0.0.1', 'localhost', $url), $token), Exception::class, 'handshake');
$c = new Client($url, $token, 10);
$until($c, 'status');
$o = new Client($url, $token, 10);
$o->observe();
$until($o, 'observing');
$o->cancel('sdk');
check($until($o, 'error')->message === 'observer connections are read-only', 'Observer accepted a write');
$c->bind('sdk', $cwd, 'task_refiner', capabilities: ['commands_v1', 'elicitation_v1'], requestId: 'bind');
$ack = $until($c, 'ack', 'bind');
$stream = $ack->stream;
check(is_array($ack->commands) && count($ack->commands) > 0 && is_string($stream), 'No commands or stream');
$until($c, 'status');
$until($o, 'stream_open');
$c->command('sdk', 'info', requestId: 'info');
$until($c, 'ack', 'info');
check(isset($until($c, 'status')->data), 'Command did not complete');
$c->message('sdk', '', [[
    'id' => '0123456789ABCDEFGHIJKLMN',
    'kind' => 'audio',
    'media_type' => 'audio/wav',
    'name' => 'missing.wav',
    'size' => 42,
]], 'missing-media');
$until($c, 'ack', 'missing-media');
$until($c, 'error', 'missing-media'); // Pre-turn rejection: there will be no cost frame.
$c->message('sdk', 'Test the loopback model', requestId: 'prompt');
$until($c, 'ack', 'prompt');
check($until($c, 'assistant')->content === 'fixture reply', 'Missing assistant response');
$cost = $until($c, 'cost', 'prompt');
$seq = $cost->stream_seq;
check(is_int($seq) && $seq > 0, 'Missing turn boundary');
$until($o, 'observed');
$c->disconnect();

$c = new Client($url, $token, 10);
$c->bind('sdk', resume: ['stream' => $stream, 'after' => $seq - 1], requestId: 'resume');
check($until($c, 'ack', 'resume')->resumed === true, 'Server rejected a held cursor');
check($until($c, 'cost', 'prompt')->stream_seq === $cost->stream_seq, 'Lost replay');
$until($c, 'status');
$c->cancel('sdk', 'idle');
$until($c, 'ack', 'idle');
$c->runLog('sdk', 'tap-test-run1', true, 'log');
check(isset($until($c, 'run_log', 'log')->error), 'Expected missing run');
$c->answer('sdk', 'absent', ['action' => 'cancel'], 'answer');
check($until($c, 'error', 'answer')->code === 'elicitation_gone', 'Expected elicitation_gone');
$c->closeSession('sdk', 'close');
$until($c, 'ack', 'close');
$until($c, 'status');
$until($o, 'stream_closed');
$c->disconnect();
$o->disconnect();
echo "Live Octomind session, replay, observer and verified TLS passed\n";
