<?php

declare(strict_types=1);

namespace Duckpanel;

final class Events
{
    /** @var array<string,int> */
    private array $ttl;
    /** @var array<string,string> */
    private array $releaseFields = [];
    private ErrorLimiter $limiter;
    private const RESERVED_NAMES = ['$error', '$timing', '$app_start', '$screen_load', '$web_vitals', '$hang', '$frame_stats', '$network_stats', '$group_set'];
    private const RESERVED_PROPERTIES = ['$session_start', '$groups', '$referrer_host', '$utm_source', '$utm_medium', '$utm_campaign', '$utm_term', '$utm_content'];
    private const AUTO = ['$platform' => 'server', '$runtime' => 'php', '$runtime_version' => PHP_VERSION];

    /** @param array<mixed> $options */
    public function __construct(private array $options, int $now, private \Closure $warn)
    {
        $this->ttl = Lifetime::read($options, $now, $warn);
        $this->limiter = new ErrorLimiter();
        foreach (['release', 'update_id', 'environment'] as $key) {
            $value = $options[$key] ?? null;
            if (is_string($value) && $value !== '' && !($key === 'environment' && $value === 'production')) {
                $this->releaseFields['$' . $key] = $value;
            }
        }
    }

    /**
     * @param array<mixed> $context
     * @param array<mixed> $props
     * @return array<mixed>
     */
    private function merge(array $context, array $props, bool $defaultsEnabled = true, bool $error = false): array
    {
        $defaults = $this->options['default_props'] ?? [];
        $merged = array_replace($defaultsEnabled && is_array($defaults) ? $defaults : [], self::AUTO, $error ? [] : $this->releaseFields, $context, $props);
        $dropped = false;
        foreach (self::RESERVED_PROPERTIES as $key) {
            if (array_key_exists($key, $merged)) {
                unset($merged[$key]);
                $dropped = true;
            }
        }
        if ($dropped) {
            ($this->warn)('duckpanel: reserved property dropped');
        }
        foreach (['ttl_days', '$session_id', '$screen_name', '$os', '$browser', '$locale', '$screen', '$app_version', '$device', '$device_id', '$device_model', '$os_version'] as $key) {
            unset($merged[$key]);
        }
        return $merged;
    }

    public function validId(mixed $id): bool
    {
        if (!is_string($id) || $id === '' || !preg_match('//u', $id)) {
            ($this->warn)('duckpanel: invalid distinct_id');
            return false;
        }
        return true;
    }

    public static function value(mixed $value): mixed
    {
        $json = Batch::json($value);
        if (strlen($json) > 8192) {
            throw new \LengthException();
        }
        // Decode a snapshot so later mutations cannot change the validated payload.
        return json_decode($json, false, 4, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $props
     * @param array<mixed> $options
     * @param array<mixed> $context
     * @return array<string,mixed>|null
     */
    public function track(mixed $id, string $name, int $now, array $props = [], array $options = [], array $context = [], bool $groupSet = false): ?array
    {
        if (!$this->validId($id)) {
            return null;
        }
        $merged = $this->merge($context, $props);
        try {
            if ((!($groupSet && $name === '$group_set') && in_array($name, self::RESERVED_NAMES, true)) || !preg_match('/\A.{1,255}\z/us', $name)) {
                throw new \InvalidArgumentException();
            }
            $merged = self::validated($merged);
        } catch (\Throwable) {
            ($this->warn)('duckpanel: invalid event or properties');
            return null;
        }
        if (array_key_exists('groups', $options) && $options['groups'] !== []) {
            if (self::validGroups($options['groups'])) {
                $merged['$groups'] = (object)$options['groups'];
            } else {
                ($this->warn)('duckpanel: invalid groups');
            }
        }
        $time = is_int($options['time'] ?? null) ? $options['time'] : $now;
        $ttl = str_starts_with($name, '$') ? [] : Lifetime::read($options, $now, $this->warn);
        return $this->event($id, $name, $time, $merged, $ttl);
    }

    public static function validGroups(mixed $groups): bool
    {
        if (!is_array($groups) || count($groups) > 5) {
            return false;
        }
        foreach ($groups as $type => $id) {
            if (!preg_match('/\A[a-z0-9_]{1,40}\z/', (string)$type) || !is_string($id) || !preg_match('/\A.{1,255}\z/us', $id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<mixed> $props
     * @return array<mixed>
     */
    private static function validated(array $props): array
    {
        if (count($props) > 255) {
            throw new \InvalidArgumentException();
        }
        foreach ($props as $key => $value) {
            Batch::json($key);
            $props[$key] = self::value($value);
        }
        return $props;
    }

    /**
     * @param array<mixed> $props
     * @return array<string,mixed>
     */
    public function timing(mixed $id, string $name, int $now, float $elapsed, array $props): array
    {
        if (!is_finite($elapsed) || $elapsed < 0 || $elapsed > 86400000) {
            throw new \InvalidArgumentException();
        }
        foreach ($props as $key => $_) {
            if (str_starts_with((string)$key, '$')) {
                throw new \InvalidArgumentException();
            }
        }
        $merged = $this->merge([], $props, false);
        $merged['$name'] = $name;
        $merged['$duration_ms'] = (int)floor($elapsed + 0.5);
        return $this->event($id, '$timing', $now, self::validated($merged));
    }

    /**
     * @param array<mixed> $props
     * @param array<string,int> $ttl
     * @return array<string,mixed>
     */
    private function event(mixed $id, string $name, int $time, array $props, array $ttl = []): array
    {
        $event = ['event' => $name, 'distinct_id' => $id, 'time' => $time, 'props' => (object)$props];
        foreach ([$this->ttl, $ttl] as $parts) {
            if ($parts) {
                $event['ttl_days'] = min($event['ttl_days'] ?? 3650, Lifetime::days($parts, $time));
            }
        }
        return $event;
    }

    /**
     * @param array<mixed> $options
     * @param array<mixed> $context
     * @return array<string,mixed>|null
     */
    public function capture(\Throwable $error, int $now, mixed $id = null, array $options = [], array $context = []): ?array
    {
        $id ??= '$server';
        if (!$this->validId($id)) {
            return null;
        }
        try {
            $base = Report::fields($error, $this->options, $options);
            $props = $this->merge($context, $base, error: true);
            $hook = $this->options['before_send'] ?? null;
            if (is_callable($hook)) {
                $props = $hook($props);
                if (!is_array($props)) {
                    return null;
                }
            }
            $report = Report::build($this->merge([], $props, false, error: true), $base, $this->limiter, $now);
            return $report === null ? null : $this->event($id, '$error', $now, $report);
        } catch (\Throwable) {
            ($this->warn)('duckpanel: could not build error report');
            return null;
        }
    }
}
