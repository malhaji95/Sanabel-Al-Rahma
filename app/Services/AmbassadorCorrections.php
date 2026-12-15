<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\AmbassadorPoint;
use App\Models\AmbassadorPointCorrection;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * T-488 — «مسؤول المسار يطلب التصحيح، مراجع مستقل يتحقق، معتمد ثالث يقرر؛
 * النظام يسجل الفرق فقط» (V4.1 §13), and §08 «لا يعدل إلا بتصحيح معتمد».
 *
 *   · request — the path's desk (`manage_campaigns`);
 *   · verify  — finance (`verify_payment`), somebody else;
 *   · decide  — the executive director or the deputy
 *               (`approve_ambassador_correction`), a third person.
 *
 * Two kinds:
 *
 *   · attribution — a confirmed donation's ambassador is changed, added or
 *     taken off. The tag moves under the correction's number, and the engine
 *     then writes only the difference, in the donation's own period;
 *   · points — a signed number of points, on a month, outside every formula
 *     (source `adjustment`), approved at once.
 *
 * Nothing in the ledger is edited, and every refusal is a sentence.
 */
class AmbassadorCorrections
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AmbassadorPoints $points,
    ) {}

    /** @param array{kind:string, reason_ar:string, donation_id?:int, to_ambassador_id?:?int, ambassador_id?:int, donor_id?:int, period?:string, points?:int} $data */
    public function request(User $by, array $data): AmbassadorPointCorrection
    {
        $this->needs($by, 'manage_campaigns');

        $reason = trim((string) ($data['reason_ar'] ?? ''));

        if (mb_strlen($reason) < 5) {
            $this->refuse('reason_required');
        }

        $row = match ($data['kind'] ?? null) {
            AmbassadorPointCorrection::ATTRIBUTION => $this->attributionRequest($data),
            AmbassadorPointCorrection::POINTS => $this->pointsRequest($data),
            default => $this->refuse('unknown'),
        };

        $correction = AmbassadorPointCorrection::create($row + [
            'reason_ar' => $reason,
            'status' => 'requested',
            'requested_by' => $by->getKey(),
        ]);

        foreach (User::holdersOf('verify_payment') as $userId) {
            if ((int) $userId !== (int) $by->getKey()) {
                $this->notifications->send($userId, 'ambassador_correction_requested', ['id' => $correction->getKey()]);
            }
        }

        return $correction;
    }

    public function verify(AmbassadorPointCorrection $correction, User $by): AmbassadorPointCorrection
    {
        $this->needs($by, 'verify_payment');

        return DB::transaction(function () use ($correction, $by) {
            $correction = AmbassadorPointCorrection::query()->whereKey($correction->getKey())->lockForUpdate()->firstOrFail();

            if ($correction->status !== 'requested') {
                $this->refuse('not_requested');
            }

            if ((int) $by->getKey() === (int) $correction->requested_by) {
                $this->refuse('three_hands');
            }

            $correction->update(['status' => 'verified', 'verified_by' => $by->getKey(), 'verified_at' => now()]);

            foreach (User::holdersOf('approve_ambassador_correction') as $userId) {
                if (! in_array((int) $userId, [(int) $correction->requested_by, (int) $by->getKey()], true)) {
                    $this->notifications->send($userId, 'ambassador_correction_verified', ['id' => $correction->getKey()]);
                }
            }

            return $correction;
        });
    }

    public function decide(AmbassadorPointCorrection $correction, User $by, bool $approve, ?string $note = null): AmbassadorPointCorrection
    {
        $this->needs($by, 'approve_ambassador_correction');

        return DB::transaction(function () use ($correction, $by, $approve, $note) {
            $correction = AmbassadorPointCorrection::query()->whereKey($correction->getKey())->lockForUpdate()->firstOrFail();

            if ($correction->status !== 'verified') {
                $this->refuse('not_verified');
            }

            if (in_array((int) $by->getKey(), [(int) $correction->requested_by, (int) $correction->verified_by], true)) {
                $this->refuse('three_hands');
            }

            $correction->update([
                'status' => $approve ? 'approved' : 'rejected',
                'decided_by' => $by->getKey(),
                'decided_at' => now(),
                'decision_note_ar' => filled($note) ? trim($note) : null,
            ]);

            if ($approve) {
                $this->apply($correction);
            }

            return $correction;
        });
    }

    /** What an approved correction changes: a tag, or one adjustment line. */
    private function apply(AmbassadorPointCorrection $correction): void
    {
        if ($correction->kind === AmbassadorPointCorrection::POINTS) {
            $payload = (array) $correction->payload_json;

            AmbassadorPoint::create([
                'ambassador_id' => $correction->ambassador_id,
                'donor_id' => $correction->donor_id,
                'source' => AmbassadorPoint::ADJUSTMENT,
                'period' => (string) $payload['period'],
                'points' => (int) $payload['points'],
                'status' => AmbassadorPoint::APPROVED,
                'approved_at' => now(),
                'reason' => 'correction',
                'basis_json' => ['correction' => $correction->getKey()],
                'correction_id' => $correction->getKey(),
            ]);

            $correction->update(['applied_at' => now()]);

            return;
        }

        $donation = Donation::query()->whereKey($correction->donation_id)->firstOrFail();
        $to = $correction->payload_json['to_ambassador_id'] ?? null;
        $tag = DonationAssignment::query()
            ->where('donation_id', $donation->getKey())
            ->where('kind', DonationAssignment::AMBASSADOR)
            ->first();

        if ($tag && $to === null) {
            $tag->correction_id = $correction->getKey();
            $tag->delete();
        } elseif ($tag) {
            $tag->update(['subject_id' => (int) $to, 'correction_id' => $correction->getKey()]);
        } elseif ($to !== null) {
            DonationAssignment::create([
                'donation_id' => $donation->getKey(),
                'kind' => DonationAssignment::AMBASSADOR,
                'subject_type' => Ambassador::class,
                'subject_id' => (int) $to,
                'via' => DonationAssignment::VIA_CODE,
                'correction_id' => $correction->getKey(),
            ]);
        }

        // Used: the tag can no longer be moved under this number.
        $correction->update(['applied_at' => now()]);

        // «النظام يسجل الفرق فقط» — in the donation's own period.
        $this->points->recomputeDonor($donation->donor, 'correction', $correction->getKey());
    }

    private function attributionRequest(array $data): array
    {
        $donation = Donation::query()->find($data['donation_id'] ?? null);

        if (! $donation || $donation->status !== 'verified' || $donation->reversal_of_id !== null) {
            $this->refuse('donation_not_verified');
        }

        $from = DonationAssignment::query()
            ->where('donation_id', $donation->getKey())
            ->where('kind', DonationAssignment::AMBASSADOR)
            ->value('subject_id');

        $to = filled($data['to_ambassador_id'] ?? null) ? (int) $data['to_ambassador_id'] : null;

        if ($to !== null && ! Ambassador::query()->whereKey($to)->exists()) {
            $this->refuse('unknown_ambassador');
        }

        if ((int) $from === (int) $to) {
            $this->refuse('nothing_to_change');
        }

        return [
            'kind' => AmbassadorPointCorrection::ATTRIBUTION,
            'ambassador_id' => $to ?? $from,
            'donor_id' => $donation->donor_id,
            'donation_id' => $donation->getKey(),
            'payload_json' => ['from_ambassador_id' => $from ? (int) $from : null, 'to_ambassador_id' => $to],
        ];
    }

    private function pointsRequest(array $data): array
    {
        $points = (int) ($data['points'] ?? 0);
        $period = (string) ($data['period'] ?? '');

        if ($points === 0 || preg_match('/^\d{4}-\d{2}$/', $period) !== 1) {
            $this->refuse('points_and_month');
        }

        if (! Ambassador::query()->whereKey($data['ambassador_id'] ?? null)->exists()
            || ! Donor::query()->whereKey($data['donor_id'] ?? null)->exists()) {
            $this->refuse('unknown_ambassador');
        }

        return [
            'kind' => AmbassadorPointCorrection::POINTS,
            'ambassador_id' => (int) $data['ambassador_id'],
            'donor_id' => (int) $data['donor_id'],
            'payload_json' => ['points' => $points, 'period' => $period],
        ];
    }

    private function needs(User $by, string $key): void
    {
        if ($by->isReadOnly() || ! $by->can_($key)) {
            $this->refuse('not_allowed');
        }
    }

    private function refuse(string $key): never
    {
        throw new \RuntimeException(__('sanabel.ambassador_corrections.'.$key));
    }
}
