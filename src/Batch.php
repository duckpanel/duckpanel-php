<?php

declare(strict_types=1);

namespace Duckpanel;

final class Batch
{
    private const VERSION = '0.1.0';

    public function __construct(private int $dropped = 0)
    {
    }

    public function drop(int $count): void
    {
        $this->dropped += max(0, $count);
    }

    public function pendingDrops(): int
    {
        return $this->dropped;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** @param list<array<string,mixed>> $events */
    public function build(array $events): string
    {
        if (!$events || count($events) > 500) {
            throw new \InvalidArgumentException('Expected 1–500 events');
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 15 | 64);
        $bytes[8] = chr(ord($bytes[8]) & 63 | 128);
        $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $sdk = ['name' => 'duckpanel-php', 'version' => self::VERSION];
        if ($this->dropped > 0) {
            $sdk['dropped'] = $this->dropped;
        }
        $body = self::json(['batch_id' => $id, 'sdk' => $sdk, 'events' => $events]);
        $this->dropped = 0;
        return $body;
    }
}
