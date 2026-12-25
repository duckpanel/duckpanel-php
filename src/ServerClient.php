<?php

declare(strict_types=1);

namespace Duckpanel;

final class ServerClient
{
    public const DEFAULT_ENDPOINT = 'https://ingest.duckpanel.io';
    private const CLI = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    private ?Transport $transport = null;
    private Events $events;
    private Spool $spool;
    private \Closure $send;
    private bool $closed = false;
    private bool $uncaught = false;
    private int $size;
    private int $cap;
    private int $interval;
    private int $timeout;
    private int $budget;
    private int $oldest = 0;
    private int $drops = 0;
    private int $remaining = 0;
    /** @var list<string> */
    private array $queue = [];
    /** @var array<mixed> */
    private array $options = [];

    /** @param array<mixed> $options */
    public function __construct(string $projectKey, array $options = [])
    {
        if (isset($this->events)) {
            $this->warn('duckpanel: already initialized');
            return;
        }
        $this->options = $options;
        $url = self::resolveEndpoint($options['endpoint'] ?? null, $this->warn(...));
        if ($url === null) {
            return;
        }
        $this->size = $this->number('flush_at', 50, 1, 500);
        $this->interval = $this->number('flush_interval_ms', 10000, 1000, 600000);
        $this->cap = $this->number('max_queued_events', 10000, 100, 100000);
        $this->budget = $this->number('shutdown_timeout_ms', 5000, 0, 60000);
        $this->timeout = $this->number('request_timeout_ms', 30000, 1, PHP_INT_MAX);
        $transport = $options['transport'] ?? null;
        $this->transport = new Transport($url, $projectKey);
        $this->send = is_callable($transport) ? $transport(...) :
            (self::CLI ? $this->transport->poll(...) : ($this->transport)(...));
        $this->spool = new Spool($projectKey, $this->cap, $this->size, $this->warn(...));
        $this->events = new Events($options, self::now(), $this->warn(...));
        if ($options['capture_errors'] ?? false) {
            $previous = set_exception_handler(function (\Throwable $error) use (&$previous): void {
                $this->uncaught = true;
                if (!$this->closed) {
                    $this->automatic($error);
                }
                if ($previous === null) {
                    throw $error;
                }
                $previous($error);
            });
        }
        register_shutdown_function(function (): void {
            if ($this->closed) {
                return;
            }
            $last = error_get_last();
            $this->finish();
            if (($this->options['capture_errors'] ?? false) && !$this->uncaught && $last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
                $this->automatic(new \ErrorException($last['message'], 0, $last['type'], $last['file'], $last['line']), shutdownFatal: true);
            }
            if (self::CLI) {
                $this->shutdown();
            } else {
                $this->endRequest();
            }
        });
    }

    public static function resolveEndpoint(mixed $endpoint = null, ?\Closure $warn = null): ?string
    {
        if ($endpoint === null || (is_string($endpoint) && preg_match('/^\s*$/u', $endpoint))) {
            return self::DEFAULT_ENDPOINT;
        }
        if (is_string($endpoint) && filter_var($endpoint, FILTER_VALIDATE_URL) && preg_match('~^https?://[^?#]+$~i', $endpoint)) {
            return rtrim($endpoint, '/');
        }
        $warn?->__invoke('duckpanel: invalid endpoint; expected an http(s) base URL without query or fragment');
        return null;
    }

    private function automatic(\Throwable $error, bool $shutdownFatal = false): void
    {
        $this->captureError($error, ['handled' => false, 'fatal' => true, 'shutdown_fatal' => $shutdownFatal]);
    }

