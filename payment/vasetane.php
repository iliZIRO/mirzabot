<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';

$orderId = trim((string) ($_GET['order'] ?? ''));
$payment = $orderId !== '' ? select('payment_report', '*', 'id_order', $orderId, 'select') : false;
$ok = $payment && $payment['Payment_Method'] === 'vasetane' && $payment['payment_Status'] === 'paid';
$title = $ok ? 'پرداخت تأیید شد' : 'پرداخت در حال بررسی است';
$detail = $ok
    ? 'پرداخت شما توسط واسطانه تأیید شد و کیف پول/سفارش شما به‌روزرسانی شده است.'
    : 'پس از تأیید پرداخت توسط واسطانه، نتیجه به‌صورت خودکار در ربات ثبت می‌شود. لطفاً چند لحظه صبر کنید و موجودی ربات را بررسی کنید.';
?><!doctype html>
<html lang="fa" dir="rtl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title></head>
<body style="font-family:Tahoma,sans-serif;text-align:center;padding:48px 20px;background:#f6f7f9">
<div style="max-width:520px;margin:auto;background:#fff;padding:32px;border-radius:14px">
<h2><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h2>
<p><?= htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') ?></p>
</div>
</body></html>
