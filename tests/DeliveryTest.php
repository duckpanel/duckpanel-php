<?php

declare(strict_types=1);

use Duckpanel\ServerClient;
use Duckpanel\Spool;
use Duckpanel\Transport;
use PHPUnit\Framework\TestCase;

final class DeliveryTest extends TestCase
{
    private string $key;
    private string $path;
    /** @var list<string> */
    private array $sent = [];
    /** @var list<string> */
    private array $warnings = [];
    /** @var list<ServerClient> */
    private array $clients = [];
    /** @var list<string> */
    private array $wire = [];
    private int $status = 204;

    protected function setUp(): void
    {
        $this->key = bin2hex(random_bytes(12));
        $this->path = Spool::path($this->key);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->shutdown();
        }
        foreach (glob($this->path . '*') ?: [] as $file) {
            unlink($file);
        }
    }

    /** @param array<mixed> $options */
    private function client(array $options = []): ServerClient
    {
        return $this->clients[] = new ServerClient($this->key, $options + [
            'endpoint' => 'http://127.0.0.1',
            'logger' => function (string $message): void {
                $this->warnings[] = $message;
            },
            'transport' => function (string $body): int {
                $this->wire[] = $body;
                $this->sent[] = str_starts_with($body, "\x1f\x8b") ? (string)gzdecode($body) : $body;
                return $this->status;
            },
        ]);
    }

    /** @return list<array{event:string,distinct_id:string,props:array<string,mixed>}> */
    private function deliveredEvents(): array
    {
        self::assertCount(1, $this->sent);
        /** @var array{events:list<array{event:string,distinct_id:string,props:array<string,mixed>}>} $body */
        $body = json_decode($this->sent[0], true, flags: JSON_THROW_ON_ERROR);
        return $body['events'];
    }

    public function testTimerPropertiesAndContext(): void
    {
        $now = 10;
        $client = $this->client(['default_props' => ['default' => 1], 'clock' => function () use (&$now): int {
            return $now;
        }]);
        $timer = $client->time('u-9', 'job');
        $now += 40;
        $timer->end(['ok' => true]);
        $timer->end();
        $context = $client->context('bound', ['ctx' => 1]);
        $context->time('job')->end();
        $context->time('job', ['distinct_id' => 'other'])->end();
        $client->shutdown();
        $events = $this->deliveredEvents();
        self::assertSame(['u-9', 'bound', 'other'], array_column($events, 'distinct_id'));
        self::assertSame(['$timing', '$timing', '$timing'], array_column($events, 'event'));
        self::assertSame([
            '$platform' => 'server', '$runtime' => 'php', '$runtime_version' => PHP_VERSION,
            'ok' => true, '$name' => 'job', '$duration_ms' => 40,
        ], $events[0]['props']);
        foreach ($events as $event) {
            self::assertArrayNotHasKey('ctx', $event['props']);
        }
        self::assertSame(['duckpanel: timer already ended'], $this->warnings);
    }

    public function testTimerRefusalsAreInert(): void
    {
        $client = $this->client();
        $invalid = $this->client(['endpoint' => 'invalid']);
        $closed = $this->client();
        $pending = $closed->time('u', 'job');
        $closed->shutdown();
        $pending->end();
        self::assertContains('duckpanel: call after shutdown', $this->warnings);

        foreach ([
            [$invalid, 'u', 'job'],
            [$closed, 'u', 'job'],
            [$client, '', 'job'],
            [$client, 4, 'job'],
            [$client, null, 'job'],
            [$client, 'u', ''],
            [$client, 'u', str_repeat('é', 256)],
        ] as [$source, $id, $name]) {
            $count = count($this->warnings);
            $timer = $source->time($id, $name);
            self::assertCount($count + 1, $this->warnings);
            $timer->end();
            self::assertCount($count + 1, $this->warnings);
        }
        $client->shutdown();
        self::assertSame([], $this->sent);
    }

    public function testTimerDurations(): void
    {
        $now = 0;
        $client = $this->client(['clock' => function () use (&$now): float {
            return $now;
        }]);
        foreach ([86400001, 86400000, 1.4, 2.5, -0.1, INF, NAN] as $elapsed) {
            $now = 0;
            $timer = $client->time('u', 'job');
            $now = $elapsed;
            $timer->end();
        }
        $client->shutdown();
        self::assertCount(4, $this->warnings);
        self::assertSame([86400000, 1, 3], array_column(array_column($this->deliveredEvents(), 'props'), '$duration_ms'));
    }

    public function testTimerInvalidPropertiesConsumeHandle(): void
    {
        $client = $this->client();
        foreach ([['$x' => 1], ['big' => str_repeat('x', 9000)], ['deep' => [[[[1]]]]], array_fill(0, 251, true)] as $props) {
            $timer = $client->time('u', 'job');
            $timer->end($props);
            self::assertCount(1, $this->warnings);
            $timer->end();
            self::assertSame('duckpanel: timer already ended', $this->warnings[1]);
            $this->warnings = [];
        }
        $client->shutdown();
        self::assertSame([], $this->sent);
    }

    public function testTimerDefaultClock(): void
    {
        $client = $this->client();
        $client->time('u', 'job')->end();
        $client->shutdown();
        $event = $this->deliveredEvents()[0];
        self::assertSame('$timing', $event['event']);
        self::assertIsInt($event['props']['$duration_ms']);
        self::assertGreaterThanOrEqual(0, $event['props']['$duration_ms']);
    }

    public function testTrackDeliversOnlyTheValidEventAfterReservedTiming(): void
    {
        $client = $this->client();
        $client->track('u', '$timing');
        $client->track('u', 'ok');
        $client->shutdown();
        self::assertCount(1, $this->sent);
        $body = json_decode($this->sent[0], true);
        self::assertIsArray($body);
        self::assertIsArray($body['events']);
        self::assertSame(['ok'], array_column($body['events'], 'event'));
    }

    public function testCliNeverSpools(): void
    {
        $this->status = 503;
        $client = $this->client(['shutdown_timeout_ms' => 50]);
        $client->track('id', 'offline');
        $client->endRequest();
        self::assertSame(['undelivered' => 1], $client->shutdown());
        self::assertSame([], glob($this->path . '*'));
    }

    public function testCliDoesNotBlockOnStalledRequest(): void
    {
        if (!function_exists('curl_multi_init')) {
            self::markTestSkipped('requires curl');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        try {
            $client = $this->client([
                'transport' => null, 'endpoint' => 'http://' . stream_socket_get_name($socket, false),
                'flush_at' => 1, 'request_timeout_ms' => 1000, 'shutdown_timeout_ms' => 50,
            ]);
            $start = microtime(true);
            $client->track('id', 'first');
            $client->track('id', 'second');
            self::assertLessThan(.5, microtime(true) - $start);
            $deadline = microtime(true) + 1;
            do {
                $client->poll();
                $read = [$socket];
                $write = $except = null;
                $ready = stream_select($read, $write, $except, 0, 10000);
            } while ($ready === 0 && microtime(true) < $deadline);
            self::assertSame(1, $ready);
            $peer = stream_socket_accept($socket, 0);
            self::assertIsResource($peer);
            self::assertSame(['undelivered' => 2], $client->shutdown());
        } finally {
            if (is_resource($peer ?? null)) {
                fclose($peer);
            }
            fclose($socket);
        }
    }

    private function drainSpool(?string $name = null, ?Closure $transport = null): void
    {
        $spool = new Spool($this->key, 100, 50, function (string $message): void {
            $this->warnings[] = $message;
        });
        $events = $name === null ? [] : [json_encode(['event' => $name], JSON_THROW_ON_ERROR)];
        $drops = 0;
        $spool->drain($events, $drops, $transport ?? function (string $body): int {
            $this->wire[] = $body;
            $this->sent[] = $body;
            return $this->status;
        }, 1000, null);
    }

    public function testRestart(): void
    {
        self::assertSame(sys_get_temp_dir() . '/duckpanel/ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad.json', Spool::path('abc'));
        $this->status = 429;
        $start = microtime(true);
        $this->drainSpool('one');
        self::assertSame(0600, fileperms($this->path) & 0777);
        $state = json_decode((string)file_get_contents($this->path), true);
        self::assertIsArray($state);
        self::assertIsArray($state['batches']);
        self::assertIsArray($state['batches'][0]);
        $due = $state['batches'][0]['due'];
        self::assertGreaterThanOrEqual($start + .8, $due);
        self::assertLessThanOrEqual(microtime(true) + 1.2, $due);
        $this->drainSpool();
        self::assertCount(1, $this->sent);
        usleep(1210000);
        $start = microtime(true);
        $this->drainSpool();
        $state = json_decode((string)file_get_contents($this->path), true);
        self::assertIsArray($state);
        self::assertIsArray($state['batches']);
        self::assertIsArray($state['batches'][0]);
        self::assertSame(2, $state['batches'][0]['attempts']);
        self::assertGreaterThanOrEqual($start + 1.6, $state['batches'][0]['due']);
        self::assertLessThanOrEqual(microtime(true) + 2.4, $state['batches'][0]['due']);
        $this->status = 200;
        usleep(2410000);
        $this->drainSpool();
        self::assertSame(array_fill(0, 3, $this->wire[0]), $this->wire);
        self::assertFileDoesNotExist($this->path);
    }

    public function testCorruption(): void
    {
        $this->drainSpool();
        file_put_contents($this->path, '{"batches":[{}]}');
        $this->drainSpool('one');
        self::assertCount(1, $this->warnings);
        self::assertCount(1, $this->sent);
        self::assertFileDoesNotExist($this->path);
    }

    public function testQueuedEventsEvictRetryBeforeNextFlush(): void
    {
        $this->status = 503;
        $client = $this->client(['max_queued_events' => 100, 'flush_at' => 500]);
        $client->track('id', 'old');
        $client->flush();
        $this->status = 200;
        for ($i = 0; $i < 100; $i++) {
            $client->track('id', "event$i");
        }
        usleep(1210000);
        $client->poll();
        self::assertCount(1, $this->sent);
        $client->flush();
        self::assertStringContainsString('"dropped":1', $this->sent[1]);
    }

    public function testCap(): void
    {
        $this->status = 503;
        $client = $this->client(['max_queued_events' => 100, 'flush_at' => 500]);
        $client->track('id', 'old');
        $client->flush();
        $this->status = 201;
        for ($i = 0; $i < 102; $i++) {
            $client->track('id', "event$i");
        }
        $client->flush();
        $client->track('id', 'next');
        $client->endRequest();
        self::assertStringContainsString('"dropped":3', $this->sent[1]);
        self::assertStringContainsString('"events":[{"event":"event2"', $this->sent[1]);
        self::assertSame(100, substr_count($this->sent[1], '"distinct_id"'));
        self::assertStringNotContainsString('dropped', $this->sent[2]);
    }

    public function testCaptureErrorWithoutContextIdUsesServer(): void
    {
        $client = $this->client();
        $client->context(null)->captureError(new Exception());
        $client->endRequest();

        self::assertSame([], $this->warnings);
        $body = json_decode($this->sent[0], true);
        self::assertIsArray($body);
        self::assertIsArray($body['events']);
        self::assertSame(['$server'], array_column($body['events'], 'distinct_id'));
    }

    public function testContexts(): void
    {
        $client = $this->client(['default_props' => ['x' => 0]]);
        $a = $client->context('a', ['x' => 1]);
        $b = $client->context('b', ['x' => 2]);
        $line = __LINE__ + 1;
        $client->captureError(new Exception());
        $a->captureError(new Exception());
        $a->captureError(new Exception(), ['distinct_id' => 'explicit']);
        $a->captureError(new Exception(), ['distinct_id' => '']);
        $a->captureError(new Exception(), ['distinct_id' => 4]);
        $client->captureError(new Exception(), ['distinct_id' => 4]);
        $client->captureError(new Exception(), ['distinct_id' => null]);
        $b->track('override', ['x' => 3], ['distinct_id' => 'c']);
        $a->track('large', array_fill(0, 252, true));
        $b->increment('visits');
        $client->endRequest();
        self::assertCount(5, $this->warnings);
        $body = $this->sent[0];
        $events = json_decode($body, true);
        self::assertIsArray($events);
        self::assertIsArray($events['events']);
        self::assertSame(['$server', 'a', 'explicit', 'c', 'b'], array_column($events['events'], 'distinct_id'));
        $explicit = $events['events'][2];
        self::assertIsArray($explicit);
        self::assertIsArray($explicit['props']);
        self::assertSame(1, $explicit['props']['x']);
        foreach ([$line, $line + 1] as $i => $number) {
            $event = $events['events'][$i];
            self::assertIsArray($event);
            self::assertIsArray($event['props']);
            $frames = $event['props']['$frames'];
            self::assertIsArray($frames);
            self::assertIsArray($frames[0]);
            self::assertSame(__FILE__, $frames[0]['file']);
            self::assertSame($number, $frames[0]['line']);
        }
        self::assertStringContainsString('"x":3', $body);
        self::assertStringContainsString('"$add":{"visits":1}', $body);
    }

    public function testEndpointResolution(): void
    {
        self::assertSame('https://ingest.duckpanel.io', ServerClient::DEFAULT_ENDPOINT);
        self::assertSame(ServerClient::DEFAULT_ENDPOINT, ServerClient::resolveEndpoint());
        foreach ([null, '', '   ', "\t\n"] as $value) {
            self::assertSame(ServerClient::DEFAULT_ENDPOINT, ServerClient::resolveEndpoint($value));
        }
        foreach (['https://ingest.acme.dev', 'https://ingest.acme.dev///', 'http://localhost:8090/duckpanel/'] as $url) {
            self::assertSame(rtrim($url, '/'), ServerClient::resolveEndpoint($url));
        }
    }

    public function testInvalidEndpointThenValidInit(): void
    {
        foreach (['ftp://x.example', 'x.example', 'https://x.example/?a=1', 'https://x.example/#f', 42] as $value) {
            $client = $this->client(['endpoint' => $value]);
            $client->track('id', 'ignored');
            $client->flush();
            self::assertSame([], $this->sent);
            self::assertSame(['duckpanel: invalid endpoint; expected an http(s) base URL without query or fragment'], $this->warnings);
            $this->warnings = [];
            $client->__construct($this->key, ['endpoint' => 'http://127.0.0.1', 'transport' => function (string $body): int {
                $this->sent[] = $body;
                return 204;
            }]);
            $client->track('id', 'delivered');
            $client->flush();
            self::assertCount(1, $this->sent);
            $this->sent = [];
        }
    }

    public function testSettingsAndCli(): void
    {
        $this->client(['endpoint' => 'ftp://x'])->track('id', 'disabled');
        $client = $this->client(['flush_at' => 0, 'flush_interval_ms' => 1, 'max_queued_events' => 1, 'shutdown_timeout_ms' => 61000]);
        $client->__construct('ignored');
        $client->track(event: 'missing');
        self::assertCount(7, $this->warnings);
        $client->setUserProperties('a', ['x' => 1]);
        $client->context('b')->setOnce(['x' => 2]);
        self::assertCount(2, $this->sent);
        self::assertStringContainsString('"$set":{"x":1}', $this->sent[0]);
        self::assertStringContainsString('"$set_once":{"x":2}', $this->sent[1]);
        self::assertFileDoesNotExist($this->path);
    }

    public function testShutdown(): void
    {
        $client = $this->client(['shutdown_timeout_ms' => 0]);
        $client->track('id', 'pending');
        self::assertSame(['undelivered' => 1], $client->shutdown());
        $client->flush();
        self::assertCount(2, $this->warnings);
        self::assertStringContainsString('1', $this->warnings[0]);
        self::assertSame([], $this->sent);
    }

    public function testConcurrentMerge(): void
    {
        $key = $this->key;
        $this->drainSpool('first', function (string $body) use ($key): int {
            $this->sent[] = str_starts_with($body, "\x1f\x8b") ? (string)gzdecode($body) : $body;
            if (count($this->sent) === 1) {
                $code = <<<'CODE'
require 'vendor/autoload.php';
$spool = new Duckpanel\Spool($argv[1], 100, 50, fn()=>exit(2));
$events = ['{"event":"second"}'];
$drops = 0;
$spool->drain($events, $drops, fn()=>exit(3), 1000, null);
CODE;
                $process = proc_open([PHP_BINARY, '-r', $code, $key], [], $pipes);
                if (!is_resource($process) || proc_close($process) !== 0) {
                    $this->warnings[] = 'second sender';
                }
            }
            return 200;
        });
        $this->drainSpool();
        self::assertSame([], $this->warnings);
        self::assertCount(2, $this->sent);
        self::assertStringContainsString('first', $this->sent[0]);
        self::assertStringContainsString('second', $this->sent[1]);
    }

    public function testAutomaticHooks(): void
    {
        foreach (["throw new Exception('uncaught');", "trigger_error('fatal', E_USER_ERROR);"] as $statement) {
            [$exit, $out] = $this->runAutomatic($statement);
            self::assertStringContainsString('"$mechanism":"exception"', $out);
            if (str_starts_with($statement, 'throw')) {
                self::assertStringStartsWith("chained\n", $out);
                self::assertSame(1, substr_count($out, "chained\n"));
                self::assertSame(0, $exit);
            } else {
                self::assertNotSame(0, $exit);
                /** @var array{events:list<array{props:array<string,list<array<string,mixed>>>}>} $batch */
                $batch = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
                $frames = $batch['events'][0]['props']['$frames'];
                self::assertCount(1, $frames);
                self::assertSame('', $frames[0]['function']);
            }
            self::assertSame(1, substr_count($out, '"event":"$error"'));
            self::assertStringContainsString('"$frames":[{"file":"Standard input code"', $out);
            self::assertStringContainsString('"distinct_id":"$server"', $out);
            self::assertStringContainsString('"$fatal":true', $out);
        }
    }

    public function testRequestedExit(): void
    {
        [$exit, $out] = $this->runAutomatic('exit(3);');
        self::assertSame(3, $exit);
        self::assertStringNotContainsString('$error', $out);
    }

    public function testInterrupt(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            self::markTestSkipped('Requires pcntl and posix');
        }
        [$exit, $out] = $this->runAutomatic('pcntl_async_signals(true); pcntl_signal(SIGINT, fn() => exit(130)); posix_kill(getmypid(), SIGINT);');
        self::assertSame(130, $exit);
        self::assertStringNotContainsString('$error', $out);
    }

    /** @return array{int,string} */
    private function runAutomatic(string $statement): array
    {
        $code = <<<'CODE'
<?php
require 'vendor/autoload.php';
set_exception_handler(function () { echo "chained\n"; });
$c = new Duckpanel\ServerClient($argv[1], [
    'endpoint'=>'http://127.0.0.1', 'capture_errors'=>true,
    'transport'=>function ($body) {
        echo function_exists('gzdecode') ? gzdecode($body) : $body;
        return 200;
    },
]);
CODE;
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '--', $this->key], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $code . "\n" . $statement);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        return [$exit, $out];
    }

    public function testHttp(): void
    {
        foreach ([0, 429, 500, 599] as $status) {
            self::assertTrue(Transport::retry($status));
        }
        foreach ([204, 301, 400, 600] as $status) {
            self::assertFalse(Transport::retry($status));
        }
        foreach ([true, false] as $streams) {
            $code = <<<'CODE'
$s = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($s,false)."\n";
$c = stream_socket_accept($s,3);
if (!$c) exit(2);
while (($line = fgets($c)) && trim($line)!=='') {
    echo $line;
    if (preg_match('/^Content-Length: (\d+)/i',$line,$m)) $length=(int)$m[1];
}
echo stream_get_contents($c,$length);
fwrite($c,"HTTP/1.1 202 Accepted\r\nContent-Length: 0\r\n\r\n");
CODE;
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            try {
                $url = 'http://' . trim((string)fgets($pipes[1]));
                $send = new Transport($url . '/prefix', 'a+b', $streams);
                $body = Transport::encode('{"ok":1}');
                self::assertSame(202, $send($body, 2000));
                $wire = (string)stream_get_contents($pipes[1]);
                self::assertStringStartsWith('POST /prefix/v1/batch?key=a%2Bb HTTP/', $wire);
                self::assertStringContainsString('Content-Type: application/json', $wire);
                self::assertNotSame('', $body);
                self::assertTrue(str_ends_with($wire, $body));
                if (function_exists('gzdecode')) {
                    self::assertSame('{"ok":1}', gzdecode($body));
                    self::assertStringContainsString('Content-Encoding: gzip', $wire);
                }
            } finally {
                fclose($pipes[1]);
                proc_close($process);
            }
        }
    }
}
