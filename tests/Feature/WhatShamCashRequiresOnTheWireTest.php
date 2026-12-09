<?php

use App\Payments\ShamCash\Jwe;
use App\Payments\ShamCash\ShamCashClient;
use Illuminate\Support\Facades\Http;

/*
 | T-383 — الربطُ مع شام كاش: الظرفُ والعميل.
 |
 | شام كاش لا تقبلُ جسداً مقروءاً، ولا تقولُ في رمزِ HTTP إن نجحتِ العمليةُ أم
 | لا. فالاختبارُ هنا يحرسُ شيئينِ لا ثالثَ لهما قبلَ أن يُمَسَّ مال: أنّ ما
 | نُرسلُه مختومٌ بالشكلِ الذي تفهمُه، وأنّ ما نقرؤُه منه هو الرقمُ داخلَ الجسدِ
 | لا الرقمُ فوقَه.
 |
 | والمفتاحُ في كلِّ اختبارٍ مفتاحٌ مُختلَق. المفتاحُ الحقيقيُّ لا يدخلُ مستودعاً.
 */

/** مفتاحٌ صالحُ الطول، لا علاقةَ له بأيِّ مفتاحٍ حقيقي. */
function shamcashTestKey(): string
{
    return base64_encode(str_repeat('k', 32));
}

function shamcashClientAgainstFakes(): ShamCashClient
{
    config()->set('sanabel.shamcash', [
        'base_url' => 'https://dev.example.test/services/',
        'agent_key' => 'agent-of-the-test',
        'secret_key' => shamcashTestKey(),
    ]);

    return ShamCashClient::fromConfig();
}

it('seals a payload into five segments, the second of them empty', function () {
    $token = (new Jwe(shamcashTestKey()))->seal(['billNo' => 'BN-1']);

    $parts = explode('.', $token);

    expect($parts)->toHaveCount(5)
        ->and($parts[1])->toBe('');
});

it('names the algorithm shamcash expects, and nothing else', function () {
    $token = (new Jwe(shamcashTestKey()))->seal(['billNo' => 'BN-1']);

    $header = json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);

    expect($header)->toBe(['alg' => 'dir', 'enc' => 'A256GCM', 'cty' => 'json']);
});

it('reads back what it sealed', function () {
    $jwe = new Jwe(shamcashTestKey());

    $opened = $jwe->open($jwe->seal(['billNo' => 'BN-1', 'amount' => 500.25, 'currencyId' => 2]));

    expect($opened['billNo'])->toBe('BN-1')
        ->and($opened['amount'])->toBe(500.25)
        ->and($opened['currencyId'])->toBe(2);
});

it('stamps every payload with an hour and an hour it dies', function () {
    $now = 1800000000;

    $opened = (new Jwe(shamcashTestKey()))->open(
        (new Jwe(shamcashTestKey()))->seal(['billNo' => 'BN-1'], $now),
        $now,
    );

    expect($opened['iat'])->toBe($now)
        ->and($opened['exp'])->toBe($now + 300);
});

it('refuses a token whose header was changed on the way', function () {
    $jwe = new Jwe(shamcashTestKey());
    $parts = explode('.', $jwe->seal(['billNo' => 'BN-1']));

    // ترويسةٌ أخرى صحيحةُ الشكل. وهي البياناتُ المُوثَّقة, فتبديلُها يُسقطُ الرمزَ كلَّه.
    $parts[0] = rtrim(strtr(base64_encode('{"alg":"dir","enc":"A256GCM","cty":"text"}'), '+/', '-_'), '=');

    expect(fn () => $jwe->open(implode('.', $parts)))
        ->toThrow(RuntimeException::class, 'failed authentication');
});

it('refuses a token whose body was changed on the way', function () {
    $jwe = new Jwe(shamcashTestKey());
    $parts = explode('.', $jwe->seal(['billNo' => 'BN-1']));

    $parts[3] = rtrim(strtr(base64_encode('a different body entirely'), '+/', '-_'), '=');

    expect(fn () => $jwe->open(implode('.', $parts)))
        ->toThrow(RuntimeException::class, 'failed authentication');
});

it('refuses a token that died an hour ago, which is what stops a replay', function () {
    $jwe = new Jwe(shamcashTestKey());

    $token = $jwe->seal(['billNo' => 'BN-1'], 1800000000);

    expect(fn () => $jwe->open($token, 1800003600))
        ->toThrow(RuntimeException::class, 'has expired');
});

it('allows the half minute two clocks may differ by, and no more', function () {
    $jwe = new Jwe(shamcashTestKey());
    $token = $jwe->seal(['billNo' => 'BN-1'], 1800000000);

    expect($jwe->open($token, 1800000000 + 300 + 20)['billNo'])->toBe('BN-1');

    expect(fn () => $jwe->open($token, 1800000000 + 300 + 40))
        ->toThrow(RuntimeException::class, 'has expired');
});

