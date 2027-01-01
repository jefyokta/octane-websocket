<?php

namespace Jefyokta\OctaneWebSocket\Octane;

use Jefyokta\OctaneWebSocket\Protocol\Gateway;
use Jefyokta\OctaneWebSocket\Transport\LoopbackPublisher;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Swoole\Handlers\OnManagerStart;
use Laravel\Octane\Swoole\Handlers\OnServerStart;
use Laravel\Octane\Swoole\Handlers\OnWorkerStart;
use Laravel\Octane\Swoole\ServerStateFile;
use Laravel\Octane\Swoole\SwooleExtension;
use Laravel\Octane\Swoole\WorkerState;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Timer;
use Swoole\WebSocket\Server;

/** Octane 2.28 adapter. Review against bin/swoole-server on Octane upgrades. */
final class ServerRunner
{
    private WorkerState $worker;

    private Gateway $sockets;

    private array $config;

    public function __construct(
        private string $stateFile,
        private array $state,
        private string $basePath,
        private string $bin,
    ) {
        $this->config = $state['octaneConfig'];
        $this->worker = new WorkerState;
    }

    public function run(): void
    {
        $server = $this->createServer();
        $swoole = $this->config['swoole'];
        $this->sockets = new Gateway($server, $swoole, $this->task(...));
        $this->createTables($this->state);

        $server->on('start', new OnServerStart(
            new ServerStateFile($this->stateFile),
            new SwooleExtension,
            $this->state['appName'],
            $this->config['max_execution_time'] ?? 0,
            $this->worker->timerTable,
            $this->config['tick'] ?? true,
        ));
        $server->on('managerstart', new OnManagerStart(new SwooleExtension, $this->state['appName']));
        $server->on('workerstart', $this->startWorker(...));
        $server->on('workerstop', $this->stopWorker(...));
        $server->on('request', $this->handleRequest(...));
        $server->on('task', fn ($server, $taskId, $source, $data) => $this->task($data));
        $server->on('finish', fn ($server, $taskId, $result) => $result);

        $server->start();
    }

    private function createServer(): Server
    {
        $host = $this->state['host'];
        $options = $this->config['swoole'];
        $socket = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? SWOOLE_SOCK_TCP : SWOOLE_SOCK_TCP6;
        $server = new Server($host, $this->state['port'], $options['mode'] ?? SWOOLE_BASE, ($options['ssl'] ?? false) ? $socket | SWOOLE_SSL : $socket);
        $server->set(array_merge($this->state['defaultServerOptions'], $options['options'] ?? [], ['enable_coroutine' => false]));

        return $server;
    }

    private function createTables(array $serverState): void
    {
        // Octane's table factories read $serverState from the including scope.
        $this->worker->timerTable = require $this->bin.'/createSwooleTimerTable.php';
        $this->worker->cacheTable = require $this->bin.'/createSwooleCacheTable.php';
        $this->worker->tickCacheTable = require $this->bin.'/createSwooleTickCacheTable.php';
        $this->worker->tables = require $this->bin.'/createSwooleTables.php';
    }

    private function startWorker(Server $server, int $id): void
    {
        $boot = new OnWorkerStart(new SwooleExtension, $this->basePath, $this->state, $this->worker);
        $boot($server, $id);

        $this->sockets->start($this->worker->worker->application(), $id);
    }

    private function stopWorker(): void
    {
        $this->sockets->stop();

        if ($this->worker->tickTimerId) {
            Timer::clear($this->worker->tickTimerId);
        }

        $this->worker->worker->terminate();
    }

    private function handleRequest(Request $request, Response $response): void
    {
        if ($request->server['request_uri'] === LoopbackPublisher::PATH) {
            $this->sockets->internal($request, $response);

            return;
        }
        $worker = $this->worker;
        $worker->lastRequestTime = microtime(true);
        $worker->timerTable?->set($worker->workerId, [
            'worker_pid' => $worker->workerPid,
            'time' => time(),
            'fd' => $request->fd,
        ]);

        try {
            $context = new RequestContext([
                'swooleRequest' => $request,
                'swooleResponse' => $response,
                'publicPath' => $this->state['publicPath'],
                'octaneConfig' => $this->config,
            ]);

            $worker->worker->handle(...$worker->client->marshalRequest($context));
        } finally {
            $worker->timerTable?->del($worker->workerId);
            $this->release();
        }
    }

    private function task(mixed $data): mixed
    {
        try {
            return $data === 'octane-tick'
                ? $this->worker->worker->handleTick()
                : $this->worker->worker->handleTask($data);
        } finally {
            $this->release();
        }
    }

    private function release(): void
    {
        $worker = $this->worker->worker;
        $worker->operationReleased();
        // Timers and socket callbacks run outside the short-lived request sandbox.
        $app = $worker->application();
        foreach (['db', 'log', 'auth', 'broadcast.manager', 'cache', 'validator', 'session', 'queue'] as $key) {
            if ($app->resolved($key) && method_exists($manager = $app->make($key), 'setApplication')) {
                $manager->setApplication($app);
            }
        }
    }
}
