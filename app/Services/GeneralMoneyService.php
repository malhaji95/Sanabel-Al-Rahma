<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Models\Gift;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * General money arrives with no family named: the donor left it to Sanabel
 * Al-Wafa to spend where the need is. This is how it is spent — one
 * allocation at a time, against a balance that cannot be overdrawn.
 *
 * Earmarked money never passes through here; it is split across the basket's
 * files the moment the transfer is verified.
 */
class GeneralMoneyService
{
    /*
     | T-476 — «تمت إحالة البندين 21 و22 (رد التبرعات والحوالات غير المطابقة)
     | إلى الهيئة الشرعية لبيان الحكم الشرعي… وحتى ذلك الحين، لا يتم تحويل
     | الأموال المقيدة تلقائياً إلى الصندوق العام أو إتاحة الحوالات غير المطابقة
     | للصرف», 15 December.
     |
     | Three ways restricted or unmatched money reached the general pool here:
     |
     |   · T-370 — a gift from a family's page above that month's need, or for
     |     a file withdrawn before the transfer was confirmed, stayed general
     |     and placeable on anybody, with no one deciding it;
     |   · T-434 — a campaign's undrawn money, released to the general fund;
     |   · T-435 — a statement line nobody claimed, recorded as a general
     |     donation from «متبرع غير معروف».
     |
     | While the hold is on, none of it is placed and no surplus is released.
     | The money stays where it is — on the donation, on the campaign — and
     | the general money screen shows it, held, beside the balance. The
     | general money donors left to the association is placed as before.
     */
    public const SHARIA_HOLD = 'sharia_hold';

    /**
     * The files general money is placed on, and the campaigns it is put on:
     * the lists «توزيع المال العام» and «وضعه على حملة» offer. A held
     * donation's own family or campaign is offered only while it is on them.
     */
    public const PLACEABLE_FAMILY_STATUSES = ['approved', 'published'];

    public const PLACEABLE_CAMPAIGN_STATUSES = ['active', 'funded', 'awaiting_execution'];

    public static function shariaHold(): bool
    {
        return (bool) Setting::value(self::SHARIA_HOLD, config('sanabel.setting_defaults.'.self::SHARIA_HOLD, true));
    }

    /**
     * Is what is left of this donation held by the Sharia hold — from
     * anywhere, or from the family or campaign it would be placed on?
     *
     * A donation that names a family or a campaign was given to it; an
     * earmarked one reaches this screen only as a released surplus; a
     * transfer carrying a gift card for a project (T-241) is earmarked money
     * too; and the unknown donor's are the unmatched transfers.
     *
     * The family or the campaign the donor named is not held from: placing a
     * family's own gift on that family (another month), or a campaign's on
     * that campaign, moves nothing into the general pool. The unknown
     * donor's money is held from everywhere.
     *
     * Only while that family or campaign is still one money is placed on —
     * the same statuses the screens offer. A closed file or a finished
     * campaign takes nothing more, and the money waits for the ruling.
     */
    public function held(Donation $donation, ?Beneficiary $on = null, ?Campaign $onCampaign = null): bool
    {
        if (! self::shariaHold()) {
            return false;
        }

        if ((bool) $donation->donor?->is_unknown) {
            return true;
        }

        if ($on !== null && $donation->beneficiary_id !== null
            && (int) $donation->beneficiary_id === (int) $on->getKey()
            && in_array($on->status, self::PLACEABLE_FAMILY_STATUSES, true)) {
            return false;
        }

        if ($onCampaign !== null && $donation->campaign_id !== null
            && (int) $donation->campaign_id === (int) $onCampaign->getKey()
            && $onCampaign->is_published
            && in_array($onCampaign->status, self::PLACEABLE_CAMPAIGN_STATUSES, true)) {
            return false;
        }

        return $donation->designation !== 'general'
            || $donation->beneficiary_id !== null
            || $donation->campaign_id !== null
            || $donation->gifts->contains(fn (Gift $gift) => $gift->campaign_id !== null);
    }

    /**
     * T-476 — the one family a held donation may still be placed on: the
     * file its donor gave it to, while that file is still approved or
     * published. Null when the donation is not held, or is held from
     * everywhere.
     */
    public function ownFamily(Donation $donation): ?Beneficiary
    {
        $family = $donation->beneficiary_id ? $donation->beneficiary : null;

        return $family && $this->held($donation) && ! $this->held($donation, on: $family) ? $family : null;
    }

