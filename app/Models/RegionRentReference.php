<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class RegionRentReference extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $table = 'region_rent_reference';

    protected $fillable = [
        'region_id', 'family_size_band', 'reference_rent', 'currency', 'effective_from', 'version', 'created_by',
    ];

    protected $casts = ['effective_from' => 'date', 'reference_rent' => 'integer', 'version' => 'integer'];

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * T-404 — قيمةٌ واحدةٌ تُكتَبُ لعدّةِ قرىً بضغطةٍ واحدة.
     *
     * «مجموعة نقدر نختار لها عدة قرى», ١١ ديسمبر. قيمةُ إيجارٍ واحدةٌ تصلحُ
     * لعشرِ قرىً متجاورة, وإدخالُها عشرَ مرّاتٍ عشرُ فرصٍ لكتابةِ رقمٍ مختلفٍ
     * في المرّةِ السابعة.
     *
     * والجدولُ لا يتغيّر: كلُّ صفٍّ يخصُّ قريةً واحدةً كما كان, ويُعدَّلُ
     * وحدَه بعدَ ذلك. وإنّما تُكتَبُ الصفوفُ معاً أو لا يُكتَبُ أحدُها, فلا
     * تبقى نصفُ مجموعةٍ محفوظةً إن سقطَ صفٌّ في المنتصف.
     *
     * @param  array<int,int|string>  $regionIds
     * @return \Illuminate\Support\Collection<int,self>
     */
    public static function writeForRegions(array $regionIds, array $values): \Illuminate\Support\Collection
    {
        $regions = collect($regionIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($regions->isEmpty()) {
            return collect();
        }

        return \Illuminate\Support\Facades\DB::transaction(
            fn () => $regions->map(fn (int $regionId) => static::create([...$values, 'region_id' => $regionId]))
        );
    }
}
