<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 | T-495 — the association, 16 December: «بنر المسار التطوعي وأطلق حملتك
 | سيكون مثل المسار الصحي … وكذالك سفير سنابل وبراعم سنابل سيكونو مثل بنر
 | الهداية. بي نفس المقاس».
 |
 |  · one row of the home page's own table (`content_cards`, block
 |    `launch_campaign_banner`) for «أطلق حملتك», drawn like the volunteer
 |    path's band: a title, a line, a link to /launch-campaign and no picture.
 |    The band stays hidden until the content manager uploads the artwork.
 |  · two square cards beside the gift («feature», the two promotions under
 |    the hero): «سفير سنابل الوفاء» to /ambassador and «براعم سنابل الوفاء»
 |    to /baraem, after the cards already there, unpublished and with no
 |    picture. A published card without a picture draws a coloured stand-in,
 |    so they wait for the content manager to upload the picture and publish.
 |
 | Additive and safe to run twice. A row the association has already written,
 | deleted or not, under the block or the address, is theirs and is left
 | alone. `down()` removes nothing: the rows are theirs from here on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('content_cards')->where('block', 'launch_campaign_banner')->exists()) {
            DB::table('content_cards')->insert([
                'block' => 'launch_campaign_banner',
                'title_ar' => 'أطلق حملتك',
                'body_ar' => 'بابٌ لإطلاق حملةٍ يجتمع حولها العطاء لحاجةٍ تعرفها.',
                'link' => '/launch-campaign',
                'is_published' => true,
                'is_highlighted' => false,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /*
         | After every card already in the band. The seeder puts the gift at
         | 1 and the quick donation at 2, and on a fresh database this runs
         | before it, so the band's end is never read below 2.
         */
        $end = max(2, (int) DB::table('content_cards')->where('block', 'feature')->max('sort_order'));

        foreach ($this->squares() as $index => [$title, $link, $line]) {
            $taken = DB::table('content_cards')
                ->where('block', 'feature')
                ->where(fn ($q) => $q->where('title_ar', $title)->orWhere('link', $link))
                ->exists();

            if ($taken) {
                continue;
            }

            DB::table('content_cards')->insert([
                'block' => 'feature',
                'title_ar' => $title,
                'body_ar' => $line,
                'link' => $link,
                'is_published' => false,
                'is_highlighted' => false,
                'sort_order' => $end + 1 + $index,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing: the rows are the association's.
    }

    /**
     * Title, address, and the line the picture's `alt` carries: the opening
     * line of the path's own page (T-478).
     *
     * @return array<int,array{0:string,1:string,2:string}>
     */
    private function squares(): array
    {
        return [
            ['سفير سنابل الوفاء', '/ambassador', 'سفراء سنابل الوفاء ينشرون فرص الخير برابطٍ شخصي يصل به من يعرفونهم إلى المنصة.'],
            ['براعم سنابل الوفاء', '/baraem', 'مسارٌ يتعلّم فيه الأطفال العطاء مع أوليائهم في سنابل الوفاء.'],
        ];
    }
};