    /** T-476 — and the one campaign, while it is published and still taking money. */
    public function ownCampaign(Donation $donation): ?Campaign
    {
        $campaign = $donation->campaign_id ? $donation->campaign : null;

        return $campaign && $this->held($donation) && ! $this->held($donation, onCampaign: $campaign) ? $campaign : null;
    }

    /**
     * What remains of one donation after what has been allocated from it.
     *
     * T-434 — and after what was given back to the donor: a refund leaves a
     * reversal row beside the donation, never a smaller donation (rule 5).
     */
    public function remaining(Donation $donation): int
    {
        $returned = (int) Donation::where('reversal_of_id', $donation->getKey())->sum('amount');

        return max(0, $donation->amount - (int) $donation->allocations()->sum('amount') - $returned);
    }

    /**
     * T-434 — whether what is left of this donation is the association's to
     * place.
     *
     * General money always was. Earmarked money is the donor's decision and
     * stays refused — except what a finished or cancelled campaign released
     * to the general fund («فائضة الحملة لا يرد ... ويبقى بالصندوق العام»).
     * A verified row's designation is never rewritten (rule 5), so that is
     * read from the campaign its money was given to.
     */
    public function placeable(Donation $donation): bool
    {
        return $this->placeableAsBuilt($donation) && ! $this->held($donation);
    }

    /** T-434's rule, before the Sharia hold of T-476 is read. */
    public function placeableAsBuilt(Donation $donation): bool
    {
        return $donation->designation === 'general'
            || $donation->allocations()
                ->whereHas('campaign', fn ($q) => $q->whereIn('status', ['completed', 'cancelled']))
                ->exists();
    }

    /** Every verified donation that still has money left to place. */
    public function undistributed()
    {
        return Donation::query()
            ->where(fn ($q) => $q->where('designation', 'general')
                ->orWhereHas('allocations.campaign', fn ($c) => $c->whereIn('status', ['completed', 'cancelled'])))
            ->where('status', 'verified')
            ->whereNull('reversal_of_id')
            ->with(['donor', 'gifts', 'beneficiary'])
            ->get()
            ->filter(fn (Donation $d) => $this->remaining($d) > 0)
            ->values();
    }

    /**
     * The whole balance still waiting to be placed, across all general money.
     *
     * T-476 — what the Sharia hold keeps is not part of it.
     */
    public function balance(): int
    {
        return $this->undistributed()
            ->reject(fn (Donation $d) => $this->held($d))
            ->sum(fn (Donation $d) => $this->remaining($d));
    }

    /** T-476 — what is left of the held donations, shown beside the balance. */
    public function heldBalance(): int
    {
        return $this->undistributed()
            ->filter(fn (Donation $d) => $this->held($d))
            ->sum(fn (Donation $d) => $this->remaining($d));
    }

