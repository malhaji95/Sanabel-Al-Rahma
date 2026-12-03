<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * T-346 — how many base-currency units one unit of a foreign currency is
 * worth, from a date.
 *
 * Versioned the way the reference tables already are: a rate is read as of a
 * date and never as «the latest», so a donation confirmed in March keeps
 * March's rate when somebody opens it in June.
 */
class ExchangeRate extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $fillable = ['currency', 'rate_to_base', 'effective_from', 'source_ar', 'created_by'];

    protected function casts(): array
    {
        return [
            'rate_to_base' => 'integer',
            'effective_from' => 'date',
        ];
    }
}
