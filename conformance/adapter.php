<?php

declare(strict_types=1);

use Duckpanel\Context;
use Duckpanel\Lifetime;
use Duckpanel\ServerClient;
use Duckpanel\Timer;

ini_set('display_errors', 'stderr');
require dirname(__DIR__) . '/vendor/autoload.php';

/** @param array<string,mixed> $message */
function reply(array $message): void
{
    fwrite(STDOUT, json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}

function warning(string $text): void
{
    reply(['warning' => $text]);
}

final class Adapter
{
    private ?ServerClient $client = null;
    /** @var array<string,Context> */
    private array $handles = [];
    /** @var array<string,Timer> */
    private array $timers = [];
    private float $now = 0.0;
    private int $sequence = 0;
    private bool $closed = false;

    public function poll(): void
    {
        if (!$this->closed) {
            $this->client?->poll();
        }
    }

    public function endRequest(): void
    {
        $this->handles = [];
        $this->client?->endRequest();
    }

    /** @param array{cmd:string,endpoint?:mixed,key?:string,options?:array<mixed>,props?:array<mixed>,distinct_id?:mixed,type?:mixed,group_id?:mixed,context?:string|array<mixed>,message?:string,event?:string,ttl?:array<string,int>,time_ms?:int,advance_ms?:int|float,name?:string,timer?:string} $call */
    public function command(array $call): mixed
    {
        $cmd = $call['cmd'];
        $options = $call['options'] ?? [];
        if ($cmd === 'ttl_days') {
            return Lifetime::days($call['ttl'] ?? [], $call['time_ms'] ?? 0);
        }
        if ($cmd === 'endpoint') {
            return ServerClient::resolveEndpoint($call['endpoint'] ?? null, warning(...));
        }
        if ($cmd === 'init') {
            $options['clock'] = fn (): float => $this->now;
            $options['logger'] = warning(...);
            if ($this->client) {
                $this->client->__construct($call['key'] ?? '', $options);
            } else {
                $this->client = new ServerClient($call['key'] ?? '', $options);
            }
            return null;
        }
        if (!in_array($cmd, ['clock', 'time', 'time_end', 'track', 'group', 'set', 'set_once', 'add', 'capture_error', 'context', 'flush', 'shutdown', 'close', 'request_end'], true)) {
            throw new RuntimeException('unsupported command');
        }
        $client = $this->client;
        if (!$client) {
            warning('duckpanel: call before init');
            return null;
        }
        $props = $call['props'] ?? [];
        $context = $call['context'] ?? null;
        $handle = is_string($context) ? ($this->handles[$context] ?? throw new RuntimeException('unknown context')) : null;
        $id = array_key_exists('distinct_id', $call) ? $call['distinct_id'] : $handle?->distinctId;
        if ($handle) {
            $options['context'] = $handle;
        }
        switch ($cmd) {
            case 'clock':
                $this->now += $call['advance_ms'] ?? 0;
                $this->poll();
                break;
            case 'time':
                $name = $call['name'] ?? '';
                $key = 'timer-' . ++$this->sequence;
                $this->timers[$key] = $handle
                    ? $handle->time($name, array_intersect_key($call, ['distinct_id' => true]))
                    : $client->time($call['distinct_id'] ?? null, $name);
                return $key;
            case 'time_end':
                $timer = $this->timers[$call['timer'] ?? ''] ?? throw new RuntimeException('unknown timer');
                $timer->end($props);
                break;
            case 'context':
                $name = 'context-' . ++$this->sequence;
                $this->handles[$name] = $client->context($id, $props);
                return $name;
            case 'group':
                $client->group($id, $call['type'] ?? '', $call['group_id'] ?? null, $call['props'] ?? null, $options);
                break;
            case 'track':
                $client->track($id, $call['event'] ?? '', $props, $options);
                break;
            case 'set':
                $client->setUserProperties($id, $props, $options);
                break;
            case 'set_once':
                $client->setOnce($id, $props, $options);
                break;
            case 'add':
                foreach ($props as $key => $amount) {
                    if (!is_int($amount) && !is_float($amount)) {
                        throw new InvalidArgumentException('Expected numeric increment');
                    }
                    $client->increment($id, (string)$key, $amount, $options);
                }
                break;
            case 'capture_error':
                $error = new Exception($call['message'] ?? '');
                if ($handle) {
                    $handle->captureError($error, array_intersect_key($call, ['distinct_id' => true]));
                } else {
                    $client->captureError($error, array_intersect_key($call, ['distinct_id' => true, 'context' => true]));
                }
                break;
            case 'flush':
                $client->flush();
                break;
            case 'shutdown':
            case 'close':
                $this->closed = true;
                return $client->shutdown();
        }
        return null;
    }
}

$capabilities = ['server', 'context', 'per_request', 'instances', 'exceptions', 'release_on_events', 'groups'];
if (function_exists('gzencode')) {
    $capabilities[] = 'gzip';
}
reply(['hello' => ['sdk' => 'php', 'version' => '0.1.0', 'contract' => '1.3', 'capabilities' => $capabilities, 'skips' => (object)[]]]);
$adapter = new Adapter();
while (true) {
    $read = [STDIN];
    $write = $except = null;
    $adapter->poll();
    if (!stream_select($read, $write, $except, 0, 10000)) {
        continue;
    }
    $line = fgets(STDIN);
    if ($line === false) {
        break;
    }
    /** @var array{id:int,cmd:string} $call */
    $call = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    try {
        reply(['id' => $call['id'], 'ok' => true, 'value' => $adapter->command($call)]);
    } catch (Throwable $error) {
        reply(['id' => $call['id'], 'ok' => false, 'error' => $error->getMessage()]);
    }
    if ($call['cmd'] === 'request_end') {
        $adapter->endRequest();
    } elseif ($call['cmd'] === 'close') {
        break;
    }
}
