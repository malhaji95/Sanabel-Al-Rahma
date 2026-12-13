<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-442 — the link a family opens its own account with.
 *
 * Not Auditable: the trait would copy every column into the log, the token's
 * hash among them. FamilyActivation writes the four rows the association
 * asked for — issued, revoked, used, locked — by hand, with nothing secret in
 * them.
 */
class FamilyActivationLink extends Model
{
    protected $fillable = [
        'beneficiary_id', 'token_hash', 'issued_by', 'expires_at', 'status', 'attempts',
        'used_at', 'user_id', 'revoked_at', 'revoked_by', 'locked_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'locked_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** Open, and its seven days (or whatever the setting says) not yet run out. */
    public function isUsable(): bool
    {
        return $this->status === 'open' && $this->expires_at->isFuture();
    }
}
