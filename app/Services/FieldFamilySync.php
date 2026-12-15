<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Region;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * T-351 — a family filled in with no signal, arriving.
 *
 * The device sends what the schema described: a bag of values keyed by table,
 * and a bag of rows for the repeating lists. This writes them, and refuses
 * everything else.
 *
 * Three rules hold the whole thing up.
 *
 * It writes only columns the schema names. The payload came from a telephone
 * that may have been lost, rooted or simply tampered with, and `status`,
 * `approved_by` and `endorsed_at` are not on any screen a delegate sees. The
 * schema is the allowlist, so a column nobody put on a form cannot arrive from
 * one.
 *
 * It writes only inside the delegate's own subtree, whatever region the
 * payload names — «المناديب يقدر يطلع على بيانات قريته فقط».
 *
 * And it computes no score. The engine reads reference tables that are not on
 * the device, so a figure worked out there would be a figure worked out from
 * nothing. The file arrives waiting to be assessed, which is what it is.
 */
class FieldFamilySync
{
    /** The rows of the family last synced that could not be written. */
    public array $droppedRows = [];

    public function __construct(private readonly DuplicateService $duplicates) {}

    /**
     * @param  array<string,mixed>  $payload  one queued family
     */
    public function sync(array $payload, User $delegate): Beneficiary
    {
        $clientUuid = (string) $payload['client_uuid'];

        // Idempotent by design: a push repeated after a flaky connection
        // returns the family it already made.
        $existing = Beneficiary::withoutGlobalScopes()->where('client_uuid', $clientUuid)->first();

        if ($existing) {
            $this->droppedRows = [];

            return $existing;
        }

        $this->droppedRows = [];

        /*
         | T-16 put a unique index on the national number, so a household can
         | hold one file and no more. Two delegates in neighbouring villages,
         | each with no signal, can still file the same household — and the
         | second cannot be written.
         |
         | The association's answer of 3 December was that the second should
         | arrive flagged rather than refused. The database says otherwise, and
         | the index is the thing that stops the same family being supported
         | twice, so it stands. What this does instead is refuse it by name:
         | the delegate is told the household already holds file F-123, which
         | is more use than a flag they would never see.
         */
        $alreadyFiled = $this->duplicates->existingFile(
            (string) ($payload['values']['beneficiaries']['national_id_encrypted'] ?? ''),
            // T-437 — a search by national ID, counted against who sent it.
            $delegate,
        );

        if ($alreadyFiled) {
            throw new \RuntimeException(__('sanabel.field.already_filed', [
                'file' => $alreadyFiled->file_number,
            ]));
        }

        /*
         | T-352 — the family's permission to be in this system at all.
         |
         | T-131 put this on the desk: no study leaves `draft` without both
         | «الاطلاع» and «الموافقة». The guard read the status it was moving
         | from, and a family filed here was never a draft — it arrives
         | `verified` — so neither was ever asked for. The guard in the model
         | now covers a file born past draft as well, and this says the same
         | thing in words a delegate in a village can act on.
         |
         | `false` is not a missing answer, so `missingRequired` is the wrong
         | instrument: a family that was asked and declined must not be filed
         | either. Both must be `true`.
         */
        $asked = (array) ($payload['values']['beneficiaries'] ?? []);

        if (($asked['privacy_policy_seen'] ?? null) !== true || ($asked['privacy_consent'] ?? null) !== true) {
            throw new \RuntimeException(__('sanabel.field.consent_required'));
        }

        /*
         | T-375 — and the number the delegate wrote on the paper.
         |
         | `file_number` is a box on the field form, typed in a house with no
         | signal and no way to ask what the next number is. Two delegates in
         | two villages can therefore choose the same one, and the unique
         | index that stops a number meaning two families is what refuses the
         | second — in Postgres's own words, which is what a delegate was
         | being shown: nine hundred characters of SQL carrying the family's
         | own answers and the hash of their national number.
         |
         | Refused by name instead, exactly as a household already filed is
         | (above). The device keeps the file, the delegate changes one box.
         */
        $wanted = trim((string) ($payload['values']['beneficiaries']['file_number'] ?? ''));

        if ($wanted !== '' && Beneficiary::withoutGlobalScopes()->where('file_number', $wanted)->exists()) {
            throw new \RuntimeException(__('sanabel.field.file_number_taken', ['file' => $wanted]));
        }

        $this->refuseMinorOrHeldElsewhere($payload, $delegate);

        $schema = $this->schema($delegate);
        $own = $this->allowed($schema, 'beneficiaries');
        $values = Arr::only((array) ($payload['values']['beneficiaries'] ?? []), $own);

        $values['region_id'] = $this->regionWithin($delegate, $values['region_id'] ?? null);

        /*
         | Every field the schema calls required is a column the database
         | refuses empty — the one was derived from the other — so a family
         | missing one cannot be written at all, and «arrives as a draft» is
         | not a state that exists for it.
         |
         | So it is refused by name. The device keeps the file (T-348), the
         | delegate is told which box to go back to, and nothing is lost: the
         | alternative is a Postgres NOT NULL violation, which says the same
         | thing in a language nobody in a village reads.
         */
        $missing = $this->missingRequired($schema, $payload);

        if ($missing !== []) {
            throw new \RuntimeException(__('sanabel.field.missing_fields', [
                'fields' => implode('، ', $missing),
            ]));
        }

        return DB::transaction(function () use ($values, $payload, $delegate, $clientUuid, $schema, $wanted) {
            $family = Beneficiary::create([
                ...$this->clean($values),
                ...$this->applicantDependency($values),

                /*
                 | T-403 — والرقمُ من الخادم, لا من يدِ المندوب.
                 |
                 | «رقم الملف لازم يتم توليده تلقائيا», ١١ ديسمبر. وكانَ صندوقاً
                 | إلزامياً يُكتَبُ في بيتٍ بلا شبكةٍ ولا طريقَ لسؤالِ ما الرقمُ
                 | التالي, ومن هنا جاءَ عطبُ T-375: قريتانِ تختارانِ الرقمَ
                 | نفسَه, والثانيةُ تُرَدُّ بعدَ أن أُنجِزَ العمل.
                 |
                 | فالرقمُ يُعطى هنا, داخلَ العملِ نفسِه الذي يكتبُ الصفَّ,
                 | فلا تصادمَ ولا كتابةَ يدوية. والحارسُ أعلاه يبقى لملفٍّ
                 | يحملُ رقماً قديماً جاءَ من دفترٍ ورقيّ.
                 */
                'file_number' => $wanted !== '' ? $wanted : Beneficiary::nextFileNumber(),

                'client_uuid' => $clientUuid,
                'national_id_hash' => Beneficiary::hashNationalId((string) ($values['national_id_encrypted'] ?? '')),
                'source' => 'field',
                'created_by' => $delegate->getKey(),

                /*
                 | A delegate who filled this in was standing in the house, so
                 | the field verification is done and the file waits for the
                 | area supervisor — the association's decision of 3 December.
                 | A file that could not be completed never reaches this line:
                 | it is refused above, by the name of the box left empty.
                 |
                 | `field_verified_by` also keeps the separation of duties: the
                 | hand that verified cannot be the hand that endorses.
                 */
                'status' => 'verified',
                'field_verified_by' => $delegate->getKey(),
                'field_verified_at' => now(),
            ]);

            $dropped = [];

            foreach ($schema as $groups) {
                foreach ($groups as $group) {
                    if (! ($group['repeats'] ?? false)) {
                        continue;
                    }

                    $dropped = [
                        ...$dropped,
                        ...$this->writeRows($family, $group, $payload['rows'][$group['table']] ?? []),
                    ];
                }
            }

            /*
             | T-482 — a file has somebody the support is for. Thrown inside
             | the transaction, so nothing of this family is kept, and the
             | device is told why and keeps the file for the delegate.
             */
            if ($family->refresh()->householdSize() === 0) {
                throw new \RuntimeException(__('sanabel.beneficiary.nobody_in_need'));
            }

            // A family with a row nobody could write is not a finished study,
            // whatever its own fields say.
            if ($dropped !== []) {
                $family->forceFill([
                    'status' => 'draft',
                    'field_verified_by' => null,
                    'field_verified_at' => null,
                ])->save();
            }

            $this->droppedRows = $dropped;

            /*
             | Two delegates in neighbouring villages, each with no signal,
             | can file the same household. The national number says so here,
             | and the file is flagged for the supervisor rather than refused
             | or merged: refusing throws away a visit to a house, and merging
             | joins two families that may not be one.
             */
            $this->duplicates->flagIfSuspicious($family);

            return $family->refresh();
        });
    }

