<?php

/*
 * Electronic payment providers (phase 4b). Every credential comes from the environment; nothing here is a
 * secret. See docs/PAYMENT_PROVIDERS.md.
 *
 * Safety: a provider runs in "production" only when its *_ENVIRONMENT is production AND the application
 * runs with APP_ENV=production AND PAYMENTS_ALLOW_LIVE=true. Anything else is refused before a request is sent.
 */
return [
    'allow_live' => (bool) env('PAYMENTS_ALLOW_LIVE', false),

    // How often pending attempts are checked again (seconds), and when a still-pending attempt is reported.
    'poll_backoff' => [20, 40, 60, 120, 300, 600],
    'stuck_after_minutes' => (int) env('PAYMENTS_STUCK_AFTER_MINUTES', 30),
    'http_timeout' => (int) env('PAYMENTS_HTTP_TIMEOUT', 15),

    'mtn_momo' => [
        'enabled' => (bool) env('MTN_MOMO_ENABLED', false),
        'environment' => env('MTN_MOMO_ENVIRONMENT', 'sandbox'), // sandbox | production
        'base_url' => [
            'sandbox' => env('MTN_MOMO_SANDBOX_URL', 'https://sandbox.momodeveloper.mtn.com'),
            // The production host is issued by MTN Rwanda at go-live; there is deliberately no default.
            'production' => env('MTN_MOMO_PRODUCTION_URL'),
        ],
        // X-Target-Environment: "sandbox" in the sandbox; the market code (e.g. mtnrwanda) in production.
        'target_environment' => env('MTN_MOMO_TARGET_ENVIRONMENT', 'sandbox'),
        // The MTN sandbox only accepts EUR; production in Rwanda uses RWF. Never converted: the configured
        // currency is sent and verified as is.
        'currency' => env('MTN_MOMO_CURRENCY', 'RWF'),
        'collection_subscription_key' => env('MTN_MOMO_COLLECTION_SUBSCRIPTION_KEY'),
        'api_user' => env('MTN_MOMO_API_USER'),
        'api_key' => env('MTN_MOMO_API_KEY'),
        // Public HTTPS base the callback is sent to (must be whitelisted with MTN in production).
        'callback_host' => env('MTN_MOMO_CALLBACK_HOST'),
    ],

    'pesapal' => [
        'enabled' => (bool) env('PESAPAL_ENABLED', false),
        'environment' => env('PESAPAL_ENVIRONMENT', 'sandbox'),
        'base_url' => [
            'sandbox' => env('PESAPAL_SANDBOX_URL', 'https://cybqa.pesapal.com/pesapalv3'),
            'production' => 'https://pay.pesapal.com/v3',
        ],
        'consumer_key' => env('PESAPAL_CONSUMER_KEY'),
        'consumer_secret' => env('PESAPAL_CONSUMER_SECRET'),
        // Registered once with `php artisan payments:pesapal-register-ipn`, then stored here.
        'ipn_id' => env('PESAPAL_IPN_ID'),
        'currency' => env('PESAPAL_CURRENCY', 'RWF'),
        // Public HTTPS base for the customer return page and the IPN.
        'public_url' => env('PESAPAL_PUBLIC_URL', env('APP_URL')),
        // The Pesapal account username sent with refund requests (required by RefundRequest).
        'refund_username' => env('PESAPAL_REFUND_USERNAME'),
    ],
];
