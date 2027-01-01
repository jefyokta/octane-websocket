<?php

namespace Jefyokta\OctaneWebSocket;

use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Support\ServiceProvider;
use Jefyokta\OctaneWebSocket\Broadcasting\OctaneBroadcaster;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use Jefyokta\OctaneWebSocket\Transport\LoopbackPublisher;

final class WebSocketServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/octane-websocket.php', 'octane-websocket');
        $this->app->bindIf(Publisher::class, LoopbackPublisher::class);
        $this->app->afterResolving(Factory::class, static function ($manager) {
            $manager->extend('octane-websocket', static fn () => new OctaneBroadcaster);
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/octane-websocket.php' => config_path('octane-websocket.php')], 'octane-websocket');
        $config = config('octane-websocket');
        config(['broadcasting.connections.octane-websocket' => ['driver' => 'octane-websocket']]);
        if ($config['enabled'] || $config['legacy']) {
            config(['octane.swoole.command' => realpath(__DIR__.'/../bin/server'),
                'octane.swoole.websocket' => array_diff_key($config, array_flip(['secret', 'handlers', 'internal_url']))]);
        }
    }
}
