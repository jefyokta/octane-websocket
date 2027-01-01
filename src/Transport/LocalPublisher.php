<?php

namespace Jefyokta\OctaneWebSocket\Transport;

use Closure;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use RuntimeException;
use Swoole\WebSocket\Server;
use Throwable;

final class LocalPublisher implements Publisher
{
    public function __construct(private Server $server, private Closure $deliver) {}

    public function publish(array $channels, string $event, array $payload, ?string $except = null): void
    {
        $this->distribute(compact('channels', 'event', 'payload', 'except'));
    }

    public function revoke(string $session, ?string $channel = null): void
    {
        $this->distribute(compact('session', 'channel'));
    }

    public function distribute(array $message): void
    {
        ($this->deliver)($message);
        $failed = [];
        for ($worker = 0; $worker < $this->server->setting['worker_num']; $worker++) {
            if ($worker === $this->server->worker_id) {
                continue;
            }
            try {
                if ($this->server->sendMessage(['echo' => $message], $worker)) {
                    continue;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
            $failed[] = $worker;
        }
        if ($failed) {
            // A queue retry here would duplicate deliveries already made by healthy workers.
            report(new RuntimeException('Unreachable WebSocket workers: '.implode(',', $failed)));
        }
    }
}
