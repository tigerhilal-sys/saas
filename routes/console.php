<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('hader:tick pos')->everyMinute()->withoutOverlapping();
Schedule::command('hader:tick payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('hader:tick billing')->hourly()->withoutOverlapping();
Schedule::command('hader:tick prune')->dailyAt('03:20');
