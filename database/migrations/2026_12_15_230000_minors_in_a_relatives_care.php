<?php

use App\Models\Beneficiary;
use App\Services\IdentityFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-484 — «أثناء إضافة الحالات واجهتنا مشكلة في تسجيل الأيتام القاصرين…
 | ويكون الأطفال تحت رعاية الجد أو الجدة أو العم أو العمة أو الخال أو
 | الخالة», 15 December.
 |
 | Two columns, no new kind of file.
 |
 | `beneficiaries.applicant_capacity` — «صفة صاحب الطلب»: the applicant is
 | either one of the family in need (every file today) or the adult who cares
 | for the minors on the file and receives on their behalf. A CHECK holds it
 | to the two values; the column has no foreign key, so MariaDB takes it.
 |
 | `household_members.national_id_hash` — the member's identity number as the
 | applicant's has been since T-16: an HMAC, so the same child sitting in two
 | files can be found without decrypting every row. Indexed and not unique:
 | siblings without numbers are all null, and the rule that a person sits in
 | one live file at a time depends on the file's status, which an index
 | cannot read. Filled here for the rows already written, in chunks, in PHP —
 | the number is decrypted, hashed and dropped, never logged (rule 10). A
 | second run touches only rows still without a hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('beneficiaries', 'applicant_capacity')) {
            Schema::table('beneficiaries', function (Blueprint $t) {
                $t->string('applicant_capacity', 32)->default('in_need');
            });

            DB::statement('ALTER TABLE beneficiaries ADD CONSTRAINT beneficiaries_applicant_capacity_known'
                ." CHECK (applicant_capacity IN ('in_need', 'minors_caretaker'))");
        }

        if (! Schema::hasColumn('household_members', 'national_id_hash')) {
            Schema::table('household_members', function (Blueprint $t) {
                $t->string('national_id_hash', 64)->nullable()->index();
            });
        }

        $this->backfill();
    }

    /** Idempotent: only rows that hold a number and no hash yet. */
    private function backfill(): void
    {
        DB::table('household_members')
            ->whereNotNull('national_id_encrypted')
            ->whereNull('national_id_hash')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        $digits = (string) IdentityFormat::digits(Crypt::decryptString($row->national_id_encrypted));
                    } catch (Throwable) {
                        // A value that does not decrypt under this key is not
                        // a number this system can compare; left unhashed.
                        continue;
                    }

                    if ($digits === '') {
                        continue;
                    }

                    DB::table('household_members')
                        ->where('id', $row->id)
                        ->update(['national_id_hash' => Beneficiary::hashNationalId($digits)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('household_members', 'national_id_hash')) {
            Schema::table('household_members', function (Blueprint $t) {
                $t->dropIndex(['national_id_hash']);
                $t->dropColumn('national_id_hash');
            });
        }

        if (Schema::hasColumn('beneficiaries', 'applicant_capacity')) {
            DB::statement('ALTER TABLE beneficiaries DROP CONSTRAINT beneficiaries_applicant_capacity_known');

            Schema::table('beneficiaries', function (Blueprint $t) {
                $t->dropColumn('applicant_capacity');
            });
        }
    }
};
