<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Liberu\Payment\Core\Http\Controllers\PaymentWebhookController;
use Liberu\Payment\Core\Services\WebhookProcessor;

/**
 * The endpoint Stripe dashboards already point at. Payment Core verifies and records
 * the event; App\Listeners\ReconcileOrderWithStripe updates the order.
 */
class StripeWebhookController extends Controller
{
    public function handle(Request $request, WebhookProcessor $processor): JsonResponse
    {
        $response = app(PaymentWebhookController::class)($request, $processor, 'stripe');

        return $response->isSuccessful()
            ? new JsonResponse(['received' => true] + (array) $response->getData(true))
            : $response;
    }
}
