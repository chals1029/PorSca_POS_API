<?php

use App\Http\Controllers\Dev\LocalQrSimulatorController;
use App\Models\Payment;
use App\Models\User;
use App\Services\CheckoutOutcomes;
use App\Services\PaymentSettlementService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('qa:reset {--force}', function () {
    if (app()->environment('production')) {
        $this->error('qa:reset is disabled in production.');

        return 1;
    }

    if (! $this->option('force')) {
        $this->error('This destroys the isolated staging database. Re-run with --force.');

        return 1;
    }

    config(['database.default' => 'staging']);
    $status = $this->call('migrate:fresh', [
        '--database' => 'staging',
        '--seed' => true,
        '--force' => true,
    ]);

    if ($status !== 0) {
        return $status;
    }

    $activeAdminSeeded = User::query()
        ->where('role', User::ROLE_ADMIN)
        ->where('is_active', true)
        ->exists();

    if (! $activeAdminSeeded) {
        $this->error('No active admin account was seeded. Set ADMIN_EMAIL and ADMIN_PASSWORD, then re-run qa:reset --force.');

        return 1;
    }

    $this->info('Staging reset to '.DatabaseSeeder::BASELINE_VERSION.'.');

    return 0;
})->purpose('Reset, migrate, and seed the isolated staging database for a QA cycle');

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Artisan::command('porsca:dev-qr {payment : Payment attempt ID} {outcome=paid : paid, failed, or expired}', function (
    CheckoutOutcomes $outcomes,
    PaymentSettlementService $settlement,
) {
    if (! app()->environment('local')) {
        $this->error('porsca:dev-qr is only available when APP_ENV=local.');

        return 1;
    }

    $outcome = strtolower((string) $this->argument('outcome'));
    if (! in_array($outcome, [Payment::PAID, Payment::FAILED, Payment::EXPIRED], true)) {
        $this->error('Outcome must be paid, failed, or expired.');

        return 1;
    }

    $payment = Payment::find((int) $this->argument('payment'));
    if ($payment === null || $payment->payment_method !== 'qrph' || ! str_starts_with((string) $payment->provider_payment_id, 'sandbox_')) {
        $this->error('Local sandbox QR Ph payment not found.');

        return 1;
    }

    $updated = LocalQrSimulatorController::applyOutcome($payment, $outcome, $outcomes, $settlement)->fresh();
    $this->info("Payment #{$updated->id}: status={$updated->status}, verification={$updated->verification_state}, sale_id=".($updated->sale_id ?? 'none'));

    return 0;
})->purpose('Simulate a QR Ph payment outcome in local development');
