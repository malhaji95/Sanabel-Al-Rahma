<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-353 — «لازم يكون نفس الترتيب وكفالة حلقة قرآنية ومصلى مفقودين», 3 December,
 | against the association's own front page.
 |
 | The two doors were not missing. They were on the page under the names we
 | gave them in August — «كفالة طالب علم» and «صدقة جارية» — and a door's
 | picture carries its name drawn inside it, so a reader looking for «بناء
 | مصلى» found neither the words nor the picture. Two more read «رعاية أرملة»
 | and «زكاة واجبة» where their own page, and our own top bar, say «كفالة
 | أرملة» and «زكاة مستحقة». And the eight stood in our order, not theirs.
 |
 | Four names, one order, two pictures.
 |
 | This is a migration and not the seeder because the seeder does not run on
 | the site they have. `card()` is firstOrCreate, so a release that edits a
 | title there changes nothing at all — T-260 is that lesson, learnt when
 | eight door pictures sat in the repository and nowhere a donor could see
 | them. The seeder says what a fresh install ships; this is what a running
 | database gets.
 |
 | Each door is found by any name it has been known by, and by any picture it
 | has carried, so a door renamed in the panel since is still the same door. A
 | picture is replaced only where a release put it: anything outside `images/`
 | was uploaded by the association and is theirs.
 |
 | Nothing else on the row is touched. A destination or an icon they edited is
 | a decision of theirs, and this is about names, order and artwork.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->doors() as $order => $door) {
            $this->place($door['title'], $door['was'], $door['image'], $door['images_was'], $order + 1, $door);
        }
    }

    public function down(): void
    {
        // The names and the order they had before, so this is reversible like
        // any other rename. The pictures go back with them.
        foreach (array_reverse($this->doors()) as $door) {
            if (! isset($door['before'])) {
                continue;
            }

            [$title, $image, $order] = $door['before'];

            $this->place($title, [$door['title']], $image, [$door['image']], $order, $door);
        }
    }

    /**
     * @param  array<int,string>  $names  every name this door has been known by
     * @param  array<int,string>  $pictures  every picture it has carried
     * @param  array<string,mixed>  $door
     */
    private function place(string $title, array $names, string $image, array $pictures, int $order, array $door): void
    {
        $row = DB::table('content_cards')
            ->where('block', 'tile')
            ->whereNull('deleted_at')
            ->where(function ($q) use ($names, $pictures, $image) {
                $q->whereIn('title_ar', $names)->orWhereIn('image', [...$pictures, $image]);
            })
            ->first();

        if ($row === null) {
            /*
             | A door the association never had. It is written rather than
             | skipped: the page draws the rows it finds, and a door nobody
             | ever created is a door nobody can give through.
             */
            DB::table('content_cards')->insert([
                'block' => 'tile',
                'title_ar' => $title,
                'image' => $image,
                'icon' => $door['icon'],
                'link' => $door['link'],
                'is_published' => true,
                'sort_order' => $order,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $changes = [
            'title_ar' => $title,
            'sort_order' => $order,
            'is_published' => true,
            'updated_at' => now(),
        ];

        // A picture a release put there is a release's to replace; a file they
        // uploaded is not. The two are told apart by where they live.
        if ($row->image === null || str_starts_with((string) $row->image, 'images/')) {
            $changes['image'] = $image;
        }

        DB::table('content_cards')->where('id', $row->id)->update($changes);
    }

    /**
     * The eight doors, in the order of their own page.
     *
     * `was` carries every earlier name so the row is found whatever it now
     * reads, and `before` is what `down()` puts back.
     *
     * @return array<int,array<string,mixed>>
     */
    private function doors(): array
    {
        $monthly = '/cases?supportType=monthly';
        $oneTime = '/cases?supportType=one_time';

        return [
            [
                'title' => 'كفالة يتيم',
                'was' => ['كفالة يتيم'],
                'image' => 'images/doors/orphan.webp',
                'images_was' => [],
                'icon' => 'child',
                'link' => $monthly,
                'before' => ['كفالة يتيم', 'images/doors/orphan.webp', 4],
            ],
            [
                // T-217 — «اسم الباب, لا صفة الشخص»: the association settled
                // on «كفالة أرملة» a month ago, and the tile kept the older
                // wording.
                'title' => 'كفالة أرملة',
                'was' => ['رعاية أرملة', 'كفالة أرملة'],
                'image' => 'images/doors/widow.webp',
                'images_was' => [],
                'icon' => 'person',
                'link' => $monthly,
                'before' => ['رعاية أرملة', 'images/doors/widow.webp', 8],
            ],
            [
                // The top bar has read «الزكاة المستحقة» since T-99. One page,
                // one word for the same door.
                'title' => 'زكاة مستحقة',
                'was' => ['زكاة واجبة', 'زكاة مستحقة'],
                'image' => 'images/doors/zakat.webp',
                'images_was' => [],
                'icon' => 'sprout',
                'link' => $oneTime.'&zakat=1',
                'before' => ['زكاة واجبة', 'images/doors/zakat.webp', 6],
            ],
            [
                /*
                 | T-256 asked whether «كفالة طالب علم» and «كفالة حلقة قرآن»
                 | were one door; the association answered that they are, and
                 | the tile kept our word for it. Their own page says which
                 | word they want on the front, and it is not ours.
                 |
                 | «طالب علم» stays where it belongs: it is one of the three
                 | sponsorship kinds a dossier carries (T-205), which is a
                 | classification of a family, not a door a donor walks
                 | through.
                 */
                'title' => 'كفالة حلقة قرآنية',
                'was' => ['كفالة طالب علم', 'كفالة حلقة قرآن', 'كفالة حلقة قرآنية'],
                'image' => 'images/doors/quran.webp',
                'images_was' => ['images/doors/quran-circle.webp'],
                'icon' => 'book',
                'link' => $monthly,
                'before' => ['كفالة طالب علم', 'images/doors/quran-circle.webp', 5],
            ],
            [
                'title' => 'ترميم منزل',
                'was' => ['ترميم منزل'],
                'image' => 'images/doors/home-repair.webp',
                'images_was' => [],
                'icon' => 'home',
                'link' => $oneTime,
                'before' => ['ترميم منزل', 'images/doors/home-repair.webp', 1],
            ],
            [
                'title' => 'تفريج كربة',
                'was' => ['تفريج كربة'],
                'image' => 'images/doors/relief.webp',
                'images_was' => [],
                'icon' => 'hand-heart',
                'link' => $oneTime,
                'before' => ['تفريج كربة', 'images/doors/relief.webp', 3],
            ],
            [
                /*
                 | «صدقة جارية» was a category; «بناء مصلى» is a thing a donor
                 | can picture being built. Their own banner keeps the first
                 | inside the second — «صدقة جارية وأجر دائم» is written on it
                 | — so nothing is lost by narrowing the door to what it buys.
                 */
                'title' => 'بناء مصلى',
                'was' => ['صدقة جارية', 'بناء مصلى'],
                'image' => 'images/doors/mosque.webp',
                'images_was' => ['images/doors/sadaqah.webp'],
                'icon' => 'mosque',
                'link' => $oneTime,
                'before' => ['صدقة جارية', 'images/doors/sadaqah.webp', 7],
            ],
            [
                'title' => 'علاج مريض',
                'was' => ['علاج مريض'],
                'image' => 'images/doors/medical.webp',
                'images_was' => [],
                'icon' => 'medical',
                'link' => $oneTime,
                'before' => ['علاج مريض', 'images/doors/medical.webp', 2],
            ],
        ];
    }
};
