<?php

namespace App;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class Immediate extends OrderUpdated implements ShouldBroadcastNow {}
