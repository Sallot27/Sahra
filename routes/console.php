<?php

use Illuminate\Support\Facades\Schedule;

// Remove rooms whose big screen has gone (with their pictures and drawings), as the privacy page promises.
// Rooms are also cleaned up whenever someone opens or joins a room, so this is a safety net.
Schedule::command('model:prune')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
