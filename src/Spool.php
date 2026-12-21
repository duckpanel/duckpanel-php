<?php

declare(strict_types=1);

namespace Duckpanel;

/**
 * @phpstan-type Entry array{body:string,count:int,attempts:int,due:float|int}
 */
final class Spool
{
    /** @var list<Entry> */
    private array $batches = [];
    /** @var list<string> */
    private array $queue = [];
    private int $drops = 0;
    private string $path;

    public function __construct(string $key, private int $cap, private int $size, private \Closure $warn)
    {
        $this->path = self::path($key);
    }

    // Stable project namespace across workers and releases: lowercase SHA-256 hex.
    public static function path(string $key): string
    {
        return sys_get_temp_dir() . '/duckpanel/' . hash('sha256', $key) . '.json';
    }

    private function load(): void
    {
        $this->batches = $this->queue = [];
        $this->drops = 0;
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return;
        }
        $raw = @file_get_contents($this->path);
        $state = json_decode((string)$raw, true);
        if (is_array($state) && isset($state['checksum'])) {
            $checksum = $state['checksum'];
            unset($state['checksum']);
            // Verify the complete snapshot before trusting even a single frozen body.
            if ($checksum === hash('sha256', Batch::json($state))) {
                /** @var array{batches:list<Entry>,queue:list<string>,drops:int} $state */
                $this->batches = $state['batches'];
                $this->queue = $state['queue'];
                $this->drops = $state['drops'];
                return;
            }
        }
        @unlink($this->path);
        ($this->warn)('duckpanel: discarded corrupt or unreadable spool');
    }

    private function count(): int
    {
        return count($this->queue) + array_sum(array_column($this->batches, 'count'));
    }

    private function save(): void
    {
        if (!$this->queue && !$this->batches && !$this->drops) {
            if (file_exists($this->path) && !@unlink($this->path)) {
                throw new \RuntimeException();
            }
            return;
        }
        $state = ['batches' => $this->batches, 'queue' => $this->queue, 'drops' => $this->drops];
        $state['checksum'] = hash('sha256', Batch::json($state));
        $data = Batch::json($state);
        $tmp = $this->path . '.tmp';
        @unlink($tmp);
        $file = @fopen($tmp, 'xb');
        if (!$file) {
            throw new \RuntimeException();
        }
        try {
            if (!@chmod($tmp, 0600) || @fwrite($file, $data) !== strlen($data) || !@fflush($file) || !@rename($tmp, $this->path)) {
                throw new \RuntimeException();
            }
        } finally {
            fclose($file);
            @unlink($tmp);
        }
    }

    /** @param list<string> $events */
    private function merge(array $events, int $drops): void
    {
        $this->queue = array_merge($this->queue, $events);
        $this->drops += $drops;
        $this->reserve(0);
    }

    // Include events still waiting for the CLI flush threshold in the cap.
    public function reserve(int $pending): int
    {
        $excess = $this->count() + $pending - $this->cap;
        while ($excess > 0 && $this->batches) {
            $removed = array_shift($this->batches)['count'];
            $excess -= $removed;
            $this->drops += $removed;
        }
        if ($excess > 0) {
            $this->drops += $excess;
            $this->queue = array_slice($this->queue, $excess);
        }
        return $this->count();
    }

    private function next(float $cutoff): ?string
    {
        foreach ($this->batches as $batch) {
            if ($batch['due'] <= $cutoff) {
                return $batch['body'];
            }
        }
        if (!$this->queue) {
            return null;
        }
        $events = [];
        foreach (array_splice($this->queue, 0, $this->size) as $json) {
            /** @var array<string,mixed> $event */
            $event = (array)json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $events[] = $event;
        }
        $body = base64_encode(Transport::encode((new Batch($this->drops))->build($events)));
        $this->drops = 0;
        $this->batches[] = ['body' => $body, 'count' => count($events), 'attempts' => 0, 'due' => 0];
        return $body;
    }

    private function complete(string $body, int $status): void
    {
        foreach ($this->batches as $i => $entry) {
            if ($entry['body'] !== $body) {
                continue;
            }
            if (Transport::retry($status)) {
                $delay = min(300, 2 ** min(9, $entry['attempts'])) * random_int(800, 1200) / 1000;
                $this->batches[$i]['due'] = microtime(true) + $delay;
                $this->batches[$i]['attempts']++;
            } else {
                array_splice($this->batches, $i, 1);
            }
            return;
        }
    }

    private ?string $sending = null;

    /** @param list<string> $events */
    public function advance(array &$events, int &$drops, \Closure $send, int $timeout, ?float $deadline): int
    {
        if ($events || $drops) {
            $this->merge($events, $drops);
            $events = [];
            $drops = 0;
        }
        $cutoff = microtime(true);
        while ($deadline === null || microtime(true) < $deadline) {
            $body = $this->sending ??= $this->next($cutoff);
            if ($body === null) {
                break;
            }
            $limit = $deadline === null ? $timeout : min($timeout, max(1, (int)(($deadline - microtime(true)) * 1000)));
            try {
                $status = $send(base64_decode($body), $limit);
            } catch (\Throwable) {
                $status = 0;
            }
            if ($status === null) {
                break;
            }
            $this->sending = null;
            $this->complete($body, is_int($status) ? $status : 0);
        }
        return $this->count();
    }

    /** @param list<string> $events */
    public function drain(array &$events, int &$drops, \Closure $send, int $timeout, ?float $deadline): int
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        if (is_link($dir) || !is_dir($dir) || (fileperms($dir) & 0022)) {
            throw new \RuntimeException();
        }
        // Stable lock files survive atomic replacement and deletion of the JSON.
        $lock = @fopen($this->path . '.lock', 'c');
        $sender = @fopen($this->path . '.send', 'c');
        if (!$lock || !$sender || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException();
        }
        try {
            $this->load();
            if ($events || $drops || $this->count() > $this->cap) {
                $this->merge($events, $drops);
                $this->save();
            }
            $events = [];
            $drops = 0;
            if (!flock($sender, LOCK_EX | LOCK_NB)) {
                return $this->count();
            }
            // Each flush attempts a failed batch at most once, even on slow links.
            $cutoff = microtime(true);
            while (($deadline === null || microtime(true) < $deadline) && ($body = $this->next($cutoff)) !== null) {
                $this->save();
                flock($lock, LOCK_UN);
                $remaining = $deadline === null ? $timeout : (int)(($deadline - microtime(true)) * 1000);
                try {
                    $status = $remaining > 0 ? $send(base64_decode($body), min($remaining, $timeout)) : 0;
                } catch (\Throwable) {
                    $status = 0;
                }
                if (!flock($lock, LOCK_EX)) {
                    throw new \RuntimeException();
                }
                // Another worker may have appended work or evicted this batch.
                $this->load();
                $this->complete($body, is_int($status) ? $status : 0);
                $this->save();
            }
            return $this->count();
        } finally {
            fclose($sender);
            fclose($lock);
        }
    }
}
