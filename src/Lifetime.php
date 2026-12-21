<?php

declare(strict_types=1);

namespace Duckpanel;

final class Lifetime
{
    /** @param array<string,int> $ttl */
    public static function days(array $ttl, int $ms): int
    {
        $date = (new \DateTimeImmutable('@' . (int)floor($ms / 1000)))->setTime(0, 0);
        $target = $date->modify('first day of this month')->modify('+' . ($ttl['months'] ?? 0) . ' months');
        $day = min((int)$date->format('j'), (int)$target->format('t'));
        return (int)$date->diff($target)->format('%r%a') + $day - 1 + 7 * ($ttl['weeks'] ?? 0) + ($ttl['days'] ?? 0);
    }

    /**
     * @param array<mixed> $options
     * @return array<string,int>
     */
    public static function read(array $options, int $now, \Closure $warn): array
    {
        if (!array_key_exists('ttl', $options)) {
            return [];
        }
        $ttl = $options['ttl'];
        if (is_array($ttl) || $ttl instanceof \stdClass) {
            $parts = [];
            foreach ((array)$ttl as $key => $value) {
                if (!in_array($key, ['months', 'weeks', 'days'], true)
                    || !(is_int($value) || is_float($value)) || !is_finite($value) || floor($value) !== (float)$value
                    || $value < 0 || $value > 3650) {
                    $parts = [];
                    break;
                }
                $parts[$key] = (int)$value;
            }
            $days = self::days($parts, $now);
            if ($days >= 1 && $days <= 3650) {
                return $parts;
            }
        }
        $warn('duckpanel: ttl must be { months, weeks, days } in whole numbers, adding up to 1 to 3650 days; ignored');
        return [];
    }
}
