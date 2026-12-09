<?php

namespace App\Console\Commands;

use App\Payments\ShamCash\ShamCashClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * T-383 — طرقةٌ واحدةٌ على بابِ شام كاش.
 *
 * تُنفَّذُ على الخادمِ بعدَ وضعِ المفاتيحِ في البيئة، وتُجيبُ عن ثلاثةِ أسئلةٍ
 * دفعةً واحدة: هل يصلُ الخادمُ إليهم، هل يَقبلونَ مفتاحَنا، وهل تُفَكُّ تعميتُنا
 * عندَهم. ولا تلمسُ قاعدةَ البيانات: فاتورةُ تجربةٍ ليست تبرعاً، ولا يجوزُ أن
 * تترُكَ أثراً في سجلِّ المال.
 *
 * والسؤالُ الرابعُ يُجيبُ عنه البشر: الرابطُ الذي تطبعُه يفتحُ صفحةَ الدفعِ
 * وعليها المبلغُ مكتوباً. فإن قالتِ الصفحةُ «٥٠٠» وكنّا أرسلْنا ما يُقابلُ
 * خمسَ مئةٍ فالمقياسُ صحيح، وإن قالتْ «٥» فالقسمةُ على مئةٍ في غيرِ محلِّها.
 */
class ShamCashPing extends Command
{
    protected $signature = 'sanabel:shamcash-ping {--amount=50000 : المبلغُ بالوحدةِ الصغرى}';

    protected $description = 'Opens one throwaway bill against ShamCash to prove the connection.';

    public function handle(): int
    {
        $minor = (int) $this->option('amount');

        if ($minor <= 0) {
            $this->error('amount must be a positive number of minor units');

            return self::FAILURE;
        }

        try {
            $client = ShamCashClient::fromConfig();
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $this->line('ضعِ SHAMCASH_BASE_URL وSHAMCASH_AGENT_KEY وSHAMCASH_SECRET_KEY في .env ثمّ php artisan config:clear');

            return self::FAILURE;
        }

        $billNo = 'PING-'.now()->format('ymdHis');
        $base = rtrim((string) config('app.url'), '/');

        $this->line("billNo: {$billNo}");
        $this->line('amount sent: '.number_format($minor / 100, 2, '.', '').' (from '.$minor.' minor units)');

        try {
            $answer = $client->createBill(
                billNo: $billNo,
                minorAmount: $minor,
                callbackUrl: $base.'/shamcash/callback',
                redirectUrl: $base.'/pay/shamcash/return',
                note: 'connection test',
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('result: '.$answer['result'].' — '.($answer['message'] ?? ''));

        if (! $answer['succeeded']) {
            return self::FAILURE;
        }

        $this->info('paymentUrl: '.($answer['data']['paymentUrl'] ?? '—'));
        $this->line('افتحِ الرابطَ خلالَ عشرِ دقائقَ وانظرِ المبلغَ المكتوبَ عليه.');

        return self::SUCCESS;
    }
}
