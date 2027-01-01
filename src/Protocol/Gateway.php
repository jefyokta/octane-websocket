<?php

namespace Jefyokta\OctaneWebSocket\Protocol;

use Closure;
use Illuminate\Contracts\Container\Container;
use Jefyokta\OctaneWebSocket\Channels\ClientEvents;
use Jefyokta\OctaneWebSocket\Channels\Grants;
use Jefyokta\OctaneWebSocket\Channels\Presence;
use Jefyokta\OctaneWebSocket\Contracts\Legacy;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use Jefyokta\OctaneWebSocket\Transport\LocalPublisher;
use Laravel\Octane\Swoole\TaskResult;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Timer;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server;
use Throwable;

final class Gateway
{
    private ?Legacy $legacy = null;

    private Grants $grants;

    private Presence $presence;

    private array $config;

    private LocalPublisher $local;

    private ?int $timer = null;

    /** @var array<int,Connection> */
    private array $peers = [];

    private array $channels = [];

    private string $secret = '';

    public function __construct(private Server $server, array $options, private Closure $task)
    {
        $this->config = $options['websocket'];
        if ($legacy = $this->config['legacy']) {
            $this->legacy = $legacy::create($server, $options);
        }
        if ($this->config['enabled']) {
            $this->grants = new Grants($this->config['grant_rows']);
            $this->presence = new Presence($this->config['presence_rows']);
        }
        $server->on('handshake', $this->handshake(...));
        $server->on('close', fn ($server, $fd) => $this->close($fd));
        $server->on('message', $this->message(...));
        $server->on('pipeMessage', function (Server $server, int $source, mixed $message) {
            if (isset($message['echo']) && $this->config['enabled']) {
                $this->deliver($message['echo']);
            } else {
                $this->legacy?->receive($server, $source, $message);
            }
        });
    }

    public function start(Container $app, int $id): void
    {
        if ($id >= $this->server->setting['worker_num']) {
            return;
        }
        $this->legacy?->start($app, $id);
        if (! $this->config['enabled']) {
            return;
        }
        $this->secret = (string) config('octane-websocket.secret');
        if (strlen($this->secret) < 32) {
            throw new RuntimeException('Set OCTANE_WS_SECRET (at least 32 bytes)');
        }
        $app->instance(Grants::class, $this->grants);
        $this->local = new LocalPublisher($this->server, $this->deliver(...));
        $app->instance(LocalPublisher::class, $this->local);
        $driver = config('octane-websocket.publisher');
        $app->instance(Publisher::class, $driver ? $app->make($driver) : $this->local);
        $app->instance(self::class, $this);
        foreach ($this->presence->resetWorker($id) as $channel => $members) {
            foreach ($members as $user => $_) {
                $this->membership($channel, 'removed', ['user_id' => (string) $user]);
            }
        }
        $this->timer = Timer::tick(5000, function () use ($id) {
            if ($id === 0) {
                $this->grants->prune();
            }
            $now = time();
            foreach ($this->peers as $fd => $peer) {
                if ($peer->expires <= $now || $peer->last + 90 < $now) {
                    $this->disconnect($fd, 4201);
                }
            }
        });
    }

    public function counts(): array
    {
        return ['connections' => count($this->peers), 'subscriptions' => array_sum(array_map('count', $this->channels))];
    }

    public function stop(): void
    {
        if ($this->timer !== null) {
            Timer::clear($this->timer);
        }
        foreach (array_keys($this->peers) as $fd) {
            $this->disconnect($fd, 1001);
        }
        $this->legacy?->stop();
    }

