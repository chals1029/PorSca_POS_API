<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Domain\UnsignedIntegerBound;
use App\Exceptions\PaymentGatewayException;
use App\Http\Controllers\Dev\LocalQrSimulatorController;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PayMongoSandboxGateway implements PaymentGateway
{
    public function createQrPayment(Payment $payment): array
    {
        $this->assertSandbox();
        $secret = (string) config('services.paymongo.secret_key');
        if ($secret === '') {
            $payload = 'PORSCA PRACTICE ONLY - NOT A PAYMENT - '.($payment->id ?? 'attempt').'-'.Str::uuid();
            if (app()->environment('local') && $payment->id !== null) {
                $payload = LocalQrSimulatorController::localPayQrDataUri($payment) ?? $payload;
            }

            return [
                'provider_payment_id' => 'sandbox_'.Str::uuid(),
                'qr_payload' => $payload,
                'checkout_url' => null,
                'metadata' => ['driver' => 'local-sandbox-fixture', 'payment_method' => 'qrph'],
            ];
        }
        if (! str_starts_with($secret, 'sk_test_') || $payment->amount < 1 || $payment->amount > UnsignedIntegerBound::MAX || $payment->currency !== 'PHP' || blank($payment->provider_operation_key)) {
            throw new PaymentGatewayException('Invalid sandbox payment configuration.');
        }

        $endpoint = rtrim((string) config('services.paymongo.endpoint'), '/');
        $providerId = $payment->provider_payment_id;
        if ($providerId === null) {
            $intent = $this->request('post', $endpoint, [
                'data' => ['attributes' => [
                    'amount' => $payment->amount, 'currency' => 'PHP',
                    'payment_method_allowed' => ['qrph'], 'description' => 'PorSca sale '.$payment->id,
                ]],
            ], $payment->provider_operation_key.':intent');
            $providerId = (string) $intent->json('data.id');
            if ($providerId === '') {
                throw new PaymentGatewayException('PayMongo returned an invalid payment intent.');
            }
            $payment->update(['provider_payment_id' => $providerId]);
            $intentAttributes = (array) $intent->json('data.attributes', []);
        } else {
            $intentAttributes = (array) $this->request('get', $endpoint.'/'.$providerId)->json('data.attributes', []);
        }
        // Recover an already attached intent before attempting to attach again.
        $qr = $this->qr($intentAttributes);
        $methodId = $payment->provider_method_id;
        if ($qr === null) {
            if ($methodId === null) {
                $method = $this->request('post', $this->resourceEndpoint($endpoint, 'payment_methods'), [
                    'data' => ['attributes' => [
                        'type' => 'qrph', 'expiry_seconds' => $payment->qr_seconds ?? (int) config('services.paymongo.qr_expiry_seconds', 1800),
                    ]],
                ], $payment->provider_operation_key.':method');
                $methodId = (string) $method->json('data.id');
                if ($methodId === '') {
                    throw new PaymentGatewayException('PayMongo returned an invalid QR Ph method.');
                }
                $payment->update(['provider_method_id' => $methodId]);
            }
            $attributes = ['payment_method' => $methodId];
            if (is_string($intentAttributes['client_key'] ?? null)) {
                $attributes['client_key'] = $intentAttributes['client_key'];
            }
            $attached = $this->request('post', $endpoint.'/'.$providerId.'/attach', [
                'data' => ['attributes' => $attributes],
            ], $payment->provider_operation_key.':attach');
            $intentAttributes = (array) $attached->json('data.attributes', []);
            $qr = $this->qr($intentAttributes);
        }
        if ($qr === null) {
            throw new PaymentGatewayException('PayMongo did not return a QR Ph image.');
        }
        $resourceId = data_get($intentAttributes, 'payments.0.id')
            ?? data_get($intentAttributes, 'payment.id') ?? data_get($intentAttributes, 'payment');
        if (! is_string($resourceId)) {
            $resourceId = null;
        }
        if ($resourceId !== null) {
            $payment->update(['provider_resource_id' => $resourceId]);
        }

        // In local dev only (opt-in), encode PayMongo's official sandbox test_url
        // into the displayed QR PNG so scanning with a phone camera opens the
        // PayMongo QRPH Test Payment Page directly. Never enabled outside local.
        if (app()->environment('local') && filter_var(env('LOCAL_QR_ENCODE_PAYMONGO_SIMULATOR', false), FILTER_VALIDATE_BOOLEAN)) {
            $testUrl = data_get($intentAttributes, 'next_action.code.test_url');
            if (is_string($testUrl) && filter_var($testUrl, FILTER_VALIDATE_URL) !== false && parse_url($testUrl, PHP_URL_SCHEME) === 'https') {
                $qr = LocalQrSimulatorController::qrUrlToDataUri($testUrl) ?? $qr;
            }
        }

        // PayMongo test_url is intentionally not stored or returned to cashiers.
        return [
            'provider_payment_id' => $providerId,
            'qr_payload' => $qr,
            'checkout_url' => null,
            'metadata' => ['driver' => 'paymongo-sandbox', 'provider_status' => $intentAttributes['status'] ?? null],
        ];
    }

    public function inspect(Payment $payment): array
    {
        $this->assertSandbox();
        if (blank($payment->provider_payment_id) || str_starts_with((string) $payment->provider_payment_id, 'sandbox_')) {
            return ['status' => Payment::PENDING, 'verified' => false];
        }
        $response = $this->request('get', rtrim((string) config('services.paymongo.endpoint'), '/').'/'.$payment->provider_payment_id);
        $attributes = (array) $response->json('data.attributes', []);
        $providerId = (string) $response->json('data.id');
        $status = strtolower((string) ($attributes['status'] ?? ''));
        $resourceId = data_get($attributes, 'payments.0.id')
            ?? data_get($attributes, 'payment.id') ?? data_get($attributes, 'payment');
        $verified = $providerId === $payment->provider_payment_id
            && ($attributes['amount'] ?? null) === $payment->amount
            && ($attributes['currency'] ?? null) === 'PHP'
            && ($attributes['livemode'] ?? null) === false;
        if ($verified && is_string($resourceId) && $resourceId !== '' && $payment->provider_resource_id === null) {
            $payment->update(['provider_resource_id' => $resourceId]);
        }

        $methodReference = data_get($attributes, 'payment_method.id') ?? ($attributes['payment_method'] ?? null);
        $paymentIntentRef = data_get($attributes, 'payments.0.attributes.payment_intent_id');
        $sourceType = data_get($attributes, 'payments.0.attributes.source.type');
        $methodMatched = $methodReference !== null
            ? is_string($methodReference) && $methodReference === $payment->provider_method_id
            : $payment->provider_method_id !== null
                && ($paymentIntentRef === null || $paymentIntentRef === $payment->provider_payment_id)
                && ($sourceType === null || strtolower((string) $sourceType) === 'qrph');

        // GATE-02 is deliberately not inferred from generic intent status.
        // Approved account validation must establish this method/payment correlation first.
        $attemptSpecific = $payment->checkout_id !== null && config('checkout.provider_finality_enabled')
            && $verified && $methodMatched
            && is_string($resourceId) && $resourceId !== '' && $resourceId === $payment->provider_resource_id;

        return [
            'attempt_specific' => $attemptSpecific,
            // No validated method-specific non-payability protocol exists yet.
            'non_payable' => false,
            'status' => match ($status) {
                'succeeded', 'paid' => Payment::PAID,
                'failed', 'cancelled', 'canceled' => Payment::FAILED,
                default => Payment::PENDING, // QR expiry is not intent failure.
            },
            'verified' => $verified,
            'resource_id' => is_string($resourceId) ? $resourceId : null,
        ];
    }

    public function simulationCapability(Payment $payment): string
    {
        if (! app()->environment('staging') || ! config('checkout.simulation_enabled')
            || config('services.paymongo.mode') !== 'sandbox' || $payment->checkout_id === null
            || blank($payment->provider_payment_id) || str_starts_with($payment->provider_payment_id, 'sandbox_')) {
            throw new PaymentGatewayException('Official simulation capability is unavailable.');
        }
        $response = $this->request('get', rtrim((string) config('services.paymongo.endpoint'), '/').'/'.$payment->provider_payment_id);
        $attributes = (array) $response->json('data.attributes', []);
        $methodReference = data_get($attributes, 'payment_method.id') ?? ($attributes['payment_method'] ?? null);
        $methodMatched = $methodReference !== null
            ? $methodReference === $payment->provider_method_id
            : $payment->provider_method_id !== null
                && data_get($attributes, 'next_action.type') === 'consume_qr'
                && data_get($attributes, 'next_action.code.amount') === $payment->amount;
        $url = data_get($attributes, 'next_action.code.test_url');
        if ($response->json('data.id') !== $payment->provider_payment_id
            || ($attributes['amount'] ?? null) !== $payment->amount || ($attributes['currency'] ?? null) !== 'PHP'
            || ($attributes['livemode'] ?? null) !== false || ! $methodMatched
            || ! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new PaymentGatewayException('Official simulation capability is unavailable.');
        }

        return $url;
    }

    public function localTestUrl(Payment $payment): ?string
    {
        if (! app()->environment('local') || config('services.paymongo.mode') !== 'sandbox'
            || blank($payment->provider_payment_id) || str_starts_with($payment->provider_payment_id, 'sandbox_')) {
            return null;
        }
        $response = $this->request('get', rtrim((string) config('services.paymongo.endpoint'), '/').'/'.$payment->provider_payment_id);
        $url = data_get($response->json('data.attributes', []), 'next_action.code.test_url');

        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https'
            ? $url
            : null;
    }

    public function status(Payment $payment): string
    {
        $result = $this->inspect($payment);

        return $result['verified'] ? $result['status'] : Payment::PENDING;
    }

    private function request(string $method, string $url, ?array $payload = null, ?string $key = null): Response
    {
        $secret = (string) config('services.paymongo.secret_key');
        if (! str_starts_with($secret, 'sk_test_')) {
            throw new PaymentGatewayException('PayMongo sandbox credentials are unavailable.');
        }
        $request = Http::withBasicAuth($secret, '')->acceptJson()->connectTimeout(5)->timeout(15);
        if ($key !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $key]);
        }
        try {
            $response = $method === 'post' ? $request->post($url, $payload) : $request->get($url);
        } catch (ConnectionException) {
            throw new PaymentGatewayException('PayMongo sandbox could not be reached.');
        }
        if ($response->failed()) {
            throw new PaymentGatewayException('PayMongo sandbox rejected the payment request.');
        }

        return $response;
    }

    private function assertSandbox(): void
    {
        if (config('services.paymongo.mode') !== 'sandbox') {
            throw new PaymentGatewayException('Only the PayMongo sandbox is enabled for this API.');
        }
    }

    private function resourceEndpoint(string $endpoint, string $resource): string
    {
        return (string) preg_replace('#/payment_intents$#', '/'.$resource, $endpoint);
    }

    private function qr(array $attributes): ?string
    {
        foreach (['next_action.code.image_url', 'qr_code', 'qr_payload'] as $key) {
            $value = data_get($attributes, $key);
            if (is_string($value) && $value !== '' && $value !== data_get($attributes, 'next_action.code.test_url')) {
                return $value;
            }
        }

        return null;
    }
}