    /**
     * T-484 — the refusals the desk's form makes, in the same words, and a
     * «صفة صاحب الطلب» that is not on the list.
     *
     * A minor in the applicant's place is a file nobody can pay: the
     * delegate is told to file the adult caretaker instead. And a person
     * already on another live file — as its applicant or as a member — is
     * not written onto this one, so one orphan is not counted twice.
     */
    private function refuseMinorOrHeldElsewhere(array $payload, User $delegate): void
    {
        $applicant = (array) ($payload['values']['beneficiaries'] ?? []);

        // Refused by name, not by the CHECK constraint's SQL, which would
        // carry the family's own answers into the report (T-375).
        if (filled($applicant['applicant_capacity'] ?? null)
            && ! in_array($applicant['applicant_capacity'], Beneficiary::APPLICANT_CAPACITIES, true)) {
            throw new \RuntimeException(__('sanabel.field.unknown_applicant_capacity'));
        }

        if (filled($applicant['birth_date'] ?? null)
            && Carbon::parse($applicant['birth_date'])->age < Beneficiary::ADULT_FROM) {
            throw new \RuntimeException(__('sanabel.cases.minor_applicant'));
        }

        $numbers = [
            $applicant['national_id_encrypted'] ?? null,
            ...array_map(
                fn ($row) => ((array) $row)['national_id_encrypted'] ?? null,
                (array) ($payload['rows']['household_members'] ?? []),
            ),
        ];

        foreach ($numbers as $number) {
            if ($why = $this->duplicates->heldByAnotherFile((string) $number, null, $delegate)) {
                throw new \RuntimeException($why);
            }
        }
    }

