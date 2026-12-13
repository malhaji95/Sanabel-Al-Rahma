<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppNotification extends Model
{
    use HasFactory;

    protected $table = 'app_notifications';

    protected $fillable = [
        'channel', 'recipient_id', 'template_key', 'payload_json', 'status', 'sent_at', 'read_at',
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
}
