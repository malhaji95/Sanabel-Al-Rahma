<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * T-438 — short messages through MTN Syria's HTTP gateway.
 *
 * One GET to ConcatenatedSender.aspx with the account, the sender name, the
 * number, the text as UTF-16BE hex and a language flag. The account's
 * password travels in that query string, which makes the whole address a
 * secret: it is built here, handed to the HTTP client and dropped. It is
 * never logged, stored, shown or put into an exception message — a client
 * that throws is recorded by the class of what it threw and nothing more,
 * the way T-425 records a refused mail.
 *
 * What the gateway answers is not yet known. Until it is, any 2xx is a send
 * and anything else is a failure for the retry policy; the reply's first
 * words are kept so the format can be learnt (docs/07-decisions.md).
 */
final class MtnSms
{
    /** Characters per (concatenated) message, as MTN gave them. */
    public const ARABIC_LIMIT = 201;

    public const ENGLISH_LIMIT = 459;

    /** How much of the gateway's reply a notification row keeps. */
    public const STORED_REPLY = 64;

    /** How much of it the settings screen shows after a test send. */
    public const SHOWN_REPLY = 200;

    /** Both halves of the account are in the server's environment. */
    public static function configured(): bool
    {
        return filled(config('services.mtn_sms.user')) && filled(config('services.mtn_sms.pass'));
    }

    /** On only when the association switched it on and the server can send. */
    public static function enabled(): bool
    {
        return self::configured()
            && (bool) Setting::value('sms_enabled', config('sanabel.setting_defaults.sms_enabled'));
    }

    /** @return list<string> the notification templates that may also go by SMS */
    public static function types(): array
    {
        return array_values(array_filter((array) Setting::value(
            'sms_types',
            config('sanabel.setting_defaults.sms_types'),
        ), 'is_string'));
    }

    public static function wants(string $templateKey): bool
    {
        return self::enabled() && in_array($templateKey, self::types(), true);
    }

    /**
     * A Syrian mobile number as the gateway takes it, 9639xxxxxxxx, or null.
     *
     * 09xxxxxxxx, +9639… and 009639… are the same number written three ways;
     * IdentityFormat::msisdn (T-339) already reads them as one, and this
     * only asks that what it gives back is a Syrian mobile.
     */
    public static function number(?string $phone): ?string
    {
        $full = IdentityFormat::msisdn($phone);

        return $full !== null && preg_match('/^9639\d{8}$/', $full) === 1 ? $full : null;
    }

    /** The text as the gateway wants it: UTF-16BE, as lower-case hex. ابت → 06270628062a */
    public static function hex(string $text): string
    {
        return bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'));
    }

    /** 0 when the text holds an Arabic letter, 1 otherwise. */
    public static function lang(string $text): int
    {
        return preg_match('/\p{Arabic}/u', $text) === 1 ? 0 : 1;
    }

    public static function limit(string $text): int
    {
        return self::lang($text) === 0 ? self::ARABIC_LIMIT : self::ENGLISH_LIMIT;
    }