    /**
     * T-433 — the form as this sender was given it: a column for a medical
     * detail they may not type is not accepted from them either.
     *
     * @return array<string,mixed>
     */
    private function schema(User $delegate): array
    {
        return MedicalAccess::fieldForm($delegate);
    }

    /**
     * The columns the study's own form offers for a table — and nothing else.
     *
     * @return array<int,string>
     */
    private function allowed(array $schema, string $table): array
    {
        $names = [];

        foreach ($schema as $groups) {
            foreach ($groups as $group) {
                if ($group['table'] !== $table) {
                    continue;
                }

                foreach ($group['fields'] as $field) {
                    $names[] = $field['name'];
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The region the family is filed in, forced into the delegate's subtree.
     *
     * A payload naming a village in another area is not an error to report to
     * a telephone that may be in a valley; it is a region the delegate may not
     * file in, and their own is the honest answer.
     */
    private function regionWithin(User $delegate, mixed $asked): int
    {
        $scope = $delegate->region_id
            ? Region::descendantIds($delegate->region_id)
            : [];

        if ($asked !== null && (in_array((int) $asked, $scope, true) || $scope === [])) {
            return (int) $asked;
        }

        return (int) ($delegate->region_id ?? $asked);
    }

    /**
     * Empty strings are not values. A telephone sends '' for every box nobody
     * touched, and '' in a date column is an error rather than a blank.
     *
     * @return array<string,mixed>
     */
    private function clean(array $values): array
    {
        return array_filter($values, fn ($value) => $value !== '' && $value !== null);
    }

    /**
     * The Arabic names of the fields the database insists on and the delegate
     * left empty.
     *
     * @return array<int,string>
     */
    private function missingRequired(array $schema, array $payload): array
    {
        $missing = [];

        foreach ($schema as $groups) {
            foreach ($groups as $group) {
                if ($group['repeats'] ?? false) {
                    continue;
                }

                foreach ($group['fields'] as $field) {
                    if (! ($field['required'] ?? false)) {
                        continue;
                    }

                    $value = $payload['values'][$group['table']][$field['name']] ?? null;

                    if ($value === null || $value === '') {
                        $missing[] = isset($field['label']) ? __($field['label']) : $field['name'];
                    }
                }
            }
        }

        return $missing;
    }

    /**
     * Writes the rows of one list, and reports the ones it could not.
     *
     * A row missing something the database insists on — a member with no year
     * of birth — cannot be written at all. Letting that fail the transaction
     * would lose the whole family, and with it the visit to the house: the
     * delegate would push a day's work and be told nothing arrived. So the row
     * is left out, the family is marked a draft, and the response names what
     * was dropped so the delegate can be told which row to finish.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<int,string> the rows that could not be written
     */
    private function writeRows(Beneficiary $family, array $group, array $rows): array
    {
        $allowed = array_column($group['fields'], 'name');
        $required = array_column(array_filter($group['fields'], fn ($f) => $f['required'] ?? false), 'name');
        $relation = $group['relation'];
        $dropped = [];

        foreach ($rows as $index => $row) {
            $clean = $this->clean(Arr::only((array) $row, $allowed));

            // A row the delegate added and left entirely empty is not a
            // household member. T-482 — and a box the form ticks by itself
            // («معال», ON) is not something the delegate wrote: a blank row
            // carries it from the moment it is added.
            if ($this->writtenByHand($group, $clean) === []) {
                continue;
            }

            $missing = array_values(array_diff($required, array_keys($clean)));

            if ($missing !== []) {
                $dropped[] = $group['relation'].'['.$index.']: '.implode(', ', $missing);

                continue;
            }

            if ($group['table'] === 'household_members') {
                $clean['dependent'] = $this->memberDependency($clean);
                $clean['is_orphan'] = $this->orphanMark($family, $clean);
            }

            $family->{$relation}()->create($clean);
        }

        return $dropped;
    }

    /**
     * T-482 — the values of a row that differ from what the form put there
     * before anybody touched it.
     *
     * @return array<string,mixed>
     */
    private function writtenByHand(array $group, array $clean): array
    {
        $defaults = [];

        foreach ($group['fields'] as $field) {
            if (array_key_exists('default', $field)) {
                $defaults[$field['name']] = $field['default'];
            }
        }

        return array_filter($clean, function ($value, $name) use ($defaults) {
            if (! array_key_exists($name, $defaults)) {
                return true;
            }

            return is_bool($defaults[$name])
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== $defaults[$name]
                : (string) $value !== (string) $defaults[$name];
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * T-482 — `dependent` is the rules' answer, from the age and the income,
     * written here as the screen writes it. The device no longer sends it:
     * the box it ticks («معال») is `counted_in_need`.
     *
     * @return array<string,bool>
     */
    private function applicantDependency(array $values): array
    {
        if (blank($values['birth_date'] ?? null)) {
            return [];
        }

        return ['dependent' => DependencyRules::isDependent(
            (int) Carbon::parse($values['birth_date'])->diffInYears(now()),
            isStudent: false,
            hasOwnIncome: (int) ($values['work_income'] ?? 0) > 0,
        )];
    }

    /**
     * T-484 — «يتيم» as the desk keeps it (FamilyAges::orphanMark): the
     * delegate's answer for a grandchild, a nephew, a brother or «أخرى»
     * under fifteen, and the head's widowhood for her own sons and
     * daughters, whatever the device sent.
     */
    private function orphanMark(Beneficiary $family, array $row): bool
    {
        $age = filled($row['birth_date'] ?? null)
            ? (int) Carbon::parse($row['birth_date'])->diffInYears(now())
            : (int) date('Y') - (int) $row['birth_year'];

        return FamilyAges::orphanMark(
            $row['relation'] ?? null,
            $age,
            $family->marital_status,
            $family->gender,
            filter_var($row['is_orphan'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    private function memberDependency(array $row): bool
    {
        return DependencyRules::isDependent(
            (int) date('Y') - (int) $row['birth_year'],
            ($row['occupation'] ?? null) === 'student',
            false,
        );
    }
}
