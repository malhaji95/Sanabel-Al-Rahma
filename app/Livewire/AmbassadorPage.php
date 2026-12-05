<?php

namespace App\Livewire;

use App\Models\Ambassador;
use App\Models\DonationAssignment;
use App\Models\MediaKitItem;
use App\Services\QrCode;
use Livewire\Component;

/**
 * T-365 — the ambassador's own page: their link, its code, and what it brought.
 *
 * Counts, never points. The sunbula and the levels are the second stage and
 * wait on values the association has not set, and a number on a screen before
 * its rule exists is a number somebody acts on.
 *
 * And never a payment. Our reading fixed this as a display rule before any of
 * it was built, because it is the rule an ambassador's page is most likely to
 * break by accident: «لا تفاصيل دفع فردية للسفير اطلاقا». An ambassador is
 * told how many people gave through their link. Who they are, what each gave
 * and when are not theirs, and no screen of theirs may add them up into a
 * sentence that says it anyway — which is why the small numbers below are
 * withheld rather than shown exactly.
 */
class AmbassadorPage extends Component
{
    /**
     * Below this, a count is one or two people, and «two donors gave» is a
     * sentence about what one of them gave. Our reading named three, and the
     * association's own document asked for it.
     */
    public const FEWEST_SHOWN = 3;

    public function render()
    {
        $ambassador = auth()->user()?->ambassador;

        abort_unless($ambassador !== null, 404);

        $brought = DonationAssignment::query()
            ->where('kind', DonationAssignment::AMBASSADOR)
            ->where('subject_type', Ambassador::class)
            ->where('subject_id', $ambassador->getKey());

        $donations = (clone $brought)->count();

        $donors = (clone $brought)
            ->join('donations', 'donations.id', '=', 'donation_assignments.donation_id')
            ->distinct()
            ->count('donations.donor_id');

        $link = route('ambassador.link', ['code' => $ambassador->code]);

        return view('livewire.ambassador-page', [
            'ambassador' => $ambassador,
            'link' => $link,
            'qrSvg' => app(QrCode::class)->svg($link, moduleSize: 4, quietZone: 2),
            // Withheld rather than shown exactly while the numbers are small
            // enough to be about one person.
            'donations' => $donations >= self::FEWEST_SHOWN ? $donations : null,
            'donors' => $donors >= self::FEWEST_SHOWN ? $donors : null,
            'fewest' => self::FEWEST_SHOWN,
            /*
             | Withheld and empty are not the same thing, and the page used to
             | say the first when it meant the second: a new ambassador who
             | had reached nobody read a rule about privacy as though figures
             | were being kept from them. The same answer T-265 gives every
             | empty list on this site.
             */
            'anyYet' => $donations > 0,
            /*
             | T-373 — «المكتبة الاعلامية». The association writes the post
             | once and every ambassador shares the same words; without it
             | each of them writes their own about a family they have never
             | met, and the association learns what was said afterwards.
             */
            'kit' => MediaKitItem::published()->get(),
        ])->layout('layouts.app');
    }
}