it('refuses a secret key that is not thirty-two bytes', function () {
    expect(fn () => (new Jwe(base64_encode('too short')))->seal(['billNo' => 'BN-1']))
        ->toThrow(RuntimeException::class, '32 bytes');
});

it('refuses a token that is not a direct jwe at all', function () {
    expect(fn () => (new Jwe(shamcashTestKey()))->open('a.b.c.d'))
        ->toThrow(RuntimeException::class, 'not a direct JWE');
});

it('sends the bill sealed, with the agent key beside it in the clear', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'succeeded' => true, 'data' => ['paymentUrl' => 'https://pay.test/x'], 'message' => 'Success'])]);

    shamcashClientAgainstFakes()->createBill('BN-1', 50000, 'https://us.test/cb', 'https://us.test/back', 'note');

    Http::assertSent(function ($request) {
        return $request->url() === 'https://dev.example.test/services/api/ElectronicPayment/createBill'
            && array_keys($request->data()) === ['encData', 'agentKey']
            && $request['agentKey'] === 'agent-of-the-test';
    });
});

it('sends the amount in whole lira, where we hold it in the smallest unit', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);

    shamcashClientAgainstFakes()->createBill('BN-1', 50000, 'https://us.test/cb', 'https://us.test/back');

    Http::assertSent(function ($request) {
        $sent = (new Jwe(shamcashTestKey()))->open($request['encData']);

        return $sent['billNo'] === 'BN-1'
            && (float) $sent['amount'] === 500.0
            && $sent['currencyId'] === 2
            && $sent['callbackUrl'] === 'https://us.test/cb';
    });
});

it('carries the piastres across without a tail the division would have left', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => []])]);

    shamcashClientAgainstFakes()->createBill('BN-2', 1234567, 'https://us.test/cb', 'https://us.test/back');

    Http::assertSent(function ($request) {
        $sent = (new Jwe(shamcashTestKey()))->open($request['encData']);

        // الرقمُ كما كُتِبَ في JSON, لا كما قرأَه PHP بعدَ قسمةٍ عائمة.
        return json_encode($sent['amount']) === '12345.67';
    });
});

it('turns the smallest unit into whole lira and back without losing a piastre', function () {
    expect(ShamCashClient::major(0))->toBe(0.0)
        ->and(ShamCashClient::major(5))->toBe(0.05)
        ->and(ShamCashClient::major(50000))->toBe(500.0)
        ->and(ShamCashClient::major(1234567))->toBe(12345.67);
});

it('calls a bill successful on the code inside the body, not the code above it', function () {
    Http::fake(['*' => Http::response(['result' => 2500, 'data' => ['paymentUrl' => 'https://pay.test/x']], 200)]);

    $answer = shamcashClientAgainstFakes()->createBill('BN-1', 50000, 'https://us.test/cb', 'https://us.test/back');

    expect($answer['succeeded'])->toBeTrue()
        ->and($answer['data']['paymentUrl'])->toBe('https://pay.test/x');
});

it('calls a bill failed on the code inside the body, though the request itself was fine', function () {
    Http::fake(['*' => Http::response(['result' => 1704, 'succeeded' => false, 'data' => null, 'message' => 'Bill No Already Exists'], 200)]);

    $answer = shamcashClientAgainstFakes()->createBill('BN-1', 50000, 'https://us.test/cb', 'https://us.test/back');

    expect($answer['succeeded'])->toBeFalse()
        ->and($answer['result'])->toBe(ShamCashClient::BILL_EXISTS);
});

it('refuses to invent a result where the answer carried none', function () {
    Http::fake(['*' => Http::response('<html>bad gateway</html>', 502)]);

    expect(fn () => shamcashClientAgainstFakes()->createBill('BN-1', 50000, 'https://us.test/cb', 'https://us.test/back'))
        ->toThrow(RuntimeException::class, 'http 502');
});

it('asks about a bill at the endpoint for asking, not the one for opening', function () {
    Http::fake(['*' => Http::response(['result' => 1703, 'message' => 'Bill Not Found'])]);

    $answer = shamcashClientAgainstFakes()->billInfo('BN-9');

    expect($answer['result'])->toBe(ShamCashClient::BILL_NOT_FOUND);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/ElectronicPayment/getBillInfo'));
});

it('refuses to start at all where the server was never given a key', function () {
    config()->set('sanabel.shamcash', ['base_url' => 'https://dev.example.test/services', 'agent_key' => null, 'secret_key' => null]);

    expect(fn () => ShamCashClient::fromConfig())
        ->toThrow(RuntimeException::class, 'agent_key');
});

it('keeps the door shut until the association opens it', function () {
    expect(config('sanabel.features.shamcash.default'))->toBeFalse();
});
