<?php

namespace App\Factories;

use App\Interfaces\PaymentGatewayInterface;
use App\Services\PaymentGateways\PayPalGateway;
use App\Services\PaymentGateways\StripeGateway;
use App\Support\Money;
use InvalidArgumentException;
use Liberu\Payment\Core\Services\GatewayAvailability;

class PaymentGatewayFactory
{
    /** Gateway key => what a shopper sees. */
    public const GATEWAYS = [
        'stripe' => 'Card (Stripe)',
        'paypal' => 'PayPal',
    ];

    /** Gateways whose integration confirms a payment with the provider before reporting success. */
    public const VERIFIED = ['stripe'];

    public static function isVerified(string $gateway): bool
    {
        return in_array($gateway, self::VERIFIED, true);
    }

    /**
     * What a shopper may be offered: verified here, and installed, enabled, configured
     * and able to charge the store's currency in Payment Core.
     *
     * @param  list<string>  $gateways
     * @return list<string>
     */
    public static function offerable(array $gateways): array
    {
        return array_values(array_filter($gateways, self::isAvailable(...)));
    }

    public static function isAvailable(string $gateway): bool
    {
        return self::isVerified($gateway)
            && app(GatewayAvailability::class)->isAvailable($gateway, GatewayAvailability::PAYMENT, Money::currency());
    }

    /** Whether the platform holds the gateway's credentials: in /admin/payment-gateways or the environment. */
    public static function isConfigured(string $gateway): bool
    {
        return app(GatewayAvailability::class)->status($gateway)?->configured() ?? false;
    }

    public static function create(string $gateway): PaymentGatewayInterface
    {
        // Resolve through the container so gateways are injectable (tests can bind
        // a fake) and their own dependencies are wired.
        return match ($gateway) {
            'stripe' => app(StripeGateway::class),
            'paypal' => app(PayPalGateway::class),
            default => throw new InvalidArgumentException("Unsupported payment gateway: {$gateway}"),
        };
    }
}