    /**
     * Places part of a general donation on one family for one month.
     *
     * The balance is read inside the transaction with the row locked, so two
     * people placing the last of the same donation cannot both succeed — the
     * same guarantee the basket reservation gives (rule 6).
     */
    public function allocate(Donation $donation, Beneficiary $case, int $amount, Carbon $month, User $by): DonationAllocation
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException(__('sanabel.general.amount_required'));
        }

        return DB::transaction(function () use ($donation, $case, $amount, $month) {
            $locked = Donation::whereKey($donation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'verified' || $locked->reversal_of_id !== null || ! $this->placeableAsBuilt($locked)) {
                throw new \RuntimeException(__('sanabel.general.not_general'));
            }

            // T-476 — general money as built, and held until the ruling,
            // except on the family its donor gave it to.
            if ($this->held($locked, on: $case)) {
                throw new \RuntimeException(__('sanabel.general.held_refused'));
            }

            if ($amount > $this->remaining($locked)) {
                throw new \RuntimeException(__('sanabel.general.exceeds_remaining'));
            }

            $allocation = DonationAllocation::create([
                'donation_id' => $locked->getKey(),
                'beneficiary_id' => $case->getKey(),
                'coverage_month' => $month->copy()->startOfMonth(),
                'amount' => $amount,
                'currency' => $locked->currency,
            ]);

            app(NotificationService::class)->send(
                $case->created_by,
                'coverage_updated',
                ['file_number' => $case->file_number],
            );

            return $allocation;
        });
    }

    /**
     * Places part of a general donation on a campaign.
     *
     * T-371 — «ما انا يلي اتبرعت وصلني رسالة منهم انهم اتبرعوا لحملة بس عداد
     * الحملة ما تحدث», 5 December.
     *
     * T-367 closed the hole for every gift given from that day on. It could
     * do nothing for the money already in the association's hand: a transfer
     * they had received and confirmed for «تدفئة الشتاء», sitting in the
     * general fund with no screen in the system able to put it on that
     * campaign's counter. The money was never lost and never needed a second
     * transfer — it needed somewhere to be placed, which is what this is.
     *
     * The mirror of allocate(): the same lock, the same balance that cannot
     * be overdrawn, the same refusals. The one difference is the destination,
     * and the family that comes with it.
     */
    public function allocateToCampaign(Donation $donation, Campaign $campaign, int $amount): DonationAllocation
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException(__('sanabel.general.amount_required'));
        }

        return DB::transaction(function () use ($donation, $campaign, $amount) {
            $locked = Donation::whereKey($donation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'verified' || $locked->reversal_of_id !== null || ! $this->placeableAsBuilt($locked)) {
                throw new \RuntimeException(__('sanabel.general.not_general'));
            }

            // T-476 — general money as built, and held until the ruling,
            // except on the campaign its donor gave it to.
            if ($this->held($locked, onCampaign: $campaign)) {
                throw new \RuntimeException(__('sanabel.general.held_refused'));
            }

            if ($amount > $this->remaining($locked)) {
                throw new \RuntimeException(__('sanabel.general.exceeds_remaining'));
            }

            $allocation = DonationAllocation::create([
                'donation_id' => $locked->getKey(),
                'campaign_id' => $campaign->getKey(),
                /*
                 | The family the campaign was opened for, exactly as a pledge
                 | through the basket carries it (BasketService::addCampaign).
                 | Null for a door, which is the right answer there too: the
                 | money then reads as sitting on the door, where T-263's own
                 | screen draws it down onto a family by hand.
                 */
                'beneficiary_id' => $campaign->beneficiary_id,
                'amount' => $amount,
                'currency' => $locked->currency,
            ]);

            // Reaching the goal closes funding. It never completes the
            // campaign: the money still has to be moved and its delivery
            // proved.
            $campaign->closeFundingIfMet();

            return $allocation;
        });
    }

    /*
     | T-434 — «فائضة الحملة لا يرد», and «ويبقى بالصندوق العام».
     |
     | A finished or cancelled campaign's money that nobody drew on is not
     | given back to its donors: it moves to the general fund, where
     | «توزيع المال العام» shows it waiting to be placed. Moving it is a
     | person's decision, from the campaign's own row; nothing does it alone.
     |
     | The allocation is cut back to what was drawn, so the campaign's counter
     | then reads what it actually spent, and the donation's unplaced
     | remainder — which is what `remaining()` reads — grows by the same
     | figure. Its fund does not change: zakat stays zakat.
     */

    /** What a finished or cancelled campaign holds that nobody drew on. */
    public function campaignSurplus(Campaign $campaign): int
    {
        return (int) $this->surplusRows($campaign)->get()->sum(fn (DonationAllocation $a) => $a->undrawn());
    }

    /** Moves that surplus to the general fund, and says how much moved. */
    public function releaseCampaignSurplus(Campaign $campaign, User $by): int
    {
        // T-476 — the surplus stays on the campaign until the ruling.
        if (self::shariaHold()) {
            throw new \RuntimeException(__('sanabel.campaign.release_held'));
        }

        if (! in_array($campaign->status, ['completed', 'cancelled'], true)) {
            throw new \RuntimeException(__('sanabel.campaign.release_not_finished'));
        }

        return DB::transaction(function () use ($campaign) {
            $rows = $this->surplusRows($campaign)
                ->orderBy('donation_allocations.id')
                ->lockForUpdate()
                ->get();

            $released = 0;

            foreach ($rows as $row) {
                $undrawn = $row->undrawn();

                if ($undrawn <= 0) {
                    continue;
                }

                // Audited: before and after of the cut are written down.
                $row->forceFill(['amount' => (int) $row->drawn_amount])->save();
                $released += $undrawn;
            }

            $campaign->closeFundingIfMet();

            return $released;
        });
    }

    /**
     * The campaign's allocations from live money, on the campaign's own family
     * or on nobody. What a door already placed on a family stays the family's.
     */
    private function surplusRows(Campaign $campaign)
    {
        return DonationAllocation::query()
            ->select('donation_allocations.*')
            ->where('donation_allocations.campaign_id', $campaign->getKey())
            ->where(fn ($q) => $campaign->beneficiary_id
                ? $q->whereNull('donation_allocations.beneficiary_id')
                    ->orWhere('donation_allocations.beneficiary_id', $campaign->beneficiary_id)
                : $q->whereNull('donation_allocations.beneficiary_id'))
            ->whereColumn('donation_allocations.drawn_amount', '<', 'donation_allocations.amount')
            ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
            ->where('donations.status', 'verified')
            ->whereNull('donations.reversal_of_id')
            ->whereNull('donations.deleted_at');
    }

    /*
     | T-263 — the money a door holds, and how it leaves.
     |
     | «مثلا كفالة حلقة القرآن وين راح يروح المبلغ ... المبالغ تروح على رقم
     | ملف الباب, تكون مقيدة له», 5 November. The answer the association's own
     | words give: it stays on the door until they place it on a family, and
     | what is placed may never exceed what was given.
     |
     | An allocation that names a campaign and no family is money sitting on
     | the door. Placing it does not write a second row against the same
     | donation — that would make the door's total read twice — it splits the
     | row it draws from: the part that is placed gains a family, the rest
     | stays where it was. So `campaignConfirmed()` never moves, the family's
     | coverage counts the part it was given, and the invariant the general
     | money screen rests on — a donation's allocations sum to the donation —
     | holds throughout.
     */

    /** What this door holds and has not placed on anybody yet. */
    public function doorBalance(Campaign $door): int
    {
        return (int) $this->unplaced($door)->sum('donation_allocations.amount');
    }

    /**
     * Places part of a door's money on one family for one month, drawing from
     * the oldest gift first.
     *
     * The rows are read inside the transaction and locked, so two people
     * placing the last of the same door cannot both succeed — rule 6, the
     * same guarantee the basket reservation gives.
     */
    public function allocateFromDoor(Campaign $door, Beneficiary $case, int $amount, Carbon $month, User $by): DonationAllocation
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException(__('sanabel.general.amount_required'));
        }

        return DB::transaction(function () use ($door, $case, $amount, $month) {
            $rows = $this->unplaced($door)
                ->select('donation_allocations.*')
                ->orderBy('donation_allocations.id')
                ->lockForUpdate()
                ->get();

            if ($amount > (int) $rows->sum('amount')) {
                throw new \RuntimeException(__('sanabel.general.exceeds_door'));
            }

            $month = $month->copy()->startOfMonth();
            $left = $amount;
            $placed = null;

            foreach ($rows as $row) {
                if ($left <= 0) {
                    break;
                }

                $take = min($left, (int) $row->amount);
                $left -= $take;

                /*
                 | The whole of this gift goes to the family, so the row it is
                 | already on becomes the family's. Nothing is created and
                 | nothing is destroyed, which keeps the donation's own sum
                 | exact however many times a door is drawn on.
                 */
                if ($take === (int) $row->amount) {
                    $row->forceFill([
                        'beneficiary_id' => $case->getKey(),
                        'coverage_month' => $month,
                    ])->save();

                    $placed = $row;

                    continue;
                }

                $row->forceFill(['amount' => (int) $row->amount - $take])->save();

                $placed = DonationAllocation::create([
                    'donation_id' => $row->donation_id,
                    'beneficiary_id' => $case->getKey(),
                    'campaign_id' => $door->getKey(),
                    'coverage_month' => $month,
                    'amount' => $take,
                    'currency' => $row->currency,
                ]);
            }

            app(NotificationService::class)->send(
                $case->created_by,
                'coverage_updated',
                ['file_number' => $case->file_number],
            );

            return $placed;
        });
    }

    /** Verified, unreversed money on this door that names no family yet. */
    private function unplaced(Campaign $door)
    {
        return DonationAllocation::query()
            ->where('donation_allocations.campaign_id', $door->getKey())
            ->whereNull('donation_allocations.beneficiary_id')
            // T-434 — a row cut back to nothing by a release or a refund.
            ->where('donation_allocations.amount', '>', 0)
            ->join('donations', 'donations.id', '=', 'donation_allocations.donation_id')
            ->where('donations.status', 'verified')
            ->whereNull('donations.reversal_of_id')
            ->whereNull('donations.deleted_at')
            // T-476 — an unmatched transfer put on the door before the hold
            // is not placed on a family while it is on.
            ->when(self::shariaHold(), fn ($q) => $q->whereNotIn(
                'donations.donor_id',
                Donor::query()->where('is_unknown', true)->select('id'),
            ));
    }
}
