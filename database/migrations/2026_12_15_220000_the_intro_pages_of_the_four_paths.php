<?php

use App\Models\ContentCard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-478 — «المطلوب إظهار جميع المسارات والخدمات في القائمة الرئيسية.
 | سنزودكم بالنصوص والبنرات اللازمة، ومن طرفكم يتم تجهيز الصفحات وتنسيقها
 | وربطها بالقائمة، مع وضع عبارة «قيد التجهيز» للخدمات غير المفعلة
 | تشغيلياً», 15 December.
 |
 | T-430 left four rows of their bar hidden and with no link, because none
 | of the four had a page. Each gets one now: an ordinary CMS page (the kind
 | «من نحن» is), with three things a page could not carry before — its
 | banner (`image`, a column the table always had and nothing drew), a
 | button, and the switch «قيد التجهيز», which puts the notice on the page
 | and takes the button off it.
 |
 | Then the four rows are linked to their pages and switched on. Only a row
 | still without a link is touched: one the association has given a link of
 | its own since is theirs, and so is a page already living at the slug. A
 | soft-deleted row or page is left where it lies; nothing is deleted.
 |
 | «جميع المسارات والخدمات» takes in two rows T-430 hid that have a page
 | already: «الهدايا» (/gift, the door `gift`) and «مسار الكفاية»
 | (/sufficiency-path). A hidden row still under its name and its address is
 | switched on and moved to the end of the bar; where neither its name nor
 | its address is on any row, deleted or not, it is written there. A row the
 | association renamed, relinked, switched on or deleted is left. The end of
 | the bar is before «تسجيل الدخول» while the sign-in row is still the last
 | one shown, as T-430 put it: the two go in ahead of it and it moves after
 | them. A bar the association has reordered keeps its order, and the two
 | follow its last row.
 |
 | A page is written with its opening line alone. What it waits for is said
 | by «قيد التجهيز»; a line saying the association has not sent its text
 | would be a note to ourselves printed for the public.
 |
 | `down()` drops the three new columns only; the pages and the rows are the
 | association's from here on. So a run after a rollback finds the four
 | pages already there and puts «قيد التجهيز» back on them as it creates the
 | switch, rather than leaving them with the column's default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pages', 'is_preparing')) {
            Schema::table('pages', function (Blueprint $table) {
                $table->boolean('is_preparing')->default(false);
            });

            // After a rollback the pages outlive the switch: theirs again.
            DB::table('pages')
                ->where(fn ($q) => $q->whereIn('slug', array_column($this->paths(), 1))
                    ->orWhereIn('body_ar', array_column($this->paths(), 2)))
                ->update(['is_preparing' => true]);
        }

        if (! Schema::hasColumn('pages', 'cta_label_ar')) {
            Schema::table('pages', function (Blueprint $table) {
                $table->string('cta_label_ar')->nullable();
                $table->string('cta_link')->nullable();
            });
        }

        foreach ($this->paths() as $index => [$title, $slug, $lead, $door]) {
            // Any page at the slug, deleted or not, is the association's.
            if (! DB::table('pages')->where('slug', $slug)->exists()) {
                DB::table('pages')->insert([
                    'slug' => $slug,
                    'title_ar' => $title,
                    'body_ar' => $lead,
                    'is_published' => true,
                    'is_preparing' => true,
                    'sort_order' => 20 + $index,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $changes = ['link' => '/'.$slug, 'is_published' => true, 'updated_at' => now()];

            // «أطلق فزعتك» goes with فزعة, as T-430 meant it to.
            if ($door !== null) {
                $changes['feature_flag'] = $door;
            }

            DB::table('content_cards')
                ->where('block', 'nav_link')
                ->whereNull('deleted_at')
                ->where('title_ar', $title)
                ->where(fn ($q) => $q->whereNull('link')->orWhere('link', ''))
                ->update($changes);
        }

        $this->showOnTheBar('الهدايا', '/gift', 'gift');
        $this->showOnTheBar('مسار الكفاية', '/sufficiency-path', null);
    }

    public function down(): void
    {
        foreach (['is_preparing', 'cta_label_ar', 'cta_link'] as $column) {
            if (Schema::hasColumn('pages', $column)) {
                Schema::table('pages', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    /**
     * A row T-430 hid although its page exists: switched on at the end of
     * the bar while it is still hidden under its name and its address, or
     * written there when no row, deleted or not, carries either. While the
     * sign-in row is the last one shown, the end is just before it, and the
     * sign-in row moves after the row put there.
     */
    private function showOnTheBar(string $title, string $link, ?string $door): void
    {
        $rows = fn () => DB::table('content_cards')->where('block', 'nav_link');

        $end = (int) $rows()->whereNull('deleted_at')->max('sort_order') + 1;
        $changes = ['link' => $link, 'is_published' => true, 'sort_order' => $end, 'updated_at' => now()];

        if ($door !== null) {
            $changes['feature_flag'] = $door;
        }

        $signIn = $this->signInRowIfLast();

        if (! $rows()->where(fn ($q) => $q->where('title_ar', $title)->orWhere('link', $link))->exists()) {
            DB::table('content_cards')->insert($changes + [
                'block' => 'nav_link',
                'title_ar' => $title,
                'is_highlighted' => false,
                'created_at' => now(),
            ]);
        } else {
            $shown = $rows()
                ->whereNull('deleted_at')
                ->where('title_ar', $title)
                ->where('is_published', false)
                ->where(fn ($q) => $q->whereNull('link')->orWhere('link', '')->orWhere('link', $link))
                ->update($changes);

            if ($shown === 0) {
                return;
            }
        }

        if ($signIn !== null) {
            DB::table('content_cards')->where('id', $signIn)
                ->update(['sort_order' => $end + 1, 'updated_at' => now()]);
        }
    }

    /**
     * The sign-in row (found by where it leads, as the bar finds it) when it
     * is still the last row shown on the bar; null once the association has
     * put another row after it, hidden it or deleted it.
     */
    private function signInRowIfLast(): ?int
    {
        $last = DB::table('content_cards')
            ->where('block', 'nav_link')
            ->whereNull('deleted_at')
            ->where('is_published', true)
            ->orderByDesc('sort_order')
            ->orderByDesc('id')
            ->first(['id', 'link']);

        if ($last === null || ! (new ContentCard)->forceFill(['link' => $last->link])->opensAccount()) {
            return null;
        }

        return (int) $last->id;
    }

    /**
     * The four, by the names T-430 gave their rows: title, slug, the line
     * that opens the page until the association sends its own, and the door
     * of the platform the row follows.
     *
     * @return array<int,array{0:string,1:string,2:string,3:?string}>
     */
    private function paths(): array
    {
        return [
            ['المسار التطوعي', 'volunteer', 'بابٌ لمن يرغب أن يُسهم بوقته وخبرته في خدمة الأسر مع سنابل الوفاء.', null],
            ['براعم سنابل الوفاء', 'baraem', 'مسارٌ يتعلّم فيه الأطفال العطاء مع أوليائهم في سنابل الوفاء.', null],
            ['سفير سنابل الوفاء', 'ambassador', 'سفراء سنابل الوفاء ينشرون فرص الخير برابطٍ شخصي يصل به من يعرفونهم إلى المنصة.', null],
            ['أطلق فزعتك', 'launch-campaign', 'بابٌ لإطلاق فزعةٍ يجتمع حولها العطاء لحاجةٍ تعرفها.', 'campaigns'],
        ];
    }
};
