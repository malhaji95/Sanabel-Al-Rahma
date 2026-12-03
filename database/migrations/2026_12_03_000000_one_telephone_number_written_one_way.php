<?php

use App\Models\Donor;
use App\Services\IdentityFormat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-339 — «رقم الجوال لازم يكون فيه مفتاح الدولة والرقم حتى ما يصير تعارض»,
 | 3 December.
 |
 | `Donor::hashPhone` now writes the number in full before hashing it, so that
 | a donor who gave as 0931234567 and registers as +963 931 234 567 is one
 | row. Every hash already in the table was computed under the old rule, and
 | left alone they would all stop matching — the donor would register and be
 | told, in effect, that they had never given.
 |
 | So the rows are re-hashed here, from `phone_encrypted`, which the
 | application can read. Nothing else about a row changes: no name, no
 | donation, no link to an account. A row whose number cannot be read is left
 | exactly as it is rather than guessed at.
 |
 | Reversible: `down()` puts the old hash back by the old rule, so a release
 | can be rolled back without stranding the rows this touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rewrite(fn (string $digits): string => (string) IdentityFormat::msisdn($digits));
    }

    public function down(): void
    {
        // The rule as it stood before: the digits, and nothing more.
        $this->rewrite(fn (string $digits): string => $digits);
    }

    /** @param  callable(string): string  $normalise */
    private function rewrite(callable $normalise): void
    {
        $key = (string) config('app.key');

        Donor::withTrashed()
            ->whereNotNull('phone_encrypted')
            ->chunkById(200, function ($donors) use ($normalise, $key) {
                foreach ($donors as $donor) {
                    try {
                        $phone = (string) $donor->phone_encrypted;
                    } catch (Throwable) {
                        // Encrypted under a key this application no longer
                        // holds. Rewriting its hash from nothing would be a
                        // guess, and a wrong hash is worse than a stale one.
                        continue;
                    }

                    $digits = IdentityFormat::digits($phone);

                    if ($digits === null) {
                        continue;
                    }

                    // Written straight, not through the model: this is a
                    // correction to a derived column and not an edit anybody
                    // made, so it carries no audit row and no timestamp.
                    DB::table('donors')
                        ->where('id', $donor->getKey())
                        ->update(['phone_hash' => hash_hmac('sha256', $normalise($digits), $key)]);
                }
            });
    }
};
