<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * T-358 — ت-٤: a day the association is not at work.
 *
 * The weekend is a setting because it repeats; a holiday is a row because it
 * does not. Both answer the same question, and the arithmetic that counts
 * working days asks it once.
 */
class OfficialHoliday extends Model
{
    use Auditable;
    use SoftDeletes;
    use TracksCreator;

    protected $fillable = ['holiday_on', 'name_ar', 'created_by'];

    protected function casts(): array
    {
        return ['holiday_on' => 'date'];
    }

    /**
     * Every holiday, as `Y-m-d` strings, read once.
     *
     * `dueAt()` walks a day at a time and is called for every row of a desk's
     * list. Asking the database per day would turn one screen into hundreds
     * of queries, and the table is a handful of rows a year.
     *
     * @return Collection<string,string>
     */
    public static function dates(): Collection
    {
        return static::$known ??= static::query()
            ->orderBy('holiday_on')
            ->get()
            ->mapWithKeys(fn (self $day) => [$day->holiday_on->toDateString() => $day->name_ar]);
    }

    public static function isHoliday(CarbonInterface $day): bool
    {
        return static::dates()->has($day->toDateString());
    }

    /** @var Collection<string,string>|null */
    private static ?Collection $known = null;

    public static function forget(): void
    {
        static::$known = null;
    }

    protected static function booted(): void
    {
        // A row written or removed makes the memo above stale.
        static::saved(fn () => static::forget());
        static::deleted(fn () => static::forget());
        static::restored(fn () => static::forget());
    }
}
