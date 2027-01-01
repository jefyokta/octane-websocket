<?php

namespace Jefyokta\OctaneWebSocket\Contracts;

use Illuminate\Contracts\Container\Container;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\WebSocket\Server;

interface Legacy
{
    public static function create(Server $server, array $options): self;

    public function handshake(Request $request, Response $response): bool;

    public function receive(Server $server, int $source, mixed $message): void;

    public function start(Container $app, int $id): void;

    public function stop(): void;

    public function forgetConnection(int $fd): void;
}
