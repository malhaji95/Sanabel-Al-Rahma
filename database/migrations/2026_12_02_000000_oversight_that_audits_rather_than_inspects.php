<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-333 — «اعادة تسمية الرقابة والتفتيش إلى الرقابة والتدقيق», 2 December.
 |
 | The committee's own name, as the association now writes it. Two rows carry
 | it: the footer page the public opens, and the role label in the panel.
 |
 | A migration rather than a seeder edit alone, because the page is written
 | with firstOrCreate — the seeder would name a fresh installation correctly
 | and leave the live site saying «التفتيش» for ever. The roles are written
 | with updateOrCreate and would have followed a reseed, but they are renamed
 | here too so that one deployment settles both and neither depends on
 | remembering to run a seeder.
 |
 | Matched on the old wording, so a name the association has since edited by
 | hand is left exactly as they wrote it.
 */
return new class extends Migration
{
    private const OLD_PAGE = 'لجنة الرقابة والتفتيش الداخلي';

    private const NEW_PAGE = 'لجنة الرقابة والتدقيق الداخلي';

    private const OLD_ROLE = 'مدير لجنة الرقابة والتفتيش';

    private const NEW_ROLE = 'مدير لجنة الرقابة والتدقيق';

    public function up(): void
    {
        DB::table('pages')
            ->where('slug', 'internal-oversight')
            ->where('title_ar', self::OLD_PAGE)
            ->update(['title_ar' => self::NEW_PAGE]);

        DB::table('roles')
            ->where('key', 'oversight_director')
            ->where('name_ar', self::OLD_ROLE)
            ->update(['name_ar' => self::NEW_ROLE]);
    }

    public function down(): void
    {
        DB::table('pages')
            ->where('slug', 'internal-oversight')
            ->where('title_ar', self::NEW_PAGE)
            ->update(['title_ar' => self::OLD_PAGE]);

        DB::table('roles')
            ->where('key', 'oversight_director')
            ->where('name_ar', self::NEW_ROLE)
            ->update(['name_ar' => self::OLD_ROLE]);
    }
};
