<?php

namespace App\Console\Commands;

use App\Models\Donor;
use App\Models\Setting;
use App\Models\User;
use App\Services\AmbassadorPoints;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * T-485 — «مطابقة يومية» (V4.1 §14), then settlement (answer 2).
 *
 * Every donor whose money an ambassador brought in the last thirteen months
 * is worked out again from the donations themselves. The hooks on the money
 * paths should already have written everything, so a difference found here
 * is something a hook missed: it is written as its own row, marked
 * `reconciliation`, and counted, and it stops that ambassador's points until
 * a person has looked at it (§14 «إيقاف النتائج المتأثرة عند الفرق»). Then
 * the points whose thirty days have passed are approved, unless something
 * holds them.
 *
 * One donor that fails does not stop the run: it is logged by its number
 * alone (rule 10) and tried again tomorrow.
 */
class SettleAmbassadorPoints extends Command
{
    protected $signature = 'sanabel:ambassador-points';

    protected $description = 'Reconcile ambassador points with the money, then settle what is due';

    public function handle(AmbassadorPoints $points): int
    {
        $donors = 0;
        $rows = 0;
        $failed = 0;

        foreach ($points->donorsToReconcile()->chunk(200) as $chunk) {
            foreach (Donor::query()->whereIn('id', $chunk)->get() as $donor) {
                try {
                    $written = $points->recomputeDonor($donor, 'reconciliation');
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('ambassador points reconciliation failed', ['donor_id' => $donor->getKey(), 'error' => $e::class]);

                    continue;
                }

                if ($written > 0) {
                    $donors++;
                    $rows += $written;
                }
            }
        }

        $settled = $points->settleDue();

        /*
         | T-488 — «المطابقة» on the dashboard reads the last run, and a
         | difference is told to the desk that keeps the register: a count,
         | nothing about anybody.
         */
        Setting::put('ambassador_reconciliation_last', [
            'at' => now()->format('Y-m-d H:i'), 'donors' => $donors, 'rows' => $rows,
        ]);

        if ($donors > 0) {
            foreach (User::holdersOf('manage_campaigns') as $userId) {
                app(NotificationService::class)->send($userId, 'ambassador_reconciliation_diff', ['count' => $donors]);
            }
        }

        $this->info("Reconciled: {$donors} donor(s) differed, {$rows} row(s) written, {$failed} failed. Settled for ".count($settled).' ambassador(s).');

        return self::SUCCESS;
    }
}
