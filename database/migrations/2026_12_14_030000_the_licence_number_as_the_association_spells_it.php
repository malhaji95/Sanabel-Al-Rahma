<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-439 — the association approved its footer line word for word, and it
 | spells the licence number «3100/ت/ر/ق». The default in config follows it,
 | but a database seeded earlier holds the old spelling in its settings row,
 | and the seeder never overwrites a row that exists.
 |
 | So the row moves here — only when it still holds exactly the spelling the
 | seeder wrote. Anything else was typed on the settings screen by the
 | association, and what they typed is theirs.
 |
 | `value_json` is a json column written by Eloquent's array cast, so the
 | stored text is a JSON string with its Arabic escaped. It is compared
 | decoded, and written back the way the cast would write it.
 |
 | Data only, and safe to run twice. Nothing to undo: going back would
 | overwrite a number the association approved.
 */
return new class extends Migration
{
    private const OLD = 'ت ر/ق/3100';

    private const NEW = '3100/ت/ر/ق';

    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'association_licence_no')->first();

        if (! $row || json_decode((string) $row->value_json, true) !== self::OLD) {
            return;
        }

        DB::table('settings')->where('id', $row->id)->update([
            'value_json' => json_encode(self::NEW),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        //
    }
};
