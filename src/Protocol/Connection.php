<?php

namespace Jefyokta\OctaneWebSocket\Protocol;

final class Connection
{
    public array $channels = [];

    public ?string $session = null;

    public ?string $user = null;

    public int $last;

    private int $window;

    private int $messages = 0;

    public function __construct(public readonly string $socket, public readonly int $expires)
    {
        $this->last = $this->window = time();
    }

    public function allowed(int $limit): bool
    {
        $this->last = time();
        if ($this->last - $this->window >= 60) {
            $this->window = $this->last;
            $this->messages = 0;
        }

        return ++$this->messages <= $limit;
    }
}
