<?php

namespace App\Listeners;

use App\Exceptions\InvalidOrderTransitionException;
use App\Models\Order;
use App\Notifications\OrderConfirmationNotification;
use App\Notifications\OrderRefundedNotification;
use App\Services\StoreContext;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Liberu\Payment\Core\Events\ProviderWebhookReceived;

/**
 * Reconciles orders with Stripe charges that happen out of band with checkout: an
 * async capture, or a refund issued from the Stripe dashboard. Payment Core has
 * already verified the signature and recorded the event once; queued, so a failure
 * here is retried rather than lost.
 */
class ReconcileOrderWithStripe implements ShouldQueue
{
    public function handle(ProviderWebhookReceived $received): void
    {
        if ($received->event->providerKey !== 'stripe') {
            return;
        }

        $charge = json_decode(json_encode($received->event->payload['data']['object'] ?? []));
        if (! is_object($charge)) {
            return;
        }

        // Across every store: Stripe posts to one endpoint, so the request's host says
        // nothing about which store the charge belongs to. The charge id is the authority.
        StoreContext::acrossAllStores(fn () => match ($received->event->eventType) {
            'charge.succeeded' => $this->markPaid($charge),
            'charge.failed' => $this->markFailed($charge),
            'charge.refunded' => $this->reconcileRefund($charge),
            default => null,
        });
    }

    private function orderForCharge(object $charge): ?Order
    {
        // Checkout stores the PaymentIntent id; older orders may hold the charge id.
        $ids = array_values(array_filter([$charge->id ?? null, $charge->payment_intent ?? null], 'is_string'));

        return $ids === [] ? null : Order::whereIn('transaction_id', $ids)->first();
    }

    private function markPaid(object $charge): void
    {
        $order = $this->orderForCharge($charge);

        if ($order && ! $this->chargeSettles($charge, $order)) {
            Log::warning('Stripe charge does not settle its order; not marking it paid.', ['order_id' => $order->id, 'charge' => $charge->id ?? null]);

            return;
        }

        // Email only when the webhook itself moves the order to paid; checkout already
        // sent the confirmation for a synchronous capture.
        if ($this->transition($order, Order::STATUS_PAID, 'Stripe webhook: charge.succeeded')) {
            Notification::route('mail', $order->customer_email)->notify(new OrderConfirmationNotification($order));
        }
    }

    private function markFailed(object $charge): void
    {
        $this->transition($this->orderForCharge($charge), Order::STATUS_FAILED, 'Stripe webhook: charge.failed');
    }

    private function reconcileRefund(object $charge): void
    {
        $order = $this->orderForCharge($charge);
        if (! $order) {
            return;
        }

        // Stripe's amount_refunded is the total so far: setting it keeps redeliveries
        // and refunds already recorded in-app idempotent.
        $refunded = (float) (($charge->amount_refunded ?? 0) / 100);
        $fully = $refunded >= (float) $order->total_amount;

        $order->update([
            'refund_total' => $refunded,
            'fully_refunded' => $fully,
            'partially_refunded' => ! $fully && $refunded > 0,
        ]);

        $target = $fully ? Order::STATUS_REFUNDED : Order::STATUS_PARTIALLY_REFUNDED;

        // Notify only for a newly recognised refund; an in-app refund already emailed.
        if ($this->transition($order, $target, 'Stripe webhook: charge.refunded')) {
            Notification::route('mail', $order->customer_email)->notify(new OrderRefundedNotification($order, $refunded));
        }
    }

    /** Webhooks arrive at least once and out of order, so an illegal transition is skipped, never thrown. */
    private function transition(?Order $order, string $status, string $notes): bool
    {
        if (! $order || ! in_array($status, Order::TRANSITIONS[$order->status] ?? [], true)) {
            return false;
        }

        try {
            $order->transitionTo($status, notes: $notes);
        } catch (InvalidOrderTransitionException) {
            return false;
        }

        return true;
    }

    private function chargeSettles(object $charge, Order $order): bool
    {
        $currency = (string) ($order->currency_code ?: Money::currency());

        return ($charge->paid ?? false) === true
            && ($charge->status ?? null) === 'succeeded'
            && (int) ($charge->amount ?? -1) === (int) round((float) $order->total_amount * 100)
            && strtoupper((string) ($charge->currency ?? '')) === strtoupper($currency);
    }
}
