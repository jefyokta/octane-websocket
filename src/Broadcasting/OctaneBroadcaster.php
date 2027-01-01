<?php

namespace Jefyokta\OctaneWebSocket\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\Broadcasters\UsePusherChannelConventions;
use Illuminate\Support\Arr;
use Jefyokta\OctaneWebSocket\Channels\Grants;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class OctaneBroadcaster extends Broadcaster
{
    use UsePusherChannelConventions;

    public function auth($request)
    {
        $channel = $request->channel_name;
        if (! config('octane-websocket.enabled') || ! app()->bound(Grants::class) ||
            ! is_string($channel) || ! preg_match('/^(?:private-|presence-)[a-zA-Z0-9_@,.;=\-]+$/D', $channel) ||
            strlen($channel) > 164 || str_starts_with($channel, 'private-encrypted-') ||
            ! is_string($request->socket_id) || ! preg_match('/^[0-9]{1,10}\.[0-9]{1,10}$/D', $request->socket_id)) {
            throw new AccessDeniedHttpException;
        }
        $name = $this->normalizeChannelName($channel);
        if (! $this->retrieveUser($request, $name)) {
            throw new AccessDeniedHttpException;
        }

        return $this->verifyUserCanAccessChannel($request, $name);
    }

    public function validAuthenticationResponse($request, $result)
    {
        $channel = $request->channel_name;
        $user = $this->retrieveUser($request, $this->normalizeChannelName($channel));
        $id = (string) (method_exists($user, 'getAuthIdentifierForBroadcasting') ? $user->getAuthIdentifierForBroadcasting() : $user->getAuthIdentifier());
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $session = match (true) {
            $token && method_exists($token, 'getKey') => 'token:'.$token->getKey(),
            $request->hasSession() => 'web:'.$request->session()->getId(),
            default => 'user:'.$id,
        };
        $response = [];
        if (str_starts_with($channel, 'presence-')) {
            $response['channel_data'] = json_encode(['user_id' => $id, 'user_info' => $result], JSON_THROW_ON_ERROR);
        }
        $response['auth'] = app(Grants::class)->issue($request->socket_id, $channel, $response['channel_data'] ?? '', $id, hash('sha256', $session));

        return $response;
    }

    public function broadcast(array $channels, $event, array $payload = [])
    {
        $except = Arr::pull($payload, 'socket');
        app(Publisher::class)->publish($this->formatChannels($channels), $event, $payload, $except);
    }
}
