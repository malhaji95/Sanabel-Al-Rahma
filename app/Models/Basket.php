<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Basket extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = ['donor_id', 'status', 'reserved_until', 'created_by'];

    protected $casts = ['reserved_until' => 'datetime'];

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BasketItem::class);
    }

    /** The transfers recorded against this basket, usually one. */
    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function total(): int
    {
        return (int) $this->items()->sum('amount');
    }

    /**
     * Whether this basket's money is still spoken for.
     *
     * T-412 — «يجب ان يخصم من المبلغ حتى قبل ما يتم التأكيد من قبل امين
     * الصندوق», 13 December.
     *
     * It used to be the clock alone: twenty-four hours from the reservation
     * and the hold lapsed, whether or not the donor had since declared the
     * transfer. A donor who paid on Monday evening and a treasurer who looked
     * on Wednesday left the family's «المتبقي» jumping back up in between,
     * inviting a second donor to fund a month that was already paid for —
     * the double-funding a hold exists to prevent.
     *
     * So a basket with a transfer recorded against it waits for the
     * treasurer. Nothing else moves: a basket nobody paid against still
     * lapses on time, and a refused transfer lets go at once, because a
     * rejected donation is no longer pending.
     */
    public function isLive(): bool
    {
        if ($this->status !== 'reserved') {
            return false;
        }

        if ($this->reserved_until?->isFuture()) {
            return true;
        }

        return $this->awaitsTheTreasurer();
    }

    /** A transfer declared against this basket and not yet judged. */
    public function awaitsTheTreasurer(): bool
    {
        // As elsewhere, read the relation when a list has already loaded it.
        if ($this->relationLoaded('donations')) {
            return $this->donations->contains(fn ($donation) => $donation->status === 'pending');
        }

        return $this->donations()->where('status', 'pending')->exists();
    }

    /**
     * The baskets whose money is spoken for, as a query.
     *
     * The same rule `isLive()` reads one row at a time, so a list and a row
     * cannot disagree about whether a family's month is held.
     */
    public function scopeHolding(Builder $query): Builder
    {
        return $query
            ->where('status', 'reserved')
            ->where(fn (Builder $q) => $q
                ->where('reserved_until', '>', now())
                ->orWhereHas('donations', fn (Builder $d) => $d->where('status', 'pending')));
    }
}
