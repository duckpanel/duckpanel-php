<?php

declare(strict_types=1);

namespace Duckpanel;

final readonly class Context
{
    /** @param array<mixed> $props */
    public function __construct(private ServerClient $client, public mixed $distinctId, public array $props)
    {
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function track(string $event, array $props = [], array $options = []): void
    {
        $id = array_key_exists('distinct_id', $options) ? $options['distinct_id'] : $this->distinctId;
        $this->client->track($id, $event, $props, ['context' => $this] + $options);
    }

    /** @param array<mixed> $options */
    public function group(mixed $type = '', mixed $groupId = null, mixed $props = null, array $options = []): void
    {
        $id = array_key_exists('distinct_id', $options) ? $options['distinct_id'] : $this->distinctId;
        $this->client->group($id, $type, $groupId, $props, ['context' => $this] + $options);
    }

    /** @param array<mixed> $options */
    public function time(string $name = '', array $options = []): Timer
    {
        $id = array_key_exists('distinct_id', $options) ? $options['distinct_id'] : $this->distinctId;
        return $this->client->time($id, $name);
    }

    /** @param array<mixed> $options */
    public function captureError(\Throwable $e, array $options = []): void
    {
        $this->client->captureError($e, ['handle' => $this] + $options);
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function setUserProperties(array $props = [], array $options = []): void
    {
        $this->track('$set', ['$set' => (object)$props], $options);
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     */
    public function setOnce(array $props = [], array $options = []): void
    {
        $this->track('$set_once', ['$set_once' => (object)$props], $options);
    }

    /**
     * @param array<mixed> $options
     */
    public function increment(string $property = '', int|float $amount = 1, array $options = []): void
    {
        $this->track('$add', ['$add' => [$property => $amount]], $options);
    }
}
