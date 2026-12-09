<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-391 — فاتورةٌ تُثبِتُ الطريقَ ولا مالَ عليها.
 |
 | «اريد فقط اختبار ان التبرع يتم عبر الربط مع شام كاش بشكل اختباري حالياً دون
 | أثر في القيم والنظام», ٩ ديسمبر.
 |
 | والطريقُ لا يُثبَتُ إلّا بالمرورِ عليه كلِّه: فاتورةٌ تُفتَح, ودفعٌ يقعُ في
 | التطبيق, وإشعارٌ يعودُ إلى خادمِنا فنعرفُ أنّه وصل. وكلُّ ذلك لا يحتاجُ
 | تبرعاً خلفَ الفاتورة — والتبرعُ هو كلُّ ما يُحرّكُ رقماً في هذا النظام.
 |
 | فيصيرُ «donation_id» قابلاً للفراغ, وفراغُه معناه واحدٌ لا ثاني له: فاتورةُ
 | تحقُّقٍ من الطريق, لا مطالبةَ مالٍ ولا متبرعَ خلفَها. لا تدخلُ عدّاداً ولا
 | طابورَ أمينِ صندوقٍ ولا سجلَّ متبرع, وأثرُها صفٌّ في جدولٍ تقنيٍّ وحدَه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('donation_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('payment_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('donation_id')->nullable(false)->change();
        });
    }
};
