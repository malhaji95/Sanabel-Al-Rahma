<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * T-241 — one of the association's own card designs.
 *
 * «اختيار بطاقة الإهداء من التصاميم المعتمدة» — so the list is theirs to
 * fill, reorder and withdraw, and a design withdrawn today stays on the
 * cards already issued with it.
 */
class GiftCard extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $guarded = ['id'];

    protected $casts = ['is_published' => 'boolean', 'sort_order' => 'integer'];

    /** T-381 — the two kinds of gift, and the card that suits either. */
    public const GENERAL = 'general';

    public const PROJECT = 'project';

    public const BOTH = 'both';

    public const KINDS = [self::GENERAL, self::PROJECT, self::BOTH];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * T-381 — whether this card may be shown for the kind of gift chosen.
     *
     * A card marked for both is shown either way, which is what every card
     * written before this column is: they are occasions, not projects.
     */
    public function suits(string $kind): bool
    {
        return $this->kind === self::BOTH || $this->kind === $kind;
    }

    /** The artwork, or null while the association has not uploaded it yet. */
    public function imageUrl(): ?string
    {
        return $this->urlOf($this->image_path);
    }

    /*
     | T-264 — «كل عبارة بتكون عندنا بلونين وليس لون واحد», 8 November.
     |
     | The same phrase in a second colour. A design that has none goes on
     | behaving as it always did, and the giver is shown no switch at all.
     */
    public function hasAlternate(): bool
    {
        return filled($this->image_path_alt);
    }

    /** The picture for the variant the giver chose: 'b' where there is one. */
    public function imageUrlFor(?string $variant): ?string
    {
        return $variant === 'b' && $this->hasAlternate()
            ? $this->urlOf($this->image_path_alt)
            : $this->imageUrl();
    }

    /*
     | T-462 — «الاسم مايجي في البطاقة», 15 December.
     |
     | Where on this design the recipient's name is written, in the design's
     | own 1200 × 675 pixels, or null: a design with no blank for a name, or
     | no name to write. The letter is made smaller for a long name, by an
     | estimate of half a letter-height per Arabic letter; the download
     | measures the real width again in the browser.
     */
    public function nameSlot(?string $name): ?array
    {
        $slot = config('sanabel.gift_name_slots.'.$this->name_slot);
        $length = mb_strlen(trim((string) $name));

        if (! is_array($slot) || $length === 0) {
            return null;
        }

        $fits = $slot['width'] / ($slot['size'] * 0.5);

        $slot['size'] = $length > $fits
            ? max($slot['size'] * 0.5, $slot['size'] * $fits / $length)
            : $slot['size'];

        return $slot;
    }

    /**
     * The same slot as CSS over the picture, which keeps the design's shape.
     *
     * T-464 — the centring on the point and the «…» of a name too long for
     * the blank are written here rather than as utility classes, so the name
     * sits on the blank whether or not the stylesheet was rebuilt after the
     * classes were first used. Fixed CSS and numbers only: never the name.
     */
    public function nameSlotStyle(?string $name): ?string
    {
        $slot = $this->nameSlot($name);

        if (! $slot) {
            return null;
        }

        $pct = fn (float $value, float $of) => round($value / $of * 100, 3);

        return sprintf(
            'left:%s%%;top:%s%%;width:%s%%;font-size:%spx;font-size:%scqw;'
            .'transform:translate(-50%%,-50%%);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;line-height:1.5;',
            $pct($slot['x'], 1200),
            $pct($slot['y'], 675),
            $pct($slot['width'], 1200),
            round($slot['size'] / 2, 1),
            $pct($slot['size'], 1200),
        );
    }

    /** What the giver reads under a variant, where the association wrote it. */
    public function variantLabel(string $variant): ?string
    {
        return $variant === 'b' ? $this->variant_alt_ar : $this->variant_ar;
    }

    private function urlOf(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        // The public disk, like the banners: marketing artwork, deliberately
        // not the media disk that holds family documents behind signed URLs.
        //
        // T-309 — and artwork that ships with the application, like the
        // banners and the door pictures, is read from `public/` where it was
        // deployed, not from a disk nobody uploaded it to.
        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return str_starts_with($path, 'images/')
            ? asset($path)
            : Storage::disk('public')->url($path);
    }
}
