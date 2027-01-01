<?php

use Jefyokta\OctaneWebSocket\Transport\LocalPublisher;
use Swoole\WebSocket\Server;

require __DIR__.'/../src/Contracts/Publisher.php';
require __DIR__.'/../src/Transport/LocalPublisher.php';

function report(Throwable $error): void
{
    $GLOBALS['reported'][] = $error->getMessage();
}

$server = new class extends Server
{
    public array $attempts = [];

    public function __construct()
    {
        $this->worker_id = 0;
        $this->setting = ['worker_num' => 4];
    }

    public function sendMessage(mixed $message, int $dst_worker_id): bool
    {
        $this->attempts[] = $dst_worker_id;

        return $dst_worker_id !== 1;
    }
};
$received = 0;
$publisher = new LocalPublisher($server, function () use (&$received) {
    $received++;
});
$publisher->publish(['test'], 'probe', []);
if ($received !== 1 || $server->attempts !== [1, 2, 3] || ($GLOBALS['reported'] ?? []) !== ['Unreachable WebSocket workers: 1']) {
    throw new RuntimeException('Failure interrupted delivery or retried healthy workers');
}
echo "PASS partial IPC failure\n";
