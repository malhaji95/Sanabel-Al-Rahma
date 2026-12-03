<?php

namespace App\Services;

use App\Models\ExchangeRate;
use App\Models\FeeRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/*
 | T-346 — the one place that answers what a transfer cost and what a foreign
 | note was worth.
 |
 | Both answers are «as of a date», never «now». A donation confirmed in March
 | keeps March's rate when somebody opens it in June, and an ambassador's
 | points do not move because a bank's board changed. That is what the
 | ambassador document means by «بسعر صرف مثبت للتأكيد».
 |
 | Every figure in and out is an integer in the smallest unit of the base
 | currency (rule 9). Nothing here returns a float, and nothing here rounds
 | twice: the percentage and the flat fee are taken from the gross in one
 | pass, and the remainder is what the association actually received.
 */
class TransferCost
{
    /**
     * What one unit of a foreign currency was worth on a date.
     *
     * The base currency is worth itself; asking for it is not an error, and a
     * path that does not know whether it holds a foreign amount should not
     * have to branch.
     */
    public function rate(string $currency, CarbonInterface|string|null $on = null): ?int
    {
        if ($currency === (string) config('sanabel.currency')) {
            return 1;
        }

        return ExchangeRate::query()
            ->where('currency', $currency)
            ->whereDate('effective_from', '<=', $this->day($on))
            ->orderByDesc('effective_from')
            ->value('rate_to_base');
    }

    /**
     * A foreign amount read in the base currency, or null when no rate was in
     * force on that day.
     *
     * Null and not zero, and not today's rate either: a figure converted at a
     * rate nobody approved is worse than a figure the screen says it cannot
     * show yet.
     */
    public function toBase(int $amount, string $currency, CarbonInterface|string|null $on = null): ?int
    {
        $rate = $this->rate($currency, $on);

        return $rate === null ? null : intdiv($amount * $rate, 1);
    }

    /**
     * What a channel charged on a gross amount, on a date.
     *
     * No rule in force means no fee, which is the honest reading: the
     * association has not told us this channel costs anything.
     */
    public function fee(int $gross, string $channel, CarbonInterface|string|null $on = null): int
    {
        $rule = FeeRule::query()
            ->where('channel', $channel)
            ->whereDate('effective_from', '<=', $this->day($on))
            ->orderByDesc('effective_from')
            ->first();

        if (! $rule) {
            return 0;
        }

        // Taken from the gross in one pass: a percentage of the gross plus the
        // flat part, never a percentage of a figure a flat fee already cut.
        $fee = intdiv($gross * $rule->percent_bp, 10000) + $rule->fixed_amount;

        // A fee can never exceed what arrived, whatever the table says.
        return max(0, min($fee, $gross));
    }

    /** What the association actually received, after the channel took its cut. */
    public function net(int $gross, string $channel, CarbonInterface|string|null $on = null): int
    {
        return $gross - $this->fee($gross, $channel, $on);
    }

    private function day(CarbonInterface|string|null $on): string
    {
        return ($on ? Carbon::parse($on) : Carbon::now())->toDateString();
    }
}
