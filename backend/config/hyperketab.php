<?php

// Hyper Ketab backend settings. Secrets come from .env — never commit real values.
return [

    // The website (WordPress + WooCommerce on hyperketab.com). Customers, the wallet (TeraWallet) and
    // website orders live there; this app links to them instead of duplicating them.
    'wordpress' => [
        'url' => env('WP_URL', 'https://hyperketab.com'),
        'connection' => env('WP_DB_CONNECTION', 'wordpress'),   // see config/database.php
        'prefix' => env('WP_TABLE_PREFIX', 'wp_'),
        // usermeta keys that may hold a customer's mobile number on this site
        'phone_meta_keys' => ['billing_phone', 'dina_user_mobile', 'phone_number', '_billing_phone', 'digits_phone_no'],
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
        'driver' => env('SMS_DRIVER', 'log'),                    // log | kavenegar | ippanel
        'kavenegar_key' => env('KAVENEGAR_API_KEY'),
        'kavenegar_template' => env('KAVENEGAR_OTP_TEMPLATE', 'hyperketab-otp'),
        'ippanel_key' => env('IPPANEL_API_KEY'),
        'ippanel_pattern' => env('IPPANEL_OTP_PATTERN'),
        'ippanel_from' => env('IPPANEL_FROM'),
        'ippanel_variable' => env('IPPANEL_OTP_VARIABLE', 'code'),
    ],

    'otp' => [
        'ttl' => 120,          // seconds
        'max_attempts' => 5,
        'length' => 5,
        'resend_after' => 60,  // seconds before a new code may be requested
    ],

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
