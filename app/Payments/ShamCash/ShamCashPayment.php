<?php

namespace App\Payments\ShamCash;

use App\Models\Donation;
use App\Models\PaymentBill;
use App\Models\Setting;
use App\Models\User;
use App\Payments\PaymentGateway;
use App\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * T-384 — الطريقُ من زرِّ «ادفع» إلى صفحةِ شام كاش.
 *
 * ولا يُغيّرُ هذا شيئاً في كيفيةِ تسجيلِ التبرع: التبرعُ يُسجَّلُ كما يُسجَّلُ
 * دائماً عبرَ «PaymentGateway»، مُعلَّقاً حتى يُتحقَّقَ منه. ما تُغيّرُه شام كاش
 * هو الدليل: بدلَ صورةِ حوالةٍ يقرؤُها محاسب، إشعارٌ موقَّعٌ من المصرفِ نفسِه.
 * فالمادةُ ٧ قائمةٌ كما هي، والواجهةُ ما تزالُ واحدةً بسائقٍ واحد.
 *
 * و«transaction_ref» هو رقمُ الفاتورةِ عندَ شام كاش. المادةُ ١ تحرسُه فريداً
 * في المحرّك، فلا يصلُ تبرعانِ من فاتورةٍ واحدة.
 */
class ShamCashPayment
{
    /** مفتاحُ قائمةِ المجرِّبين في الإعدادات. */
    public const TESTERS = 'shamcash_testers';

    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * هل يرى هذا الحسابُ زرَّ الدفع؟
     *
     * بابانِ لا بابٌ واحد. البوابةُ تفتحُ الطريقَ أصلاً، وقائمةُ المجرِّبينَ
     * تضيّقُه ما دامتْ غيرَ فارغة: هكذا نُجرّبُ على خادمٍ حيٍّ دونَ أن يرى
     * متبرعٌ حقيقيٌّ زرّاً لم نطمئنَّ إليه بعد. وتُفرَّغُ القائمةُ يومَ يصيرُ
     * الدفعُ للناسِ جميعاً — وهذا تغييرُ صفٍّ في الإعدادات، لا إصدارٌ جديد.
     */
    public static function openTo(?User $user): bool
    {
        if (! Features::enabled('shamcash')) {
            return false;
        }

        $testers = array_filter(array_map('intval', (array) Setting::value(self::TESTERS, [])));

        if ($testers === []) {
            return true;
        }

        return $user !== null && in_array($user->getKey(), $testers, true);
    }

    /**
     * يفتحُ فاتورةً لتبرعٍ جديد.
     *
     * تُنادى لحظةَ الضغطِ على «ادفع» لا قبلَها: عمرُ الفاتورةِ عشرُ دقائقَ من
     * هذه اللحظةِ بالذات.
     *
     * الصفّانِ يُكتَبانِ معاً أو لا يُكتَبُ أحدُهما، ثمَّ يُغلَقُ العمل قبلَ أن
     * نُكلّمَ الشبكة: لا يُفتَحُ عملٌ على قاعدةِ البيانات ويُنتظَرُ فيه ردُّ
     * خادمٍ بعيد.
     */
    public function start(array $payload, string $callbackUrl, string $redirectUrl, string $note = ''): PaymentBill
    {
        $billNo = 'SWA-'.strtoupper(Str::random(12));

        $bill = DB::transaction(function () use ($payload, $billNo) {
            $donation = $this->gateway->record($payload + ['transaction_ref' => $billNo]);

            return PaymentBill::create([
                'bill_no' => $billNo,
                'donation_id' => $donation->getKey(),
                // T-498 — the bill is for what the donor pays: the donation
                // and whatever they added to it.
                'amount' => $donation->totalPaid(),
                'currency' => $donation->currency,
                'status' => PaymentBill::PENDING,
            ]);
        });

        try {
            $answer = ShamCashClient::fromConfig()->createBill(
                billNo: $billNo,
                amount: $bill->amount,
                callbackUrl: $callbackUrl,
                redirectUrl: $redirectUrl,
                note: $note,
            );
        } catch (Throwable $e) {
            /*
             | انقطاعُ شبكةٍ أو ردٌّ لا يحملُ رمزاً. الفاتورةُ تبقى معلَّقةً لا
             | فاشلة: قد يكونُ طلبُنا قد وصلَ وماتَ الردُّ في الطريق، والتسويةُ
             | الاحتياطيةُ هي من يقولُ الكلمةَ الأخيرة. ونُبلّغُ الخطأَ ولا
             | نكتبُ جسدَه (المادة ١٠).
             */
            report($e);

            return $bill;
        }

        if ($answer['result'] === ShamCashClient::BILL_EXISTS) {
            // وثيقتُهم: 1704 بعدَ انقطاعٍ تعني أنّ فاتورتَنا سُجِّلتْ عندَهم.
            // لا نفتحُ غيرَها، ولا نملكُ رابطاً؛ التسويةُ تتولّاها.
            return $bill;
        }

        if (! $answer['succeeded']) {
            $bill->forceFill(['status' => PaymentBill::FAILED, 'settled_at' => now()])->save();

            return $bill->refresh();
        }

        $bill->forceFill(['payment_url' => $answer['data']['paymentUrl'] ?? null])->save();

        return $bill->refresh();
    }

