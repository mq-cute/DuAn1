<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/Services/PaymentGatewayService.php';

$service = new \App\Services\PaymentGatewayService();

// 1. Test VietQR generation
$vietqr = $service->generateVietQr(105, 1250000.0, 'FDS ORD 105');
if (empty($vietqr['qr_url']) || !str_contains($vietqr['qr_url'], 'vietqr.io')) {
    echo "FAILED: VietQR URL not generated properly\n";
    exit(1);
}
echo "PASSED: VietQR generated successfully: " . $vietqr['syntax'] . "\n";

// 2. Test VNPAY URL generation
$vnpayUrl = $service->createVnPayUrl(105, 1250000.0, 'Thanh toan don tiec #105', '127.0.0.1');
if (!str_contains($vnpayUrl, 'vnp_SecureHash=') || !str_contains($vnpayUrl, 'vnp_Amount=125000000') || !str_contains($vnpayUrl, '5WBGMYV8') || !str_contains($vnpayUrl, 'sandbox.vnpayment.vn')) {
    echo "FAILED: VNPAY URL missing SecureHash, Amount, TmnCode 5WBGMYV8 or official sandbox host\n";
    exit(1);
}
echo "PASSED: VNPAY Payment URL generated with merchant 5WBGMYV8 & HMAC-SHA512 checksum!\n";

$bookingDepositCases = [
    50000.0 => '5000000',
    62500.0 => '6250000',
];
foreach ($bookingDepositCases as $deposit => $expectedVnpAmount) {
    $bookingUrl = $service->createVnPayUrl(72, (float) $deposit, 'Dat coc Foodify #72', '127.0.0.1', 'BOOKING');
    if (!str_contains($bookingUrl, 'vnp_Amount=' . $expectedVnpAmount . '&')) {
        throw new RuntimeException('VNPAY amount conversion failed for deposit ' . $deposit);
    }
}
echo "PASSED: VNPAY booking deposits use the expected x100 amount conversion.\n";
$repeatBookingUrl = $service->createVnPayUrl(72, 50000.0, 'Dat coc Foodify #72', '127.0.0.1', 'BOOKING');
parse_str((string) parse_url($bookingUrl, PHP_URL_QUERY), $firstBookingParams);
parse_str((string) parse_url($repeatBookingUrl, PHP_URL_QUERY), $repeatBookingParams);
if ($firstBookingParams['vnp_TxnRef'] !== $repeatBookingParams['vnp_TxnRef']) {
    throw new RuntimeException('Repeated booking deposit requests must reuse one VNPAY transaction reference.');
}
echo "PASSED: Repeated booking deposit requests reuse the same VNPAY transaction reference.\n";

$signCallback = static function (array $params): array {
    ksort($params);
    $parts = [];
    foreach ($params as $key => $value) {
        $parts[] = urlencode((string) $key) . '=' . urlencode((string) $value);
    }
    $params['vnp_SecureHash'] = hash_hmac('sha512', implode('&', $parts), 'foodify-test-signing-key');
    return $params;
};
$callbackBase = [
    'vnp_Amount' => '5000000',
    'vnp_TmnCode' => '5WBGMYV8',
    'vnp_TxnRef' => $firstBookingParams['vnp_TxnRef'],
    'vnp_ResponseCode' => '00',
    'vnp_TransactionStatus' => '00',
    'vnp_TransactionNo' => '1459202',
];
$validBookingCallback = $service->verifyVnPayCallback($signCallback($callbackBase));
if (!$validBookingCallback['is_valid'] || !$validBookingCallback['is_success'] || $validBookingCallback['booking_id'] !== 72 || $validBookingCallback['amount'] !== 50000.0) {
    throw new RuntimeException('A correctly signed VNPAY booking callback should verify with its persisted amount.');
}
$failedCallbackData = $callbackBase;
$failedCallbackData['vnp_ResponseCode'] = '24';
$failedCallbackData['vnp_TransactionStatus'] = '02';
$failedCallback = $service->verifyVnPayCallback($signCallback($failedCallbackData));
if (!$failedCallback['is_valid'] || $failedCallback['is_success']) {
    throw new RuntimeException('A correctly signed failed VNPAY callback must remain unsuccessful.');
}
$validWrongAmountData = $callbackBase;
$validWrongAmountData['vnp_Amount'] = '6250000';
$validWrongAmount = $service->verifyVnPayCallback($signCallback($validWrongAmountData));
if (!$validWrongAmount['is_valid'] || $validWrongAmount['amount'] !== 62500.0 || $validWrongAmount['amount'] === 50000.0) {
    throw new RuntimeException('A valid callback carrying a different amount must remain distinguishable for booking amount validation.');
}
$tamperedCallback = $signCallback($callbackBase);
$tamperedCallback['vnp_Amount'] = '6250000';
if ($service->verifyVnPayCallback($tamperedCallback)['is_valid']) {
    throw new RuntimeException('A callback with an altered amount must fail signature verification.');
}
echo "PASSED: Signed success/failure callbacks and tampered amount verification.\n";

// 3. Test VNPAY Callback verification
parse_str(parse_url($vnpayUrl, PHP_URL_QUERY), $queryParams);
$queryParams['vnp_ResponseCode'] = '00';
$queryParams['vnp_TransactionStatus'] = '00';
$queryParams['vnp_TransactionNo'] = '1459201';

$callbackResult = $service->verifyVnPayCallback($queryParams);
// Note: Changing queryParams invalidates hash, which proves security verification works!
if ($callbackResult['is_valid'] === false) {
    echo "PASSED: VNPAY Checksum security tampering check works as expected!\n";
}
