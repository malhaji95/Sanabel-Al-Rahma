<?php

namespace App\Services;

use Closure;

/**
 * T-121 — how long an identity number and a telephone number are, in one
 * place, because the association asked for both «في كل شي في الموقع».
 *
 * «عند ادخال الرقم الوطني 11 الرقم يتوقف, يعني لا يقبل اكثر او اقل» and «عند
 * ادخال رقم الهاتف … موجود ارقام التي هي 10 ارقام», 25 October.
 *
 * Two lengths, five screens and a public form between them, which is what a
 * shared rule is for: a number typed into the household file, the landlord's,
 * the doctor's, the creditor's and a donor's all answers to the same one.
 *
 * It also accepts Arabic-Indic digits. A researcher filling the form on an
 * Arabic keyboard types ٠٩٣٣, and a field that refuses it is a field that
 * reads as broken rather than as strict.
 */
final class IdentityFormat
{
    public const NATIONAL_ID_DIGITS = 11;

    public const PHONE_DIGITS = 10;

    /** ٠١٢٣٤٥٦٧٨٩ and ۰۱۲۳۴۵۶۷۸۹, which phone keyboards send. */
    private const ARABIC_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * A rule that counts the digits rather than the characters.
     *
     * `digits:11` would do, if people typed only ASCII and never a space.
     * They type ٠٩٣٣ and they type «0933 123 456», and both are the number
     * they mean — so the value is read as digits first and measured after,
     * exactly as it will be stored.
     */
    public static function lengthRule(int $digits, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($digits, $message) {
            if (blank($value)) {
                return;
            }

            if (strlen((string) self::digits((string) $value)) !== $digits) {
                $fail($message);
            }
        };
    }

    /**
     * A telephone number the system can tell apart from somebody else's.
     *
     * T-339 — it must carry a country, either written into it or taken from
     * the default, and the rest must be a plausible subscriber number. E.164
     * caps the whole thing at fifteen digits; the floor of eight is what
     * stops half a number being stored as a whole one.
     */
    public static function phoneRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (blank($value)) {
                return;
            }

            /*
             | T-368 — a field holding a code and nothing else is a field
             | nobody filled in.
             |
             | The picker now writes the country code into the box so that
             | what a person sees is what will be sent. On an optional field
             | — the general donation's telephone is one — that would
             | otherwise turn «left alone» into «too short», and refuse a
             | donation over a box the donor never touched.
             */
            if (self::isBareDialCode((string) $value)) {
                return;
            }

            $full = self::msisdn((string) $value);
            $length = strlen((string) $full);

            if ($length < 8 || $length > 15) {
                $fail(__('sanabel.auth.phone_length'));

                return;
            }

            if (app(CallingCodes::class)->dialOf((string) $full) === null) {
                $fail(__('sanabel.auth.phone_country'));
            }
        };
    }

    /**
     * One telephone number written one way, so that two spellings of it are
     * one donor and two people are never one.
     *
     * T-339 — «رقم الجوال لازم يكون فيه مفتاح الدولة والرقم حتى ما يصير
     * تعارض», 3 December. The donation forms took ten local digits and
     * nothing else, so a Syrian on 0791234567 and a Jordanian on 0791234567
     * hashed the same and the system counted them as one person giving
     * twice.
     *
     * The rule, and it is the whole rule:
     *
     *   00963931234567  →  963931234567   an international prefix, dropped
     *   +963 931 234567 →  963931234567   punctuation, dropped
     *   0931234567      →  963931234567   a national trunk 0, replaced by
     *                                     the default country's code
     *   963931234567    →  963931234567   already written in full
     *
     * The default country is configuration (`sanabel.default_dial`), because
     * a dialling code is data about where the association works, and rule 5
     * keeps that out of the code.
     *
     * A number this cannot place is returned as its digits, unchanged. It is
     * not the formatter's business to refuse one; validation says so, where
     * the person who typed it can read the reason.
     */
    /** Whether this is a country code with no number after it. */
    public static function isBareDialCode(string $value): bool
    {
        $digits = self::digits($value);

        if ($digits === null || $digits === '') {
            return true;
        }

        foreach (app(CallingCodes::class)->all() as $country) {
            if ($digits === ltrim((string) $country['dial'], '+')) {
                return true;
            }
        }

        return false;
    }

    public static function msisdn(?string $value): ?string
    {
        $digits = self::digits($value);

        if ($digits === null) {
            return null;
        }

        // The international access prefix people dial from a landline.
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = ltrim((string) config('sanabel.default_dial', '963'), '+').substr($digits, 1);
        }

        return $digits === '' ? null : $digits;
    }

    /**
     * T-461 — what a telephone box holds before anybody types in it: the
     * default country's code and a space, «+963 ».
     *
     * «مفتاح الدولة في الاهداء والتبرع لازم يكون تلقائيا سوريا الا في حال
     * تغييره», 15 December. The phone field wrote this into an empty box
     * from the browser (T-368), but on a Livewire form `wire:model` then
     * set the box back to the component's empty property, so the donor saw
     * «+», typed a local number and was told the code was unknown. A form
     * that binds the box therefore starts its property here instead.
     */
    public static function defaultDialPrefix(): string
    {
        return '+'.ltrim((string) config('sanabel.default_dial', '963'), '+').' ';
    }

    /**
     * The number a guest left, or null when the box still holds nothing but
     * the code it was opened with — so every guest who leaves it alone is
     * not one donor keyed on «963».
     */
    public static function guestMsisdn(?string $value): ?string
    {
        return self::isBareDialCode((string) $value) ? null : self::msisdn($value);
    }

    /**
     * The digits of a number as typed: Arabic-Indic read as the digits they
     * are, and the spaces, dashes and brackets people put in a telephone
     * number dropped.
     */
    public static function digits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strtr($value, self::ARABIC_DIGITS);

        $digits = preg_replace('/\D+/u', '', $value);

        return $digits === '' ? null : $digits;
    }
}