    /**
     * T-391 — يفتحُ فاتورةً تُثبِتُ الطريقَ ولا مالَ عليها.
     *
     * لا تبرعَ خلفَها ولا متبرع: الغايةُ أن نرى الدفعَ يقعُ والإشعارَ يعود،
     * وذلك لا يحتاجُ صفّاً في سجلِّ المال. فأثرُها صفٌّ في جدولٍ تقنيٍّ لا
     * يدخلُ عدّاداً ولا طابورَ تحقُّقٍ ولا سجلَّ متبرع.
     *
     * والمالُ الذي يدفعُه المُجرِّبُ يصلُ إلى محفظةِ الجمعيةِ عندَ شام كاش
     * كأيِّ دفعةٍ أخرى — فليكنْ صغيراً.
     */
    public function probe(int $amount, string $callbackUrl, string $redirectUrl, string $note = ''): PaymentBill
    {
        $billNo = 'SWA-PROBE-'.strtoupper(Str::random(8));

        $bill = PaymentBill::create([
            'bill_no' => $billNo,
            'donation_id' => null,
            'amount' => $amount,
            'currency' => config('sanabel.currency'),
            'status' => PaymentBill::PENDING,
        ]);

        $answer = ShamCashClient::fromConfig()->createBill(
            billNo: $billNo,
            amount: $amount,
            callbackUrl: $callbackUrl,
            redirectUrl: $redirectUrl,
            note: $note,
        );

        if (! $answer['succeeded']) {
            $bill->forceFill(['status' => PaymentBill::FAILED, 'settled_at' => now()])->save();

            return $bill->refresh();
        }

        $bill->forceFill(['payment_url' => $answer['data']['paymentUrl'] ?? null])->save();

        return $bill->refresh();
    }

    /**
     * يُنهي أمرَ فاتورة، مرّةً واحدةً مهما تكرّرَ الخبر.
     *
     * شام كاش قد تُعيدُ إرسالَ الإشعارِ نفسِه، ووثيقتُهم تطلبُ ألّا نُقيّدَ
     * المالَ مرّتين. فالقفلُ على الصفِّ داخلَ عملٍ واحد، والفاتورةُ التي
     * استقرّتْ تُعادُ كما هي دونَ أن يُمَسَّ تبرعُها (المادة ٦).
     *
     * @param  int  $statusId  ٤ مدفوعة، ٣ منتهية. وما عداهما لم يستقرَّ بعد.
     */
    public function settle(string $billNo, int $statusId, ?int $tranId = null): ?PaymentBill
    {
        /*
         | الإشعارُ لا يأتي إلّا بالأربعةِ أو الثلاثة، لكنَّ التسويةَ تسألُ عن
         | الفاتورةِ سؤالاً عامّاً وقد تعودُ بـ«قيدَ الانتظار» أو بـ«مُعادٌ
         | بعضُها». فما ليسَ نهايةً لا يُنهي شيئاً: الصمتُ هنا أصحُّ من أن
         | تُحسَبَ فاتورةٌ حيّةٌ منتهية.
         */
        $terminal = [4 => PaymentBill::PAID, 3 => PaymentBill::EXPIRED];

        if (! array_key_exists($statusId, $terminal)) {
            return PaymentBill::where('bill_no', $billNo)->first();
        }

        $bill = DB::transaction(function () use ($billNo, $statusId, $tranId, $terminal) {
            $bill = PaymentBill::where('bill_no', $billNo)->lockForUpdate()->first();

            if ($bill === null || $bill->settled()) {
                return $bill;
            }

            $bill->forceFill([
                'status' => $terminal[$statusId],
                'tran_id' => $statusId === 4 ? $tranId : null,
                'settled_at' => now(),
            ])->save();

            return $bill->refresh();
        });

        if ($bill === null) {
            return null;
        }

        if ($bill->status === PaymentBill::EXPIRED) {
            /*
             | T-390 — ولا تُترَكُ مطالبةٌ معلّقةً خلفَ فاتورةٍ ماتت.
             |
             | «معلّق» في هذا النظامِ معناه «متبرعٌ يقولُ إنّه حوّلَ مالاً,
             | فتحقّقوا». ومتبرعٌ فتحَ صفحةَ الدفعِ ثمَّ أغلقَها لم يقلْ ذلك
             | ولم يتحرّكْ منه قرش. فترْكُها معلّقةً عملٌ وهميٌّ على أمينِ
             | الصندوق, يتراكمُ مع كلِّ متبرعٍ تردّد.
             |
             | والرافضُ لا إنسان, كما أنّ المُحقِّقَ لا إنسان.
             */
            $donation = $bill->donation;

            if ($donation !== null && $donation->status === 'pending') {
                $this->gateway->reject($donation, null, __('sanabel.donation.shamcash_expired'));
            }

            return $bill;
        }

        if ($bill->status !== PaymentBill::PAID) {
            return $bill;
        }

        /*
         | التحقُّقُ خارجَ العملِ الأوّل: يُخصّصُ المالَ ويُصدرُ البطاقاتِ
         | ويُرسلُ إشعارات، وهذا أطولُ من أن يُحبَسَ تحتَه قفلُ صفّ. والصفُّ
         | صارَ «paid» قبلَ ذلك، فإشعارٌ ثانٍ يصلُ الآنَ لا يجدُ ما يفعلُه.
         |
         | ولا فاعلَ بشريّاً هنا: ما حقّقَ من التبرعِ مصرفٌ لا محاسب، فيُكتَبُ
         | «verified_by» فارغاً, وسجلُّ التدقيقِ يُسمّي النظام.
         */
        $donation = $bill->donation;

        if ($donation !== null && $donation->status === 'pending') {
            $this->gateway->verify($donation, null);
        }

        return $bill;
    }
}
