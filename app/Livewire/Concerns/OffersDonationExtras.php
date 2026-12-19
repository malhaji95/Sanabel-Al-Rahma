<?php

namespace App\Livewire\Concerns;

use App\Models\Donation;
use App\Services\DonationExtras;
use Illuminate\Validation\ValidationException;

/**
 * T-498 — «تحمّل أجور الدفع والتحويل» and «سهم في استدامة الخير» on the forms
 * a donor gives on: the general page (a family or a campaign carried, or
 * neither), the basket, the gift page and the portal's quick form.
 *
 * Both unticked when the page opens. The figures are worked out again on the
 * server when the transfer is recorded: what the browser sends back is only
 * which boxes were ticked and which share was picked.
 */
trait OffersDonationExtras
{
    public bool $coverFees = false;

    public bool $addSustain = false;

    /** One of the suggested amounts, or 'other' for a figure the donor types. */
    public ?string $sustainPick = null;

    public $sustainOther = null;

    /**
     * The two figures to write on the donation for a base of `$base`.
     *
     * @return array{fee_cover_amount:int, sustain_amount:int}
     */
    protected function donationExtras(int $base): array
    {
        return app(DonationExtras::class)->resolve(
            $base,
            $this->coverFees,
            $this->addSustain,
            $this->sustainPick,
            $this->sustainOther,
        );
    }

    protected function resetDonationExtras(): void
    {
        $this->coverFees = $this->addSustain = false;
        $this->sustainPick = $this->sustainOther = null;
    }

    /**
     * What the options' block draws: whether each is offered, the texts, the
     * suggested shares, and the breakdown for the base the page holds now.
     *
     * The breakdown is drawn from the same arithmetic the record uses, with a
     * share not yet picked read as none, so the total on screen is the total
     * that will be recorded.
     *
     * @return array<string,mixed>
     */
    protected function donationExtrasView(int $base): array
    {
        $extras = app(DonationExtras::class);
        $feeOffered = $extras->feeOffered();
        $sustainOffered = $extras->sustainOffered();

        // An amount above the most a donation may be is refused when the form
        // is sent; until then there is no breakdown to draw for it.
        $base = $base > Donation::maxAmount() ? 0 : max(0, $base);

        try {
            $figures = $this->donationExtras($base);
        } catch (ValidationException) {
            try {
                $fee = $this->coverFees ? (int) $extras->feeCover($base) : 0;
            } catch (ValidationException) {
                // A cover past the bound is refused when the form is sent.
                $fee = 0;
            }

            $figures = ['sustain_amount' => 0, 'fee_cover_amount' => $fee];
        }

        return [
            'fee_offered' => $feeOffered,
            'sustain_offered' => $sustainOffered,
            'texts' => $extras->texts(),
            'amounts' => $sustainOffered ? $extras->sustainAmounts() : [],
            'free' => $sustainOffered && $extras->freeAllowed(),
            'adding_sustain' => $sustainOffered && $this->addSustain,
            'pick' => $this->sustainPick,
            'base' => $base,
            'fee' => $figures['fee_cover_amount'],
            'sustain' => $figures['sustain_amount'],
            'total' => $base + $figures['fee_cover_amount'] + $figures['sustain_amount'],
        ];
    }
}
