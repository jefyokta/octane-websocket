<?php

namespace Jefyokta\OctaneWebSocket\Transport;

use Illuminate\Support\Facades\Http;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use RuntimeException;

/** Publishers outside HTTP workers (queues, scheduled jobs and Artisan). */
final class LoopbackPublisher implements Publisher
{
    public const PATH = '/_octane/websocket/publish';

    public function publish(array $channels, string $event, array $payload, ?string $except = null): void
    {
        $this->send(compact('channels', 'event', 'payload', 'except'));
    }

    public function revoke(string $session, ?string $channel = null): void
    {
        $this->send(compact('session', 'channel'));
    }

    private function send(array $message): void
    {
        $url = config('octane-websocket.internal_url');
        $secret = config('octane-websocket.secret');
        if (! config('octane-websocket.enabled') || ! $secret || ! preg_match('~^https?://127\.0\.0\.1:\d+$~D', $url)) {
            throw new RuntimeException('Configure the Octane WebSocket loopback listener and secret.');
        }
        $body = json_encode(['time' => time(), 'nonce' => bin2hex(random_bytes(16)), 'message' => $message], JSON_THROW_ON_ERROR);
        $response = Http::timeout(3)->withoutRedirecting()->withBody($body, 'application/json')
            ->withHeaders(['X-Octane-Signature' => hash_hmac('sha256', $body, $secret)])
            ->post($url.self::PATH)->throw();
        if ($response->status() !== 204) {
            throw new RuntimeException('Broadcast failed');
        }
    }
}
