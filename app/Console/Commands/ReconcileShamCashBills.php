<?php

namespace App\Console\Commands;

use App\Models\PaymentBill;
use App\Payments\ShamCash\ShamCashClient;
use App\Payments\ShamCash\ShamCashPayment;
use Illuminate\Console\Command;
use Throwable;

/**
 * T-385 — الفاتورةُ التي لم يصلْ خبرُها.
 *
 * الإشعارُ هو الطريقُ الأوّلُ وآخرُ كلمةٍ عادةً، لكنَّ طريقاً عبرَ الإنترنت
 * ينقطع. فهذا سؤالٌ واحدٌ يُطرَحُ بعدَ أن تكونَ الفاتورةُ قد ماتتْ أصلاً — عمرُها
 * عشرُ دقائق — ولا يُطرَحُ دوريّاً: وثيقتُهم تمنعُ ذلك صراحةً، والعدّادُ على
 * الصفِّ هو ما يحفظُ المنع.
 *
 * ولا تُقفَلُ فاتورةٌ لأنّنا عجزْنا عن السؤال. إن لم يصلْ جواب، تبقى معلّقةً
 * وينظرُ فيها إنسان: أن نحسبَ فاتورةً مدفوعةً منتهيةً لانقطاعِ شبكةٍ عندَنا هو
 * أن نُنكِرَ على متبرعٍ مالاً دفعَه.
 */
class ReconcileShamCashBills extends Command
{
    protected $signature = 'sanabel:shamcash-reconcile';

    protected $description = 'Asks ShamCash once about a bill whose notice never arrived.';

    /** أقصى ما نسألُ عن فاتورةٍ واحدة. بعدَها تنتظرُ عيناً بشرية. */
    private const ASKS = 3;

    public function handle(ShamCashPayment $payments): int
    {
        if (blank(config('sanabel.shamcash.agent_key'))) {
            return self::SUCCESS;
        }

        $waiting = PaymentBill::query()
            ->where('status', PaymentBill::PENDING)
            ->where('created_at', '<=', now()->subMinutes(15))
            ->where('reconcile_attempts', '<', self::ASKS)
            ->orderBy('created_at')
            ->limit(50)
            ->get();

        if ($waiting->isEmpty()) {
            return self::SUCCESS;
        }

        $client = ShamCashClient::fromConfig();

        foreach ($waiting as $bill) {
            $bill->increment('reconcile_attempts');

            try {
                $answer = $client->billInfo($bill->bill_no);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($answer['result'] === ShamCashClient::BILL_NOT_FOUND) {
                /*
                 | رقمٌ لا يعرفونَه: طلبُنا لم يصلْ إليهم أصلاً، فلا مالَ تحرّكَ
                 | تحتَه ولا يمكنُ أن يتحرّك. تُقفَلُ منتهيةً والتبرعُ معلّقٌ
                 | كما كان.
                 */
                $payments->settle($bill->bill_no, 3);

                continue;
            }

            if (! $answer['succeeded']) {
                continue;
            }

            $payments->settle(
                $bill->bill_no,
                (int) ($answer['data']['statusId'] ?? 0),
                isset($answer['data']['tranId']) && is_numeric($answer['data']['tranId'])
                    ? (int) $answer['data']['tranId']
                    : null,
            );
        }

        return self::SUCCESS;
    }
}
