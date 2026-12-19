<?php

namespace App\Services;

use App\Models\Donation;
use App\Models\ExchangeRate;
use App\Models\FeeRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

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
        $rule = $this->rule($channel, $on);

        if (! $rule) {
            return 0;
        }

        // Taken from the gross in one pass: a percentage of the gross plus the
        // flat part, never a percentage of a figure a flat fee already cut.
        $fee = intdiv($gross * $rule->percent_bp, 10000) + $rule->fixed_amount;

        // A fee can never exceed what arrived, whatever the table says.
        return max(0, min($fee, $gross));
    }

    /** T-498 — the channel's rule in force on a date, or null where none is written. */
    public function rule(string $channel, CarbonInterface|string|null $on = null): ?FeeRule
    {
        return FeeRule::query()
            ->where('channel', $channel)
            ->whereDate('effective_from', '<=', $this->day($on))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * T-498 — «تحمّل أجور الدفع والتحويل»: what a donor adds so that, once the
     * channel has taken its cut of everything they send, the association
     * still receives `$net` whole.
     *
     * The fee is taken from the gross, so covering it means grossing up:
     * the smallest c with c ≥ fee(net + c), which is
     * ⌈(net × bp + fixed × 10000) ÷ (10000 − bp)⌉, rounded up to the unit.
     *
     * Null where the channel has no rule in force, or a rule that charges
     * nothing, or one that would take everything: there is then no fee to
     * offer to cover, and the screen hides the option.
     *
     * A rule near 100%, or a fixed fee beyond any donation, grosses up past
     * what the column holds (Donation::EXTRA_MAX). That is refused with the
     * forms' own «too large» message rather than left to overflow.
     *
     * @throws ValidationException where the cover would exceed Donation::EXTRA_MAX
     */
    public function cover(int $net, string $channel, CarbonInterface|string|null $on = null): ?int
    {
        $rule = $this->rule($channel, $on);

        if (! $rule || ($rule->percent_bp <= 0 && $rule->fixed_amount <= 0) || $rule->percent_bp >= 10000) {
            return null;
        }

        $net = max(0, $net);
        $fixed = max(0, (int) $rule->fixed_amount);
        $bp = max(0, (int) $rule->percent_bp);
        $keeps = 10000 - $bp;

        // The same ⌈…⌉ written as fixed + ⌈(net + fixed) × bp ÷ (10000 − bp)⌉,
        // so that the fixed fee is never multiplied by 10000. The bound is
        // checked first in floating point, where a product past 64 bits
        // cannot overflow; under it, the integer arithmetic below cannot.
        if ($net > Donation::EXTRA_MAX || $fixed > Donation::EXTRA_MAX
            || $fixed + ($net + $fixed) * $bp / $keeps > Donation::EXTRA_MAX) {
            throw self::tooLarge();
        }

        return $fixed + intdiv(($net + $fixed) * $bp + $keeps - 1, $keeps);
    }

    /** T-498 — the forms' «too large» refusal, on the box that asked for the cover. */
    public static function tooLarge(): ValidationException
    {
        return ValidationException::withMessages(['coverFees' => __('sanabel.extras.amount_too_large', [
            'max' => number_format(Donation::maxAmount()),
        ])]);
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
