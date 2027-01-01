<?php

use App\Immediate;
use App\OrderUpdated;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Jefyokta\OctaneWebSocket\Contracts\Publisher;
use Jefyokta\OctaneWebSocket\Protocol\Gateway;

Broadcast::channel('orders.{id}', fn ($user, $id) => (string) $user->id === $id);
Broadcast::channel('room', fn ($user) => ['name' => 'User'.$user->id]);
Route::get('/auth', function (Request $request) {
    $request->setUserResolver(fn () => new GenericUser(['id' => $request->header('X-Test-Id', '42')]));
    $request->setLaravelSession(app('session')->driver());
    $request->session()->setId(str_repeat('a', 40));

    return Broadcast::auth($request);
});
Route::get('/fire/{id}', function ($id) {
    $event = request('queue') ? new OrderUpdated($id) : new Immediate($id);
    if (request('others')) {
        broadcast($event)->toOthers();
    } else {
        event($event);
    }

    return ['pid' => getmypid()];
});
Route::get('/revoke', function (Publisher $publisher) {
    $publisher->revoke('web:'.str_repeat('a', 40));

    return 'ok';
});
Route::get('/stats', function (Gateway $gateway) {
    return $gateway->counts() + ['pid' => getmypid(), 'rss' => getrusage()['ru_maxrss'], 'cpu' => array_sum(array_map(fn ($k) => getrusage()["ru_{$k}time.tv_sec"] + getrusage()["ru_{$k}time.tv_usec"] / 1e6, ['u', 's']))];
});
Route::get('/send/{id}', function (Publisher $publisher, $id) {
    $publisher->publish(['test', 'test'], 'bench', ['id' => $id]);

    return ['pid' => getmypid()];
});