    /** Counted as UTF-16 units, which is what the gateway receives. */
    public static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);
    }

    public static function tooLong(string $text): bool
    {
        return self::length($text) > self::limit($text);
    }

    /**
     * Sends one text to one number.
     *
     * Never throws. `error` is a short key — `not_configured`, `bad_number`,
     * `too_long`, `http_<status>` — or the class basename of whatever the
     * HTTP client threw, never its message: the message of a failed
     * connection carries the full address, password included.
     *
     * @return array{sent: bool, status: ?int, reply: string, error: ?string}
     */
    public function send(string $number, string $text): array
    {
        if (! self::configured()) {
            return self::outcome(error: 'not_configured');
        }

        if (self::number($number) !== $number) {
            return self::outcome(error: 'bad_number');
        }

        if (self::tooLong($text)) {
            return self::outcome(error: 'too_long');
        }

        $query = [
            'User' => (string) config('services.mtn_sms.user'),
            'Pass' => (string) config('services.mtn_sms.pass'),
            'From' => (string) config('services.mtn_sms.from'),
            'Gsm' => $number,
            'Msg' => self::hex($text),
            'Lang' => self::lang($text),
        ];

        try {
            /*
             | Redirects are not followed blindly: a 3xx would send the same
             | address, password and all, on to wherever the Location header
             | points. T-454 — the live gateway answered 302, so one redirect
             | is followed when, and only when, it stays on the gateway's own
             | host and port over https: the password then reaches nobody but
             | the party it belongs to.
             */
            $response = self::request()->get((string) config('services.mtn_sms.url'), $query);
            $moved = null;

            if ($response->redirect()) {
                $moved = (string) $response->header('Location');
                $next = self::onTheGateway($moved);

                if ($next !== null) {
                    $response = str_contains($next, '?')
                        ? self::request()->get($next)
                        : self::request()->get($next, $query);
                    $moved = $response->redirect() ? (string) $response->header('Location') : null;
                }
            }
        } catch (Throwable $e) {
            return self::outcome(error: class_basename($e));
        }

        $sent = $response->successful();
        // Where it pointed, without the query string, which may carry the password.
        $where = $moved === null || $moved === '' ? '' : 'Location: '.strtok($moved, '?#').' ';

        return self::outcome(
            sent: $sent,
            status: $response->status(),
            // T-456 — the gateway answers a delivered text with the number
            // it went to; a phone number is not kept beside the notice (rule 10).
            reply: str_replace([$number, '0'.substr($number, 3)], '***', self::clean($where.$response->body())),
            error: $sent ? null : 'http_'.$response->status(),
        );
    }

    private static function request(): PendingRequest
    {
        return Http::timeout(20)->connectTimeout(10)->withoutRedirecting();
    }

    /**
     * T-454 — the absolute address of a redirect that stays on the gateway
     * (same host and port, over https), or null for anything else.
     */
    public static function onTheGateway(string $location): ?string
    {
        $base = parse_url((string) config('services.mtn_sms.url'));

        if ($location === '' || ! isset($base['host'])) {
            return null;
        }

        $origin = 'https://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');

        if (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
            return $origin.$location;
        }

        $to = parse_url($location);

        $same = is_array($to)
            && strtolower($to['scheme'] ?? '') === 'https'
            && strtolower($to['host'] ?? '') === strtolower($base['host'])
            && ($to['port'] ?? 443) === ($base['port'] ?? 443)
            && ! isset($to['user']) && ! isset($to['pass']);

        return $same ? $location : null;
    }

    /**
     * The gateway's reply, made safe to keep and to show.
     *
     * Read as UTF-8 with anything else replaced, control characters folded to
     * a space (the database refuses a NUL), and the account's credentials cut
     * out should the gateway ever echo the request back. Cut to what the
     * screen shows; a row keeps less.
     */
    public static function clean(string $reply): string
    {
        $reply = mb_convert_encoding($reply, 'UTF-8', 'UTF-8');

        foreach ([config('services.mtn_sms.pass'), config('services.mtn_sms.user')] as $secret) {
            $secret = (string) $secret;

            if ($secret === '') {
                continue;
            }

            // As typed, as a query string writes it, and as an HTML page would.
            $spellings = [$secret, urlencode($secret), rawurlencode($secret)];
            $spellings = array_merge($spellings, array_map(fn (string $spelling) => e($spelling), $spellings));

            $reply = str_ireplace(array_unique($spellings), '***', $reply);
        }

        $reply = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $reply);

        return mb_substr(trim($reply), 0, self::SHOWN_REPLY);
    }

    /** @return array{sent: bool, status: ?int, reply: string, error: ?string} */
    private static function outcome(bool $sent = false, ?int $status = null, string $reply = '', ?string $error = null): array
    {
        return ['sent' => $sent, 'status' => $status, 'reply' => $reply, 'error' => $error];
    }
}
