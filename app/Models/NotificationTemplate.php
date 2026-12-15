<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\Money;
use App\Services\MtnSms;
use Illuminate\Database\Eloquent\Model;

/**
 * T-480 — one notification template as the association set it: on or off,
 * the channels it goes on, and a subject and body that replace the defaults
 * in lang/ar/notifications.php (null keeps the default).
 *
 * The text may only carry the placeholders its default carries, plus the
 * link, so an edited text can hold nothing a caller did not already put in
 * the payload: a file number, a reference, a count, a link — never a name,
 * a phone or a wallet (rule 10).
 */
class NotificationTemplate extends Model
{
    use Auditable;

    public const CHANNELS = ['in_app', 'email', 'sms', 'whatsapp'];

    /**
     * Templates that cannot be switched off, nor lose their in-app channel:
     * the alerts the system raises about writes to watched records (T-95)
     * and about unusual behaviour (T-437). Nothing else in the system tells
     * the people named for them that it happened (docs/07-decisions.md).
     */
    public const MANDATORY = ['security_alert', 'unusual_national_id_searches', 'unusual_new_files'];

    /**
     * Values at the long end of what each placeholder carries, for the SMS
     * length estimate the edit screen makes. `:giver` is cut by the sender
     * to fit (T-469), so it counts as the two characters it can shrink to.
     */
    private const SAMPLES = [
        'ref' => 'DO-2026-000123-ABCDEFGHI',
        'reason' => 'لم يطابق رقم العملية كشف الحساب',
        'file_number' => 'SWA-12345',
        'period' => '2026-12',
        'due_date' => '2026-12-31',
        'expires_at' => '2026-12-31 23:59',
        'reference_no' => 'CMP-2026-000123',
        'id' => '123456',
        'count' => '999',
        'giver' => 'ع…',
    ];

    protected $fillable = ['key', 'subject', 'body', 'enabled', 'channels'];

    protected $casts = [
        'enabled' => 'boolean',
        'channels' => 'array',
    ];

    /**
     * Rows already read in this request, by key (null for a key with no row).
     * A batch of notices asks for the same template once per notice, and its
     * text once more per row drawn; without this each was a query.
     *
     * @var array<string, ?self>
     */
    private static array $loaded = [];

    protected static function booted(): void
    {
        // Any write to the table drops what the request is holding.
        static::saved(fn () => self::forget());
        static::deleted(fn () => self::forget());
    }

    public static function forget(): void
    {
        self::$loaded = [];
    }

    public static function for(string $key): ?self
    {
        if (! array_key_exists($key, self::$loaded)) {
            self::$loaded[$key] = static::query()->where('key', $key)->first();
        }

        return self::$loaded[$key];
    }

    /**
     * Whether a notice on this template goes by SMS, as far as the template
     * decides it: on and with SMS chosen, or with no row yet. The gateway
     * being on and the number being a Syrian mobile are asked separately.
     *
     * `$noAccount` is a message addressed through a gift card alone, to
     * somebody with no account (see carries()).
     */
    public static function sendsBySms(string $key, bool $noAccount = false): bool
    {
        $template = self::for($key);

        return $template === null || ($template->sends() && $template->carries('sms', $noAccount));
    }

    /** @return array<string, array<string, mixed>> every template the language file holds */
    public static function defaults(): array
    {
        return collect((array) trans('notifications', [], 'ar'))
            ->filter(fn ($template) => is_array($template) && isset($template['subject'], $template['body']))
            ->all();
    }

    /**
     * Gives every template in the language file its row, as T-480's
     * migration did: a template added later is on, in-app and by email.
     */
    public static function sync(): void
    {
        $have = static::query()->pluck('key')->all();

        foreach (array_diff_key(self::defaults(), array_flip($have)) as $key => $template) {
            static::query()->create([
                'key' => $key,
                'enabled' => true,
                'channels' => ($template['sms_by_giver'] ?? false) ? ['sms'] : ['in_app', 'email'],
            ]);
        }
    }

    public function mandatory(): bool
    {
        return in_array($this->key, self::MANDATORY, true);
    }

    /** T-469 — a message the giver chooses on the card, by SMS only. */
    public function byGiver(): bool
    {
        return (bool) (self::defaults()[$this->key]['sms_by_giver'] ?? false);
    }

    public function sends(): bool
    {
        return $this->enabled || $this->mandatory();
    }

    public function allows(string $channel): bool
    {
        return in_array($channel, (array) $this->channels, true)
            || ($channel === 'in_app' && $this->mandatory());
    }

    /**
     * Whether a row on this channel is written and sent.
     *
     * One exception to the channels chosen: `gift_card_ready` to a giver
     * with no account (T-469) goes by SMS while the template is on, whatever
     * its SMS box says, because it is the one way that giver is reached; a
     * giver with an account gets the SMS only when the box is ticked
     * (docs/07-decisions.md).
     */
    public function carries(string $channel, bool $noAccount = false): bool
    {
        return $this->allows($channel)
            || ($noAccount && $channel === 'sms' && $this->key === 'gift_card_ready');
    }

    public function defaultSubject(): string
    {
        return (string) (self::defaults()[$this->key]['subject'] ?? $this->key);
    }

    public function defaultBody(): string
    {
        return (string) (self::defaults()[$this->key]['body'] ?? '');
    }

    public function subjectText(): string
    {
        return filled($this->subject) ? (string) $this->subject : $this->defaultSubject();
    }

    public function bodyText(): string
    {
        return filled($this->body) ? (string) $this->body : $this->defaultBody();
    }

    /** @return list<string> the placeholders a text holds, without their colon */
    public static function placeholdersIn(string $text): array
    {
        preg_match_all('/:([a-z_]+)/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> the placeholders the default holds, which every text must keep */
    public function requiredPlaceholders(): array
    {
        return self::placeholdersIn($this->defaultBody());
    }

    /**
     * @return list<string> what an edited body may carry: what the default
     *                      carries, and the link, which every notice has
     */
    public function allowedPlaceholders(): array
    {
        return array_values(array_unique([...$this->requiredPlaceholders(), 'url']));
    }

    /** The body at its longest reasonable length, as the gateway counts it. */
    public function smsEstimate(string $body): int
    {
        return MtnSms::length($this->smsSample($body));
    }

    /**
     * The gateway's limit for the body as it is sent: a text written in
     * Latin letters is still an Arabic message once a placeholder fills it
     * with Arabic, and is held to the Arabic limit.
     */
    public function smsLimit(string $body): int
    {
        return MtnSms::limit($this->smsSample($body));
    }

    /** The body with every placeholder at the long end of what it carries. */
    private function smsSample(string $body): string
    {
        $replace = [':url' => route('gift.card', ['token' => str_repeat('x', 32)])];

        foreach (self::SAMPLES as $key => $value) {
            $replace[':'.$key] = $value;
        }

        $replace[':amount'] = number_format(12_500_000).' '.Money::short('SYP');

        return strtr($body, $replace);
    }
}
