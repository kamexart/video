<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('videos:sync')->hourly()->withoutOverlapping();
