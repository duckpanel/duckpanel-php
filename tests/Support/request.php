<?php

declare(strict_types=1);

use Duckpanel\ServerClient;

require (string)file_get_contents(__DIR__ . '/autoload');
if (realpath(sys_get_temp_dir()) !== __DIR__) {
    throw new RuntimeException('Spool is not isolated');
}
$event = getenv('EVENT');
if (!$event) {
    throw new RuntimeException('Missing event');
}
$client = new ServerClient('test', ['endpoint' => file_get_contents(__DIR__ . '/endpoint'), 'flush_at' => 1]);
if ($event !== 'retry') {
    $client->track('id', $event);
}
if ($event === 'first' || $event === 'second') {
    touch(__DIR__ . "/ready-$event");
    $limit = microtime(true) + 3;
    while (!is_file(__DIR__ . '/ready-first') || !is_file(__DIR__ . '/ready-second')) {
        if (microtime(true) > $limit) {
            throw new RuntimeException('Workers did not overlap');
        }
        usleep(1000);
    }
}
register_shutdown_function(static fn () => touch(__DIR__ . "/done-$event"));
echo 'ok ' . getmypid();
