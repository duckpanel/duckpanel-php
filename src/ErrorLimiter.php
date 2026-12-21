<?php

declare(strict_types=1);

namespace Duckpanel;

final class ErrorLimiter
{
    /** @var array<string,array{non-empty-list<int>,int}> In order of last observation, including suppressed calls. */
    private array $keys = [];

    public function size(): int
    {
        return count($this->keys);
    }

    public function allow(string $key, int $now): ?int
    {
        [$times, $repeats] = $this->keys[$key] ?? [[], 0];
        unset($this->keys[$key]);
        $cutoff = $now - 60000;
        if (count($this->keys) >= 1000) {
            foreach ($this->keys as $old => [$sent]) {
                if (max($sent) <= $cutoff) {
                    unset($this->keys[$old]);
                }
            }
            if (count($this->keys) >= 1000) {
                unset($this->keys[array_key_first($this->keys)]);
            }
        }
        $times = array_values(array_filter($times, static fn (int $t) => $t > $cutoff));
        if (count($times) >= 5) {
            $this->keys[$key] = [$times, $repeats + 1];
            return null;
        }
        $times[] = $now;
        $this->keys[$key] = [$times, 0];
        return $repeats;
    }
}
