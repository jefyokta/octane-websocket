<?php

namespace Jefyokta\OctaneWebSocket\Channels;

use RuntimeException;
use Swoole\Lock;
use Swoole\Table;

final class Grants
{
    private Table $table;

    private Lock $nonceLock;

    public function __construct(int $rows)
    {
        $this->nonceLock = new Lock(SWOOLE_MUTEX);
        $this->table = new Table($rows);
        $this->table->column('expires', Table::TYPE_INT);
        $this->table->column('user', Table::TYPE_STRING, 128);
        $this->table->column('session', Table::TYPE_STRING, 64);
        $this->table->column('channel', Table::TYPE_STRING, 164);
        $this->table->create();
    }

    public function issue(string $socket, string $channel, string $data, string $user, string $session): string
    {
        if ($user === '' || strlen($user) > 128 || strlen($data) > 2048) {
            throw new RuntimeException('Invalid member identity');
        }
        $auth = config('octane-websocket.key').':'.hash_hmac('sha256', random_bytes(32), config('octane-websocket.secret'));
        $this->store($this->key($socket, $channel, $data, $auth), $user, $session, $channel);

        return $auth;
    }

    private function key(string ...$parts): string
    {
        return substr(hash('sha256', serialize($parts)), 0, 56);
    }

    private function store(string $key, string $user, string $session, string $channel): void
    {
        if (! $this->table->set($key, compact('user', 'session', 'channel') + ['expires' => time() + 30])) {
            throw new RuntimeException('WebSocket grant table full');
        }
    }

    public function consume(string $socket, string $channel, string $data, string $auth): ?array
    {
        $key = $this->key($socket, $channel, $data, $auth);
        $row = $this->table->get($key);
        if (! $row || ! $this->table->del($key) || $row['expires'] <= time()) {
            return null;
        }

        return $row;
    }

    public function acceptNonce(string $nonce): bool
    {
        $this->nonceLock->lock();
        try {
            $key = $this->key($nonce);
            if ($this->table->exist($key)) {
                return false;
            }
            $this->store($key, '', '', '');

            return true;
        } finally {
            $this->nonceLock->unlock();
        }
    }

    public function prune(?string $session = null, ?string $channel = null): void
    {
        foreach ($this->table as $key => $row) {
            if ($row['expires'] <= time() || ($session === $row['session'] && (! $channel || $channel === $row['channel']))) {
                $this->table->del($key);
            }
        }
    }
}
