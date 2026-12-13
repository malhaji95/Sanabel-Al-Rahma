<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-430 — «نعتمد القائمة الرئيسية بالترتيب التالي: الحالات، الفزعات،
 | الكفالات، أبواب العطاء، المسار الصحي، المسار التطوعي، براعم سنابل الوفاء،
 | سفير سنابل الوفاء، أطلق فزعتك، تسجيل الدخول. مع إبراز «أطلق فزعتك» بشكل
 | مميز», 13 December, and the bar is to be theirs to change from the panel.
 |
 | The bar has been rows since T-89 (`content_cards`, block `nav_link`), so
 | the rows stay where they are and gain two columns: whether a row is drawn
 | as the one distinct button, and which door of the platform it follows
 | when the association closes that door.
 |
 | Then the ten, in their order, on the database they are running. This is
 | a migration and not the seeder for the reason T-353 gives: the seeder does
 | not run on their site, and a firstOrCreate changes no title that exists.
 |
 | Each item is found by any name it has carried, or by a link a release
 | wrote for it — matched whole, so «/cases?zakat=1» is never taken for
 | «الحالات». A link they typed is theirs and stays. The four whose page does
 | not exist yet (التطوع، البراعم، السفير، أطلق فزعتك) are created hidden
 | and with no link; a row of theirs that is already switched on is not
 | switched off. Every other row on the bar is hidden, never deleted, and a
 | soft-deleted row is left where it lies.
 |
 | `down()` drops the two columns only. Names and order are left as they
 | are: from here on they are the association's, edited from the panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('content_cards', 'is_highlighted')) {
            Schema::table('content_cards', function (Blueprint $table) {
                $table->boolean('is_highlighted')->default(false);
            });
        }

        if (! Schema::hasColumn('content_cards', 'feature_flag')) {
            Schema::table('content_cards', function (Blueprint $table) {
                // A key of config('sanabel.features'). Named so as not to be
                // read as the block called `feature`.
                $table->string('feature_flag')->nullable();
            });
        }

        $claimed = [];

        foreach ($this->items() as $index => $item) {
            $claimed[] = $this->place($item, $index + 1, $claimed);
        }

        DB::table('content_cards')
            ->where('block', 'nav_link')
            ->whereNull('deleted_at')
            ->whereNotIn('id', $claimed)
            ->where('is_published', true)
            ->update(['is_published' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (['is_highlighted', 'feature_flag'] as $column) {
            if (Schema::hasColumn('content_cards', $column)) {
                Schema::table('content_cards', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    /**
     * @param  array<string,mixed>  $item
     * @param  array<int,int>  $claimed  rows already given to an earlier item
     */
    private function place(array $item, int $order, array $claimed): int
    {
        $names = $item['names'];
        $links = $item['links'];

        $rows = DB::table('content_cards')
            ->where('block', 'nav_link')
            ->whereNull('deleted_at')
            ->whereNotIn('id', $claimed)
            ->where(function ($q) use ($names, $links) {
                $q->whereIn('title_ar', $names);

                if ($links !== []) {
                    $q->orWhereIn('link', $links);
                }
            })
            ->orderBy('id')
            ->get();

        // A row carrying one of its names comes before one that only shares
        // its link, and an earlier name before a later one.
        $row = $rows->sortBy(function ($row) use ($names) {
            $at = array_search($row->title_ar, $names, true);

            return [$at === false ? count($names) : $at, $row->id];
        })->first();

        if ($row === null) {
            return DB::table('content_cards')->insertGetId([
                'block' => 'nav_link',
                'title_ar' => $item['title'],
                'link' => $item['link'],
                'is_published' => $item['shown'],
                'is_highlighted' => $item['highlighted'],
                'sort_order' => $order,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $changes = [
            'title_ar' => $item['title'],
            'sort_order' => $order,
            'is_highlighted' => $item['highlighted'],
            'updated_at' => now(),
        ];

        // Their page exists, and the association asked for it on the bar.
        // A page that does not exist yet is left as the row already is.
        if ($item['shown']) {
            $changes['is_published'] = true;
        }

        if ($row->link === null || $row->link === '' || in_array($row->link, $links, true)) {
            $changes['link'] = $item['link'];
        }

        DB::table('content_cards')->where('id', $row->id)->update($changes);

        return (int) $row->id;
    }

    /**
     * The ten, in their order.
     *
     * `names` is every name the row has been known by; `links` every link a
     * release wrote for it, which is what may be replaced.
     *
     * @return array<int,array<string,mixed>>
     */
    private function items(): array
    {
        return [
            $this->item('الحالات', '/cases', ['/cases']),
            $this->item('الفزعات', '/campaigns', ['/campaigns'], ['فزعة', 'الحملات', 'حملات']),
            $this->item('الكفالات', '/sponsorships', ['/sponsorships', '/cases?supportType=monthly'], ['كفالات']),
            // The band of giving doors on the home page, the same target the
            // drawer has used since T-327.
            $this->item('أبواب العطاء', '/#zakat', ['/#zakat']),
            $this->item('المسار الصحي', '/#health', ['/#health']),
            $this->item('المسار التطوعي', null, [], shown: false),
            $this->item('براعم سنابل الوفاء', null, [], shown: false),
            $this->item('سفير سنابل الوفاء', null, [], shown: false),
            $this->item('أطلق فزعتك', null, [], shown: false, highlighted: true),
            $this->item('تسجيل الدخول', '/login', ['/login'], ['تسجيل دخول/حساب جديد']),
        ];
    }

    /** @return array<string,mixed> */
    private function item(
        string $title,
        ?string $link,
        array $links,
        array $was = [],
        bool $shown = true,
        bool $highlighted = false,
    ): array {
        return [
            'title' => $title,
            'link' => $link,
            'links' => $links,
            'names' => [$title, ...$was],
            'shown' => $shown,
            'highlighted' => $highlighted,
        ];
    }
};
