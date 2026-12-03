<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-343 — one currency, refused by the database and not only by the code.
 |
 | Promised to the association and never built. Rule 9 says money is an integer
 | in the smallest unit with a `currency` column beside it, and the decision of
 | `docs/07-decisions.md` is that there is one base currency; USD exists only
 | as a reference rate for reading an approval threshold, never as a stored
 | amount. Twenty-seven tables carry that column, every one of them defaulting
 | to the base, and nothing but habit kept a second currency out.
 |
 | «Prefer a database constraint over application logic» is the project's own
 | rule, and this is the clearest case of it: a row in another currency is not
 | a validation failure to report, it is a row that must not exist. An import,
 | a seeder, a console command and a hand-written UPDATE all reach these tables
 | without passing a single line of our validation.
 |
 | `donation_import_rows` is deliberately NOT constrained. It stages what an
 | accountant's spreadsheet said, before anybody approves it, and telling the
 | association «this row is in the wrong currency» is the whole purpose of that
 | screen. A constraint there would crash the upload instead of reporting it.
 |
 | The base currency is written into the constraint as a literal, because that
 | is what a CHECK can hold. Changing it is a migration, which is right: it is
 | not a setting somebody should be able to flip on a Tuesday.
 */
return new class extends Migration
{
    /*
     | Two tables carry the column without holding an amount in it.
     |
     | `donation_import_rows` stages what an accountant's spreadsheet said,
     | before anybody approves it, and telling the association «row 14 is in
     | dollars» is the whole purpose of that screen.
     |
     | `exchange_rates` (T-346) names the currency it is pricing. Constraining
     | it to the base currency would empty the table of its meaning: a rate for
     | the base currency against itself is the number one, and nobody needs a
     | row to say so.
     */
    private const NOT_OURS = ['donation_import_rows', 'exchange_rates'];

    public function up(): void
    {
        $currency = (string) config('sanabel.currency', 'SYP');

        foreach ($this->tables() as $table) {
            $this->refuseExisting($table, $currency);

            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (currency IS NULL OR currency = %s)',
                $table,
                $this->name($table),
                DB::getPdo()->quote($currency),
            ));
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $table) {
            DB::statement(sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, $this->name($table)));
        }
    }

    /**
     * Every table carrying the column, read from the schema rather than listed
     * here: a table added later gets the rule without anybody remembering.
     *
     * @return array<int,string>
     */
    private function tables(): array
    {
        $rows = DB::select(
            'select table_name from information_schema.columns
             where table_schema = ? and column_name = ? order by table_name',
            [$this->schema(), 'currency'],
        );

        return array_values(array_diff(
            array_map(fn ($r) => (string) ($r->table_name ?? $r->TABLE_NAME), $rows),
            self::NOT_OURS,
        ));
    }

    private function schema(): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => (string) DB::scalar('select current_schema()'),
            default => (string) DB::getDatabaseName(),
        };
    }

    private function name(string $table): string
    {
        return 'chk_'.$table.'_currency';
    }

    /**
     * A row already in another currency would make the ALTER fail with a
     * message naming a constraint nobody has heard of. This says which table
     * and which values, so whoever reads the failed deploy can act on it.
     */
    private function refuseExisting(string $table, string $currency): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $strays = DB::table($table)
            ->whereNotNull('currency')
            ->where('currency', '!=', $currency)
            ->distinct()
            ->pluck('currency')
            ->all();

        if ($strays !== []) {
            throw new RuntimeException(
                "Table {$table} holds amounts in ".implode(', ', $strays)
                .", and the base currency is {$currency}. Correct those rows before this release."
            );
        }
    }
};
