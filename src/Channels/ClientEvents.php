<?php

namespace Jefyokta\OctaneWebSocket\Channels;

use Illuminate\Support\Str;
use Jefyokta\OctaneWebSocket\Contracts\MessageHandler;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use Throwable;

final class ClientEvents
{
    public function dispatch(string $user, string $socket, string $channel, string $event, array $data): bool
    {
        foreach (config('octane-websocket.handlers') as $pattern => $events) {
            if (! Str::is($pattern, $channel)) {
                continue;
            }
            $handler = $events[substr($event, 7)] ?? null;
            if (! $handler) {
                return false;
            }
            try {
                if (is_array($handler) && isset($handler['whisper'])) {
                    $validation = validator($data, $handler['whisper']);
                    if ($validation->fails()) {
                        return false;
                    }
                    app(Publisher::class)->publish([$channel], $event, ['user_id' => $user, 'data' => $validation->validated()], $socket);
                } else {
                    $instance = app($handler);
                    if (! $instance instanceof MessageHandler || ! $instance->authorize($user, $channel)) {
                        return false;
                    }
                    $validation = validator($data, $instance->rules());
                    if ($validation->fails()) {
                        return false;
                    }
                    $instance->handle($user, $channel, $validation->validated());
                }

                return true;
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        }

        return false;
    }
}
