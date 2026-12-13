<?php

namespace App\Services;

use App\Exceptions\ReservationUnavailable;
use App\Models\Basket;
use App\Models\BasketItem;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Donor;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * docs/03-rules.md §6.
 *
 * Rule 6 — a reservation happens inside DB::transaction with lockForUpdate on
 * the target rows. Never check-then-write outside a transaction: two donors
 * reserving the last remaining amount at the same time must not both succeed.
 */
class BasketService
{
    public function __construct(private readonly CoverageService $coverage) {}

    public function openFor(Donor $donor): Basket
    {
        return Basket::firstOrCreate(
            ['donor_id' => $donor->getKey(), 'status' => 'open'],
            ['reserved_until' => null],
        );
    }

    /**
     * The basket the donor is actually working with: the live reservation if one
     * is held, otherwise the open one. `openFor` alone would hand back a fresh
     * empty basket the moment a reservation is made.
     */
    public function currentFor(Donor $donor): Basket
    {
        return $this->existingFor($donor) ?? $this->openFor($donor);
    }

    /**
     * The same basket, but nothing is created when there is none.
     *
     * The count in the top bar asks this on every page a donor opens, and a
     * reading question must not write a row.
     */
    public function existingFor(Donor $donor): ?Basket
    {
        return $this->liveReservation($donor) ?? Basket::query()
            ->where('donor_id', $donor->getKey())
            ->where('status', 'open')
            ->latest('id')
            ->first();
    }

    /**
     * A hold that is still the donor's to fill.
     *
     * T-147 — once the transfer for a held basket has been recorded, that
     * basket is waiting on the finance desk and not on the donor. It stops
     * being the basket they are filling, so the next family they add lands in
     * one they can see, rather than behind a basket they have already paid.
     * Before this, an addition made in that window went into a new open basket
     * while the screen kept showing the paid one: «موجود بالسلة منتج ولكنه ما
     * يظهر شي».
     */
    private function liveReservation(Donor $donor): ?Basket
    {
        return Basket::query()
            ->where('donor_id', $donor->getKey())
            ->where('status', 'reserved')
            ->where('reserved_until', '>', now())
            ->whereDoesntHave('donations')
            ->latest('id')
            ->first();
    }

    /**
     * A pledge answers one calendar month. The month defaults to the current
     * one; the next opens for funding a configurable number of days before this
     * one ends, so a family is not left with a gap at the turn of the month.
     */
    public function addItem(
        Basket $basket,
        Beneficiary $beneficiary,
        int $amount,
        ?Carbon $month = null,
    ): BasketItem {
        $month = ($month ?? $this->coverage->currentMonth())->copy()->startOfMonth();

        if (! $this->coverage->monthIsOpen($month)) {
            throw ReservationUnavailable::monthNotOpen($month);
        }

        return BasketItem::updateOrCreate(
            [
                'basket_id' => $basket->getKey(),
                'beneficiary_id' => $beneficiary->getKey(),
                'campaign_id' => null,
                'coverage_month' => $month->toDateString(),
            ],
            ['amount' => $amount, 'currency' => config('sanabel.currency')],
        );
    }

    /**
     * A pledge to a campaign rides the same basket and the same 24h hold as a
     * pledge to a family. The campaign carries the beneficiary it was opened
     * for, so the money still lands on that file when the transfer is verified.
     */
    public function addCampaign(Basket $basket, Campaign $campaign, int $amount): BasketItem
    {
        if (! $campaign->isOpenToday()) {
            throw ReservationUnavailable::campaignClosed($campaign->title_ar);
        }

        return BasketItem::updateOrCreate(
            ['basket_id' => $basket->getKey(), 'campaign_id' => $campaign->getKey()],
            [
                'beneficiary_id' => $campaign->beneficiary_id,
                'amount' => $amount,
                'currency' => config('sanabel.currency'),
            ],
        );
    }

