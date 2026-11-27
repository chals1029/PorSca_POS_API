<?php

namespace Tests\Unit;

use App\Exceptions\PaymentGatewayException;
use App\Models\Payment;
use App\Services\Payments\PayMongoSandboxGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayMongoSandboxGatewayTest extends TestCase
{
    public function test_missing_key_uses_a_labeled_local_sandbox_fixture(): void
    {
        config(['services.paymongo.mode' => 'sandbox', 'services.paymongo.secret_key' => null]);
        $payment = new Payment(['amount' => 1000, 'currency' => 'PHP']);

        $result = (new PayMongoSandboxGateway)->createQrPayment($payment);

        $this->assertStringStartsWith('sandbox_', $result['provider_payment_id']);
        $this->assertStringContainsString('PRACTICE ONLY', $result['qr_payload']);
        $this->assertStringContainsString('NOT A PAYMENT', $result['qr_payload']);
        $this->assertFalse(filter_var($result['qr_payload'], FILTER_VALIDATE_URL));
        $this->assertIsString($result['qr_payload']);
        $this->assertSame($result['qr_payload'], (string) $result['qr_payload']);
        $nextAttempt = (new PayMongoSandboxGateway)->createQrPayment($payment);
        $this->assertNotSame($result['qr_payload'], $nextAttempt['qr_payload']);
        $this->assertSame('local-sandbox-fixture', $result['metadata']['driver']);
    }

    public function test_configured_key_creates_a_qrph_payment_and_normalizes_status(): void
    {
        $secret = 'sk_test_fixture';
        config([
            'services.paymongo.mode' => 'sandbox',
            'services.paymongo.secret_key' => $secret,
            'services.paymongo.endpoint' => 'https://api.paymongo.test/v1/payment_intents',
        ]);
        Http::fake([
            'https://api.paymongo.test/v1/payment_intents' => Http::response([
                'data' => [
                    'id' => 'pi_test_001',
                    'attributes' => ['qr_code' => 'qr://test', 'status' => 'awaiting_payment'],
                ],
            ], 201),
            'https://api.paymongo.test/v1/payment_intents/pi_test_001' => Http::response([
                'data' => ['id' => 'pi_test_001', 'attributes' => ['status' => 'succeeded', 'amount' => 1000, 'currency' => 'PHP', 'livemode' => false]],
            ]),
        ]);
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'PHP',
            'id' => 10,
            'provider_operation_key' => 'op_fixture',
        ]);

        $gateway = new PayMongoSandboxGateway;
        $created = $gateway->createQrPayment($payment);
        $this->assertSame('pi_test_001', $created['provider_payment_id']);
        $this->assertSame('qr://test', $created['qr_payload']);
        $payment->provider_payment_id = $created['provider_payment_id'];
        $this->assertSame(Payment::PAID, $gateway->status($payment));

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization') && str_contains($request->body(), 'qrph'));
    }

    public function test_non_sandbox_mode_is_rejected(): void
    {
        config(['services.paymongo.mode' => 'production']);
        $this->expectException(PaymentGatewayException::class);

        (new PayMongoSandboxGateway)->createQrPayment(new Payment(['amount' => 100]));
    }

    public function test_inspect_correlates_real_paymongo_qrph_response_without_payment_method_field(): void
    {
        config([
            'services.paymongo.mode' => 'sandbox',
            'services.paymongo.secret_key' => 'sk_test_fixture',
            'services.paymongo.endpoint' => 'https://api.paymongo.test/v1/payment_intents',
            'checkout.provider_finality_enabled' => true,
        ]);

        Http::fake([
            'https://api.paymongo.test/v1/payment_intents/pi_real_qrph' => Http::response([
                'data' => [
                    'id' => 'pi_real_qrph',
                    'attributes' => [
                        'status' => 'succeeded',
                        'amount' => 1500,
                        'currency' => 'PHP',
                        'livemode' => false,
                        'payments' => [[
                            'id' => 'pay_real_qrph_001',
                            'attributes' => [
                                'payment_intent_id' => 'pi_real_qrph',
                                'source' => ['type' => 'qrph'],
                            ],
                        ]],
                    ],
                ],
            ]),
            'https://api.paymongo.test/v1/payment_intents/pi_wrong_source' => Http::response([
                'data' => [
                    'id' => 'pi_wrong_source',
                    'attributes' => [
                        'status' => 'succeeded',
                        'amount' => 1500,
                        'currency' => 'PHP',
                        'livemode' => false,
                        'payments' => [[
                            'id' => 'pay_card_001',
                            'attributes' => [
                                'payment_intent_id' => 'pi_wrong_source',
                                'source' => ['type' => 'card'],
                            ],
                        ]],
                    ],
                ],
            ]),
        ]);

        $payment = new Payment([
            'checkout_id' => '01950000-0000-7000-8000-000000000001',
            'amount' => 1500,
            'currency' => 'PHP',
            'provider_payment_id' => 'pi_real_qrph',
            'provider_method_id' => 'pm_real_qrph',
            'provider_resource_id' => 'pay_real_qrph_001',
        ]);

        $gateway = new PayMongoSandboxGateway;
        $result = $gateway->inspect($payment);
        $this->assertTrue($result['verified']);
        $this->assertTrue($result['attempt_specific']);
        $this->assertSame(Payment::PAID, $result['status']);
        $this->assertSame('pay_real_qrph_001', $result['resource_id']);

        $wrongSource = new Payment([
            'checkout_id' => '01950000-0000-7000-8000-000000000002',
            'amount' => 1500,
            'currency' => 'PHP',
            'provider_payment_id' => 'pi_wrong_source',
            'provider_method_id' => 'pm_real_qrph',
            'provider_resource_id' => 'pay_card_001',
        ]);
        $mismatch = $gateway->inspect($wrongSource);
        $this->assertTrue($mismatch['verified']);
        $this->assertFalse($mismatch['attempt_specific']);
    }

    public function test_simulation_capability_uses_consume_qr_fallback_when_payment_method_omitted(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'staging';
        try {
            config([
                'services.paymongo.mode' => 'sandbox',
                'services.paymongo.secret_key' => 'sk_test_fixture',
                'services.paymongo.endpoint' => 'https://api.paymongo.test/v1/payment_intents',
                'checkout.simulation_enabled' => true,
            ]);

            Http::fake([
                'https://api.paymongo.test/v1/payment_intents/pi_sim_ok' => Http::response([
                    'data' => [
                        'id' => 'pi_sim_ok',
                        'attributes' => [
                            'amount' => 2500,
                            'currency' => 'PHP',
                            'livemode' => false,
                            'next_action' => [
                                'type' => 'consume_qr',
                                'code' => [
                                    'amount' => 2500,
                                    'test_url' => 'https://sandbox.paymongo.com/qrph/test/sim_ok',
                                ],
                            ],
                        ],
                    ],
                ]),
                'https://api.paymongo.test/v1/payment_intents/pi_sim_bad_amt' => Http::response([
                    'data' => [
                        'id' => 'pi_sim_bad_amt',
                        'attributes' => [
                            'amount' => 2500,
                            'currency' => 'PHP',
                            'livemode' => false,
                            'next_action' => [
                                'type' => 'consume_qr',
                                'code' => [
                                    'amount' => 9999,
                                    'test_url' => 'https://sandbox.paymongo.com/qrph/test/sim_bad',
                                ],
                            ],
                        ],
                    ],
                ]),
            ]);

            $gateway = new PayMongoSandboxGateway;
            $payment = new Payment([
                'checkout_id' => '01950000-0000-7000-8000-000000000003',
                'amount' => 2500,
                'currency' => 'PHP',
                'provider_payment_id' => 'pi_sim_ok',
                'provider_method_id' => 'pm_sim_ok',
            ]);

            $this->assertSame('https://sandbox.paymongo.com/qrph/test/sim_ok', $gateway->simulationCapability($payment));

            $badPayment = new Payment([
                'checkout_id' => '01950000-0000-7000-8000-000000000004',
                'amount' => 2500,
                'currency' => 'PHP',
                'provider_payment_id' => 'pi_sim_bad_amt',
                'provider_method_id' => 'pm_sim_bad',
            ]);
            $this->expectException(PaymentGatewayException::class);
            $gateway->simulationCapability($badPayment);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_local_test_url_is_restricted_to_local_environment_and_https(): void
    {
        config([
            'services.paymongo.mode' => 'sandbox',
            'services.paymongo.secret_key' => 'sk_test_fixture',
            'services.paymongo.endpoint' => 'https://api.paymongo.test/v1/payment_intents',
        ]);
        Http::fake([
            'https://api.paymongo.test/v1/payment_intents/pi_local_001' => Http::response([
                'data' => [
                    'id' => 'pi_local_001',
                    'attributes' => [
                        'next_action' => ['code' => ['test_url' => 'https://sandbox.paymongo.com/qrph/test/local']],
                    ],
                ],
            ]),
        ]);

        $gateway = new PayMongoSandboxGateway;
        $payment = new Payment(['provider_payment_id' => 'pi_local_001']);

        // Blocked in testing environment
        $this->assertNull($gateway->localTestUrl($payment));

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->assertSame('https://sandbox.paymongo.com/qrph/test/local', $gateway->localTestUrl($payment));
            $this->assertNull($gateway->localTestUrl(new Payment(['provider_payment_id' => 'sandbox_abc'])));
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }
}
