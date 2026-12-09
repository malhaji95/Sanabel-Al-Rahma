<?php

namespace App\Console\Commands;

use App\Models\PaymentBill;
use App\Payments\ShamCash\ShamCashClient;
use App\Payments\ShamCash\ShamCashPayment;
use Illuminate\Console\Command;
use Throwable;

/**
 * T-391 — الطريقُ كلُّه، ولا أثرَ في أيِّ رقم.
 *
 * «اريد فقط اختبار ان التبرع يتم عبر الربط مع شام كاش بشكل اختباري حالياً دون
 * أثر في القيم والنظام», ٩ ديسمبر.
 *
 * فالفاتورةُ هنا بلا تبرعٍ خلفَها. تمرُّ على الطريقِ كلِّه — تُفتَحُ عندَهم،
 * تُدفَعُ في التطبيق، ويعودُ الإشعارُ إلى خادمِنا — ولا تدخلُ عدّاداً ولا
 * طابورَ تحقُّقٍ ولا سجلَّ متبرع، لأنّ التبرعَ وحدَه هو ما يُحرّكُ رقماً في
 * هذا النظام.
 *
 * وتُفرّقُ في النهايةِ بينَ أمرينِ يبدوانِ واحداً وهما نقيضان: «لم يُدفَع»
 * و«دُفِعَ ولم يصلْ خبرُه». الأوّلُ لا شيءَ فيه، والثاني عطبٌ في الطريقِ
 * إلينا يجبُ أن يُعرَفَ الآنَ لا بعدَ أوّلِ متبرعٍ حقيقيّ.
 */
class ShamCashProbe extends Command
{
    protected $signature = 'sanabel:shamcash-probe
        {--amount=50000 : المبلغُ بالوحدةِ الصغرى}
        {--wait=11 : دقائقُ الانتظارِ قبلَ السؤالِ المباشر, وصفرٌ لعدمِ الانتظار}';

    protected $description = 'Walks the whole ShamCash road on a bill with no donation behind it.';

    public function handle(ShamCashPayment $payments): int
    {
        $minor = (int) $this->option('amount');

        if ($minor <= 0) {
            $this->error('amount must be a positive number of minor units');

            return self::FAILURE;
        }

        $base = rtrim((string) config('app.url'), '/');

        $this->line('المبلغ المُرسَل: '.number_format($minor / 100, 2, '.', '').'  (من '.$minor.' بالوحدة الصغرى)');
        $this->line('عنوان الإشعار: '.$base.'/shamcash/callback');
        $this->newLine();

        try {
            $bill = $payments->probe(
                $minor,
                $base.'/shamcash/callback',
                $base.'/pay/shamcash/return',
                'اختبار الربط',
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $this->line('تأكّدْ من SHAMCASH_BASE_URL وSHAMCASH_AGENT_KEY وSHAMCASH_SECRET_KEY ثمّ php artisan config:clear');

            return self::FAILURE;
        }

        if ($bill->status === PaymentBill::FAILED) {
            $this->error('شام كاش رفضتْ فتحَ الفاتورة. راجعِ المفاتيح.');

            return self::FAILURE;
        }

        $this->info('١/٣  فُتِحتِ الفاتورة: '.$bill->bill_no);
        $this->line('٢/٣  افتحِ الرابطَ وادفعْ خلالَ عشرِ دقائق:');
        $this->line('     '.$bill->payment_url);
        $this->newLine();
        $this->line('وانظرِ المبلغَ المكتوبَ على صفحتِهم: إن طابقَ ما فوقُ فالمقياسُ صحيح.');
        $this->newLine();

        return $this->awaitTheNotice($bill, (int) $this->option('wait'));
    }

    /**
     * ينتظرُ الإشعارَ من بابِه، لا من سؤالِنا.
     *
     * نسألُ قاعدةَ البيانات لا شام كاش: الذي يُثبِتُ الطريقَ هو أن يصلَ
     * إشعارُهم إلى خادمِنا ويُغيّرَ صفّاً، لا أن نعرفَ نحنُ بسؤالٍ مباشرٍ أنّ
     * الدفعَ وقع.
     */
    private function awaitTheNotice(PaymentBill $bill, int $minutes): int
    {
        if ($minutes <= 0) {
            // لمن يريدُ الرابطَ الآنَ ويعودُ لاحقاً: الفاتورةُ قائمةٌ عندَهم
            // والإشعارُ سيصلُ إلى خادمِنا سواءٌ بقيَ هذا الأمرُ مفتوحاً أم لا.
            $this->line('٣/٣  لا انتظار. راجعْ حالةَ الفاتورةِ لاحقاً بالرقمِ أعلاه.');

            return self::SUCCESS;
        }

        $deadline = now()->addMinutes($minutes);

        $this->line('٣/٣  في انتظارِ الإشعار… (اضغطْ Ctrl+C للخروج, الفاتورةُ لا تتأثّر)');

        while (now()->lt($deadline)) {
            sleep(5);

            $bill->refresh();

            if ($bill->status === PaymentBill::PAID) {
                $this->newLine();
                $this->info('وصلَ الإشعارُ إلى خادمِنا: الفاتورةُ مدفوعة. رقمُ الحركة: '.$bill->tran_id);
                $this->line('الطريقُ كاملٌ وسليم, ولم يتحرّكْ أيُّ رقمٍ في النظام.');

                return self::SUCCESS;
            }

            if ($bill->status === PaymentBill::EXPIRED) {
                $this->newLine();
                $this->warn('وصلَ الإشعار: الفاتورةُ انتهتْ مهلتُها ولم تُدفَع.');
                $this->line('الطريقُ إلينا سليم — الإشعارُ وصل. أعدِ المحاولةَ وادفعْ هذه المرّة.');

                return self::SUCCESS;
            }
        }

        return $this->askThemDirectly($bill);
    }

    /**
     * لم يصلْ إشعار. والسؤالُ الآن: هل لأنّ أحداً لم يدفع، أم لأنّ الخبرَ ضاعَ
     * في الطريقِ إلينا؟ الفرقُ بينَهما هو الفرقُ بينَ «لا شيء» و«عطبٌ يجبُ أن
     * يُصلَحَ قبلَ أوّلِ متبرعٍ حقيقيّ».
     */
    private function askThemDirectly(PaymentBill $bill): int
    {
        $this->newLine();
        $this->warn('لم يصلْ إشعارٌ خلالَ المهلة. أسألُ شام كاش مباشرةً…');

        try {
            $answer = ShamCashClient::fromConfig()->billInfo($bill->bill_no);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $status = (int) ($answer['data']['statusId'] ?? 0);

        if ($status === 4) {
            $this->error('الدفعُ تمَّ عندَهم, والإشعارُ لم يصلْ إلينا.');
            $this->line('أي أنّ عنوانَ الإشعارِ لا يصلُه خادمُهم. تأكّدْ أنّ العنوانَ أعلاه مفتوحٌ من الإنترنت.');

            return self::FAILURE;
        }

        if ($status === 3) {
            $this->line('شام كاش تقولُ: انتهتْ مهلةُ الفاتورةِ ولم تُدفَع. أعدِ المحاولةَ وادفعْ هذه المرّة.');

            return self::SUCCESS;
        }

        $this->line('شام كاش تقولُ: الحالة '.($answer['data']['statusName'] ?? $status).'. أعدِ المحاولة.');

        return self::SUCCESS;
    }
}