    /**
     * Holds every family in the basket for the configured window.
     *
     * The whole check-and-write runs in one transaction with the beneficiary
     * rows locked, so a concurrent reservation for the same family blocks until
     * this one commits and then sees the updated remaining need.
     */
    public function reserve(Basket $basket): Basket
    {
        $hours = (int) Setting::value(
            'basket_hold_hours',
            config('sanabel.setting_defaults.basket_hold_hours')
        );

        $this->useReadCommitted();

        return DB::transaction(function () use ($basket, $hours) {
            $items = $basket->items()->orderBy('beneficiary_id')->get();

            if ($items->isEmpty()) {
                throw new ReservationUnavailable(__('sanabel.basket.empty'));
            }

            // Lock the target rows in a stable order — ascending id avoids deadlocks
            // between two donors holding overlapping baskets.
            $beneficiaries = Beneficiary::withoutGlobalScopes()
                ->whereIn('id', $items->pluck('beneficiary_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $campaigns = Campaign::query()
                ->whereIn('id', $items->pluck('campaign_id')->filter())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                // A campaign has its own ceiling — the goal — and the family's
                // remaining need does not bound it: a campaign may be opened
                // for a one-off cost the monthly need says nothing about.
                if ($item->campaign_id) {
                    $campaign = $campaigns[$item->campaign_id];

                    if (! $campaign->acceptsPledges()) {
                        throw ReservationUnavailable::campaignClosed($campaign->title_ar);
                    }

                    // T-263 — a door has no goal, so there is no ceiling to
                    // exceed. `campaignRemaining()` answers zero for one,
                    // which would have refused every pledge to it.
                    if (! $campaign->isOpenEnded()
                        && $item->amount > $this->coverage->campaignRemaining($campaign)) {
                        throw ReservationUnavailable::exceedsCampaignGoal($campaign->title_ar);
                    }

                    continue;
                }

                $beneficiary = $beneficiaries[$item->beneficiary_id];

                // Computed while the row is locked, so it accounts for every
                // reservation that committed before this transaction started —
                // and for the month this item answers, not for all time.
                $remaining = $this->coverage->remainingNeed(
                    $beneficiary,
                    month: $item->coverage_month ?? $this->coverage->currentMonth(),
                );

                if ($item->amount > $remaining) {
                    throw ReservationUnavailable::exceedsRemaining($beneficiary->file_number);
                }
            }

            $basket->forceFill([
                'status' => 'reserved',
                'reserved_until' => now()->addHours($hours),
            ])->save();

            return $basket->refresh();
        });
    }

    /**
     * Aligns the isolation level with what this check assumes.
     *
     * PostgreSQL runs READ COMMITTED by default; InnoDB runs REPEATABLE READ.
     * Under REPEATABLE READ the transaction keeps the snapshot it took before
     * it blocked on the row lock, so the remaining-need read below would not
     * see a hold another donor committed while this one waited — and both
     * donors would reserve the same last amount. Verified by
     * scripts/basket-race-check.php, which fails on MySQL without this.
     *
     * This is the one place in the system where a check and a write have to
     * agree across concurrent transactions, so the change is scoped to it.
     */
    private function useReadCommitted(): void
    {
        $connection = DB::connection();

        // Both engines refuse to change transaction characteristics once a
        // transaction is open, and the test suite runs inside one.
        if ($connection->transactionLevel() > 0) {
            return;
        }

        if ($connection->getDriverName() === 'mysql') {
            // Applies to the next transaction only, not the session.
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    /** Releases one basket back to the funding list. */
    public function release(Basket $basket, string $status = 'expired'): void
    {
        DB::transaction(function () use ($basket, $status) {
            $basket->forceFill(['status' => $status, 'reserved_until' => null])->save();
        });
    }

    /** Run by the scheduler every five minutes. */
    /**
     * Tells a donor, once, that their hold is about to run out.
     *
     * It shares the five-minute schedule with releaseExpired(), so the basket
     * carries the mark that the donor was told; without it they would hear
     * the same thing every five minutes until the hold lapsed.
     */
    public function warnExpiring(?int $hoursBefore = null): int
    {
        $hoursBefore ??= (int) Setting::value(
            'basket_warn_hours',
            config('sanabel.setting_defaults.basket_warn_hours')
        );

        $expiring = Basket::query()
            ->where('status', 'reserved')
            ->whereNull('expiry_warned_at')
            ->whereNotNull('reserved_until')
            ->where('reserved_until', '>', now())
            ->where('reserved_until', '<=', now()->addHours($hoursBefore))
            /*
             | T-412 — not a donor who has already declared the transfer.
             | Their hold is waiting for the treasurer and is not going to
             | lapse, so «حجزك على وشك الانتهاء» would be a false alarm about
             | money they have already sent.
             */
            ->whereDoesntHave('donations', fn ($q) => $q->where('status', 'pending'))
            ->with('donor')
            ->get();

        foreach ($expiring as $basket) {
            app(NotificationService::class)->send(
                $basket->donor?->user_id,
                'basket_expiring',
                ['expires_at' => $basket->reserved_until->translatedFormat('Y-m-d H:i')],
            );

            $basket->forceFill(['expiry_warned_at' => now()])->save();
        }

        return $expiring->count();
    }

    public function releaseExpired(): int
    {
        $expired = Basket::query()
            ->where('status', 'reserved')
            ->whereNotNull('reserved_until')
            ->where('reserved_until', '<=', now())
            /*
             | T-412 — a basket with a transfer declared against it waits for
             | the treasurer, not for the clock. A refused transfer is no
             | longer pending, so the next sweep lets that basket go.
             */
            ->whereDoesntHave('donations', fn ($q) => $q->where('status', 'pending'))
            ->get();

        foreach ($expired as $basket) {
            $this->release($basket);
        }

        return $expired->count();
    }
}
