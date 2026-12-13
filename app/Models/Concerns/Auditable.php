<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Services\SecurityAlerts;
use App\Services\UnusualBehaviour;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Rule 4 — every write to a case or money is logged.
 * Writes only. Reads are not logged in phase 1.
 */
trait Auditable
{
    /** Attributes never written into the audit log (rule 10). */
    protected array $auditRedacted = [
        'national_id_encrypted', 'national_id_hash', 'phone_encrypted', 'wallet_encrypted',
        // T-230 — T-218 made the spouse's identity number a changeable
        // field and nobody added it here, so a direct correction of it
        // wrote the number into the log in clear. Same rule, same list.
        'spouse_national_id_encrypted',
        'landlord_phone_encrypted', 'contact_encrypted', 'password', 'remember_token',
        // T-95 — the account's own secrets and its address. That a sign-in
        // address changed is the signal an auditor needs; the address itself
        // belongs to the row, not to a log that is read by more people.
        'email', 'two_factor_secret',
    ];

    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => $m->writeAudit('created', null, $m->auditPayload($m->getAttributes())));

        static::updated(function (Model $m) {
            $changed = array_keys($m->getDirty());
            $before = array_intersect_key($m->getOriginal(), array_flip($changed));

            /*
             | Both sides read through the casts. getOriginal() applies them and
             | getDirty() does not, so a cast column used to be logged as one
             | thing before and another after: a switch going from false to true
             | read «false → "true"», a JSON column read as its encoded string.
             | A reviewer comparing the two columns of one row has to be
             | comparing like with like.
             */
            $after = [];

            foreach ($changed as $key) {
                $after[$key] = $m->getAttribute($key);
            }

            $m->writeAudit('updated', $m->auditPayload($before), $m->auditPayload($after));
        });

        static::deleted(fn (Model $m) => $m->writeAudit('deleted', $m->auditPayload($m->getOriginal()), null));

        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $m) => $m->writeAudit('restored', null, $m->auditPayload($m->getAttributes())));
        }
    }

    /**
     * The columns this model keeps out of the log.
     *
     * T-230 — a model may add its own. `ChangeRequest` has to: its personal
     * data is inside a column whose own name says nothing about it.
     *
     * @return array<int,string>
     */
    protected function auditRedactedKeys(): array
    {
        return $this->auditRedacted;
    }

    protected function auditPayload(array $attributes): array
    {
        foreach ($this->auditRedactedKeys() as $key) {
            if (array_key_exists($key, $attributes)) {
                $attributes[$key] = '[redacted]';
            }
        }

        return $attributes;
    }

    protected function writeAudit(string $action, ?array $before, ?array $after): void
    {
        $actor = Auth::user();

        $entry = AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'actor_role' => $actor?->role?->key,
            'action' => $action,
            'entity_type' => static::class,
            'entity_id' => $this->getKey(),
            'before_json' => $before,
            'after_json' => $after,
        ]);

        /*
         | T-95 — OPS-03. Every sensitive write already passed through here, so
         | this is where the handful that somebody must hear about is noticed.
         | The service decides which, and sends nothing at all until the
         | association has named a recipient.
         */
        app(SecurityAlerts::class)->consider($entry);

        // T-437 — and a new file is counted toward the unusual-pattern alert.
        app(UnusualBehaviour::class)->consider($entry);
    }

    public function auditEntries()
    {
        return AuditLog::where('entity_type', static::class)->where('entity_id', $this->getKey());
    }
}
