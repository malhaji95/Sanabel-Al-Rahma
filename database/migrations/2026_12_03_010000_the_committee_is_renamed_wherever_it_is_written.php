<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-340 — finishing the rename T-333 began, and correcting how it was done.
 |
 | «اعادة تسمية الرقابة والتفتيش إلى الرقابة والتدقيق», 2 December. T-333
 | renamed the committee and changed nothing on the live site. Two mistakes,
 | and the second is the one worth writing down.
 |
 | The first: it looked in two tables and the name lives in four. The footer
 | link is a `content_cards` row, the page's own sections are `page_sections`
 | rows, and neither was touched — so the footer said «التفتيش» while the page
 | it opened was supposed to say «التدقيق».
 |
 | The second, and the real one: it matched on a whole string it had guessed.
 | `OLD_PAGE` was «لجنة الرقابة والتفتيش الداخلي», which is what the seeder
 | writes; the live row said «الرقابة والتفتيش», because somebody had shortened
 | it by hand months ago. The guard meant to protect a hand-edited name
 | silently protected every row from being renamed at all, and the migration
 | ran, reported success and did nothing.
 |
 | So this one replaces the phrase wherever the phrase appears, and leaves the
 | rest of the sentence as whoever wrote it wrote it. «ما دور لجنة الرقابة
 | والتفتيش؟» becomes «ما دور لجنة الرقابة والتدقيق؟» and keeps its question
 | mark. A name that does not contain the phrase is not touched, which is the
 | protection T-333 was reaching for and missed.
 */
return new class extends Migration
{
    private const OLD = 'الرقابة والتفتيش';

    private const NEW = 'الرقابة والتدقيق';

    /** table => columns that may carry the name. */
    private const PLACES = [
        'pages' => ['title_ar', 'body_ar'],
        'page_sections' => ['title_ar', 'body_ar'],
        'content_cards' => ['title_ar', 'body_ar'],
        'roles' => ['name_ar'],
        'posts' => ['title_ar', 'body_ar'],
    ];

    public function up(): void
    {
        $this->swap(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->swap(self::NEW, self::OLD);
    }

    private function swap(string $from, string $to): void
    {
        foreach (self::PLACES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                /*
                 | REPLACE() rather than reading each row and writing it back:
                 | both PostgreSQL and MySQL have it, it touches only the rows
                 | that carry the phrase, and it cannot race with somebody
                 | editing a different row at the same moment.
                 */
                DB::table($table)
                    ->where($column, 'like', '%'.$from.'%')
                    ->update([$column => DB::raw(
                        'REPLACE('.$column.', '.DB::getPdo()->quote($from).', '.DB::getPdo()->quote($to).')'
                    )]);
            }
        }
    }
};
