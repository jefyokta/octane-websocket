<?php

use App\Cancel;

return ['handlers' => ['presence-room' => ['typing' => ['whisper' => ['on' => 'required|boolean']], 'cancel-export' => Cancel::class]]];