    public function internal(Request $request, Response $response): void
    {
        $status = 403;
        try {
            if (($request->server['content_length'] ?? $request->header['content-length'] ?? 0) > 65536) {
                $response->status(413);
                $response->end();

                return;
            }
            $body = $request->rawContent();
            if ($this->secret !== '' && $request->server['request_method'] === 'POST' && $request->server['remote_addr'] === '127.0.0.1'
                && ! array_intersect(['forwarded', 'x-forwarded-for', 'x-real-ip'], array_keys($request->header))
                && strlen($body) <= 65536 && hash_equals(hash_hmac('sha256', $body, $this->secret), $request->header['x-octane-signature'] ?? '')) {
                $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (abs(time() - $data['time']) <= 10 && $this->grants->acceptNonce($data['nonce'])) {
                    $this->local->distribute($data['message']);
                    $status = 204;
                }
            }
        } catch (Throwable $e) {
            report($e);
            $status = 503;
        }
        $response->status($status);
        $response->end();
    }

    private function handshake(Request $request, Response $response): bool
    {
        if (! $this->config['enabled'] || $request->server['request_uri'] !== '/ws/app/'.$this->config['key']) {
            if ($this->legacy) {
                return $this->legacy->handshake($request, $response);
            }
            $response->status(404);
            $response->end();

            return false;
        }
        $origin = $request->header['origin'] ?? null;
        $key = $request->header['sec-websocket-key'] ?? '';
        if (($origin !== null && ! in_array($origin, array_map('trim', $this->config['origins']), true)) ||
            ($request->header['sec-websocket-version'] ?? '') !== '13' || strlen((string) base64_decode($key, true)) !== 16 ||
            count($this->peers) >= $this->config['connections_per_worker']) {
            $response->status(403);
            $response->end();

            return false;
        }
        $fd = $request->fd;
        $socket = random_int(1, 2147483647).'.'.random_int(1, 2147483647);
        $response->status(101);
        $response->header('Upgrade', 'websocket');
        $response->header('Connection', 'Upgrade');
        $response->header('Sec-WebSocket-Accept', base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)));
        if (! $response->end()) {
            return false;
        }
        $this->peers[$fd] = new Connection($socket, time() + $this->config['lifetime']);
        Timer::after(1, function () use ($fd, $socket) {
            if (($this->peers[$fd]->socket ?? null) === $socket) {
                $this->send($fd, 'pusher:connection_established', ['socket_id' => $socket, 'activity_timeout' => 30]);
            }
        });

        return true;
    }

    private function message(Server $server, Frame $frame): void
    {
        $fd = $frame->fd;
        $peer = $this->peers[$fd] ?? null;
        if (! $peer || $frame->opcode !== WEBSOCKET_OPCODE_TEXT || ! $peer->allowed($this->config['messages_per_minute'])) {
            $this->disconnect($fd, 1008);

            return;
        }
        if (strlen($frame->data) > $this->config['message_bytes']) {
            $this->disconnect($fd, 1009);

            return;
        }
        try {
            $input = json_decode($frame->data, true, 16);
            $event = $input['event'] ?? null;
            $data = $input['data'] ?? [];
            if ($event === 'pusher:ping') {
                $this->send($fd, 'pusher:pong', []);

                return;
            }
            if ($event === 'pusher:pong') {
                return;
            }
            $channel = in_array($event, ['pusher:subscribe', 'pusher:unsubscribe'], true) ? ($data['channel'] ?? null) : ($input['channel'] ?? null);
            if (is_array($data) && is_string($event) && is_string($channel) && preg_match('/^[a-zA-Z0-9_@,.;=\-]{1,164}$/D', $channel)) {
                if ($event === 'pusher:unsubscribe') {
                    $this->leave($fd, $channel);

                    return;
                }
                if ($event === 'pusher:subscribe' && $this->join($fd, $channel, $data)) {
                    return;
                }
                if (config('octane-websocket.handlers') && str_starts_with($event, 'client-') && ($peer->channels[$channel] ?? false)) {
                    $result = ($this->task)(fn () => app(ClientEvents::class)->dispatch($peer->user, $peer->socket, $channel, $event, $data));
                    if ($result instanceof TaskResult && $result->result === true) {
                        return;
                    }
                }
            }
            $this->send($fd, 'pusher:error', ['code' => 4301, 'message' => 'Message denied']);
        } catch (Throwable $e) {
            report($e);
            $this->disconnect($fd, 1011);
        }
    }

    private function join(int $fd, string $channel, array $data): bool
    {
        $peer = $this->peers[$fd];
        if (isset($peer->channels[$channel])) {
            return true;
        }
        if (count($peer->channels) >= $this->config['channels_per_connection']) {
            return false;
        }
        $presence = str_starts_with($channel, 'presence-');
        $private = $presence || str_starts_with($channel, 'private-');
        $response = [];
        if ($private) {
            $info = $data['channel_data'] ?? '';
            if (! is_string($info) || ! is_string($data['auth'] ?? null)) {
                return false;
            }
            $grant = $this->grants->consume($peer->socket, $channel, $info, $data['auth']);
            if (! $grant || ($peer->session !== null && ($peer->session !== $grant['session'] || $peer->user !== $grant['user']))) {
                return false;
            }
            $peer->user = $grant['user'];
            $peer->session = $grant['session'];
            if ($presence) {
                [$response,$added] = $this->presence->change($this->server->worker_id, $peer->socket, $channel, $info);
                if ($added) {
                    $this->membership($channel, 'added', $added, $peer->socket);
                }
            }
        }
        $peer->channels[$channel] = $private;
        $this->channels[$channel][$fd] = true;
        $this->send($fd, 'pusher_internal:subscription_succeeded', $response, $channel);

        return true;
    }

    private function leave(int $fd, string $channel): void
    {
        $peer = $this->peers[$fd];
        if (! isset($peer->channels[$channel])) {
            return;
        }
        unset($peer->channels[$channel],$this->channels[$channel][$fd]);
        if (! $this->channels[$channel]) {
            unset($this->channels[$channel]);
        }
        if (str_starts_with($channel, 'presence-')) {
            [, $removed] = $this->presence->change($this->server->worker_id, $peer->socket, $channel, null);
            if ($removed) {
                $this->membership($channel, 'removed', ['user_id' => $removed['user_id']]);
            }
        }
    }

    private function membership(string $channel, string $action, array $member, ?string $except = null): void
    {
        try {
            $this->local->publish([$channel], 'pusher_internal:member_'.$action, $member, $except);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function disconnect(int $fd, int $code): void
    {
        $this->close($fd);
        $this->server->disconnect($fd, $code);
    }

    private function close(int $fd): void
    {
        if (! isset($this->peers[$fd])) {
            $this->legacy?->forgetConnection($fd);

            return;
        }
        foreach (array_keys($this->peers[$fd]->channels) as $channel) {
            $this->leave($fd, (string) $channel);
        }
        unset($this->peers[$fd]);
    }

    private function deliver(array $message): void
    {
        if (isset($message['session'])) {
            $session = hash('sha256', $message['session']);
            $channel = $message['channel'] ?? null;
            $this->grants->prune($session, $channel);
            foreach ($this->peers as $fd => $peer) {
                if ($peer->session !== $session) {
                    continue;
                }
                if ($channel === null) {
                    $this->disconnect($fd, 4009);
                } else {
                    $this->leave($fd, $channel);
                }
            }

            return;
        }
        foreach (array_unique($message['channels']) as $channel) {
            $frame = $this->encode($message['event'], $message['payload'], $channel);
            foreach ($this->channels[$channel] ?? [] as $fd => $_) {
                if ($message['except'] !== $this->peers[$fd]->socket) {
                    $this->push($fd, $frame);
                }
            }
        }
    }

    private function send(int $fd, string $event, array $data, ?string $channel = null): void
    {
        $this->push($fd, $this->encode($event, $data, $channel));
    }

    private function encode(string $event, array $data, ?string $channel): string
    {
        $message = ['event' => $event, 'data' => json_encode($data ?: new \stdClass, JSON_THROW_ON_ERROR)];
        if ($channel !== null) {
            $message['channel'] = $channel;
        }

        return json_encode($message, JSON_THROW_ON_ERROR);
    }

    private function push(int $fd, string $frame): void
    {
        if (! $this->server->push($fd, $frame)) {
            $this->disconnect($fd, 1013);
        }
    }
}
