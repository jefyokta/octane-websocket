<?php

namespace Jefyokta\OctaneWebSocket\Contracts;

interface Publisher
{
    public function publish(array $channels, string $event, array $payload, ?string $except = null): void;

    public function revoke(string $session, ?string $channel = null): void;
}
