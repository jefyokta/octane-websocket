<?php

namespace Jefyokta\OctaneWebSocket\Contracts;

interface MessageHandler
{
    public function authorize(string $userId, string $channel): bool;

    public function rules(): array;

    public function handle(string $userId, string $channel, array $input): void;
}