    private function finish(): void
    {
        if (($this->options['finish_request'] ?? true) && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    private function warn(string $message): void
    {
        try {
            $logger = $this->options['logger'] ?? null;
            if (is_callable($logger)) {
                $logger($message);
            } else {
                trigger_error($message, E_USER_WARNING);
            }
        } catch (\Throwable) {
        }
    }

    private function number(string $key, int $default, int $low, int $high): int
    {
        $value = $this->options[$key] ?? $default;
        $result = is_int($value) ? max($low, min($high, $value)) : $default;
        if ($value !== $result) {
            $this->warn("duckpanel: invalid $key, using $result");
        }
        return $result;
    }

    private static function now(): int
    {
        return (int)(microtime(true) * 1000);
    }

    private function active(): bool
    {
        if ($this->closed) {
            $this->warn('duckpanel: call after shutdown');
            return false;
        }
        return isset($this->events);
    }

    /** @param array<string,mixed>|null $event */
    private function enqueue(?array $event): void
    {
        if ($event === null) {
            return;
        }
        if (!$this->queue) {
            $this->oldest = self::now();
        }
        $this->queue[] = Batch::json($event);
        if (count($this->queue) > $this->cap) {
            array_shift($this->queue);
            $this->drops++;
        }
        if (self::CLI && $this->remaining + count($this->queue) > $this->cap) {
            $this->remaining = $this->spool->reserve(count($this->queue));
        }
        if (count($this->queue) >= $this->size || self::now() - $this->oldest >= $this->interval) {
            $this->flush();
        }
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function track(mixed $distinctId = null, string $event = '', array $props = [], array $options = []): void
    {
        $this->queueEvent($distinctId, $event, $props, $options);
    }

    /** @param array<mixed> $options */
    public function group(mixed $distinctId = null, mixed $type = '', mixed $groupId = null, mixed $props = null, array $options = []): void
    {
        if (!$this->active() || !$this->events->validId($distinctId)) {
            return;
        }
        if (!is_string($type) || !Events::validGroups([$type => $groupId]) || ($props !== null && !is_array($props))) {
            $this->warn('duckpanel: invalid group');
            return;
        }
        if (!$props) {
            return;
        }
        unset($options['groups']);
        $this->queueEvent($distinctId, '$group_set', [
            '$group_type' => $type, '$group_id' => $groupId, '$set' => (object)$props,
        ], $options, true);
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    private function queueEvent(mixed $distinctId, string $event, array $props, array $options, bool $groupSet = false): void
    {
        if (!$this->active()) {
            return;
        }
        $this->poll();
        $context = $options['context'] ?? null;
        try {
            $this->enqueue($this->events->track($distinctId, $event, self::now(), $props, $options, $context instanceof Context ? $context->props : [], $groupSet));
        } catch (\Throwable) {
            $this->warn('duckpanel: invalid event');
        }
    }

    private function clock(): float
    {
        $clock = $this->options['clock'] ?? null;
        $now = is_callable($clock) ? $clock() : hrtime(true) / 1e6;
        if (!is_int($now) && !is_float($now)) {
            throw new \UnexpectedValueException();
        }
        return $now;
    }

    public function time(mixed $distinctId = null, string $name = ''): Timer
    {
        if (!$this->active()) {
            if (!$this->closed) {
                $this->warn('duckpanel: client not initialized');
            }
            return new Timer();
        }
        if (!$this->events->validId($distinctId)) {
            return new Timer();
        }
        if (!preg_match('/\A.{1,255}\z/us', $name)) {
            $this->warn('duckpanel: invalid timer name');
            return new Timer();
        }
        try {
            $start = $this->clock();
        } catch (\Throwable) {
            $this->warn('duckpanel: invalid timer clock');
            return new Timer();
        }
        return new Timer(function (array $props, bool $ended) use ($distinctId, $name, $start): void {
            if ($ended) {
                $this->warn('duckpanel: timer already ended');
                return;
            }
            if (!$this->active()) {
                return;
            }
            try {
                $elapsed = $this->clock() - $start;
                $this->enqueue($this->events->timing($distinctId, $name, self::now(), $elapsed, $props));
            } catch (\Throwable) {
                $this->warn('duckpanel: invalid timing or properties');
            }
        });
    }

    /** @param array<mixed> $options */
    public function captureError(\Throwable $e, array $options = []): void
    {
        if (!$this->active()) {
            return;
        }
        $this->poll();
        $context = $options['handle'] ?? $options['context'] ?? null;
        $id = null;
        $props = [];
        if ($context instanceof Context) {
            $id = $context->distinctId;
            $props = $context->props;
            if (($options['context'] ?? null) instanceof Context) {
                unset($options['context']);
            }
        }
        if (array_key_exists('distinct_id', $options)) {
            $id = $options['distinct_id'] ?? '';
        }
        try {
            $this->enqueue($this->events->capture($e, self::now(), $id, $options, $props));
        } catch (\Throwable) {
            $this->warn('duckpanel: invalid error');
        }
    }

    /** @param array<mixed> $props */
    public function context(mixed $distinctId = null, array $props = []): Context
    {
        $this->poll();
        return new Context($this, $distinctId, $props);
    }

    public function flush(): void
    {
        if ($this->active() && self::CLI) {
            $this->deliver(null);
        }
    }

    public function poll(): void
    {
        if (!$this->active() || !self::CLI) {
            return;
        }
        if ($this->queue && self::now() - $this->oldest >= $this->interval) {
            $this->deliver(null);
        } elseif ($this->remaining) {
            $this->deliver(null, false);
        }
    }

    private function deliver(?float $deadline, bool $includeQueue = true): void
    {
        try {
            if (!$includeQueue) {
                $empty = [];
                $drops = 0;
                $this->remaining = $this->spool->advance($empty, $drops, $this->send, $this->timeout, null);
                return;
            }
            $this->remaining = self::CLI
                ? $this->spool->advance($this->queue, $this->drops, $this->send, $this->timeout, $deadline)
                : $this->spool->drain($this->queue, $this->drops, $this->send, $this->timeout, $deadline);
        } catch (\Throwable) {
            $this->remaining = count($this->queue);
            $this->warn('duckpanel: spool unavailable');
        }
    }

    public function endRequest(): void
    {
        if ($this->active()) {
            $this->deliver(microtime(true) + $this->budget / 1000);
        }
    }

    /** @return array{undelivered:int} */
    public function shutdown(): array
    {
        if ($this->active()) {
            $this->finish();
            $this->closed = true;
            $deadline = microtime(true) + $this->budget / 1000;
            do {
                $this->deliver($deadline);
                $left = (int)(($deadline - microtime(true)) * 1000000);
                if (!$this->remaining || $left <= 0) {
                    break;
                }
                usleep(min(10000, $left));
            } while (microtime(true) < $deadline);
            $this->transport?->cancel();
            if ($this->remaining) {
                $this->warn("duckpanel: {$this->remaining} undelivered events");
            }
        }
        return ['undelivered' => $this->remaining];
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function setUserProperties(mixed $distinctId = null, array $props = [], array $options = []): void
    {
        $this->track($distinctId, '$set', ['$set' => (object)$props], $options);
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function setOnce(mixed $distinctId = null, array $props = [], array $options = []): void
    {
        $this->track($distinctId, '$set_once', ['$set_once' => (object)$props], $options);
    }

    /**
     * @param array<mixed> $options
     */
    public function increment(mixed $distinctId = null, string $property = '', int|float $amount = 1, array $options = []): void
    {
        $this->track($distinctId, '$add', ['$add' => [$property => $amount]], $options);
    }
}
