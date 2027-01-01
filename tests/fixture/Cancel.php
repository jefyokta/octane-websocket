<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Jefyokta\OctaneWebSocket\Contracts\MessageHandler;

class Cancel implements MessageHandler
{
    public function authorize(string $userId, string $channel): bool
    {
        return $userId === '42';
    }

    public function rules(): array
    {
        return ['id' => 'required|integer'];
    }

    public function handle(string $userId, string $channel, array $input): void
    {
        DB::transaction(function () use ($input, $userId) {
            DB::afterCommit(fn () => event(new Immediate($userId.'-'.$input['id'])));
            if ($input['id'] === 0) {
                throw new \DomainException('Test rollback');
            }
        });
    }
}
