# Octane WebSocket

A Laravel Broadcasting driver for a single Octane Swoole instance. HTTP and WebSocket upgrades share a listener. Worker-local subscriptions use Swoole IPC for cross-worker delivery and shared tables for short-lived grants and presence. Tested with PHP 8.6.1, Laravel 13, Octane 2.28, Swoole 6.3.2, Echo 2.6.5 and pusher-js 8.6.0. The server adapter follows Octane's internal launcher. Review it before changing the Octane minor version.

## Install from a local checkout

From the host Laravel application, point Composer at the package checkout and enable package discovery.

```sh
composer config repositories.websocket '{"type":"path","url":"../octane-websocket","options":{"versions":{"jefyokta/octane-websocket":"dev-main"}}}'
composer require jefyokta/octane-websocket:dev-main
php artisan vendor:publish --tag=octane-websocket
openssl rand -hex 32
```

Use the generated secret in the application environment. Only expose the key to clients. An artifact build for applications without the package checkout is available with `php bin/artifact 0.1.1 /path/to/packages/octane-websocket-0.1.1.zip`. Configure a Composer artifact repository for that relative directory and pin the version. The archive includes the PHP runtime only.

```dotenv
OCTANE_SERVER=swoole
OCTANE_WEBSOCKET=true
OCTANE_WS_KEY=app
OCTANE_WS_SECRET=
OCTANE_WS_INTERNAL_URL=http://127.0.0.1:8000
OCTANE_WS_ORIGINS=https://app.example.org
BROADCAST_CONNECTION=octane-websocket
```

In `bootstrap/app.php` enable `->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth']])` or register a protected POST route calling `Broadcast::connection('octane-websocket')->auth($request)`. Use one of these approaches. In `routes/channels.php` register authorization with the same connection used by your events.

```php
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('orders.{id}', fn ($user, $id) => $user->orders()->whereKey($id)->exists());
Broadcast::channel('room', fn ($user) => ['name' => $user->name]);
```

Use `ShouldBroadcast` for queue dispatch or `ShouldBroadcastNow` for synchronous delivery. Define `broadcastOn()` returning `[new PrivateChannel('orders.42')]`, `broadcastAs()` returning `'order.updated'` and `broadcastWith()` returning the public payload. Include `InteractsWithSockets` and send `X-Socket-ID` for `broadcast($event)->toOthers()`. The examples show [Echo](examples/echo.js) and [native WebSocket](examples/native.js). See the [event fixture](tests/fixture/OrderUpdated.php).

Start with `php artisan octane:start --server=swoole --host=127.0.0.1 --workers=2 --task-workers=1`. Route `/ws/app/{key}` through an HTTP/1.1 reverse proxy with Upgrade and Connection headers. Block the entire `/_octane/` prefix at the public proxy. Queue workers, scheduled tasks and CLI must be on the same host and use the same secret. External process publishing uses signed loopback POSTs with a timestamp and single-use nonce. The internal request size limit is 64 KiB. Use TLS at the public proxy. Restart Octane and queue workers after changes to startup options, secrets or the package.

## Protocol and limits

The endpoint implements the Pusher Channels subset used by Echo for public, private and presence channels, subscriptions, membership, client events and ping/pong. Only the Laravel driver issues the opaque, one-use 30-second grants. It does not expose the Pusher REST API, encrypted channels, user sign-in, hosted Pusher signatures or cross-instance replication. Preserve the leading dot on custom event names in Echo. A socket may join several channels under one identity. Presence callbacks should return only fields safe for every room member. The membership table counts distinct users per channel. `app(Gateway::class)->counts()` in an HTTP worker returns that worker's connection and subscription counts.

By default each worker accepts 1,500 connections. A socket can subscribe to 32 channels and send 120 messages per minute, up to 10 KiB per message. Heartbeats are expected within 90 seconds. The default lifetime is one hour with a five-second cleanup interval. Reconnect and reauthorize after disconnect or restart. Authorize every protected subscription, check domain permissions again for commands and explicitly revoke on logout or permission change. Use `app(Publisher::class)->revoke('token:'.$id)` for a Sanctum token, `'web:'.$sessionId` for a browser, or `'user:'.$id` for a stateless principal. Pass an exact prefixed channel as the second argument to remove a single subscription. Revoke does not change your application's underlying permissions.

## Optional client events

Inbound messages are disabled by default. Configure prefixed private or presence channels. First matching pattern wins. A whisper sends only validated fields to other sockets as `{user_id, data}`. A command calls a server handler in an Octane task sandbox and never forwards the original command.

```php
'handlers' => [
    'presence-room' => [
        'typing' => ['whisper' => ['on' => 'required|boolean']],
        'cancel-export' => App\Cancel::class,
    ],
],
```

Send with `echo.join('room').whisper('typing', {on: true})`. Implement `Contracts\MessageHandler` with `authorize`, `rules` and `handle`. Use the provided user ID and validated input. Resolve users and domain permissions afresh. Publish success via `DB::afterCommit`. See [the test handler](tests/fixture/Cancel.php). Keep handlers short and offload expensive tasks to the queue.

Delivery is best effort. A partial IPC failure is reported and remaining workers are attempted once. A failed worker may miss a message or revocation. Disconnects lose pending events. An application or queue retry can produce another delivery. Use idempotent commands, refetch authoritative data on reconnect and configure short socket lifetimes for sensitive channels. The optional `publisher` config can resolve an implementation of `Contracts\Publisher` with `Transport\LocalPublisher` injected for local fan-out. Supply the matching publisher binding for CLI processes. Presence and grants remain instance-local.

## Development

Run `npm ci` and `bash tests/setup.sh` from a clean checkout. This creates a disposable Laravel app in `clean/` with synthetic auth on loopback. Keep the fixture isolated. Its test-only identity header and routes must never be enabled in a real application. From another shell run `npm test` and `php tests/partial.php`. The rollback case deliberately logs a domain exception. Repeat after `cd clean && php artisan octane:reload` and after restarting. The Echo test runs its own queue worker, so stop other queue consumers for that test.

Run `WARM=5 STABLE=12 npm run bench` separately. The harness uses two workers, two subscriptions per socket, 100 through 2,000 sockets, 10 percent reconnects between three rounds, and parallel HTTP requests. It emits JSON lines. Latency arrays contain p50, p95, p99 in milliseconds. For a longer run set `WARM=120 STABLE=200` for two minutes of warmup and three 200-second rounds per level. Ensure the generators and listener have sufficient file descriptors and memory. Stop from the fixture directory with `php artisan octane:stop`.
