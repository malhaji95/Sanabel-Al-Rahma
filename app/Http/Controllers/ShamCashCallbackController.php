<?php

namespace App\Http\Controllers;

use App\Payments\ShamCash\Jwe;
use App\Payments\ShamCash\ShamCashPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * T-385 — البابُ الذي تطرُقُه شام كاش.
 *
 * وهو الطرفُ الوحيدُ في هذا الربطِ الذي ينادينا فيه غيرُنا، فكلُّ ما يصلُ إليه
 * مشكوكٌ فيه حتى يُفَكَّ ختمُه بمفتاحِنا. لا توقيعَ في الترويسةِ ولا عنوانَ
 * نثقُ به: الختمُ وحدَه هو الهويّة، وانتهاءُ صلاحيةِ الرمزِ وحدَه هو ما يمنعُ
 * إعادةَ إرسالِ خبرٍ قديم.
 *
 * ويبقى مفتوحاً وإن أُغلِقتْ بوابةُ «shamcash»: الإغلاقُ يمنعُ فاتورةً جديدة،
 * ولا يجوزُ أن يقطعَ خبرَ فاتورةٍ خرجتْ قبلَه.
 *
 * ويعملُ في مكانِه لا في طابور. وثيقتُهم تطلبُ ردّاً خلالَ عشرِ ثوانٍ وتُعيدُ
 * الإرسالَ إن لم يصل — فإن تعثّرَ شيءٌ هنا فالخطأُ خمسُ مئةٍ وإشعارٌ يعود، لا
 * مئتانِ وعملٌ ضاعَ في طابورٍ متوقّف.
 */
class ShamCashCallbackController extends Controller
{
    public function __invoke(Request $request, ShamCashPayment $payments): JsonResponse
    {
        $token = $request->input('encData');

        if (! is_string($token) || $token === '') {
            return response()->json(['received' => false], 400);
        }

        $secret = (string) config('sanabel.shamcash.secret_key');

        if ($secret === '') {
            return response()->json(['received' => false], 503);
        }

        try {
            $payload = (new Jwe($secret))->open($token);
        } catch (Throwable $e) {
            // ما لا نستطيعُ فكَّ ختمِه ليسَ منهم. نُبلّغُ ولا نكتبُ الرمز.
            report($e);

            return response()->json(['received' => false], 400);
        }

        $billNo = $payload['billNo'] ?? null;

        if (! is_string($billNo) || $billNo === '') {
            return response()->json(['received' => false], 400);
        }

        $payments->settle(
            $billNo,
            (int) ($payload['statusId'] ?? 0),
            isset($payload['tranId']) && is_numeric($payload['tranId']) ? (int) $payload['tranId'] : null,
        );

        /*
         | مئتانِ حتى لرقمِ فاتورةٍ لا نعرفُها: المعنى «وصلَ الخبرُ ولا تُعِدْه»،
         | وإعادتُه إلينا ألفَ مرّةٍ لن تجعلَنا نعرفُها.
         */
        return response()->json(['received' => true]);
    }
}
