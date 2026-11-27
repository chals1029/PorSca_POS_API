<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocalQrSimulatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_dev_qr_routes_return_404_outside_local_environment(): void
    {
        $this->get('/dev/qr')->assertNotFound();

        $payment = $this->createSandboxPayment();
        $this->get('/dev/qr/pay/'.$payment->id)->assertNotFound();
        $this->get('/dev/qr/paymongo/'.$payment->id)->assertNotFound();
        $this->post('/dev/qr/'.$payment->id, ['outcome' => Payment::PAID])->assertNotFound();
    }

    public function test_local_qr_simulator_settles_paid_and_non_paid_outcomes_cleanly(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $product = Product::factory()->create(['price' => 1200]);
            $product->inventory()->create(['quantity' => 5, 'reorder_level' => 1]);
            $payment = $this->createSandboxPayment($product, 'local-sim-paid');

            $this->get('/dev/qr')->assertOk()->assertSee('PorSca Local QR Ph Simulator');
            $this->get('/dev/qr/pay/'.$payment->id)->assertOk()->assertSee('Waiting for payment');

            $this->post('/dev/qr/'.$payment->id, ['_token' => csrf_token(), 'outcome' => Payment::PAID])
                ->assertRedirect('/dev/qr');

            $payment->refresh();
            $this->assertSame(Payment::PAID, $payment->status);
            $this->assertNotNull($payment->sale_id);
            $this->assertSame(1, Sale::count());
            $this->assertSame(4, $product->fresh()->inventory->quantity);

            $failedPayment = $this->createSandboxPayment($product, 'local-sim-failed');
            $this->post('/dev/qr/pay/'.$failedPayment->id, ['_token' => csrf_token(), 'outcome' => Payment::FAILED])
                ->assertRedirect('/dev/qr/pay/'.$failedPayment->id);

            $failedPayment->refresh();
            $this->assertSame(Payment::FAILED, $failedPayment->status);
            $this->assertNull($failedPayment->sale_id);
            $this->assertSame(1, Sale::count());
            $this->assertSame(4, $product->fresh()->inventory->quantity);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    private function createSandboxPayment(?Product $product = null, string $key = 'local-sim-default'): Payment
    {
        config([
            'services.paymongo.mode' => 'sandbox',
            'services.paymongo.secret_key' => '',
        ]);
        $token = User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('test')->plainTextToken;
        if ($product === null) {
            $product = Product::factory()->create(['price' => 1000]);
            $product->inventory()->create(['quantity' => 5, 'reorder_level' => 1]);
        }

        $this->postJson('/api/v1/payments', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], [
            'Authorization' => 'Bearer '.$token,
            'Idempotency-Key' => $key,
        ])->assertCreated();

        return Payment::where('idempotency_key', $key)->firstOrFail();
    }
}
