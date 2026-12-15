<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\DonationRefund;
use App\Models\FeeRule;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * T-434 — «فائضة الحملة لا يرد. يرد مبلغ الخطأ. او عند الغاء. ويتحمل
 * المتبرع رسوم إعادة المبلغ. ويبقى بالصندوق العام ألا اذا طلب المتبرع
 * رده.»
 *
 * The money stays with the association unless the donor asks for it back.
 * When they do, and the reason is a wrong amount or a cancellation, the part
 * nobody has spent goes back to them, less the fee of sending it, which the
 * donor bears. A campaign's surplus is never a reason: it moves to the
 * general fund (GeneralMoneyService::releaseCampaignSurplus).
 *
 * Three hands — prepare, review, execute — as a payment to a family has.
 * The money that leaves is a reversal row linked to the original (rule 5):
 * the verified donation itself is never edited, save the one transition to
 * `reversed` when the whole of it goes back.
 *
 * Every refusal is a RuntimeException carrying a sentence in Arabic, and
 * nothing here writes a wallet, a name or a figure to the log (rule 10).
 */
class DonationRefundService
{
    public function __construct(private readonly TransferCost $cost) {}

    /** Days the donor has to ask, from the day the window opens. Data, not code. */
    public static function requestDays(): int
    {
        return (int) Setting::value('refund_request_days', config('sanabel.setting_defaults.refund_request_days', 30));
    }

    /**
     * T-449 — the channels a refund may be sent through: those the
     * association has written a fee rule for, in force today. A channel
     * typed by hand that matched no rule cost the donor no fee, which the
     * association then bore.
     *
     * @return array<string,string>
     */
    public static function channels(): array
    {
        return FeeRule::query()
            ->whereDate('effective_from', '<=', now()->toDateString())
            ->distinct()
            ->orderBy('channel')
            ->pluck('channel', 'channel')
            ->all();
    }

    /**
     * What of this donation nobody has spent: its amount, less what payments
     * drew from it, less what has already been given back.
     */
    public function unspent(Donation $donation): int
    {
        if ($donation->reversal_of_id !== null || ! in_array($donation->status, ['verified', 'reversed'], true)) {
            return 0;
        }

        $drawn = (int) DonationAllocation::where('donation_id', $donation->getKey())->sum('drawn_amount');
        $returned = (int) Donation::where('reversal_of_id', $donation->getKey())->sum('amount');

        return max(0, (int) $donation->amount - $drawn - $returned);
    }

    /**
     * The day the donor's window opens: the day the money was confirmed for
     * a wrong amount or a cancelled donation, the day the campaign was
     * cancelled for a cancelled campaign. Null when no linked campaign is
     * cancelled.
     */
    public function windowOpensAt(Donation $donation, string $reason): ?Carbon
    {
        if ($reason !== 'campaign_cancelled') {
            return $donation->verified_at?->copy();
        }

        $cancelled = $this->cancelledCampaigns($donation);

        return $cancelled->isEmpty() ? null : $cancelled->max('cancelled_at')->copy();
    }

    /**
     * The first hand: the request as the donor made it, with its figures
     * frozen. Nothing moves yet.
     *
     * @param  array{reason:string, requested_on:mixed, gross:int, channel:string, wallet:string, note_ar?:?string}  $data
     */
    public function prepare(Donation $donation, User $by, array $data): DonationRefund
    {
        $reason = (string) $data['reason'];

        if (! in_array($reason, DonationRefund::REASONS, true)) {
            $this->refuse('reason_unknown');
        }

        return DB::transaction(function () use ($donation, $by, $data, $reason) {
            $donation = Donation::whereKey($donation->getKey())->lockForUpdate()->firstOrFail();

            $this->refuseIfNotRefundable($donation);

            if ($reason === 'campaign_cancelled' && $this->cancelledCampaigns($donation)->isEmpty()) {
                $this->refuse($this->linkedCampaigns($donation)->contains('status', 'completed')
                    ? 'surplus_never_refunded'
                    : 'campaign_not_cancelled');
            }

            $requestedOn = Carbon::parse($data['requested_on'])->startOfDay();

            // T-449 — a request is something the donor already made.
            if ($requestedOn->gt(now()->startOfDay())) {
                $this->refuse('requested_in_future');
            }

            $opens = $this->windowOpensAt($donation, $reason);
            $days = self::requestDays();

            if (! $opens || $requestedOn->gt($opens->copy()->startOfDay()->addDays($days))) {
                $this->refuse('window_closed', ['days' => $days]);
            }

            $gross = (int) $data['gross'];

            if ($gross <= 0 || $gross > $this->unspent($donation)) {
                $this->refuse('over_unspent');
            }

            $channel = trim((string) $data['channel']);

            if (! array_key_exists($channel, self::channels())) {
                $this->refuse('channel_unknown');
            }

            $fee = $this->cost->fee($gross, $channel, now());

            if ($fee >= $gross) {
                $this->refuse('nothing_after_fee');
            }

            return DonationRefund::create([
                'donation_id' => $donation->getKey(),
                'reason' => $reason,
                'note_ar' => $data['note_ar'] ?? null,
                'requested_on' => $requestedOn->toDateString(),
                'channel' => $channel,
                'wallet_encrypted' => (string) $data['wallet'],
                'gross_amount' => $gross,
                'fee_amount' => $fee,
                // The donor bears the fee: it comes out of what they receive.
                'net_amount' => $gross - $fee,
                'currency' => $donation->currency,
                'status' => 'prepared',
                'prepared_by' => $by->getKey(),
                'prepared_at' => now(),
            ]);
        });
    }

