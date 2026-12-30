<?php

declare(strict_types=1);

// STRIPE_* predates Payment Core. A deployment that only sets those keeps working:
// they fill whichever mode the secret key belongs to, and switch Stripe on.
$legacySecret = (string) env('STRIPE_SECRET', '');
$legacyMode = $legacySecret === '' ? null : (preg_match('/^(sk|rk)_live_/', $legacySecret) ? 'live' : 'test');
$legacy = static fn (string $mode, string $key): ?string => $legacyMode === $mode ? env($key) : null;

return [
    'default_provider' => env('LIBERU_PAYMENT_PROVIDER', 'stripe'),

    'tenant' => env('PAYMENT_TENANT', 'platform'),

    'webhooks' => [
        'enabled' => (bool) env('PAYMENT_WEBHOOKS_ENABLED', true),
        'path' => env('PAYMENT_WEBHOOKS_PATH', 'payments/webhooks'),
    ],

    // A value set here wins over what an administrator saved in /admin/payment-gateways.
    'gateways' => [
        'stripe' => [
            'enabled' => env('PAYMENT_STRIPE_ENABLED', $legacyMode === null ? null : true),
            'mode' => env('PAYMENT_STRIPE_MODE', $legacyMode),
            'credentials' => [
                'test' => [
                    'secret_key' => env('PAYMENT_STRIPE_TEST_SECRET_KEY', $legacy('test', 'STRIPE_SECRET')),
                    'publishable_key' => env('PAYMENT_STRIPE_TEST_PUBLISHABLE_KEY', $legacy('test', 'STRIPE_KEY')),
                    'webhook_secret' => env('PAYMENT_STRIPE_TEST_WEBHOOK_SECRET', $legacy('test', 'STRIPE_WEBHOOK_SECRET')),
                ],
                'live' => [
                    'secret_key' => env('PAYMENT_STRIPE_LIVE_SECRET_KEY', $legacy('live', 'STRIPE_SECRET')),
                    'publishable_key' => env('PAYMENT_STRIPE_LIVE_PUBLISHABLE_KEY', $legacy('live', 'STRIPE_KEY')),
                    'webhook_secret' => env('PAYMENT_STRIPE_LIVE_WEBHOOK_SECRET', $legacy('live', 'STRIPE_WEBHOOK_SECRET')),
                ],
            ],
        ],
    ],
];
