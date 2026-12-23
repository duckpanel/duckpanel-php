<?php

declare(strict_types=1);

namespace Duckpanel;

final class Report
{
    private static function text(mixed $value, int $limit = 1024): string
    {
        $text = is_string($value) ? substr($value, 0, $limit) : '';
        while ($text !== '' && !preg_match('//u', $text)) {
            $text = substr($text, 0, -1);
        }
        return $text;
    }

    /**
     * @param array<mixed> $init
     * @param array<mixed> $options
     * @return array<string,mixed>
     */
    public static function fields(\Throwable $error, array $init, array $options): array
    {
        $trace = ($options['shutdown_fatal'] ?? false) ? [] : $error->getTrace();
        $location = ['file' => $error->getFile(), 'line' => $error->getLine()];
        $frames = [];
        // Each trace entry names the callee but locates its caller.
        for ($i = 0; $i < 100; ++$i) {
            $entry = $trace[$i] ?? null;
            $file = $location['file'] ?? '';
            $prefix = isset($entry['class'], $entry['type']) ? $entry['class'] . $entry['type'] : '';
            $frame = [
                'file' => $file, 'function' => $prefix . ($entry['function'] ?? ''),
                'in_app' => $file !== '' && !str_contains($file, '/vendor/'),
            ];
            if (isset($location['line']) && $location['line'] >= 1) {
                $frame['line'] = $location['line'];
            }
            $frames[] = $frame;
            if ($entry === null) {
                break;
            }
            $location = $entry;
        }
        $fields = [
            '$mechanism' => 'exception',
            '$error_type' => $error::class, '$error_message' => $error->getMessage(),
            '$handled' => $options['handled'] ?? true, '$fatal' => $options['fatal'] ?? false,
            '$environment' => $init['environment'] ?? 'production', '$frames' => $frames, '$trail' => [],
        ];
        foreach (['release', 'debug_id', 'update_id'] as $key) {
            if (isset($init[$key])) {
                $fields['$' . $key] = $init[$key];
            }
        }
        if (isset($options['context'])) {
            $fields['$context'] = (object)$options['context'];
        }
        return $fields;
    }

    /**
     * @param array<mixed> $props
     * @param array<string,mixed> $base
     * @return array<mixed>|null
     */
    public static function build(array $props, array $base, ErrorLimiter $limit, int $now): ?array
    {
        $out = ['$trail' => [], '$frames' => [], '$error_message' => self::text($props['$error_message'] ?? '', 8192)];
        $out['$mechanism'] = is_string($props['$mechanism'] ?? null) ? self::text($props['$mechanism']) : 'exception';
        foreach (['$handled', '$fatal'] as $key) {
            $out[$key] = (bool)($props[$key] ?? $base[$key]);
        }
        foreach (['$error_type', '$environment', '$platform', '$runtime', '$runtime_version', '$release', '$debug_id', '$update_id'] as $key) {
            if (isset($props[$key]) || in_array($key, ['$error_type', '$environment'], true)) {
                $out[$key] = self::text($props[$key] ?? $base[$key] ?? '');
            }
        }
        $top = null;
        $frames = $props['$frames'] ?? [];
        foreach (is_array($frames) ? array_slice($frames, 0, 100) : [] as $raw) {
            $frame = (array)$raw;
            $clean = ['file' => self::text($frame['file'] ?? ''), 'function' => self::text($frame['function'] ?? ''), 'in_app' => (bool)($frame['in_app'] ?? false)];
            if (is_int($frame['line'] ?? null) && $frame['line'] >= 1) {
                $clean['line'] = $frame['line'];
            }
            if ($clean['in_app']) {
                $top ??= $clean;
            }
            $out['$frames'][] = $clean;
        }
        $key = hash('sha256', Batch::json([$out['$error_type'], $out['$error_message'], $top]));
        $repeats = $limit->allow($key, $now);
        if ($repeats === null) {
            return null;
        }
        if ($repeats) {
            $out['$repeats'] = $repeats;
        }
        while (strlen(Batch::json($out)) > 65536 && $out['$frames']) {
            array_pop($out['$frames']);
        }
        while (strlen(Batch::json($out)) > 65536) {
            $out['$error_message'] = self::text($out['$error_message'], intdiv(strlen($out['$error_message']), 2));
        }
        if (isset($props['$context'])) {
            $out['$context'] = self::context((array)$props['$context'], 65536 - strlen(Batch::json($out)) - 12);
            if (strlen(Batch::json($out)) > 65536) {
                unset($out['$context']);
            }
        }
        unset($props['$context'], $props['$repeats']);
        $extra = [];
        foreach (array_diff_key($props, $out) as $name => $value) {
            try {
                Batch::json($name);
                $extra[$name] = Events::value($value);
            } catch (\Throwable) {
                continue;
            }
            if (count($out) + count($extra) > 255 || strlen(Batch::json($out + $extra)) > 65536) {
                return $out;
            }
        }
        return $out + $extra;
    }

    /**
     * @param array<mixed> $data
     */
    private static function context(array $data, int $budget): object
    {
        $result = [];
        $budget -= 2;
        foreach ($data as $key => $value) {
            try {
                $room = $budget - strlen(Batch::json((string)$key)) - 1 - (int)(bool)$result;
                $json = Batch::json($value);
                if (strlen($json) > $room && is_string($value) && $room >= 2) {
                    $value = self::text($value, $room - 2);
                    while (strlen(Batch::json($value)) > $room) {
                        $value = self::text($value, intdiv(strlen($value), 2));
                    }
                    $json = Batch::json($value);
                }
                if (strlen($json) <= $room) {
                    $result[$key] = json_decode($json, false, 500, JSON_THROW_ON_ERROR);
                    $budget = $room - strlen($json);
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return (object)$result;
    }
}
