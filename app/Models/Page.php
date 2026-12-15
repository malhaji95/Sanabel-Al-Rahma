<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Page extends Model
{
    use Auditable, HasFactory, SoftDeletes, TracksCreator;

    protected $guarded = ['id'];

    protected $casts = ['is_published' => 'boolean', 'is_preparing' => 'boolean', 'sort_order' => 'integer'];

    /**
     * T-478 — the page's banner, or null. A path under `images/` ships with
     * the application; anything else was uploaded to the public disk, the
     * same rule a section's picture follows.
     */
    public function imageUrl(): ?string
    {
        if (blank($this->image)) {
            return null;
        }

        return str_starts_with($this->image, 'images/')
            ? asset($this->image)
            : Storage::disk('public')->url($this->image);
    }

    /**
     * T-478 — the page's button, drawn only with both its words and its
     * link, and never while the page says «قيد التجهيز».
     */
    public function showsCallToAction(): bool
    {
        return ! $this->is_preparing && filled($this->cta_label_ar) && filled($this->cta_link);
    }

    /**
     * T-113 — the page's own shape: a flat, ordered list of typed sections.
     *
     * `body_ar` is still here and still shown above them, for the pages that
     * are a paragraph and nothing more. A page with sections is the same
     * page with more of them.
     */
    public function sections(): HasMany
    {
        return $this->hasMany(PageSection::class)->orderBy('sort_order')->orderBy('id');
    }

    /** What a visitor is served: the published sections, in order. */
    public function publishedSections(): HasMany
    {
        return $this->sections()->where('is_published', true);
    }
}
