<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\BasketItem;
use App\Models\Beneficiary;
use App\Models\Delivery;
use App\Models\DistributionItem;
use App\Models\DonationAllocation;
use App\Models\HealthRecord;
use App\Models\HouseholdMember;
use App\Models\Income;
use App\Models\Media;
use App\Models\Referral;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Models\Setting;
use App\Models\Sponsorship;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;

/**
 * docs/03-rules.md §11. Exact national-ID match blocks a second file.
 * A similar phone or wallet only raises a review flag — never an auto-merge.
 *
 * T-424 — and so does every other rule here: an address, a document, too
 * many edits. The rules raise a review flag; nothing here rejects, deletes
 * or merges a file because one fired, and the flag is closed by a person
 * with a written reason.
 */
class DuplicateService
{
    /**
     * T-437 — every duplicate check is a search by national ID, and is
     * counted as one: the panel form, the association's form, the API and
     * the field sync all come through here. The number is never written down
     * (rule 10); the row says who asked, when, and whether a file answered.
     */
    public function existingFile(string $nationalId, ?User $askedBy = null, ?Beneficiary $except = null): ?Beneficiary
    {
        $askedBy ??= auth()->user();

        $found = $this->findByNationalId($nationalId, $except);

        $entry = AuditLog::create([
            'actor_id' => $askedBy?->getKey(),
            'actor_role' => $askedBy?->role?->key,
            'action' => 'national_id_checked',
            'entity_type' => Beneficiary::class,
            'entity_id' => $found?->getKey(),
            'before_json' => null,
            'after_json' => ['found' => $found !== null],
        ]);

        app(UnusualBehaviour::class)->consider($entry);

        return $found;
    }

    private function findByNationalId(string $nationalId, ?Beneficiary $except = null): ?Beneficiary
    {
        return Beneficiary::withoutGlobalScopes()
            ->where('national_id_hash', Beneficiary::hashNationalId($nationalId))
            ->when($except?->exists, fn ($q) => $q->whereKeyNot($except->getKey()))
            ->first();
    }

    /**
     * T-484 — «منع ازدواج التسجيل واحتساب الاستحقاقات بين الملفات».
     *
     * The applicant's number has been unique since T-16, and a member's was
     * never compared with anything: the same orphan could be a member of his
     * grandmother's file and of his uncle's, and counted in the need of both.
     *
     * Answers why this person may not be written on `$file`, or null when
     * they may: their number is the applicant's or a member's on another file
     * that has not freed its people (closed, refused, graduated, merged —
     * Beneficiary::FREES_ITS_PEOPLE) and is not in the bin. The other file is
     * named only to a reader who may open it (BeneficiaryPolicy::view);
     * anybody else is told to ask the management.
     *
     * A person with no number is not compared (docs/07-decisions.md, T-484).
     * Not counted as a search (T-437): it is the file being written checking
     * itself, asked again on every step that validates.
     */
    public function heldByAnotherFile(?string $nationalId, ?Beneficiary $file, ?User $reader = null): ?string
    {
        $digits = IdentityFormat::digits($nationalId);

        if (blank($digits)) {
            return null;
        }

        return $this->hashHeldByAnotherFile(Beneficiary::hashNationalId($digits), $file, $reader);
    }

