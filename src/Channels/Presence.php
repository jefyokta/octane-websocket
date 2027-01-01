<?php

namespace Jefyokta\OctaneWebSocket\Channels;

use RuntimeException;
use Swoole\Lock;
use Swoole\Table;

final class Presence
{
    private Table $table;

    private Lock $lock;

    public function __construct(int $rows)
    {
        $this->lock = new Lock(SWOOLE_MUTEX);
        $this->table = new Table($rows);
        $this->table->column('worker', Table::TYPE_INT);
        $this->table->column('channel', Table::TYPE_STRING, 164);
        $this->table->column('data', Table::TYPE_STRING, 2048);
        $this->table->create();
    }

    public function resetWorker(int $worker): array
    {
        $this->lock->lock();
        try {
            $lost = [];
            foreach ($this->table as $key => $row) {
                if ($worker === $row['worker']) {
                    $lost[$row['channel']][json_decode($row['data'], true)['user_id']] = true;
                    $this->table->del($key);
                }
            }
            foreach ($this->table as $row) {
                unset($lost[$row['channel']][json_decode($row['data'], true)['user_id']]);
            }

            return $lost;
        } finally {
            $this->lock->unlock();
        }
    }

    public function change(int $worker, string $socket, string $channel, ?string $data): array
    {
        $key = substr(hash('sha256', $socket.':'.$channel), 0, 56);
        $this->lock->lock();
        try {
            $members = [];
            $previous = $this->table->get($key, 'data');
            if ($data === null) {
                $this->table->del($key);
            }
            foreach ($this->table as $row) {
                if ($row['channel'] !== $channel) {
                    continue;
                }
                $member = json_decode($row['data'], true);
                $members[$member['user_id']] = $member['user_info'];
            }
            $member = json_decode($data ?? ($previous ?: 'null'), true);
            $changed = $member && ! array_key_exists($member['user_id'], $members);
            if ($data !== null) {
                if (! $this->table->set($key, compact('worker', 'channel', 'data'))) {
                    throw new RuntimeException('Presence table full');
                }
                $members[$member['user_id']] = $member['user_info'];
            }

            return [['presence' => ['ids' => array_map('strval', array_keys($members)), 'hash' => (object) $members, 'count' => count($members)]], $changed ? $member : null];
        } finally {
            $this->lock->unlock();
        }
    }
}
