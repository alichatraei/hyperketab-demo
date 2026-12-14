<?php

// Hyper Ketab backend settings. Secrets come from .env — never commit real values.
return [

    // The website (WordPress + WooCommerce on hyperketab.com). Customers, the wallet (TeraWallet) and
    // website orders live there; this app links to them instead of duplicating them.
    'wordpress' => [
        'url' => env('WP_URL', 'https://hyperketab.com'),
        'connection' => env('WP_DB_CONNECTION', 'wordpress'),   // see config/database.php
        'prefix' => env('WP_TABLE_PREFIX', 'wp_'),
        // usermeta keys written by the site's SMS-login plugins after the number was verified by a code. Only these
        // link an OTP sign-in to an existing website account.
        'verified_phone_meta_keys' => ['dina_user_mobile', 'digits_phone_no'],
        // other keys that may hold a mobile number (typed by the customer, never verified): only shown/prefilled,
        // never used to pick the account an OTP sign-in lands in
        'phone_meta_keys' => ['billing_phone', 'phone_number', '_billing_phone'],
        'timezone' => env('WP_TIMEZONE', 'Asia/Tehran'),         // WordPress "current_time('mysql')" zone
        // phone-only app signups get this placeholder e-mail on the website ({phone}@domain)
        'placeholder_email_domain' => env('WP_PLACEHOLDER_EMAIL_DOMAIN', 'app.hyperketab.com'),
    ],

    'woocommerce' => [
        'key' => env('WC_CONSUMER_KEY'),
        'secret' => env('WC_CONSUMER_SECRET'),
        // fake = don't call the website (local development / tests)
        'fake' => env('WC_FAKE', true),
        'auth' => env('WC_AUTH', 'basic'),                       // basic | query (if the host strips Authorization)
        'timeout' => 20,
    ],

    // One wallet for site + app: TeraWallet.
    //   terawallet_api  → TeraWallet REST API on the website (needs WooCommerce keys)   [production]
    //   terawallet_db   → read/write wp_woo_wallet_transactions directly (same server, no keys)
    //   fake            → local table, for development and tests
    'wallet' => [
        'driver' => env('WALLET_DRIVER', 'fake'),
        'currency' => env('WALLET_CURRENCY', 'IRT'),
        'blog_id' => 1,
        'lock_timeout' => 10,                                    // seconds, MySQL GET_LOCK shared with TeraWallet
        'topup_min' => 10000,
        'topup_max' => 50000000,
    ],

    'zibal' => [
        'merchant' => env('ZIBAL_MERCHANT', 'zibal'),           // "zibal" = Zibal's sandbox merchant
        'callback' => env('ZIBAL_CALLBACK_URL'),                 // defaults to route('payments.zibal.callback')
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),                    // log | kavenegar | ippanel | safirak
        'kavenegar_key' => env('KAVENEGAR_API_KEY'),
        'kavenegar_template' => env('KAVENEGAR_OTP_TEMPLATE', 'hyperketab-otp'),
        'ippanel_key' => env('IPPANEL_API_KEY'),
        'ippanel_pattern' => env('IPPANEL_OTP_PATTERN'),
        'ippanel_from' => env('IPPANEL_FROM'),
        'ippanel_variable' => env('IPPANEL_OTP_VARIABLE', 'code'),
        // Safirak / «یک پیامک» panel (payam.safirak.com → وب سرویس / الگو / توکن امنیتی)
        'safirak_token' => env('SAFIRAK_TOKEN'),
        'safirak_pattern' => env('SAFIRAK_OTP_PATTERN'),
        'safirak_from' => env('SAFIRAK_FROM'),                  // a «خدماتی» (service) line, e.g. 21000051112
        'safirak_variable' => env('SAFIRAK_OTP_VARIABLE', 'code'),
        'safirak_base' => env('SAFIRAK_BASE', 'https://api-payamak.com/api/v3/rest'),
    ],

    'otp' => [
        'ttl' => 120,               // seconds
        'max_attempts' => 3,        // wrong guesses per code
        'length' => 4,              // digits, for apps that size their code screen from the reply (any_length)
        'legacy_length' => 5,       // Android 1.0.6 and older: their code screen has 5 fixed boxes
        'resend_after' => 60,       // seconds before a new code may be requested
        'max_codes_per_day' => 8,   // codes per phone in 24 hours
        'lock_failures' => 15,      // wrong guesses per phone in 24 hours that lock it…
        'lock_hours' => 24,         // …for this long
    ],

    // Push to the app (App\Services\Push). Secrets stay in .env / a file outside public_html.
    'push' => [
        // Android (FCM HTTP v1): path of the Firebase service-account JSON («Project settings › Service accounts ›
        // Generate new private key»), e.g. /home/julaeico/firebase-hyperketab.json — never inside public_html
        'fcm_credentials' => env('FCM_CREDENTIALS'),
        // a relay outside Iran can stand in for Google if the host's address is refused (same paths)
        'fcm_endpoint' => env('FCM_ENDPOINT', 'https://fcm.googleapis.com'),
        'fcm_oauth_url' => env('FCM_OAUTH_URL'),                // default: token_uri of the JSON file
        // the web app (PWA): VAPID key pair from `php artisan hk:vapid-keys` (base64url, P-256)
        'vapid_public' => env('VAPID_PUBLIC_KEY'),
        'vapid_private' => env('VAPID_PRIVATE_KEY'),
        'vapid_subject' => env('VAPID_SUBJECT', 'https://hyperketab.com'),
        'android_channel' => 'default',                          // created by the app before it asks for permission
        'ttl' => 3 * 86400,                                      // seconds a push waits for a phone that is offline
        'timeout' => 15,
    ],

    // «پیام‌های گروهی» in /admin (App\Services\Campaigns): push + the app's bell + SMS to a segment of app customers
    'campaigns' => [
        // advertising line of the Safirak panel for campaign SMS (free text through sms/send) — not the service line
        // of the login codes (SAFIRAK_FROM). Empty = campaigns cannot send SMS.
        'sms_from' => env('SAFIRAK_BULK_FROM'),
        'sms_max' => (int) env('HK_SMS_CAMPAIGN_MAX', 1000),     // numbers per campaign; a bigger audience is refused
        'sms_hours' => env('HK_SMS_HOURS', '8-21'),              // Tehran hours SMS may go out (from-to, "to" excluded)
        'inbox_days' => 30,                                      // how long a campaign stays in the app's bell
        'batch' => 200,                                          // recipients per step (Safirak's limit per call)
        'budget' => 45,                                          // seconds one cron run may spend (cron runs every minute)
    ],

    // «تیکت‌های پشتیبانی» (App\Services\Tickets): conversations with app customers in both panels
    'tickets' => [
        'disk' => env('HK_PRIVATE_DISK', 'local'),               // attachments: private, served through signed URLs only
        'max_kb' => 4096,                                        // one image (jpg, png, webp) or PDF per message
        'max_open' => 5,                                         // tickets a customer may have open at once
        'link_minutes' => 60,                                    // how long an attachment's signed URL works
        'inbox_days' => 30,                                      // how long a staff reply stays in the app's bell
    ],

    'auth' => [
        // POST /auth/register (e-mail + password signup). Off: the e-mail is not verified, so new app accounts
        // sign up with a mobile number (OTP). Existing website users can still sign in with e-mail + password.
        'email_signup' => (bool) env('HK_EMAIL_SIGNUP', false),
        // how often (seconds) an app session is compared with the website password (changed → signed out)
        'password_check_every' => 600,
    ],

    // Production refuses to boot with sandbox / development settings (APP_DEBUG, WC_FAKE, fake wallet, SMS log,
    // Zibal sandbox merchant) unless this is true — only for a first test on the host; the panels show a red banner.
    'allow_sandbox' => (bool) env('HK_ALLOW_SANDBOX', false),

    'reader' => [
        'max_devices' => 3,
        'licence_days' => 30,
        'sample_pages' => 3,
        'disk' => env('HK_PRIVATE_DISK', 'local'),               // encrypted books + audio, never public
    ],

    // where the app goes back to after a gateway payment
    'app_return_url' => env('APP_RETURN_URL', 'hyperketab://pay/result'),
    // …and for payments started from the web app (PWA). The query string is appended, so it may
    // already have one, e.g. https://app.hyperketab.com/?pay=result. Empty = use app_return_url.
    'web_return_url' => env('WEB_RETURN_URL'),
];
