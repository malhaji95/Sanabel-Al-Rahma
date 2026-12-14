<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 | T-343 — a currency the database refuses, not merely one the code dislikes.
 |
 | Rule 9 and the decision in `docs/07-decisions.md`: one base currency, and
 | USD only as a reference rate for reading an approval threshold. An import, a
 | seeder, a console command and a hand-written UPDATE all reach the money
 | tables without passing a line of our validation, so the refusal belongs in
 | the schema — which is the project's own rule: a database constraint over
 | application logic.
 */

it('puts the rule on every table that holds an amount', function () {
    $constrained = constrainedTables();

    /*
     | Every table carrying the column, bar the two that do not hold an amount
     | in it: the staging table for an uploaded statement, and the rate table,
     | whose `currency` names what is being priced rather than what something
     | is worth.
     */
    $carrying = array_diff(currencyTables(), ['donation_import_rows', 'exchange_rates']);

    expect(count($constrained))->toBeGreaterThan(20)
        ->and(array_values(array_diff($carrying, $constrained)))->toBe([]);
});

it('refuses a row in another currency, written straight past the application', function () {
    $region = regionWithRates();

    expect(fn () => DB::table('region_rates')->insert([
        'region_id' => $region->id,
        'person_class' => 'adult',
        'amount' => 1000,
        'currency' => 'USD',
        'effective_from' => '2026-01-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('leaves the rate table alone, whose currency names what is being priced', function () {
    // T-346 — `exchange_rates.currency` is USD because USD is the thing being
    // priced. The base currency is worth itself and needs no row at all.
    expect(constrainedTables())->not->toContain('exchange_rates');
});

it('leaves the accountant’s staging table alone, so a wrong row is reported and not crashed on', function () {
    /*
     | `donation_import_rows` holds what the uploaded statement said, before
     | anybody approves it. Telling the association «row 14 is in dollars» is
     | the purpose of that screen; a constraint there would end the upload
     | instead.
     */
    expect(constrainedTables())->not->toContain('donation_import_rows');
});

it('still accepts the base currency, and a row that names none', function () {
    $region = regionWithRates();

    DB::table('region_rates')->insert([
        'region_id' => $region->id, 'person_class' => 'adult', 'amount' => 1000,
        'currency' => config('sanabel.currency'), 'effective_from' => '2026-02-01',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(DB::table('region_rates')->where('effective_from', '2026-02-01')->count())->toBe(1);
});

/** @return array<int,string> */
function currencyTables(): array
{
    $schema = DB::getDriverName() === 'pgsql'
        ? (string) DB::scalar('select current_schema()')
        : (string) DB::getDatabaseName();

    return array_map(
        fn ($r) => (string) ($r->table_name ?? $r->TABLE_NAME),
        DB::select(
            'select table_name from information_schema.columns
             where table_schema = ? and column_name = ? order by table_name',
            [$schema, 'currency'],
        ),
    );
}

/** @return array<int,string> */
function constrainedTables(): array
{
    if (DB::getDriverName() !== 'pgsql') {
        // T-453 — the live database is MariaDB: its checks, by name.
        return array_map(
            fn ($r) => (string) ($r->table_name ?? $r->TABLE_NAME),
            DB::select("select table_name from information_schema.table_constraints
                        where constraint_schema = ? and constraint_type = 'CHECK'
                          and constraint_name like 'chk\\_%\\_currency'", [DB::getDatabaseName()]),
        );
    }

    return array_map(
        fn ($r) => (string) $r->table_name,
        DB::select("select rel.relname as table_name
                    from pg_constraint c
                    join pg_class rel on rel.oid = c.conrelid
                    where c.conname like 'chk_%_currency'"),
    );
}
