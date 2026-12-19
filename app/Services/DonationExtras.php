<?php

namespace App\Services;

use App\Models\Donation;
use App\Models\Setting;
use Illuminate\Validation\ValidationException;

/*
 | T-498 — the association, 19 December: two independent options on the
 | donation forms, each switched on and off from the settings screen.
 |
 |  1. «تحمّل أجور الدفع والتحويل» — the donor adds the channel's fee to what
 |     they send. The figure comes from the fee rule the association already
 |     writes per channel on «رسوم القنوات» (T-346), percentage or fixed; a
 |     channel with no rule offers nothing to cover, and the option is hidden.
 |  2. «سهم في استدامة الخير» — a share for the association's own work, from
 |     the suggested amounts or, where allowed, a figure the donor types. No
 |     percentage is shown or computed.
 |
 | Both unticked by default. Both held beside the donation, never inside its
 | `amount`, so what a family, a campaign, an ambassador or the impact report
 | is credited with is the donation alone.
 */
class DonationExtras
{
    public const FEE_SWITCH = 'donation_fee_cover_enabled';

    public const SUSTAIN_SWITCH = 'donation_sustain_enabled';

    public const SUSTAIN_FREE = 'donation_sustain_free_amount';

    public const SUSTAIN_AMOUNTS = 'donation_sustain_amounts';

    /** The most a share may be, typed or suggested. */
    public const SUSTAIN_MAX = 'donation_sustain_max';

    /** The channel whose fee rule the donation forms read. */
    public const FEE_CHANNEL = 'donation_fee_channel';

    /** The four texts the association words for itself; empty means the default. */
    public const TEXTS = [
        'fee_title' => 'donation_fee_cover_title',
        'fee_help' => 'donation_fee_cover_help',
        'sustain_title' => 'donation_sustain_title',
        'sustain_help' => 'donation_sustain_help',
    ];

    /** The switches drawn in the options' own section rather than the general list. */
    public const SWITCHES = [self::FEE_SWITCH, self::SUSTAIN_SWITCH, self::SUSTAIN_FREE];

    /** The numbers drawn in the options' own section rather than the general list. */
    public const NUMBERS = [self::SUSTAIN_MAX];

    public function __construct(private readonly TransferCost $cost) {}

    public static function channel(): string
    {
        return trim((string) Setting::value(self::FEE_CHANNEL, config('sanabel.donation_fee_channel'))) ?: (string) config('sanabel.donation_fee_channel');
    }

    /** What covering the fee adds to `$net`, or null where the option is not offered. */
    public function feeCover(int $net): ?int
    {
        if (! $this->switch(self::FEE_SWITCH)) {
            return null;
        }

        return $this->cost->cover($net, self::channel(), now());
    }

    public function feeOffered(): bool
    {
        try {
            return $this->feeCover(1) !== null;
        } catch (ValidationException) {
            // A fixed fee beyond what a cover may be: nothing to offer.
            return false;
        }
    }

    public function sustainOffered(): bool
    {
        return $this->switch(self::SUSTAIN_SWITCH)
            && ($this->sustainAmounts() !== [] || $this->freeAllowed());
    }

    /** @return array<int,int> */
    public function sustainAmounts(): array
    {
        $max = $this->sustainMax();

        return array_values(array_unique(array_filter(array_map(
            fn ($amount) => (int) $amount,
            (array) Setting::value(self::SUSTAIN_AMOUNTS, config('sanabel.setting_defaults.'.self::SUSTAIN_AMOUNTS)),
        ), fn (int $amount) => $amount > 0 && $amount <= $max)));
    }

    /**
     * The ceiling on a share, from the settings screen, never above what a
     * donation itself may be: a share typed as nineteen digits would turn the
     * total paid into a float and break every page that prints it.
     */
    public function sustainMax(): int
    {
        $max = (int) Setting::value(self::SUSTAIN_MAX, config('sanabel.setting_defaults.'.self::SUSTAIN_MAX));

        return min(max(1, $max), Donation::maxAmount());
    }

    public function freeAllowed(): bool
    {
        return $this->switch(self::SUSTAIN_FREE);
    }

    /** @return array{fee_title:string, fee_help:string, sustain_title:string, sustain_help:string} */
    public function texts(): array
    {
        return collect(self::TEXTS)
            ->map(fn (string $key, string $text) => trim((string) Setting::value($key, '')) ?: __('sanabel.extras.'.$text))
            ->all();
    }

    /**
     * The two figures to write on the donation, worked out here and never
     * taken from the browser.
     *
     * @param  string|null  $pick  one of the suggested amounts, or 'other'
     * @return array{fee_cover_amount:int, sustain_amount:int}
     *
     * @throws ValidationException where the share is not one the page offered
     */
    public function resolve(int $base, bool $coverFees, bool $addSustain, ?string $pick, mixed $other): array
    {
        $sustain = 0;

        if ($addSustain && $this->sustainOffered()) {
            if ($pick === 'other' && $this->freeAllowed()) {
                $sustain = filter_var($other, FILTER_VALIDATE_INT) ?: 0;
            } elseif (in_array((int) $pick, $this->sustainAmounts(), true)) {
                $sustain = (int) $pick;
            }

            if ($sustain < 1) {
                throw ValidationException::withMessages(['sustainOther' => __('sanabel.extras.sustain_required')]);
            }

            if ($sustain > $this->sustainMax()) {
                throw ValidationException::withMessages(['sustainOther' => __('sanabel.extras.sustain_too_large', [
                    'max' => number_format($this->sustainMax()),
                ])]);
            }
        }

        $cover = $coverFees ? (int) $this->feeCover($base + $sustain) : 0;

        // T-498 — and what the donor pays in all stays under the same bound,
        // so the three added up are a figure the database and a page can hold.
        if ($base + $sustain + $cover > Donation::EXTRA_MAX) {
            throw TransferCost::tooLarge();
        }

        return ['fee_cover_amount' => $cover, 'sustain_amount' => $sustain];
    }

    private function switch(string $key): bool
    {
        return (bool) Setting::value($key, config('sanabel.setting_defaults.'.$key));
    }
}
