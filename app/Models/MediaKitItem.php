<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * T-373 — one item on the shelf an ambassador shares from.
 *
 * Audited like every other register the association edits from the panel.
 * Rule 4 names the entities that carry money or a household; this carries
 * neither, but it carries the association's published words about them, and
 * «من غيّر هذا المنشور ومتى» is a question somebody will ask.
 */
class MediaKitItem extends Model
{
    use Auditable, SoftDeletes, TracksCreator;

    protected $fillable = ['title_ar', 'body_ar', 'image', 'link', 'is_published', 'sort_order'];

    protected $casts = ['is_published' => 'boolean', 'sort_order' => 'integer'];

    /** What an ambassador may see: published, in the association's own order. */
    public function scopePublished($query)
    {
        return $query->where('is_published', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** The artwork's public address, or null. The same rule a campaign uses. */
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
