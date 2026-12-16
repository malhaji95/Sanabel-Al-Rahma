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
 * T-89 — one card on the home page, or one link in the footer.
 *
 * `block` says which band of the page it belongs to. Nothing in the page is
 * written in a template: the association adds a way to give, reorders the
 * promises or renames a footer link from the panel.
 */
class ContentCard extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    /** The bands of the page, in the order they appear on it. */
    // T-99 — «شركاؤنا», at the foot of the page and nowhere else, by the
    // association's own instruction of 15 October.
    // T-494 — «بنر المسار التطوعي», one row under the health path.
    // T-495 — «بنر أطلق حملتك», one row under the volunteer path's.
    public const BLOCKS = ['nav_link', 'feature', 'tile', 'advantage', 'footer_link', 'partner', 'volunteer_banner', 'launch_campaign_banner'];

    /** T-495 — the bands drawn the page's full width, as the health path's banner is. */
    public const WIDE_BLOCKS = ['volunteer_banner', 'launch_campaign_banner'];

    protected $guarded = ['id'];

    protected $casts = ['is_published' => 'boolean', 'is_highlighted' => 'boolean', 'sort_order' => 'integer'];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    /** One band, in its order. */
    public function scopeBlock(Builder $query, string $block): Builder
    {
        return $query->where('block', $block)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * T-430 — whether this row on the bar is the way into an account.
     *
     * The row is found by where it leads, not by what it is called: the
     * association may rename «تسجيل الدخول» to anything, and the row that
     * points at the sign-in page still turns into «حسابي» once somebody is
     * signed in. A full address back to our own site counts; another site's
     * `/login` is not ours.
     */
    public function opensAccount(): bool
    {
        $link = (string) $this->link;

        if ($link === '') {
            return false;
        }

        $host = parse_url($link, PHP_URL_HOST);

        if ($host !== null && $host !== parse_url((string) config('app.url'), PHP_URL_HOST)) {
            return false;
        }

        return trim((string) parse_url($link, PHP_URL_PATH), '/')
            === trim(route('login', absolute: false), '/');
    }

    /**
     * The picture, if the association has supplied one.
     *
     * A path under `images/` is a file shipped with the application and served
     * as it is; anything else was uploaded and lives on the public disk.
     */
    public function imageUrl(): ?string
    {
        if (! $this->image) {
            return null;
        }

        return str_starts_with($this->image, 'images/')
            ? asset($this->image)
            : Storage::disk('public')->url($this->image);
    }
}
