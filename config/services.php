<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    /*
     | T-438 — MTN Syria's HTTP gateway for short messages. The three values
     | come from the server's environment and nowhere else: the gateway takes
     | the password in its query string, so the full address is a secret too
     | and is never logged, stored or shown (see App\Services\MtnSms).
     */
    'mtn_sms' => [
        // T-455 — `General` with a capital G: the gateway answers the
        // lower-case path with a 302 to this one (checked from the server).
        'url' => 'https://services.mtnsyr.com:7443/General/MTNSERVICES/ConcatenatedSender.aspx',
        'user' => env('MTN_SMS_USER'),
        'pass' => env('MTN_SMS_PASS'),
        // An empty line in .env reads as '', which is not «unset».
        'from' => env('MTN_SMS_FROM') ?: 'Sanabel',
    ],

    /*
     | T-480 — WhatsApp Business API, not connected yet. While these are
     | empty the channel is shown «غير مربوط بعد» and nothing is written or
     | sent for it (App\Services\Notifications\WhatsAppSender).
     */
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
