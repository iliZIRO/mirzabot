<?php
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';

$ManagePanel = new ManagePanel();
$textbotlang = languagechange();

function vasetane_webhook_response(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $code >= 200 && $code < 300, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function vasetane_api_request(string $method, string $path): array
{
    $base = 'https://api.vasetane.ir';
    $key = trim((string) getPaySettingValue('vasetane_api_key', ''));
    $secret = trim((string) getPaySettingValue('vasetane_api_secret', ''));
    if ($key === '' || $secret === '') return ['ok' => false, 'error' => 'credentials missing'];

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $base . $path,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => [
            'X-Vasetane-Api-Key: ' . $key,
            'X-Vasetane-Api-Secret: ' . $secret,
            'Accept: application/json',
        ],
    ]);
    $raw = curl_exec($curl);
    $error = curl_error($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['ok' => $raw !== false && $code >= 200 && $code < 300, 'code' => $code, 'data' => $json, 'error' => $error];
}

$raw = file_get_contents('php://input');
if (!is_string($raw) || $raw === '') vasetane_webhook_response(400, 'empty body');

$headers = function_exists('getallheaders') ? getallheaders() : [];
$header = static function (string $name) use ($headers): string {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$serverKey])) return trim((string) $_SERVER[$serverKey]);
    foreach ($headers as $key => $value) {
        if (strtolower((string) $key) === strtolower($name)) return trim((string) $value);
    }
    return '';
};

$timestamp = $header('X-Vasetane-Timestamp');
$signature = $header('X-Vasetane-Signature');
$eventHeaderId = $header('X-Vasetane-Event-Id');
$webhookSecret = trim((string) getPaySettingValue('vasetane_webhook_secret', ''));
if ($webhookSecret === '' || !ctype_digit($timestamp) || $signature === '') {
    vasetane_webhook_response(401, 'missing authentication headers');
}
if (abs(time() - (int) $timestamp) > 300) vasetane_webhook_response(400, 'stale timestamp');

$expected = hash_hmac('sha256', $timestamp . '.' . $raw, $webhookSecret);
if (!hash_equals($expected, $signature)) vasetane_webhook_response(401, 'invalid signature');

$event = json_decode($raw, true);
if (!is_array($event)) vasetane_webhook_response(400, 'invalid json');
$type = (string) ($event['type'] ?? '');
$eventId = (string) ($event['event_id'] ?? '');
$data = $event['data'] ?? [];
if ($eventId === '' || $eventHeaderId === '' || !is_array($data)) vasetane_webhook_response(400, 'invalid event');
if (!hash_equals($eventId, $eventHeaderId)) vasetane_webhook_response(400, 'event id mismatch');

if ($type !== 'payment.approved') {
    // Settlement, dispute and refund notifications are acknowledged but do not
    // credit the wallet a second time.
    vasetane_webhook_response(200, 'event acknowledged');
}

$templateId = (string) ($data['payment_id'] ?? '');
$transactionId = (string) ($data['transaction_id'] ?? '');
$amountRaw = $data['amount'] ?? null;
$amountRial = is_int($amountRaw) || (is_string($amountRaw) && ctype_digit($amountRaw)) ? (int) $amountRaw : 0;
$currency = strtoupper((string) ($data['currency'] ?? 'IRR'));
if ($templateId === '' || $transactionId === '' || $currency !== 'IRR' || $amountRial <= 0) {
    vasetane_webhook_response(400, 'invalid payment data');
}

$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE dec_not_confirmed = ? AND Payment_Method = 'vasetane' LIMIT 1");
$stmt->execute([$templateId]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) vasetane_webhook_response(404, 'order not found');
if (!in_array($payment['payment_Status'], ['Unpaid', 'waiting', 'paid', 'processing', 'failed'], true)) {
    vasetane_webhook_response(409, 'payment is not payable');
}

$expectedRial = (int) $payment['price'] * 10;
if ($amountRial !== $expectedRial) vasetane_webhook_response(400, 'amount mismatch');

$lockName = 'vasetane_' . substr(hash('sha256', (string) $payment['id_order']), 0, 40);
$lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
$lockStmt->execute([$lockName]);
if ((int) $lockStmt->fetchColumn() !== 1) vasetane_webhook_response(503, 'payment is being processed');

