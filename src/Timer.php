<?php

declare(strict_types=1);

namespace Duckpanel;

final class Timer
{
    private bool $ended = false;

    /** @param (\Closure(array<mixed>, bool): void)|null $finish */
    public function __construct(private ?\Closure $finish = null)
    {
    }

    /** @param array<mixed> $props */
    public function end(array $props = []): void
    {
        $alreadyEnded = $this->ended;
        $this->ended = true;
        $this->finish?->__invoke($props, $alreadyEnded);
    }
}