    /**
     * T-484 — the same question asked of a number already hashed: what a
     * file holds on its rows, read back when it is approved or reopened.
     */
    public function hashHeldByAnotherFile(?string $hash, ?Beneficiary $file, ?User $reader = null): ?string
    {
        if (blank($hash)) {
            return null;
        }

        $exceptId = $file?->exists ? $file->getKey() : null;

        $live = fn ($q) => $q->withoutGlobalScope(RegionScope::class)
            ->whereNotIn('status', Beneficiary::FREES_ITS_PEOPLE)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId));

        $other = $live(Beneficiary::query())->where('national_id_hash', $hash)->first()
            ?? HouseholdMember::query()
                ->where('national_id_hash', $hash)
                ->whereHas('beneficiary', $live)
                ->first()
                ?->beneficiary()->withoutGlobalScope(RegionScope::class)->first();

        if ($other === null) {
            return null;
        }

        return $this->readerSees($other, $reader ?? auth()->user())
            ? __('sanabel.cases.person_in_file', ['file' => $other->file_number])
            : __('sanabel.cases.person_in_another_file');
    }

    /**
     * Whether the reader may open the other file, as the file's own policy
     * answers it: the region, and also who an association may see (its own
     * files) and what the health path opens (its files alone). The region
     * alone named an association a file another body registered in its city.
     */
    private function readerSees(Beneficiary $file, ?User $reader): bool
    {
        return $reader !== null && $reader->can('view', $file);
    }

    public function guardAgainstDuplicate(string $nationalId): void
    {
        if ($this->existingFile($nationalId)) {
            throw new \RuntimeException(__('sanabel.cases.duplicate_national_id'));
        }
    }

    /**
     * The risk rules, as the association may switch them.
     *
     * T-321 — «قواعد مخاطر قابلة للضبط», phase two item 13. The two checks of
     * docs/07-decisions.md were written into the method below; they are now
     * read from the settings, both on, which is how they have always behaved.
     *
     * @return array<string,bool>
     */
    public static function riskRules(): array
    {
        return [
            'same_wallet' => (bool) Setting::value(
                'risk_rule_same_wallet',
                config('sanabel.setting_defaults.risk_rule_same_wallet')
            ),
            'same_phone_region' => (bool) Setting::value(
                'risk_rule_same_phone_region',
                config('sanabel.setting_defaults.risk_rule_same_phone_region')
            ),
            // T-424
            'same_address' => (bool) Setting::value(
                'risk_rule_same_address',
                config('sanabel.setting_defaults.risk_rule_same_address')
            ),
            'same_document' => (bool) Setting::value(
                'risk_rule_same_document',
                config('sanabel.setting_defaults.risk_rule_same_document')
            ),
            'edit_density' => (bool) Setting::value(
                'risk_rule_edit_density',
                config('sanabel.setting_defaults.risk_rule_edit_density')
            ),
        ];
    }

    /**
     * Holds a file for review, and says which rule held it.
     *
     * T-321 — «تُحال إلى المراجعة ولا ترفض وحدها». Both halves were already
     * true: the flag holds the file and nothing here rejects a family. What
     * was missing is the reason. The flag is a yes or a no, so whoever opens
     * a held file had to guess which check fired and go looking for the other
     * file themselves.
     *
     * The status is never touched. A rule is a reason to look, not a verdict.
     *
     * @return array<int,string> the rules that fired, empty if none did
     */
    public function flagIfSuspicious(Beneficiary $case): array
    {
        $rules = static::riskRules();

        $candidates = Beneficiary::withoutGlobalScopes()
            ->whereKeyNot($case->getKey())
            ->where(fn ($q) => $q->where('region_id', $case->region_id)->orWhereNotNull('wallet_encrypted'))
            ->get();

        $fired = [];

        $decimals = (int) Setting::value(
            'risk_address_decimals',
            config('sanabel.setting_defaults.risk_address_decimals')
        );

        foreach ($candidates as $other) {
            if ($rules['same_wallet']
                && $case->wallet_encrypted
                && $other->wallet_encrypted === $case->wallet_encrypted) {
                $fired['same_wallet'] = true;
            }

            if ($rules['same_phone_region']
                && $case->phone_encrypted
                && $other->phone_encrypted === $case->phone_encrypted
                && $other->region_id === $case->region_id) {
                $fired['same_phone_region'] = true;
            }

            /*
             | T-424 — «عنوان مكرر». The pin, in the same region, rounded to
             | the setting's decimals. A file with no pin is not a file at the
             | same pin as another one with no pin.
             */
            if ($rules['same_address']
                && $case->latitude !== null && $case->longitude !== null
                && $other->latitude !== null && $other->longitude !== null
                && $other->region_id === $case->region_id
                && round((float) $other->latitude, $decimals) === round((float) $case->latitude, $decimals)
                && round((float) $other->longitude, $decimals) === round((float) $case->longitude, $decimals)) {
                $fired['same_address'] = true;
            }
        }

        $fired = array_keys($fired);

        $this->raise($case, $fired);

        return $fired;
    }

    /**
     * T-424 — «إثبات مكرر»: the same paper uploaded to two families.
     *
     * Compared by the hash of its bytes (T-344), never by its name. Only the
     * file that just received the upload is held, as the other rules hold
     * the newer file.
     *
     * T-429 — only the paper just uploaded is compared. Comparing every
     * paper the family holds re-raised a flag a reviewer had closed, and
     * held the older family, on an upload that matched nobody. A file merged
     * into THIS one is not a second family: its papers stay with it (merge()
     * moves no media), so they do not count against the file they joined.
     *
     * T-429, second round — only the files merged into this one are left
     * out. Leaving out every merged file dropped the true case of a third
     * family uploading the paper a merged twin holds, and the list went
     * through the region scope, so a scoped uploader's family still matched
     * its own twin when that twin sat in another village. The look-up is
     * by the file's own id and sees every region and the trashed.
     */
    public function flagSameDocument(Beneficiary $case, ?string $contentHash): bool
    {
        if ($contentHash === null || ! static::riskRules()['same_document']) {
            return false;
        }

        $shared = Media::where('owner_type', Beneficiary::class)
            ->where('owner_id', '<>', $case->getKey())
            ->where('content_hash', $contentHash)
            ->whereNotIn('owner_id', Beneficiary::withoutGlobalScopes()->where('merged_into_id', $case->getKey())->select('id'))
            ->exists();

        if ($shared) {
            $this->raise($case, ['same_document']);
        }

        return $shared;
    }

    /**
     * T-424 — «كثافة تعديلات»: many edits to one live file in a short time.
     *
     * Counted from the audit log, which already holds a row for every write.
     * Three things are left out on purpose:
     *
     *  - a draft. The study wizard saves on every step, so a family being
     *    filled in would trip this on its first afternoon;
     *  - writes with no person behind them — an import, a nightly job. An
     *    edit is something somebody did;
     *  - anything before the last time a reviewer closed the flag. Otherwise
     *    the next single edit would raise it again.
     *
     * T-429 — and a merged file, which is no longer a family's live file:
     * merge() itself saves it, and used to raise the flag on it again.
     */
    public function flagEditDensity(Beneficiary $case): bool
    {
        if (! static::riskRules()['edit_density'] || in_array($case->status, ['draft', 'merged'], true)) {
            return false;
        }

        if ($case->duplicate_review_flag && in_array('edit_density', $case->risk_reasons_json ?? [], true)) {
            return false;
        }

        $threshold = (int) Setting::value(
            'risk_edit_density_count',
            config('sanabel.setting_defaults.risk_edit_density_count')
        );

        $count = $this->humanEdits($case)
            ->where('created_at', '>=', now()->subHours($this->editDensityHours()))
            ->count();

        if ($threshold < 1 || $count < $threshold) {
            return false;
        }

        $this->raise($case, ['edit_density']);

        return true;
    }

    private function editDensityHours(): int
    {
        return (int) Setting::value(
            'risk_edit_density_hours',
            config('sanabel.setting_defaults.risk_edit_density_hours')
        );
    }

    /**
     * The edits the density rule counts: a person's `updated` rows on this
     * file since the later of the last review close and the last time the
     * file left draft.
     *
     * By the row's id rather than its time: a close and an edit made in the
     * same second must still fall on the right sides of each other.
     *
     * T-429 — the draft cutoff. The wizard's saves are written while the
     * file is still a draft, and sending it to the field the same day used
     * to count them all at once. The row that took it out of draft is the
     * one whose `before` reads draft (the Auditable trait writes the old
     * value of every changed column there).
     */
    private function humanEdits(Beneficiary $case)
    {
        $rows = fn () => AuditLog::where('entity_type', Beneficiary::class)
            ->where('entity_id', $case->getKey());

        $cutoff = max(
            (int) $rows()->where('action', 'risk_flag_closed')->max('id'),
            (int) $rows()->where('action', 'updated')->where('before_json->status', 'draft')->max('id'),
        );

        return $rows()
            ->where('action', 'updated')
            ->whereNotNull('actor_id')
            ->when($cutoff > 0, fn ($q) => $q->where('id', '>', $cutoff));
    }

    /**
     * The flag and the reasons, and nothing else. Not the status, not a
     * rejection, not the other file's number: the reviewer searches by the
     * rule's own criterion, which is what the rule names.
     *
     * T-424 — the reasons add up. With more than one place raising, writing
     * only this call's reasons would erase the ones already standing.
     *
     * Quietly, with its own line in the log: the raise can happen inside
     * the `updated` event of somebody else's save, where an ordinary save
     * would log their change twice and run the guards of a write nobody made.
     * A flag must never be the thing that refuses a save.
     */
    private function raise(Beneficiary $case, array $fired): void
    {
        if ($fired === []) {
            return;
        }

        $open = $case->duplicate_review_flag ? ($case->risk_reasons_json ?? []) : [];
        $reasons = array_values(array_unique([...$open, ...$fired]));

        if ($case->duplicate_review_flag && $reasons === $open) {
            return;
        }

        $case->forceFill([
            'duplicate_review_flag' => true,
            'risk_reasons_json' => $reasons,
        ])->saveQuietly();

        $actor = auth()->user();

        AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'actor_role' => $actor?->role?->key,
            'action' => 'risk_flag_raised',
            'entity_type' => Beneficiary::class,
            'entity_id' => $case->getKey(),
            'before_json' => ['risk_reasons' => $open],
            'after_json' => ['risk_reasons' => $reasons],
        ]);
    }

    /**
     * T-424 — «الإشارة لا تعني إدانة وتذهب للمراجعة».
     *
     * The review's other answer: «looked at it, not a duplicate». Until now
     * the only thing that cleared a flag was merge(), which is the opposite
     * verdict. This clears the flag and nothing else — not the status, not
     * the other file — and the reasons it cleared go into the log beside the
     * reviewer's own sentence, which is required.
     */
    public function closeFlag(Beneficiary $case, User $actor, string $reasonAr): void
    {
        if (! $actor->can('reviewRiskFlag', $case)) {
            throw new \RuntimeException(__('sanabel.risk_review.not_allowed'));
        }

        if (trim($reasonAr) === '') {
            throw new \RuntimeException(__('sanabel.risk_review.reason_required'));
        }

        if (! $case->duplicate_review_flag) {
            return;
        }

        $reasons = $case->risk_reasons_json ?? [];

        /*
         | T-429 — the person whose edits raised «كثافة تعديلات» is the one
         | the flag asks about, and does not answer it. The edits looked at
         | are the ones the rule counts, in the window that led up to the
         | raise (and anything since): a review done a day later must not
         | let the editor through because the edits have aged out.
         */
        if (in_array('edit_density', $reasons, true)) {
            $raisedAt = AuditLog::where('entity_type', Beneficiary::class)
                ->where('entity_id', $case->getKey())
                ->where('action', 'risk_flag_raised')
                ->orderBy('id')
                ->get()
                ->last(fn (AuditLog $row) => in_array('edit_density', $row->after_json['risk_reasons'] ?? [], true)
                    && ! in_array('edit_density', $row->before_json['risk_reasons'] ?? [], true))
                ?->created_at;

            $since = ($raisedAt ?? now())->copy()->subHours($this->editDensityHours());

            if ($this->humanEdits($case)->where('created_at', '>=', $since)->where('actor_id', $actor->getKey())->exists()) {
                throw new \RuntimeException(__('sanabel.risk_review.editor_not_independent'));
            }
        }

        $case->forceFill([
            'duplicate_review_flag' => false,
            'risk_reasons_json' => null,
        ])->saveQuietly();

        AuditLog::create([
            'actor_id' => $actor->getKey(),
            'actor_role' => $actor->role?->key,
            'action' => 'risk_flag_closed',
            'entity_type' => Beneficiary::class,
            'entity_id' => $case->getKey(),
            'before_json' => ['risk_reasons' => $reasons],
            'after_json' => null,
            'reason_ar' => trim($reasonAr),
        ]);
    }

    /**
     * Admin-only. Picks a primary file and moves donations and history across.
     * Nothing is deleted — the duplicate is marked `merged` and points at the primary.
     */
    public function merge(Beneficiary $primary, Beneficiary $duplicate, User $admin): Beneficiary
    {
        if ($primary->is($duplicate)) {
            throw new \RuntimeException('A file cannot be merged into itself.');
        }

        return DB::transaction(function () use ($primary, $duplicate) {
            foreach ([
                DonationAllocation::class,
                BasketItem::class,
                Delivery::class,
                Sponsorship::class,
                Visit::class,
                Assessment::class,
                HouseholdMember::class,
                Income::class,
                HealthRecord::class,
                Referral::class,
                DistributionItem::class,
            ] as $model) {
                $model::where('beneficiary_id', $duplicate->getKey())
                    ->update(['beneficiary_id' => $primary->getKey()]);
            }

            $duplicate->forceFill([
                'status' => 'merged',
                'merged_into_id' => $primary->getKey(),
                'duplicate_review_flag' => false,
            ])->save();

            return $primary->refresh();
        });
    }

    /*
     | T-317 — phase two, item 5: «تسجيل قراءة البيانات الحساسة».
     |
     | Rule 4 logs every write, and said plainly that reads are not logged in
     | phase 1. This is the read the association named first, and it is the
     | sharpest one in the system: somebody hands it a particular person's
     | identity number and it answers whether that person is on file. Nothing
     | recorded who had asked, or about whom.
     |
     | The screen and the partner API both come through here, so there is one
     | place to write it rather than two to keep in step.
     |
     | The number itself is never written down (rule 10). The row says who
     | asked, when, and which file answered — the file is named by its own id,
     | the way every other row in this log names its subject. A lookup that
     | found nothing is logged too, with no subject: a hundred misses in a
     | morning is the shape of somebody fishing, and the log that cannot show
     | that is the log that misses it.
     */
    private function logTheAsking(?Beneficiary $case, ?User $askedBy): void
    {
        $entry = AuditLog::create([
            'actor_id' => $askedBy?->getKey(),
            'actor_role' => $askedBy?->role?->key,
            'action' => 'read_by_national_id',
            'entity_type' => Beneficiary::class,
            'entity_id' => $case?->getKey(),
            'before_json' => null,
            'after_json' => ['found' => $case !== null],
        ]);

        // T-437 — and counted toward the unusual-searches alert.
        app(UnusualBehaviour::class)->consider($entry);
    }

    /**
     * Hard rule 3 — an out-of-scope lookup returns four values only.
     *
     * @return array{registered:bool,has_active_assessment:bool,supported_this_period:bool,coverage:string}
     */
    public function coordinationLookup(string $nationalId, ?User $askedBy = null): array
    {
        $askedBy ??= auth()->user();
        // T-437 — the bare query: this asking is logged as a lookup below,
        // not a second time as a duplicate check.
        $case = $this->findByNationalId($nationalId);

        $this->logTheAsking($case, $askedBy);

        if (! $case) {
            return [
                'registered' => false,
                'resident' => false,
                'assessment_state' => 'none',
                'has_active_assessment' => false,
                'supported_this_period' => false,
                'coverage' => 'none',
            ];
        }

        $assessment = $case->assessments()->where('status', 'approved')->latest('id')->first();
        $coverage = app(CoverageService::class);

        // A partner association asked to tell "we assessed them and it ran
        // out" from "we never assessed them at all" (decision of 6 October).
        // The two mean different things on their side: the first says come
        // back to us, the second says start from the beginning.
        $state = match (true) {
            $assessment === null => 'none',
            ! $assessment->valid_until || $assessment->valid_until->isFuture() => 'active',
            default => 'expired',
        };

        return [
            'registered' => true,
            // T-182 — «يظهر فقط مسجلة, مقيمة, وهل مدعومة, بدون اسم أو عنوان»,
            // 29 October. «مسجلة» has always been answered across the whole
            // country, because that is what stops two associations opening one
            // family twice. «مقيمة» is the other half of the question they
            // actually ask: is she one of mine. A place, answered as a yes or
            // a no — never the place itself.
            'resident' => $this->isResidentInScopeOf($case, $askedBy),
            'assessment_state' => $state,
            // Kept beside the new value: partner systems already read it.
            'has_active_assessment' => $state === 'active',
            'supported_this_period' => $coverage->confirmedForMonth($case) > 0,
            'coverage' => $coverage->coverageLabel($case),
        ];
    }

    /**
     * T-182 — whether this family lives inside the asking account's own area.
     *
     * «الاستعلام برقم الهوية يتم ضمن منطقته كاملة»: an association coordinates
     * over its whole area, not over the files it happens to have opened, so the
     * question is asked of the area above the locality and answered down every
     * village under it.
     *
     * An account tied to no region — the administrator, a director — is tied to
     * no area either, so there is no area for the family to be inside: the
     * answer is no, and the four values beside it are unchanged. It says
     * nothing about where the family is in any case; it says whether they are
     * here, which is what a coordinating association is deciding on.
     */
    private function isResidentInScopeOf(Beneficiary $case, ?User $askedBy): bool
    {
        $own = $askedBy?->region_id
            ? Region::withoutGlobalScopes()->find($askedBy->region_id)
            : null;

        $area = $own?->ancestorOfType('area') ?? $own;

        return $area !== null
            && in_array((int) $case->region_id, Region::descendantIds($area->id), true);
    }
}
