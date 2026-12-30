<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Store;
use App\Services\ChannelResolver;
use App\Services\PaymentGateways\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\Payment\Contracts\Contracts\PaymentGatewayRegistryContract;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Stripe\StripePaymentAdapter;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/** Checkout reaches Stripe through the payment modules the application actually boots. */
class StripeModuleWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_application_registers_the_stripe_adapter(): void
    {
        $registry = app(PaymentGatewayRegistryContract::class);

        $this->assertTrue($registry->has('stripe'));
        $this->assertInstanceOf(StripePaymentAdapter::class, $registry->resolve('stripe'));
    }

    #[DataProvider('unavailableGateways')]
    public function test_the_application_registers_no_unavailable_gateway(string $gateway): void
    {
        $this->assertFalse(app(PaymentGatewayRegistryContract::class)->has($gateway));
    }

    /** @return array<string, array{string}> */
    public static function unavailableGateways(): array
    {
        return array_combine(
            ['paypal', 'paddle', 'adyen', 'mollie', 'square', 'gocardless'],
            [['paypal'], ['paddle'], ['adyen'], ['mollie'], ['square'], ['gocardless']],
        );
    }

    public function test_checkout_charges_through_the_registered_stripe_adapter(): void
    {
        config(['payment-core.gateways.stripe.credentials.test.secret_key' => 'sk_test_wiring']);
        Store::query()->update(['currency_code' => 'GBP']);
        request()->attributes->set(ChannelResolver::ATTRIBUTE, Channel::firstOrFail());

        $previousClient = ApiRequestor::httpClient();
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()
            ->with('post', 'https://api.stripe.com/v1/payment_intents', Mockery::any(),
                Mockery::on(fn (array $params): bool => $params['amount'] === 1250
                    && $params['currency'] === 'gbp'
                    && $params['payment_method'] === 'pm_test'),
                false, 'v1', Mockery::any())
            ->andReturn(['{"id":"pi_wiring","object":"payment_intent","status":"succeeded","amount":1250,"currency":"gbp"}', 200, []]);
        ApiRequestor::setHttpClient($http);

        try {
            $result = app(StripeGateway::class)->processPayment(12.50, ['token' => 'pm_test', 'idempotency_key' => 'order_1']);
        } finally {
            ApiRequestor::setHttpClient($previousClient);
        }

        $this->assertSame(['success' => true, 'transaction_id' => 'pi_wiring'], $result);
        $this->assertTrue(Payment::query()->where('provider_intent_id', 'pi_wiring')->sole()->isPaid());
    }
}
