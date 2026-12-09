<?php

namespace App\Payments\ShamCash;

use RuntimeException;

/**
 * T-383 — الظرفُ المختوم.
 *
 * شام كاش لا تقبلُ جسداً مقروءاً: كلُّ طلبٍ يُرسَلُ معمّى داخلَ رمزِ JWE من
 * نوعِ Direct، والمفتاحُ متبادَلٌ سلفاً (alg: dir) لا مُرسَلٌ مع الرسالة. لذلك
 * المقطعُ الثاني من الرمزِ فارغٌ دائماً — خمسةُ مقاطعَ لا أربعة.
 *
 * ولا حزمةَ جديدةً هنا (المادة ٣): A256GCM هي ما تفعلُه openssl أصلاً، وكلُّ
 * ما تبقّى ترميزُ base64url. حزمةُ JWE كاملةٌ لأربعينَ سطراً مقايضةٌ خاسرة.
 *
 * الترويسةُ المُرمَّزةُ نفسُها هي البياناتُ المُوثَّقةُ الإضافية (AAD): هكذا
 * يَنصُّ RFC 7516، وهكذا تتحقّقُ شام كاش. فإن بدّلَ أحدٌ حرفاً من الترويسةِ
 * سقطَ فكُّ التعميةِ كلُّه، وهذا هو المقصود.
 */
class Jwe
{
    /** الترويسةُ التي نُرسلُ بها، بترتيبِ حقولِها كما في وثيقةِ شام كاش. */
    private const HEADER = ['alg' => 'dir', 'enc' => 'A256GCM', 'cty' => 'json'];

    /** عمرُ الرمز. الوثيقةُ تفرضُ خمسَ دقائقَ من لحظةِ إصداره. */
    public const LIFETIME = 300;

    /** @param  string  $secret  المفتاحُ السرّيُّ كما تُسلّمُه شام كاش: base64 لاثنينِ وثلاثينَ بايت. */
    public function __construct(private readonly string $secret) {}

    /** المفتاحُ الخام. يُتحقَّقُ من طولِه هنا لا عندَ أوّلِ طلبٍ فاشل. */
    private function key(): string
    {
        $key = base64_decode($this->secret, true);

        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('shamcash secret key must decode to 32 bytes');
        }

        return $key;
    }

    /**
     * يختمُ حمولةً. تُضافُ iat وexp هنا لا عندَ المُنادي، لأنّهما شرطٌ في كلِّ
     * طلبٍ ونسيانُهما في مكانٍ واحدٍ يكفي لتعطيلِ ذلك المكانِ وحدَه.
     */
    public function seal(array $payload, ?int $now = null): string
    {
        $now ??= time();

        $payload['iat'] = $now;
        $payload['exp'] = $now + self::LIFETIME;

        $header = $this->b64(json_encode(self::HEADER, JSON_UNESCAPED_SLASHES));
        $iv = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $header,
            16,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('shamcash payload could not be encrypted');
        }

        // المقطعُ الثاني فارغ: لا مفتاحَ مُرسَلٌ مع رسالةٍ مفتاحُها متبادَلٌ سلفاً.
        return implode('.', [$header, '', $this->b64($iv), $this->b64($ciphertext), $this->b64($tag)]);
    }

    /**
     * يفتحُ ظرفاً وصلَنا — وهذا هو الطرفُ الخطير، لأنّ الرمزَ هنا يأتي من
     * الشبكةِ لا منّا. فكلُّ ما لا نثقُ به يُرفَضُ باستثناءٍ واحد، ولا يُسلَّمُ
     * نصفُ نتيجةٍ إلى مُنادٍ يظنُّها كاملة.
     */
    public function open(string $token, ?int $now = null): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 5 || $parts[1] !== '') {
            throw new RuntimeException('shamcash token is not a direct JWE');
        }

        [$header, , $iv, $ciphertext, $tag] = $parts;

        $plain = openssl_decrypt(
            $this->unb64($ciphertext),
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $this->unb64($iv),
            $this->unb64($tag),
            $header,
        );

        if ($plain === false) {
            throw new RuntimeException('shamcash token failed authentication');
        }

        $payload = json_decode($plain, true);

        if (! is_array($payload)) {
            throw new RuntimeException('shamcash token carried no object');
        }

        /*
         | انتهاءُ الصلاحيةِ هو ما يمنعُ إعادةَ إرسالِ إشعارٍ قديمٍ بعدَ أسبوع.
         | نسمحُ بانحرافِ ثلاثينَ ثانيةً بينَ الساعتين، لا أكثر: هذا فرقُ
         | ساعاتِ خوادمَ لا فرقُ نيّة.
         */
        $now ??= time();

        if (! isset($payload['exp']) || ! is_numeric($payload['exp'])) {
            throw new RuntimeException('shamcash token carried no expiry');
        }

        if ((int) $payload['exp'] + 30 < $now) {
            throw new RuntimeException('shamcash token has expired');
        }

        return $payload;
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function unb64(string $encoded): string
    {
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($raw === false) {
            throw new RuntimeException('shamcash token segment is not base64url');
        }

        return $raw;
    }
}
