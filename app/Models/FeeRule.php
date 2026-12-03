<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-346 — what a channel takes out of a transfer, from a date.
 *
 * `percent_bp` is basis points, so 1.5% is 150: rule 9 does not bend for a
 * percentage any more than it bends for an amount.
 */
class FeeRule extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = ['channel', 'percent_bp', 'fixed_amount', 'effective_from', 'note_ar', 'created_by'];

    protected function casts(): array
    {
        return [
            'percent_bp' => 'integer',
            'fixed_amount' => 'integer',
            'effective_from' => 'date',
        ];
    }
}
