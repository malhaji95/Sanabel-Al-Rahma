<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-384 — الفاتورةُ التي فتحَتْها شام كاش لتبرعٍ بعينِه.
 |
 | صفٌّ لكلِّ محاولةِ دفع, لا لكلِّ تبرع. المتبرعُ قد يفتحَ صفحةَ الدفعِ ويتركَها
 | حتى تنتهيَ, ثمَّ يعود: تلك محاولتانِ وفاتورتان, والتبرعُ واحد.
 |
 | و«bill_no» فريدٌ على مستوى قاعدةِ البيانات. هذا ما يجعلُ إشعارَ شام كاش غيرَ
 | قابلٍ للتكرار: وثيقتُهم تقولُ إنّهم قد يُعيدونَ إرسالَ الإشعارِ نفسِه, وأنّ
 | علينا ألّا نُقيّدَ المالَ مرّتين. والحارسُ قيدٌ في المحرّك, لا شرطٌ في شيفرة.
 |
 | و«tran_id» فريدٌ كذلك حيثُ وُجِد: رقمُ الحركةِ عندَهم لا يصلحُ لفاتورتين.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_bills', function (Blueprint $table) {
            $table->id();

            $table->string('bill_no')->unique();

            $table->foreignId('donation_id')->constrained('donations')->cascadeOnUpdate();

            // المادة ٩: عددٌ صحيحٌ بالوحدةِ الصغرى, ومعه عملتُه.
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('SYP');

            // pending|paid|expired|failed
            $table->string('status')->default('pending');

            $table->unsignedBigInteger('tran_id')->nullable()->unique();

            $table->text('payment_url')->nullable();
            $table->timestamp('settled_at')->nullable();

            /*
             | T-385 — كم مرّةً سألْنا عنها حينَ لم يصلْ إشعارُها. وثيقتُهم
             | تمنعُ الاستجوابَ الدوريَّ وتطلبُ سؤالاً واحداً بعدَ انقضاءِ
             | عمرِ الفاتورة؛ وهذا العدّادُ هو ما يمنعُ السؤالَ من أن يصيرَ
             | دوريّاً حينَ لا يأتي جواب.
             */
            $table->unsignedTinyInteger('reconcile_attempts')->default(0);

            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        /*
         | T-343 — العملةُ الواحدةُ التي يرفضُ المحرّكُ كسرَها. الهجرةُ التي
         | وضعَتِ القيدَ على كلِّ جدولٍ يحملُ العمودَ مرّتْ قبلَ وجودِ هذا
         | الجدول، فيأخذُ قيدَه هنا بالاسمِ نفسِه. والمادةُ ٩: قيدٌ في قاعدةِ
         | البيانات لا شرطٌ في شيفرة.
         */
        DB::statement(sprintf(
            'ALTER TABLE payment_bills ADD CONSTRAINT chk_payment_bills_currency'
            .' CHECK (currency IS NULL OR currency = %s)',
            DB::getPdo()->quote((string) config('sanabel.currency', 'SYP')),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_bills');
    }
};
