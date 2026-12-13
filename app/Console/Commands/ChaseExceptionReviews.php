<?php

namespace App\Console\Commands;

use App\Services\ExceptionReview;
use Illuminate\Console\Command;

/**
 * T-423 — an exceptional access that ended and stayed unreviewed past the
 * association's number of days, read once a morning.
 */
class ChaseExceptionReviews extends Command
{
    protected $signature = 'sanabel:chase-exception-reviews';

    protected $description = 'Alert on exceptional access that ended and was not reviewed in time';

    public function handle(ExceptionReview $review): int
    {
        $sent = $review->chaseOverdue();

        $this->info("Alerted on {$sent} unreviewed exception(s).");

        return self::SUCCESS;
    }
}
