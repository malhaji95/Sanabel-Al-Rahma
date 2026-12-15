<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-488 — one ambassador's line in a closed year (V4.1 §12). Written once
 * when the year is closed, after its thirty days of review, and never
 * changed: the index starts again in January, the sunbulas stay.
 */
class AmbassadorAnnualResult extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'year', 'ambassador_id', 'financial_points', 'new_count', 'qualifying_months', 'returning_count',
        'unique_qualified', 'index_score', 'rank', 'award', 'consent_at_close', 'closed_by', 'closed_at',
    ];

    protected $casts = ['consent_at_close' => 'datetime', 'closed_at' => 'datetime'];

    public function ambassador(): BelongsTo
    {
        return $this->belongsTo(Ambassador::class);
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \RuntimeException(__('sanabel.ambassador_year.closed_is_final')));
        static::deleting(fn () => throw new \RuntimeException(__('sanabel.ambassador_year.closed_is_final')));
    }
}
