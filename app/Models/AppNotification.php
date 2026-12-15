<?php

namespace App\Models;

use App\Models\Scopes\RegionScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppNotification extends Model
{
    use HasFactory;

    protected $table = 'app_notifications';

    protected $fillable = [
        'channel', 'recipient_id', 'template_key', 'payload_json', 'status', 'sent_at', 'read_at',
        // T-469 — a message about a card, to somebody with no account.
        'gift_id',
        // T-481 — a message to a family with no active account, and what it is about.
        'beneficiary_id', 'event_ref',
    ];

    protected $casts = [
        'payload_json' => 'array',
        'sent_at' => 'datetime',
        'read_at' => 'datetime',
        // T-425 — a refused send is counted and tried again later.
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        // T-429 — held by the sender that took it until then.
        'sending_until' => 'datetime',
    ];

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /**
     * T-469 — the card a message is about. A row with no recipient is
     * addressed through it: to the giver who gave without an account, or to
     * the person the card is for. Read with trashed rows, so a failed send
     * still shows what it was about.
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class)->withTrashed();
    }

    /**
     * T-481 — the file a message is addressed to when the family has no
     * active account. Read past the region scope and with trashed rows: the
     * sender runs for nobody in particular, and a failed send still shows
     * what it was about. Who may see the row is the failures screen's own
     * question, asked through the file's region.
     */
    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class)->withoutGlobalScope(RegionScope::class)->withTrashed();
    }

    /**
     * T-446 — the signed-in account's own inbox: its in-app rows and nobody
     * else's. Every screen that lists, counts or opens a notice for its
     * reader starts here, so a row addressed to someone else is never found.
     */
    public function scopeInboxOf(Builder $query, User $user): Builder
    {
        return $query
            ->where('recipient_id', $user->getKey())
            ->where('channel', 'in_app');
    }

    /**
     * Unread is `read_at` empty. The status can still be overwritten by a
     * sender that took the row before it was read; the time it was read is
     * written once and never by the sender.
     */
    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public static function unreadCountFor(?User $user): int
    {
        return $user ? static::query()->inboxOf($user)->unread()->count() : 0;
    }

    /** Opened by its reader: read now, unless it already was. */
    public function markRead(): void
    {
        static::query()->whereKey($this->getKey())->unread()->update([
            'status' => 'read',
            'read_at' => now(),
            'updated_at' => now(),
        ]);

        $this->refresh();
    }

    public static function markAllReadFor(User $user): int
    {
        return static::query()->inboxOf($user)->unread()->update([
            'status' => 'read',
            'read_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
