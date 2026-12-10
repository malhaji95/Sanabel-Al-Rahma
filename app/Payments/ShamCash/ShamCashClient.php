<?php

namespace App\Payments\ShamCash;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * T-383 — الطرفُ الذي يكلّمُ شام كاش.
 *
 * ولا شيءَ غيرُه يكلّمُها: المفتاحُ السرّيُّ لا يخرجُ من هذا الملف، والردُّ
 * لا يصلُ إلى بقيّةِ النظامِ إلّا مصفوفةً مفهومة.
 *
 * وأهمُّ ما فيه سطرٌ واحد: رمزُ HTTP لا يعني نجاحاً. الوثيقةُ تقولُها صراحةً —
 * «لا تكتبْ شيفرةً تفترضُ أنّ 200 تعني نجاحَ العملية». النجاحُ هو result = 2500
 * وحدَه، وكلُّ ما عداه رقمٌ نُعيدُه كما هو ليقرأَه المُنادي.
 */
class ShamCashClient
{
    public const SUCCESS = 2500;

    public const BILL_NOT_FOUND = 1703;

    public const BILL_EXISTS = 1704;

    /** الليرةُ السورية. الدولارُ 1 ولا نستعملُه بعد. */
    public const SYP = 2;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $agentKey,
        private readonly Jwe $jwe,
    ) {}

    public static function fromConfig(): self
    {
        $settings = (array) config('sanabel.shamcash');

        foreach (['base_url', 'agent_key', 'secret_key'] as $needed) {
            if (blank($settings[$needed] ?? null)) {
                throw new RuntimeException("shamcash is missing [{$needed}]");
            }
        }

        return new self(
            rtrim($settings['base_url'], '/'),
            $settings['agent_key'],
            new Jwe($settings['secret_key']),
        );
    }

    /**
     * يفتحُ فاتورة. تُنادى لحظةَ ضغطِ المتبرعِ «ادفع» لا قبلَها: عمرُ الفاتورةِ
     * عشرُ دقائقَ من هذه اللحظةِ بالذات، فإنشاؤُها مبكّراً يعني أن تموتَ قبلَ
     * أن يصلَ إليها.
     *
     * @param  int  $amount  المبلغُ كما يحفظُه النظامُ ويقرؤُه المتبرعُ على
     *                       الشاشة: ليرةٌ سوريةٌ جديدةٌ صحيحة، بلا كسور.
     */
    public function createBill(
        string $billNo,
        int $amount,
        string $callbackUrl,
        string $redirectUrl,
        string $note = '',
        int $currencyId = self::SYP,
    ): array {
        return $this->call('createBill', [
            'billNo' => $billNo,
            /*
             | T-395 — الرقمُ كما هو، بلا قسمةٍ ولا ضرب.
             |
             | حقلُهم DECIMAL(18,2)، وكانَ يُقسَمُ على مئةٍ ظنّاً أنّ عمودَنا
             | يحفظُ القروش. وهو لا يحفظُها: ٥٠٠ في العمودِ هي ٥٠٠ ليرةٍ على
             | شاشةِ المتبرعِ وفي زرِّ الإهداء، وليسَ خمسَ ليرات. فكانتِ
             | الفاتورةُ تطلبُ واحداً من مئةٍ ممّا نوى المتبرعُ أن يدفع.
             |
             | والليرةُ الجديدةُ بلا جزءٍ متداوَل، فلا وحدةَ أصغرَ تُقسَمُ إليها.
             */
            'amount' => $amount,
            'currencyId' => $currencyId,
            'callbackUrl' => $callbackUrl,
            'redirectUrl' => $redirectUrl,
            'note' => $note,
        ]);
    }

    /**
     * يسألُ عن فاتورة. تسويةٌ احتياطيةٌ فقط: الوثيقةُ تمنعُ الاستجوابَ الدوريَّ
     * صراحةً، فلا تُنادى إلّا مرّةً بعدَ انقضاءِ عمرِ الفاتورةِ وحينَ لم يصلْ
     * إشعار.
     */
    public function billInfo(string $billNo): array
    {
        return $this->call('getBillInfo', ['billNo' => $billNo]);
    }

    /** @return array{result:int, succeeded:bool, data:?array, message:?string} */
    private function call(string $endpoint, array $payload): array
    {
        $response = Http::asJson()
            ->timeout(20)
            ->post($this->baseUrl.'/api/ElectronicPayment/'.$endpoint, [
                'encData' => $this->jwe->seal($payload),
                'agentKey' => $this->agentKey,
            ]);

        $body = $response->json();

        if (! is_array($body) || ! array_key_exists('result', $body)) {
            /*
             | 400 و404 و415 و502 تصلُ بأجسادٍ ليست من عندِ التطبيق. لا نُخفيها
             | خلفَ رقمِ نجاحٍ مُلفَّق، ولا نكتبُ جسدَها في السجلِّ — قد يحملُ
             | صدى طلبِنا، وفيه ما لا يُكتَب (المادة ١٠).
             */
            throw new RuntimeException(
                "shamcash {$endpoint} answered http {$response->status()} with no result code"
            );
        }

        return [
            'result' => (int) $body['result'],
            'succeeded' => (int) $body['result'] === self::SUCCESS,
            'data' => is_array($body['data'] ?? null) ? $body['data'] : null,
            'message' => is_string($body['message'] ?? null) ? $body['message'] : null,
        ];
    }
}
