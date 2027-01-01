<?php

use App\Immediate;
use Illuminate\Support\Facades\Artisan;

Artisan::command('test:publish', function () {
    event(new Immediate('artisan'));
});
