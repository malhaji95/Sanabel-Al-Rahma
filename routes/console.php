<?php

use Illuminate\Support\Facades\Schedule;

/*
 | The scheduled work docs/03-rules.md calls for. Everything else is triggered
 | by a person acting in a panel.
 */

// Rule 6 — expired reservations are released every five minutes.
Schedule::command('sanabel:release-expired-baskets')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('sanabel:send-notifications')->everyMinute()->withoutOverlapping();

Schedule::command('sanabel:sponsorship-cycle')->dailyAt('06:00');

Schedule::command('sanabel:flag-reassessments')->dailyAt('06:15');

Schedule::command('sanabel:expire-referrals')->dailyAt('06:30');

Schedule::command('sanabel:chase-receipts')->dailyAt('06:45');

// T-240 — tasks left untouched past the association's working-day window.
Schedule::command('sanabel:chase-tasks')->dailyAt('07:00');

// T-320 — the complaints desk's own window, a quarter hour after the data
// desk's so the two mornings do not land on the queue at once.
Schedule::command('sanabel:chase-complaints')->dailyAt('07:15');

// T-423 — exceptional access that ended and nobody has reviewed.
Schedule::command('sanabel:chase-exception-reviews')->dailyAt('07:30');

// T-485 — the ambassadors' points: the daily reconciliation, then what has settled.
Schedule::command('sanabel:ambassador-points')->dailyAt('07:45')->withoutOverlapping();

// T-241 — gift cards whose scheduled hour has come.
Schedule::command('sanabel:issue-gifts')->everyFifteenMinutes()->withoutOverlapping();

/*
 | T-385 — الفواتيرُ التي لم يصلْ خبرُها. كلُّ خمسِ دقائقَ يمرُّ على ما مضى على
 | فتحِه ربعُ ساعةٍ وما يزالُ معلّقاً، وثلاثةُ أسئلةٍ لكلِّ فاتورةٍ على الأكثر:
 | وثيقتُهم تمنعُ الاستجوابَ الدوريّ.
 */
Schedule::command('sanabel:shamcash-reconcile')->everyFiveMinutes()->withoutOverlapping();
