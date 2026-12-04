<?php

namespace App\Http\Controllers\Dev;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\CheckoutOutcomes;
use App\Services\Payments\PayMongoSandboxGateway;
use App\Services\PaymentSettlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\Rule;

/** Local-only QR Ph simulator for development without PayMongo credentials. */
class LocalQrSimulatorController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(app()->environment('local'), 404);

        $payments = Payment::query()
            ->where('payment_method', 'qrph')
            ->with(['items.product', 'sale'])
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $notice = (string) $request->session()->get('dev_qr_notice', '');
        $token = csrf_token();
        $rows = '';

        foreach ($payments as $payment) {
            $amount = number_format($payment->amount / 100, 2);
            $items = $payment->items
                ->map(fn ($item) => e(($item->product?->name ?? 'Product #'.$item->product_id).' x'.$item->quantity))
                ->implode(', ');
            $isFixture = str_starts_with((string) $payment->provider_payment_id, 'sandbox_');
            $canAct = $isFixture && $payment->first_verified_outcome === null && $payment->status === Payment::PENDING;
            $status = e($payment->status.' / '.$payment->verification_state);
            $sale = $payment->sale_id ? 'Sale #'.$payment->sale_id : '—';
            $checkout = $payment->checkout_id ? e(substr($payment->checkout_id, 0, 8).'…') : 'legacy';
            $payUrl = e(url('/dev/qr/pay/'.$payment->id));

            if ($canAct) {
                $actionUrl = e(url('/dev/qr/'.$payment->id));
                $actions = <<<HTML
                    <form method="POST" action="{$actionUrl}" style="display:inline-flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <input type="hidden" name="_token" value="{$token}">
                        <button name="outcome" value="paid" style="background:#16a34a;color:#fff;border:0;padding:6px 12px;border-radius:6px;cursor:pointer;font-weight:600">Mark Paid</button>
                        <button name="outcome" value="failed" style="background:#dc2626;color:#fff;border:0;padding:6px 10px;border-radius:6px;cursor:pointer">Fail</button>
                        <button name="outcome" value="expired" style="background:#64748b;color:#fff;border:0;padding:6px 10px;border-radius:6px;cursor:pointer">Expire</button>
                        <a href="{$payUrl}" style="font-size:12px;color:#0f766e">Mobile Pay Page</a>
                    </form>
                HTML;
            } elseif (! $isFixture && $payment->first_verified_outcome === null && $payment->status === Payment::PENDING) {
                $simUrl = e(url('/dev/qr/paymongo/'.$payment->id));
                $actions = <<<HTML
                    <a href="{$simUrl}" target="_blank" rel="noopener" style="display:inline-block;background:#0f766e;color:#fff;text-decoration:none;padding:6px 12px;border-radius:6px;font-weight:600;font-size:13px">Open PayMongo Simulator</a>
                HTML;
            } elseif (! $isFixture) {
                $actions = '<span style="color:#64748b">PayMongo settled</span>';
            } else {
                $actions = '<a href="'.$payUrl.'" style="font-size:12px;color:#64748b">Receipt</a>';
            }

            $rows .= <<<HTML
                <tr>
                    <td>#{$payment->id}</td>
                    <td><code>{$checkout}</code></td>
                    <td><strong>&#8369;{$amount}</strong></td>
                    <td>{$items}</td>
                    <td><code>{$status}</code></td>
                    <td>{$sale}</td>
                    <td>{$actions}</td>
                </tr>
            HTML;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="7" style="text-align:center;color:#64748b;padding:24px">No QR Ph attempts yet. Start a QR Ph checkout in the app and it will appear here automatically.</td></tr>';
        }

        $noticeHtml = $notice !== ''
            ? '<div style="background:#ecfdf5;border:1px solid #86efac;color:#166534;padding:10px 14px;border-radius:8px;margin-bottom:16px">'.e($notice).'</div>'
            : '';

        $html = <<<HTML
        <!doctype html>
        <html lang="en">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width,initial-scale=1">
            <meta http-equiv="refresh" content="3">
            <title>PorSca Local QR Simulator</title>
            <style>
                body{font-family:system-ui,-apple-system,sans-serif;max-width:980px;margin:28px auto;padding:0 16px;background:#f8fafc;color:#0f172a}
                h1{margin:0 0 6px;font-size:22px}
                p.sub{margin:0 0 18px;color:#475569;font-size:14px}
                table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden}
                th,td{padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:left;font-size:14px;vertical-align:middle}
                th{background:#f1f5f9;font-weight:600;color:#334155}
                code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:12px}
            </style>
        </head>
        <body>
            <h1>PorSca Local QR Ph Simulator</h1>
            <p class="sub">Local development only (<code>APP_ENV=local</code>). Auto-refreshes every 3s. Scan the QR code with a phone on the same Wi-Fi or click <strong>Mark Paid</strong> here.</p>
            {$noticeHtml}
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Checkout</th>
                        <th>Amount</th>
                        <th>Items</th>
                        <th>Status</th>
                        <th>Sale</th>
                        <th>Simulate</th>
                    </tr>
                </thead>
                <tbody>{$rows}</tbody>
            </table>
        </body>
        </html>
        HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function payPage(Payment $payment): Response
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($payment->payment_method === 'qrph', 404);

        $payment->load(['items.product', 'sale']);
        $amount = number_format($payment->amount / 100, 2);
        $isFixture = str_starts_with((string) $payment->provider_payment_id, 'sandbox_');
        $canPay = $isFixture && $payment->first_verified_outcome === null && $payment->status === Payment::PENDING;
        $token = csrf_token();
        $actionUrl = e(url('/dev/qr/pay/'.$payment->id));

        $itemRows = '';
        foreach ($payment->items as $item) {
            $name = e($item->product?->name ?? 'Product #'.$item->product_id);
            $line = number_format(($item->unit_price * $item->quantity) / 100, 2);
            $itemRows .= "<div class=\"line\"><span>{$name} &times; {$item->quantity}</span><strong>&#8369;{$line}</strong></div>";
        }

        if ($payment->status === Payment::PAID) {
            $saleLabel = $payment->sale_id ? "Sale #{$payment->sale_id}" : 'Recorded';
            $body = <<<HTML
                <div class="badge ok">Payment Successful</div>
                <p class="msg">Paid <strong>&#8369;{$amount}</strong> ({$saleLabel}). The cashier POS screen will update automatically.</p>
            HTML;
        } elseif ($payment->status === Payment::FAILED || $payment->status === Payment::EXPIRED) {
            $label = ucfirst($payment->status);
            $body = <<<HTML
                <div class="badge err">Payment {$label}</div>
                <p class="msg">This QR attempt is no longer payable. Ask the cashier to start a new payment.</p>
            HTML;
        } elseif ($canPay) {
            $body = <<<HTML
                <div class="badge wait">Waiting for payment</div>
                <form method="POST" action="{$actionUrl}" class="actions">
                    <input type="hidden" name="_token" value="{$token}">
                    <button name="outcome" value="paid" class="btn pay">Pay &#8369;{$amount} Now</button>
                    <div class="secondary">
                        <button name="outcome" value="failed" class="btn fail">Simulate Failed</button>
                        <button name="outcome" value="expired" class="btn exp">Simulate Expired</button>
                    </div>
                </form>
            HTML;
        } else {
            $status = e($payment->status);
            $body = "<div class=\"badge err\">Status: {$status}</div><p class=\"msg\">This attempt cannot be simulated locally.</p>";
        }

        $html = <<<HTML
        <!doctype html>
        <html lang="en">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width,initial-scale=1">
            <title>PorSca QR Ph Pay</title>
            <style>
                *{box-sizing:border-box}
                body{font-family:system-ui,-apple-system,sans-serif;margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;background:#f1f5f9;color:#0f172a}
                .card{width:100%;max-width:400px;background:#fff;border-radius:18px;padding:24px;box-shadow:0 10px 30px rgba(15,23,42,.08);border:1px solid #e2e8f0}
                .tag{display:inline-block;font-size:12px;font-weight:700;color:#0f766e;background:#ccfbf1;padding:4px 10px;border-radius:999px;margin-bottom:10px}
                h1{margin:0;font-size:20px}
                .amount{font-size:38px;font-weight:800;margin:12px 0;color:#0f172a;letter-spacing:-1px}
                .items{border-top:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0;padding:12px 0;margin:14px 0;display:flex;flex-direction:column;gap:8px;font-size:14px}
                .line{display:flex;justify-content:space-between;gap:12px}
                .badge{display:inline-block;padding:6px 12px;border-radius:999px;font-size:13px;font-weight:700;margin:6px 0 14px}
                .wait{background:#fef3c7;color:#92400e}
                .ok{background:#dcfce7;color:#166534}
                .err{background:#fee2e2;color:#991b1b}
                .msg{margin:0;color:#475569;font-size:14px;line-height:1.5}
                .actions{display:flex;flex-direction:column;gap:10px}
                .btn{width:100%;border:0;border-radius:12px;padding:14px 16px;font-size:16px;font-weight:700;cursor:pointer}
                .pay{background:#16a34a;color:#fff}
                .secondary{display:flex;gap:8px}
                .fail{background:#fee2e2;color:#991b1b;font-size:13px;padding:10px}
                .exp{background:#e2e8f0;color:#334155;font-size:13px;padding:10px}
                .foot{margin-top:16px;font-size:12px;color:#94a3b8;text-align:center}
            </style>
        </head>
        <body>
            <div class="card">
                <span class="tag">QR Ph &bull; Local Simulator</span>
                <h1>PorSca Store</h1>
                <div class="amount">&#8369;{$amount}</div>
                <div class="items">{$itemRows}</div>
                {$body}
                <div class="foot">Payment #{$payment->id} &bull; Local dev test only</div>
            </div>
        </body>
        </html>
        HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function paySubmit(Request $request, Payment $payment, CheckoutOutcomes $outcomes, PaymentSettlementService $settlement): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($payment->payment_method === 'qrph' && str_starts_with((string) $payment->provider_payment_id, 'sandbox_'), 422);

        $validated = $request->validate([
            'outcome' => ['required', Rule::in([Payment::PAID, Payment::FAILED, Payment::EXPIRED])],
        ]);

        self::applyOutcome($payment, $validated['outcome'], $outcomes, $settlement);

        return redirect('/dev/qr/pay/'.$payment->id);
    }

    public function paymongoSimulator(Payment $payment, PayMongoSandboxGateway $gateway): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($payment->payment_method === 'qrph', 404);

        $url = $gateway->localTestUrl($payment);
        if ($url === null) {
            return redirect('/dev/qr')->with('dev_qr_notice', "No active PayMongo simulator URL for Payment #{$payment->id} (it may already be paid or expired).");
        }

        return redirect()->away($url);
    }

    public function settle(Request $request, Payment $payment, CheckoutOutcomes $outcomes, PaymentSettlementService $settlement): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($payment->payment_method === 'qrph' && str_starts_with((string) $payment->provider_payment_id, 'sandbox_'), 422);

        $validated = $request->validate([
            'outcome' => ['required', Rule::in([Payment::PAID, Payment::FAILED, Payment::EXPIRED])],
        ]);
        $outcome = $validated['outcome'];

        self::applyOutcome($payment, $outcome, $outcomes, $settlement);

        return redirect('/dev/qr')->with('dev_qr_notice', "Payment #{$payment->id} marked as {$outcome}.");
    }

    public static function localPayQrDataUri(Payment $payment): ?string
    {
        $base = rtrim((string) env('LOCAL_QR_PAY_BASE_URL', config('app.url', 'http://127.0.0.1:8000')), '/');

        return self::qrUrlToDataUri($base.'/dev/qr/pay/'.$payment->id);
    }

    public static function qrUrlToDataUri(string $url): ?string
    {
        $qrLib = dirname(base_path()).DIRECTORY_SEPARATOR.'PorSca_POS'.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'qrcode';
        if (is_dir($qrLib)) {
            $node = is_file('C:\\Program Files\\nodejs\\node.exe') ? 'C:\\Program Files\\nodejs\\node.exe' : 'node';
            $script = "const QR=require(process.argv[1]);QR.toDataURL(process.argv[2],{width:320,margin:4,errorCorrectionLevel:'M'}).then(u=>process.stdout.write(u));";
            $result = Process::timeout(10)
                ->env([
                    'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
                    'TEMP' => sys_get_temp_dir(),
                    'TMP' => sys_get_temp_dir(),
                ])
                ->run([$node, '-e', $script, $qrLib, $url]);
            $output = trim($result->output());
            if ($result->successful() && str_starts_with($output, 'data:image/png;base64,')) {
                return $output;
            }
        }

        try {
            $resp = Http::timeout(8)->get('https://api.qrserver.com/v1/create-qr-code/', [
                'size' => '320x320',
                'format' => 'png',
                'margin' => '12',
                'data' => $url,
            ]);
            $body = $resp->body();
            if ($resp->successful() && str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
                return 'data:image/png;base64,'.base64_encode($body);
            }
        } catch (\Throwable $e) {
            Log::warning('Remote sandbox QR PNG generation failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    public static function applyOutcome(
        Payment $payment,
        string $outcome,
        CheckoutOutcomes $outcomes,
        PaymentSettlementService $settlement,
    ): Payment {
        if ($payment->checkout_id !== null) {
            return $outcomes->observe($payment, [
                'verified' => true,
                'attempt_specific' => true,
                'non_payable' => $outcome !== Payment::PAID,
                'status' => $outcome,
                'resource_id' => 'local_dev_'.$outcome.'_'.$payment->id,
            ], 'local-dev-'.$payment->id.'-'.$outcome);
        }

        return $settlement->settle($payment, $outcome, 'local-dev-'.$payment->id.'-'.$outcome, [
            'source' => 'local_dev_simulator',
        ]);
    }
}