    /** The second hand: a reviewer who is not the one who prepared it. */
    public function approve(DonationRefund $refund, User $by, ?string $noteAr = null): DonationRefund
    {
        return DB::transaction(function () use ($refund, $by, $noteAr) {
            $refund = DonationRefund::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseUnlessAwaitingReview($refund, $by);
            $this->refuseIfSurplus($refund->donation);

            if ($refund->gross_amount > $this->unspent($refund->donation)) {
                $this->refuse('unspent_changed');
            }

            $refund->forceFill([
                'status' => 'approved',
                'reviewed_by' => $by->getKey(),
                'reviewed_at' => now(),
                'review_note_ar' => $noteAr,
            ])->save();

            return $refund;
        });
    }

    public function reject(DonationRefund $refund, User $by, string $reasonAr): DonationRefund
    {
        return DB::transaction(function () use ($refund, $by, $reasonAr) {
            $refund = DonationRefund::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseUnlessAwaitingReview($refund, $by);

            $refund->forceFill([
                'status' => 'rejected',
                'reviewed_by' => $by->getKey(),
                'reviewed_at' => now(),
                'review_note_ar' => $reasonAr,
            ])->save();

            return $refund;
        });
    }

    /**
     * The third hand: the money is sent, and the system records it (rule 7).
     *
     * The gross comes off the donation's unplaced remainder first, then off
     * the allocations nobody has drawn on, oldest first, never below what was
     * drawn. The counters that read those allocations drop by exactly the
     * part given back. The reversal row carries the gross, which is what
     * leaves the fund; the donor receives the net.
     */
    public function execute(DonationRefund $refund, User $by, string $transferRef, UploadedFile $proof): DonationRefund
    {
        $transferRef = trim($transferRef);

        if ($transferRef === '') {
            $this->refuse('transfer_ref_required');
        }

        return DB::transaction(function () use ($refund, $by, $transferRef, $proof) {
            $refund = DonationRefund::whereKey($refund->getKey())->lockForUpdate()->firstOrFail();

            if ($refund->status !== 'approved') {
                $this->refuse('not_approved');
            }

            if (in_array((int) $by->getKey(), [(int) $refund->prepared_by, (int) $refund->reviewed_by], true)) {
                $this->refuse('no_same_hand');
            }

            $donation = Donation::whereKey($refund->donation_id)->lockForUpdate()->firstOrFail();

            if ($donation->status !== 'verified' || $donation->reversal()->exists()) {
                $this->refuse('already_reversed');
            }

            $this->refuseIfSurplus($donation);

            $allocations = DonationAllocation::where('donation_id', $donation->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $gross = (int) $refund->gross_amount;

            if ($gross > $this->unspent($donation)) {
                $this->refuse('unspent_changed');
            }

            // The part of the donation nobody placed anywhere goes first.
            $unplaced = max(0, (int) $donation->amount - (int) $allocations->sum('amount'));
            $left = $gross - min($gross, $unplaced);
            $campaigns = collect();

            foreach ($allocations as $allocation) {
                if ($left <= 0) {
                    break;
                }

                $take = min($left, $allocation->undrawn());

                if ($take <= 0) {
                    continue;
                }

                // Audited: the before and after of every cut are written down.
                $allocation->forceFill(['amount' => (int) $allocation->amount - $take])->save();
                $left -= $take;

                if ($allocation->campaign_id) {
                    $campaigns->push($allocation->campaign_id);
                }
            }

            foreach (Campaign::whereIn('id', $campaigns->unique())->get() as $campaign) {
                $campaign->closeFundingIfMet();
            }

            // Rule 5 — what left the fund is a row of its own.
            $reversal = Donation::create([
                'donor_id' => $donation->donor_id,
                'route' => $donation->route,
                'designation' => $donation->designation,
                'amount' => $gross,
                'currency' => $donation->currency,
                // Rule 1 — unique, and traceable to the refund it records.
                'transaction_ref' => $donation->transaction_ref.'-REF-'.$refund->getKey(),
                'status' => 'verified',
                'verified_by' => $by->getKey(),
                'verified_at' => now(),
                'reject_reason' => __('sanabel.refund.reasons.'.$refund->reason),
                'fund_id' => $donation->fund_id,
                'reversal_of_id' => $donation->getKey(),
            ]);

            // The one edit a verified donation takes, and only when all of it went back.
            if ($gross === (int) $donation->amount) {
                $donation->status = 'reversed';
                $donation->save();
            }

            $media = app(MediaService::class)->store($proof, $refund, 'refund_proof', $by);

            $refund->forceFill([
                'status' => 'executed',
                'executed_by' => $by->getKey(),
                'executed_at' => now(),
                'transfer_ref' => $transferRef,
                'proof_media_id' => $media->getKey(),
                'reversal_donation_id' => $reversal->getKey(),
            ])->save();

            $donation->donor?->refreshBadge();

            // T-485 — «الاسترداد يعكس النقاط», in the original's own period.
            if ($donation->donor) {
                app(AmbassadorPoints::class)->recomputeDonor($donation->donor, 'refund');
            }

            return $refund;
        });
    }

    /** Whether a refund may be started on this donation at all. */
    public function mayPrepare(Donation $donation): bool
    {
        try {
            $this->refuseIfNotRefundable($donation);
        } catch (\RuntimeException) {
            return false;
        }

        return $this->unspent($donation) > 0;
    }

    private function refuseIfNotRefundable(Donation $donation): void
    {
        if ($donation->status !== 'verified' || $donation->reversal_of_id !== null) {
            $this->refuse('not_verified');
        }

        if ($donation->reversal()->exists()) {
            $this->refuse('already_reversed');
        }

        if ($donation->liveRefund()->exists()) {
            $this->refuse('one_live');
        }

        $this->refuseIfSurplus($donation);
    }

    /**
     * T-449 — «فائضة الحملة لا يرد», whatever reason is typed. Money given
     * to a campaign that completed is that campaign's surplus once nobody
     * spent it, released or not, so a donation tied to one is not given
     * back for any reason: a wrong amount or a cancelled donation reached
     * the same money by another door.
     */
    private function refuseIfSurplus(Donation $donation): void
    {
        if ($this->linkedCampaigns($donation)->contains('status', 'completed')) {
            $this->refuse('surplus_never_refunded');
        }
    }

    private function refuseUnlessAwaitingReview(DonationRefund $refund, User $by): void
    {
        if ($refund->status !== 'prepared') {
            $this->refuse('not_awaiting_review');
        }

        if ((int) $by->getKey() === (int) $refund->prepared_by) {
            $this->refuse('no_same_hand');
        }
    }

    /** The campaigns this donation's money was given to: on its allocations, or named on it. */
    private function linkedCampaigns(Donation $donation)
    {
        $ids = DonationAllocation::where('donation_id', $donation->getKey())
            ->whereNotNull('campaign_id')
            ->pluck('campaign_id')
            ->push($donation->campaign_id)
            ->filter()
            ->unique();

        return Campaign::whereIn('id', $ids)->get();
    }

    private function cancelledCampaigns(Donation $donation)
    {
        return $this->linkedCampaigns($donation)
            ->filter(fn (Campaign $c) => $c->status === 'cancelled' && $c->cancelled_at !== null)
            ->values();
    }

    private function refuse(string $key, array $replace = []): never
    {
        throw new \RuntimeException(__('sanabel.refund.refused.'.$key, $replace));
    }
}