$processingError = null;
$processingResponseCode = 503;
try {
    $payment = select('payment_report', '*', 'id_order', $payment['id_order'], 'select');
    if (!$payment) {
        $processingError = 'order not found';
    } elseif ($payment['payment_Status'] === 'paid') {
        // Already fulfilled: only retry the idempotent delivery declaration.
    } elseif ($payment['payment_Status'] === 'processing') {
        // An earlier worker may have died after an external side effect. Never
        // replay DirectPayment automatically; it contains legacy refund paths.
        $processingError = 'payment requires manual reconciliation';
    } elseif ($payment['payment_Status'] === 'failed') {
        // Terminal failure: do not issue another wallet refund on webhook retry.
        $processingError = 'fulfillment previously failed; delivery not declared';
        $processingResponseCode = 200;
    } elseif (!in_array($payment['payment_Status'], ['Unpaid', 'waiting'], true)) {
        $processingError = 'payment is not payable';
    } else {
        $existingOrder = paymentOrder($payment['id_order']);
        $existingInvoice = $existingOrder['invoice'];
        $existingService = $existingOrder['service'];
        $alreadyFulfilled = ($existingInvoice && ($existingInvoice['Status'] ?? '') === 'active')
            || (!$existingInvoice && $existingService && ($existingService['status'] ?? '') === 'paid');
        $indeterminateOrder = ($existingInvoice && ($existingInvoice['Status'] ?? '') === 'processing')
            || (!$existingInvoice && $existingService && ($existingService['status'] ?? '') === 'processing');

        if ($indeterminateOrder) {
            $processingError = 'order requires manual reconciliation';
        } elseif ($alreadyFulfilled) {
            // Never call DirectPayment for an already fulfilled order: its legacy
            // duplicate branch credits the wallet instead of being a no-op.
            $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid' WHERE id_order = ? AND payment_Status IN ('Unpaid', 'waiting')")->execute([$payment['id_order']]);
            clearSelectCache('payment_report');
        } else {
            $claim = $pdo->prepare("UPDATE payment_report SET payment_Status = 'processing' WHERE id_order = ? AND payment_Status IN ('Unpaid', 'waiting')");
            $claim->execute([$payment['id_order']]);
            clearSelectCache('payment_report');
            if ($claim->rowCount() !== 1) {
                $processingError = 'payment state changed; retry later';
            } else {
                // Durable claim before any wallet/panel side effect. If PHP crashes,
                // retries stop here and an operator can reconcile the uncertain order.
                DirectPayment($payment['id_order'], __DIR__ . '/../images.jpg');
                $freshPayment = select('payment_report', '*', 'id_order', $payment['id_order'], 'select');
                $order = paymentOrder($payment['id_order']);
                $invoice = $order['invoice'];
                $service = $order['service'];
                $fulfilled = ($invoice && ($invoice['Status'] ?? '') === 'active')
                    || (!$invoice && $service && ($service['status'] ?? '') === 'paid')
                    || (!$invoice && !$service && $freshPayment && ($freshPayment['payment_Status'] ?? '') === 'paid');

                if ($fulfilled) {
                    $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid' WHERE id_order = ? AND payment_Status = 'processing'")->execute([$payment['id_order']]);
                    clearSelectCache('payment_report');
                } else {
                    // DirectPayment's known failure paths refund the user before
                    // returning. Persist a terminal failure to prevent repeat refunds.
                    $pdo->prepare("UPDATE payment_report SET payment_Status = 'failed' WHERE id_order = ? AND payment_Status = 'processing'")->execute([$payment['id_order']]);
                    clearSelectCache('payment_report');
                    $processingError = 'fulfillment failed; delivery not declared';
                    $processingResponseCode = 200;
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('Vasetane payment processing failed for ' . ($payment['id_order'] ?? 'unknown') . ': ' . $e->getMessage());
    // Keep processing on unknown outcome. Resetting to Unpaid could duplicate
    // provisioning or refund if the remote panel already accepted the request.
    $processingError = 'payment requires manual reconciliation';
} finally {
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
}

if ($processingError !== null) {
    vasetane_webhook_response($processingResponseCode, $processingError);
}

// Vasetane keeps the funds in escrow until we declare delivery. Calling this
// endpoint is safe to retry; Vasetane returns already_declared on repeats.
$delivery = vasetane_api_request(
    'POST',
    '/v1/seller-bot/transactions/' . rawurlencode($transactionId) . '/delivery'
);
if (!$delivery['ok']) {
    error_log('Vasetane delivery declaration failed for ' . $payment['id_order'] . ': ' . json_encode($delivery));
    vasetane_webhook_response(500, 'delivery declaration failed');
}

vasetane_webhook_response(200, 'payment processed and delivery declared');
