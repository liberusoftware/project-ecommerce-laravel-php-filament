<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

use App\Interfaces\PaymentGatewayInterface;
use App\Support\Money;
use Exception;
use Liberu\Payment\Contracts\DTOs\MoneyAmount;
use Liberu\Payment\Contracts\DTOs\RefundPaymentCommand;
use Liberu\Payment\Core\Models\Payment;
use Liberu\Payment\Core\Services\MerchantAccountResolver;
use Liberu\Payment\Core\Services\PaymentOrchestrator;
use Liberu\Payment\Core\Services\PaymentService;
use Liberu\Payment\Core\Support\ChargeRequest;

class StripeGateway implements PaymentGatewayInterface
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentOrchestrator $orchestrator,
        private readonly MerchantAccountResolver $accounts,
    ) {}

    public function processPayment(float $amount, array $paymentDetails): array
    {
        try {
            $token = $paymentDetails['token'] ?? $paymentDetails['payment_method'] ?? null;
            $orderId = $paymentDetails['order_id'] ?? null;
            $payment = $this->payments->charge(new ChargeRequest(
                providerKey: 'stripe',
                amount: new MoneyAmount((int) round($amount * 100), Money::currency()),
                idempotencyKey: (string) ($paymentDetails['idempotency_key'] ?? uniqid('ecom_stripe_', true)),
                payableType: $orderId === null ? null : 'order',
                payableId: $orderId === null ? null : (string) $orderId,
                paymentMethodToken: is_string($token) ? $token : null,
                description: 'Ecommerce payment transaction',
                metadata: array_filter(['order_id' => $orderId === null ? null : (string) $orderId]),
            ));
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        // Only a capture for exactly the requested amount counts as paid.
        return match (true) {
            $payment->isPaid() && $payment->provider_intent_id !== '' => ['success' => true, 'transaction_id' => $payment->provider_intent_id],
            $payment->requiresAction() => ['success' => false, 'error' => 'This payment needs additional authentication, which checkout does not support yet.'],
            $payment->hasFailed() => ['success' => false, 'error' => $payment->failure_message ?: 'The payment was declined.'],
            $payment->awaitingProvider() => ['success' => false, 'error' => 'The payment could not be processed.'],
            default => ['success' => false, 'error' => $payment->failure_message ?: 'Payment was not completed: '.$payment->state->value],
        };
    }

    public function processSubscription(string $planId, array $subscriptionDetails): array
    {
        return ['success' => false, 'error' => 'Stripe subscriptions are managed through liberusoftware/payment-core.'];
    }

    public function refundPayment(string $transactionId, float $amount): array
    {
        $refund = new MoneyAmount((int) round($amount * 100), Money::currency());
        $key = 'refund_'.$transactionId.'_'.$refund->amountMinor;

        try {
            $payment = Payment::query()->where('provider_key', 'stripe')->where('provider_intent_id', $transactionId)->first();
            if ($payment !== null) {
                $payment = $this->payments->refund($payment, $refund, $key);

                return ['success' => true, 'refund_id' => $payment->metadata['refunds'][$key]['provider_refund_id'] ?? null];
            }

            // Paid before the ledger existed.
            $result = $this->orchestrator->refund(new RefundPaymentCommand(
                account: $this->accounts->account('stripe'),
                providerReference: $transactionId,
                amount: $refund,
                idempotencyKey: $key,
                reason: 'requested_by_customer',
            ));

            return ['success' => true, 'refund_id' => $result->providerRefundId];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
