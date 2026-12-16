<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-494 — the association, 16 December: «ورح نرسل لكم بنر المسار التطوعي
 | لإضافته على الصفحة الرئيسية بنفس ترتيب المسار الصحي، وتكون الصفحة الداخلية
 | شاملة للتسجيل والفرص التطوعية والحملات والمبادرات المتاحة للتبرع، ودعم
 | المسار بشكل عام، والدورات والإنجازات وقياس الأثر، بالربط مع المنظومة نفسها».
 |
 |  · `campaigns.path` — the one link from a campaign to a path: null, or
 |    'volunteer' for a campaign or an initiative of the volunteer path. Set
 |    on the campaign's form; the volunteer page lists the published ones.
 |  · one row of the home page's own table (`content_cards`, block
 |    `volunteer_banner`) for the path's band under the health path: a title,
 |    a line, a link to /volunteer and no picture. The band stays hidden until
 |    the content manager uploads the artwork the association will send.
 |  · a «الدورات» section on the /volunteer page (T-478), a heading the
 |    content manager writes: there is no courses module.
 |
 | Additive and safe to run twice. A row or a section the association has
 | already written, deleted or not, is theirs and is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('campaigns', 'path')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->string('path', 20)->nullable();
                $table->index(['path', 'is_published', 'status']);
            });
        }

        DB::statement('ALTER TABLE campaigns DROP CONSTRAINT IF EXISTS campaigns_path_known');
        DB::statement("ALTER TABLE campaigns ADD CONSTRAINT campaigns_path_known CHECK (path IS NULL OR path IN ('volunteer'))");

        if (! DB::table('content_cards')->where('block', 'volunteer_banner')->exists()) {
            DB::table('content_cards')->insert([
                'block' => 'volunteer_banner',
                'title_ar' => 'المسار التطوعي',
                'body_ar' => 'بابٌ لمن يرغب أن يُسهم بوقته وخبرته في خدمة الأسر مع سنابل الوفاء.',
                'link' => '/volunteer',
                'is_published' => true,
                'is_highlighted' => false,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $page = DB::table('pages')->where('slug', 'volunteer')->first(['id']);

        if ($page !== null && ! DB::table('page_sections')->where('page_id', $page->id)->where('anchor', 'courses')->exists()) {
            DB::table('page_sections')->insert([
                'page_id' => $page->id,
                'kind' => 'heading',
                'title_ar' => 'الدورات',
                'body_ar' => 'دورات تدريبية للمتطوعين في المهارات التي يحتاجها العمل التطوعي، تُعلن مواعيدها هنا.',
                'anchor' => 'courses',
                'sort_order' => 10,
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE campaigns DROP CONSTRAINT IF EXISTS campaigns_path_known');

        if (Schema::hasColumn('campaigns', 'path')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->dropIndex(['path', 'is_published', 'status']);
                $table->dropColumn('path');
            });
        }
    }
};
