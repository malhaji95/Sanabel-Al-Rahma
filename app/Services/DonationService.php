<?php

namespace App\Services;

use App\Exceptions\DuplicateTransactionRef;
use App\Models\Basket;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Fund;
use App\Models\User;
use App\Support\DatabaseErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class DonationService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly CoverageService $coverage,
    ) {}

    /**
     * Records a donation the donor says they have transferred.
     * Nothing about coverage changes here — only verification moves money.
     *
     * Two kinds, and no third: money earmarked for the files in a basket, or
     * general money the association may spend at its discretion. Both reach
     * the association's own wallet; a donor never pays a household directly,
     * so a payload claiming otherwise is refused rather than quietly stored.
     */
    public function record(array $payload): Donation
    {
        $payload['fund_id'] ??= Fund::byKey(Fund::OPERATIONAL)->id;
        $payload['currency'] ??= config('sanabel.currency');
        $payload['status'] = 'pending';
        $payload['route'] = 'platform';
        $payload['designation'] ??= empty($payload['basket_id']) ? 'general' : 'earmarked';

        if ($payload['designation'] === 'earmarked' && empty($payload['basket_id'])) {
            throw new \InvalidArgumentException('Earmarked money must name the files it is for.');
        }

        if ($payload['designation'] === 'general' && ! empty($payload['basket_id'])) {
            throw new \InvalidArgumentException('General money is not tied to a basket.');
        }

        // T-498 — the two extras are whole sums of their own, never negative
        // and never part of `amount`. The database refuses a negative too.
        foreach (['fee_cover_amount', 'sustain_amount'] as $extra) {
            $payload[$extra] = (int) ($payload[$extra] ?? 0);

            if ($payload[$extra] < 0) {
                throw new \InvalidArgumentException('An extra on a donation is never negative.');
            }
        }

        try {
            return DB::transaction(function () use ($payload) {
                $donation = Donation::create($payload);

                /*
                 | T-364 — and who brought it, if anybody did.
                 |
                 | Inside the same transaction, so a donation and the mark
                 | saying who brought it arrive together or not at all. Most
                 | donations come to the association directly and this returns
                 | nothing, which is the ordinary case.
                 */
                app(AmbassadorAttribution::class)->tag($donation);

                // Whoever verifies money hears that there is money to verify.
                // The payload carries the transaction reference and nothing
                // about the donor or the family (rule 10).
                foreach (User::verifiers() as $verifierId) {
                    $this->notifications->send($verifierId, 'donation_pending', [
                        'ref' => $donation->transaction_ref,
                    ]);
                }

                return $donation;
            });
        } catch (QueryException $e) {
            // Rule 1 — the unique index is the guard; this only turns it into a message.
            if ($this->isUniqueViolation($e, 'transaction_ref')) {
                throw DuplicateTransactionRef::make((string) $payload['transaction_ref']);
            }

            throw $e;
        }
    }

    /**
     * Verification is the only thing that changes coverage. It splits the money
     * across the basket's families, updates the campaign, refreshes the badge
     * and notifies both sides.
     */
    public function verify(Donation $donation, ?int $verifierId): Donation
    {
        // Money paths always act on database truth, never on whatever a caller
        // left dirty on the in-memory model.
        $donation->refresh();

        if ($donation->status !== 'pending') {
            throw new \RuntimeException('Only a pending donation can be verified.');
        }

        return DB::transaction(function () use ($donation, $verifierId) {
            $donation->forceFill([
                'status' => 'verified',
                'verified_by' => $verifierId,
                'verified_at' => now(),
            ])->save();

            $this->allocate($donation);

            /*
             | T-241 — requirement 9: «إصدار وإرسال البطاقة بعد التحقق من
             | نجاح التبرع». Here and nowhere earlier: a card saying money
             | was given in somebody's name must not exist while the
             | transfer is still a claim. A card with an hour on it waits
             | for its hour; the scheduler picks it up.
             */
            app(GiftService::class)->issueDue($donation);

            $donation->donor->refreshBadge();

            // T-485 — what the confirmed money earns the ambassador who brought it.
            app(AmbassadorPoints::class)->recomputeDonor($donation->donor, 'formula');

            $this->notifications->send(
                $donation->donor->user_id,
                'donation_verified',
                ['ref' => $donation->transaction_ref],
            );

            return $donation->refresh();
        });
    }

    public function reject(Donation $donation, ?int $verifierId, string $reason): Donation
    {
        $donation->refresh();

        if ($donation->status !== 'pending') {
            throw new \RuntimeException('Only a pending donation can be rejected.');
        }

        // A rejection changes nothing but the donation's own status and reason.
        $donation->forceFill([
            'status' => 'rejected',
            'verified_by' => $verifierId,
            'verified_at' => now(),
            'reject_reason' => $reason,
        ])->save();

        $this->notifications->send(
            $donation->donor->user_id,
            'donation_rejected',
            ['ref' => $donation->transaction_ref, 'reason' => $reason],
        );

        return $donation->refresh();
    }

    /**
     * Rule 5 — a verified donation is never edited. A correction creates a new
     * row linked by reversal_of_id, with mirrored allocations that cancel the
     * original out.
     */
    public function reverse(Donation $donation, int $actorId, string $reason): Donation
    {
        $donation->refresh();

        if (! $donation->isVerified()) {
            throw new \RuntimeException('Only a verified donation can be reversed.');
        }

        // T-434 — a donation answers once: not reversed whole after a refund
        // took part of it, nor while a refund is being prepared against it.
        if ($donation->reversal()->exists() || $donation->liveRefund()->exists()) {
            throw new \RuntimeException(__('sanabel.donations.reverse_blocked'));
        }

        return DB::transaction(function () use ($donation, $actorId, $reason) {
            $reversal = Donation::create([
                'donor_id' => $donation->donor_id,
                'route' => $donation->route,
                'amount' => $donation->amount,
                // T-498 — a correction undoes the whole transfer, extras and all,
                // so the operational fund's lines for them are cancelled too.
                'fee_cover_amount' => $donation->fee_cover_amount,
                'sustain_amount' => $donation->sustain_amount,
                'currency' => $donation->currency,
                'transaction_ref' => $donation->transaction_ref.'-REV-'.now()->format('YmdHis'),
                'status' => 'verified',
                'verified_by' => $actorId,
                'verified_at' => now(),
                'reject_reason' => $reason,
                'fund_id' => $donation->fund_id,
                'reversal_of_id' => $donation->getKey(),
            ]);

            foreach ($donation->allocations as $allocation) {
                DonationAllocation::create([
                    'donation_id' => $reversal->getKey(),
                    'beneficiary_id' => $allocation->beneficiary_id,
                    'campaign_id' => $allocation->campaign_id,
                    'coverage_month' => $allocation->coverage_month,
                    'amount' => $allocation->amount,
                    'currency' => $allocation->currency,
                ]);

                // Nothing to decrement — what a campaign raised is derived from
                // its allocations, and the mirrored row above already cancels
                // this one out. Only the status has to be revisited, in case
                // the reversal takes it back below its goal.
                $allocation->campaign?->closeFundingIfMet();
            }

            // The only edit a verified donation ever takes: its status.
            $donation->status = 'reversed';
            $donation->save();

            $donation->donor->refreshBadge();

            // T-485 — the points come off in the original's own period.
            app(AmbassadorPoints::class)->recomputeDonor($donation->donor, 'reversal');

            return $reversal;
        });
    }

    /**
     * Splits a verified donation across its basket's families.
     * If the verified amount is lower than the basket total, allocate
     * proportionally and note it — never fail (docs/03-rules.md §6).
     */
    private function allocate(Donation $donation): void
    {
        /*
         | T-241 — a gift aimed at a project is earmarked money, and this is
         | «الحفاظ على تخصيص التبرعات» with the machinery that was already
         | here: one allocation row per card, naming the campaign and no
         | family, which is what `donation_allocations` has always allowed.
         |
         | A general gift allocates nothing, exactly like the general giving
         | T-103 added: the association spends it at its discretion.
         */
        $gifts = $donation->gifts()->whereNotNull('campaign_id')->get();

        foreach ($gifts as $gift) {
            DonationAllocation::create([
                'donation_id' => $donation->getKey(),
                'campaign_id' => $gift->campaign_id,
                'amount' => $gift->amount,
                'currency' => $gift->currency,
            ]);

            $gift->campaign?->closeFundingIfMet();
        }

        /*
         | T-367 — and the campaign a visitor opened and gave to.
         |
         | The same machinery as the gift above and for the same reason: one
         | allocation row naming the campaign and no family. Without it the
         | association received a transfer for «فزعة», confirmed it, and the
         | bar stayed at zero — because a campaign totals what was allocated
         | to it, and nothing had been.
         |
         | Only when the gifts did not already name it: a donation is not
         | counted twice for being described twice.
         */
        if ($donation->campaign_id && $gifts->isEmpty()) {
            DonationAllocation::create([
                'donation_id' => $donation->getKey(),
                'campaign_id' => $donation->campaign_id,
                'amount' => $donation->amount,
                'currency' => $donation->currency,
            ]);

            $donation->campaign?->closeFundingIfMet();
        }

        /*
         | T-370 — and the family a visitor opened and gave to.
         |
         | «تأكد انه التبرع حسب الملفات او العائلات بنفس الشكل بحيث يمكن تتبعه
         | ولا يذهب لتبرع عام», 5 December. Same machinery again, with the one
         | difference a family has and a campaign does not: a month. A gift
         | answers the month the family is being funded for, which is the month
         | the page the donor read was asking for.
         |
         | Capped at what that month is actually short, exactly as the basket
         | caps it (T-201): a family credited with six times its need would
         | read as six hundred per cent covered and the surplus would be
         | invisible. What is over the cap stays general money, where
         | «توزيع المال العام» shows it waiting to be placed — which is the
         | truth of it. A campaign is not capped, deliberately: a campaign may
         | overshoot its goal and says in its own surplus policy what then
         | happens to the excess.
         |
         | Never alongside a campaign or a basket: the blocks above have
         | already placed the whole amount, and a donation is not counted twice
         | for being described twice.
         */
        $case = $donation->beneficiary_id
            && $gifts->isEmpty()
            && ! $donation->campaign_id
            && ! $donation->basket_id
                // Null where the file was withdrawn between the transfer and
                // its confirmation. The money stays general; there is no file
                // left to credit and no researcher left to tell.
                ? $donation->beneficiary
                : null;

        if ($case) {
            $month = $this->coverage->fundableMonth($case) ?? $this->coverage->currentMonth();
            $amount = min($donation->amount, max(0, $this->coverage->remainingNeed($case, month: $month)));

            // A month answered between the donor reading the page and the
            // treasurer confirming the transfer. The money stays general
            // rather than being forced onto a family that is not short.
            if ($amount > 0) {
                DonationAllocation::create([
                    'donation_id' => $donation->getKey(),
                    'beneficiary_id' => $case->getKey(),
                    'coverage_month' => $month,
                    'amount' => $amount,
                    'currency' => $donation->currency,
                ]);

                // Rule 10 — the file number and nothing else about the family.
                // T-263's lesson: a file may have nobody recorded as having
                // opened it, and that is not a reason for a verification to
                // die.
                if ($case->created_by) {
                    $this->notifications->send(
                        $case->created_by,
                        'coverage_updated',
                        ['file_number' => $case->file_number],
                    );
                }
            }
        }

        $basket = $donation->basket;

        if (! $basket) {
            return;
        }

        $items = $basket->items()->with(['beneficiary', 'campaign'])->get();
        $total = (int) $items->sum('amount');

        if ($total <= 0) {
            return;
        }

        $ratio = min(1.0, $donation->amount / $total);
        $allocated = 0;
        $last = $items->count() - 1;

        foreach ($items->values() as $i => $item) {
            // The final family absorbs the rounding remainder so the split is exact.
            $amount = $i === $last
                ? max(0, min($donation->amount, $donation->amount) - $allocated)
                : (int) floor($item->amount * $ratio);

            $allocated += $amount;

            DonationAllocation::create([
                'donation_id' => $donation->getKey(),
                'beneficiary_id' => $item->beneficiary_id,
                // Set when the donor pledged through a campaign, so the campaign
                // can total what it raised from its own allocations.
                'campaign_id' => $item->campaign_id,
                // The month this money answers, carried from the basket item.
                'coverage_month' => $item->coverage_month,
                'amount' => $amount,
                'currency' => $donation->currency,
            ]);

            /*
             | T-263 — a pledge to a door names no family, and this line read
             | `$item->beneficiary->created_by` on a null. The treasurer's
             | verification died on it, so money pledged to a door could not
             | be confirmed at all. There is no researcher to tell: nobody's
             | file moved, and the money waits on the door until the
             | association places it.
             */
            if ($item->beneficiary) {
                $this->notifications->send(
                    $item->beneficiary->created_by,
                    'coverage_updated',
                    ['file_number' => $item->beneficiary->file_number],
                );
            }
        }

        $basket->forceFill(['status' => 'paid', 'reserved_until' => null])->save();

        // Reaching the goal closes funding. It never completes the campaign:
        // the money still has to be moved and its delivery proved.
        foreach ($items->pluck('campaign')->filter()->unique('id') as $campaign) {
            $campaign->closeFundingIfMet();
        }
    }

    private function isUniqueViolation(QueryException $e, string $column): bool
    {
        return DatabaseErrors::isUniqueViolation($e, $column);
    }
}
