<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Csrf;
use App\Core\Database;
use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Order;
use App\Services\PaymentGatewayService;
use DomainException;
use Throwable;

final class PaymentController extends Controller
{
    /**
     * Trang Cổng Thanh Toán Trực Tuyến (Checkout)
     */
    public function checkout(string $orderId): void
    {
        $currentUser = $this->requireRole('customer', 'staff', 'admin');
        $id = (int)$orderId;

        $db = Database::connection();
        $orderModel = new Order($db);
        $order = $this->findAuthorizedOrder($orderModel, $id, $currentUser);

        if ($order === null) {
            $this->redirect('/account/orders?error=order_not_found');
        }

        // Kiểm tra quyền: khách sở hữu đơn hoặc nhân viên / admin
        $isCustomer = (($currentUser['role'] ?? '') === 'customer');
        // Nếu đơn đã thanh toán -> chuyển thẳng sang hóa đơn
        if ($order['payment_status'] === 'paid') {
            $invoiceModel = new Invoice($db);
            $invoice = $invoiceModel->findByOrderId($id);
            if ($invoice !== null) {
                $this->redirect('/invoices/' . $invoice['id'] . '?message=already_paid');
            }
        }

        $invoiceModel = new Invoice($db);
        $prebill = $invoiceModel->generatePrebillData($id);
        $totalAmount = (float)($prebill['amountDue'] ?? 0);
        if ($totalAmount <= 0) {
            $this->redirect('/account/orders?error=invalid_order_total');
        }

        $gatewayService = new PaymentGatewayService();
        $vietQr = $gatewayService->generateVietQr($id, $totalAmount, 'FDS ORD ' . $id);

        $layout = $isCustomer ? 'layouts/guest' : 'layouts/staff';

        $this->render('payment/checkout', [
            'pageTitle' => 'Cổng Thanh Toán Trực Tuyến — Đơn #' . $id,
            'currentUser' => $currentUser,
            'order' => $order,
            'totalAmount' => $totalAmount,
            'vietQr' => $vietQr,
            'csrfToken' => Csrf::token(),
            'isCustomer' => $isCustomer,
        ], 200, $layout);
    }

    /**
     * Khởi tạo giao dịch qua Cổng VNPAY
     */
    public function processVnPay(string $orderId): void
    {
        $currentUser = $this->requireRole('customer', 'staff', 'admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/payment/checkout/' . $orderId . '?error=csrf_expired');
        }

        $id = (int)$orderId;
        $db = Database::connection();
        $orderModel = new Order($db);
        $order = $this->findAuthorizedOrder($orderModel, $id, $currentUser);

        if ($order === null) {
            $this->redirect('/account/orders?error=order_not_found');
        }

        $prebill = (new Invoice($db))->generatePrebillData($id);
        $totalAmount = (float)($prebill['amountDue'] ?? 0);
        if ($totalAmount <= 0 || $order['payment_status'] === 'paid') {
            $this->redirect('/account/orders?error=invalid_order_total');
        }

        $orderInfo = 'Thanh toan don hang Foodify #' . $id . ' - Ban ' . ($order['table_code'] ?? 'VIP');
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        $gatewayService = new PaymentGatewayService();

        try {
            $vnpayUrl = $gatewayService->createVnPayUrl($id, $totalAmount, $orderInfo, $clientIp);
            $this->redirect($vnpayUrl);
        } catch (DomainException $exception) {
            $this->redirect('/payment/checkout/' . $id . '?error=merchant_not_configured');
        }
    }

    /**
     * Tiếp nhận kết quả trả về từ Cổng VNPAY (Return URL Callback)
     */
    public function vnpayCallback(): void
    {
        $currentUser = Auth::user();
        $params = $_GET;

        $gatewayService = new PaymentGatewayService();
        $orderId = 0;
        $amount = 0.0;
        $transactionNo = '';
        $verifyResult = $gatewayService->verifyVnPayCallback($params);
        if (($verifyResult['type'] ?? 'order') === 'booking') {
            $this->handleBookingVnPayReturn($verifyResult, $params, $currentUser);
            return;
        }
        $orderId = $verifyResult['order_id'];
        $amount = $verifyResult['amount'];
        $transactionNo = $verifyResult['transaction_no'];
        $isSuccess = $verifyResult['is_success'];

        $db = Database::connection();
        $invoiceModel = new Invoice($db);
        $invoiceId = 0;

        $orderModel = new Order($db);
        $order = $orderId > 0 ? $orderModel->getOrderDetails($orderId) : null;
        $prebill = $order === null ? null : (new Invoice($db))->generatePrebillData($orderId);
        $expectedTotal = (float)($prebill['amountDue'] ?? 0);
        $paymentConfig = require dirname(__DIR__, 2) . '/config/payment.php';
        $responseCode = (string)($params['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string)($params['vnp_TransactionStatus'] ?? '');
        $merchantMatches = $verifyResult['merchant_code'] !== ''
            && hash_equals((string)$paymentConfig['vnpay']['tmn_code'], $verifyResult['merchant_code']);
        $amountMatches = $order !== null && abs($amount - $expectedTotal) < 0.005;
        $isSuccess = $verifyResult['is_valid']
            && $responseCode === '00'
            && $transactionStatus === '00'
            && $transactionNo !== ''
            && $order !== null
            && $merchantMatches
            && $amountMatches;

        $this->logVnpayDiagnostic(sprintf(
            'return order=%d response=%s transaction_status=%s signature=%s merchant=%s order_exists=%s amount_matches=%s returned_amount=%.2f expected_amount=%.2f',
            $orderId,
            $responseCode !== '' ? $responseCode : 'missing',
            $transactionStatus !== '' ? $transactionStatus : 'missing',
            $verifyResult['is_valid'] ? 'valid' : 'invalid',
            $merchantMatches ? 'match' : 'mismatch',
            $order !== null ? 'yes' : 'no',
            $amountMatches ? 'yes' : 'no',
            $amount,
            $expectedTotal
        ));

        if ($isSuccess && $orderId > 0) {
            try {
                $userId = $currentUser !== null ? (int)$currentUser['id'] : null;
                if ($order['payment_status'] === 'paid') {
                    $existing = $invoiceModel->findByOrderId($orderId);
                    $invoiceId = (int)($existing['id'] ?? 0);
                } else {
                    $invoiceId = $invoiceModel->confirmPayment($orderId, 'ewallet', $userId, $transactionNo);
                }

                // Tạo thông báo xác nhận thanh toán
                if ($userId !== null && $order['payment_status'] !== 'paid') {
                    $notifModel = new Notification($db);
                    $notifModel->create(
                        $userId,
                        'payment_success',
                        'Thanh toán điện tử thành công',
                        'Đơn hàng #' . $orderId . ' đã được thanh toán thành công qua cổng VNPAY. Mã GD: ' . $transactionNo,
                        [
                            'order_id' => $orderId,
                            'invoice_id' => $invoiceId,
                            'amount' => $amount,
                            'transaction_no' => $transactionNo,
                            'gateway' => 'VNPAY',
                        ]
                    );
                }
            } catch (Throwable $e) {
                $this->logVnpayDiagnostic('invoice persistence failed: ' . get_class($e) . ' ' . $e->getMessage());
                // Chỉ giữ kết quả thành công nếu hóa đơn đã được ghi nhận là đã thanh toán.
                $existing = $invoiceModel->findByOrderId($orderId);
                if ($existing !== null && ($existing['status'] ?? '') === 'paid') {
                    $invoiceId = (int)$existing['id'];
                } else {
                    $isSuccess = false;
                }
            }

            if ($isSuccess && $invoiceId > 0 && $currentUser !== null) {
                $this->redirect('/invoices/' . $invoiceId . '?message=vnpay-success');
            }
        }

        $this->render('payment/result', [
            'pageTitle' => 'Kết Quả Giao Dịch — Cổng Thanh Toán VNPAY',
            'currentUser' => $currentUser,
            'isSuccess' => $isSuccess,
            'orderId' => $orderId,
            'invoiceId' => $invoiceId,
            'amount' => $amount,
            'transactionNo' => $transactionNo,
            'gateway' => 'VNPAY (Cổng thanh toán điện tử)',
            'responseCode' => (string)($params['vnp_ResponseCode'] ?? '99'),
        ], 200, 'layouts/guest');
    }

    private function logVnpayDiagnostic(string $message): void
    {
        $logFile = dirname(__DIR__, 2) . '/storage/logs/app.log';
        error_log('[' . date(DATE_ATOM) . '] VNPAY ' . $message . PHP_EOL, 3, $logFile);
    }

    /**
     * Ghi nhận khách hàng báo đã chuyển khoản VietQR (chỉ chuyển sang chờ xác nhận, KHÔNG tự chốt thanh toán).
     */
    public function vietQrConfirm(string $orderId): void
    {
        $currentUser = $this->requireRole('customer', 'staff', 'admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/payment/checkout/' . $orderId . '?error=csrf_expired');
        }

        $id = (int)$orderId;
        $db = Database::connection();
        $orderModel = new Order($db);
        $order = $this->findAuthorizedOrder($orderModel, $id, $currentUser);
        if ($order === null) {
            $this->redirect('/account/orders?error=order_not_found');
        }

        if ($order['payment_status'] === 'paid') {
            $invoice = (new Invoice($db))->findByOrderId($id);
            if ($invoice !== null) {
                $this->redirect('/invoices/' . $invoice['id'] . '?message=already_paid');
            }
            $this->redirect('/account/orders?message=already_paid');
        }

        if ($order['payment_status'] === 'unpaid') {
            $orderModel->markPendingVerification($id);
            $prebill = (new Invoice($db))->generatePrebillData($id);
            $amountDue = (float)($prebill['amountDue'] ?? 0);

            (new Notification($db))->create(
                null,
                'payment_pending_verification',
                'Khách báo đã chuyển khoản VietQR',
                sprintf('Đơn hàng #%d (%s) vừa báo đã chuyển khoản %sđ. Vui lòng đối soát sao kê trước khi xác nhận.', $id, (string)($order['table_code'] ?? ''), number_format($amountDue, 0, ',', '.')),
                [
                    'order_id' => $id,
                    'amount' => $amountDue,
                    'gateway' => 'VietQR Napas 247',
                    'submitted_by' => (int)$currentUser['id'],
                ]
            );
        }

        $this->redirect('/payment/checkout/' . $id . '?message=vietqr_pending');
    }

    /**
     * Webhook xác thực giao dịch chuyển khoản VietQR từ cổng thanh toán / ngân hàng.
     */
    public function vietQrWebhook(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $paymentConfig = require dirname(__DIR__, 2) . '/config/payment.php';
        $secret = (string)($paymentConfig['vietqr']['webhook_secret'] ?? '');
        $rawBody = (string)file_get_contents('php://input');

        if ($secret === '' || !$this->verifyVietQrWebhookAuth($secret, $rawBody)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'message' => 'Unauthorized webhook request']);
            exit;
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            $payload = $_POST;
        }

        $orderId = isset($payload['order_id']) ? (int)$payload['order_id'] : 0;
        if ($orderId <= 0) {
            $content = (string)($payload['content'] ?? $payload['description'] ?? '');
            if (preg_match('/FDS\s*ORD\s*(\d+)/i', $content, $matches) === 1) {
                $orderId = (int)$matches[1];
            }
        }

        $amount = (float)($payload['amount'] ?? $payload['transferAmount'] ?? 0);
        $transactionId = trim((string)($payload['transaction_id'] ?? $payload['referenceCode'] ?? ''));

        if ($orderId <= 0 || $amount <= 0) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Invalid order_id or amount']);
            exit;
        }

        $db = Database::connection();
        $orderModel = new Order($db);
        $order = $orderModel->findById($orderId);
        if ($order === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Order not found']);
            exit;
        }

        $invoiceModel = new Invoice($db);
        if ($order['payment_status'] === 'paid') {
            $existing = $invoiceModel->findByOrderId($orderId);
            echo json_encode(['ok' => true, 'message' => 'Order already paid', 'invoice_id' => (int)($existing['id'] ?? 0)]);
            exit;
        }

        $prebill = $invoiceModel->generatePrebillData($orderId);
        $expectedTotal = (float)($prebill['amountDue'] ?? 0);
        if ($expectedTotal <= 0 || abs($amount - $expectedTotal) >= 0.005) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'message' => 'Amount mismatch']);
            exit;
        }

        $invoiceId = $invoiceModel->confirmPayment($orderId, 'transfer', null, $transactionId !== '' ? $transactionId : null);
        echo json_encode(['ok' => true, 'message' => 'Payment confirmed', 'invoice_id' => $invoiceId]);
        exit;
    }

    private function verifyVietQrWebhookAuth(string $secret, string $rawBody): bool
    {
        $headerSecret = (string)($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');
        if ($headerSecret !== '' && hash_equals($secret, $headerSecret)) {
            return true;
        }

        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (stripos($authHeader, 'Bearer ') === 0) {
            $token = trim(substr($authHeader, 7));
            if ($token !== '' && hash_equals($secret, $token)) {
                return true;
            }
        }

        $signature = (string)($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
        if ($signature !== '') {
            $expected = hash_hmac('sha256', $rawBody, $secret);
            if (hash_equals($expected, strtolower($signature))) {
                return true;
            }
        }

        return false;
    }

    /**
     * VNPAY IPN Webhook Server-to-Server
     */
    public function vnpayIpn(): void
    {
        $params = $_GET;
        $gatewayService = new PaymentGatewayService();
        $verify = $gatewayService->verifyVnPayCallback($params);

        header('Content-Type: application/json; charset=utf-8');

        if (!$verify['is_valid']) {
            $this->logVnpayDiagnostic('ipn rejected signature=invalid');
            echo json_encode(['RspCode' => '97', 'Message' => 'Invalid Signature']);
            exit;
        }

        if (($verify['type'] ?? 'order') === 'booking') {
            $this->handleBookingVnPayIpn($verify);
            return;
        }

        $orderId = $verify['order_id'];
        $db = Database::connection();
        $orderModel = new Order($db);
        $order = $orderModel->findById($orderId);

        if ($order === null) {
            echo json_encode(['RspCode' => '01', 'Message' => 'Order not found']);
            exit;
        }

        if ($order['payment_status'] === 'paid') {
            echo json_encode(['RspCode' => '02', 'Message' => 'Order already confirmed']);
            exit;
        }

        $prebill = (new Invoice($db))->generatePrebillData($orderId);
        $paymentConfig = require dirname(__DIR__, 2) . '/config/payment.php';
        $matchesOrder = $prebill !== null
            && abs($verify['amount'] - (float)$prebill['amountDue']) < 0.005
            && $verify['merchant_code'] === (string)$paymentConfig['vnpay']['tmn_code'];
        if (!$matchesOrder) {
            echo json_encode(['RspCode' => '04', 'Message' => 'Invalid Amount']);
            exit;
        }
        if ($verify['is_success'] && $matchesOrder) {
            $invoiceModel = new Invoice($db);
            $invoiceModel->confirmPayment($orderId, 'ewallet', null, $verify['transaction_no']);
            echo json_encode(['RspCode' => '00', 'Message' => 'Confirm Success']);
        } else {
            echo json_encode(['RspCode' => '00', 'Message' => 'Payment Cancelled or Failed']);
        }
        exit;
    }

    private function handleBookingVnPayReturn(array $verifyResult, array $params, ?array $currentUser): void
    {
        $bookingId = (int)($verifyResult['booking_id'] ?? 0);
        $amount = (float)($verifyResult['amount'] ?? 0);
        $transactionNo = (string)($verifyResult['transaction_no'] ?? '');
        $responseCode = (string)($params['vnp_ResponseCode'] ?? '');
        $transactionStatus = (string)($params['vnp_TransactionStatus'] ?? '');

        $db = Database::connection();
        $bookingModel = new Booking($db);
        $booking = $bookingId > 0 ? $bookingModel->findForStaff($bookingId) : null;
        $expectedDeposit = (float)($booking['deposit_amount'] ?? 0);
        $paymentConfig = require dirname(__DIR__, 2) . '/config/payment.php';
        $merchantMatches = $verifyResult['merchant_code'] !== ''
            && hash_equals((string)$paymentConfig['vnpay']['tmn_code'], $verifyResult['merchant_code']);
        $amountMatches = $booking !== null && $expectedDeposit > 0 && abs($amount - $expectedDeposit) < 0.005;
        $isSuccess = $verifyResult['is_valid']
            && $responseCode === '00'
            && $transactionStatus === '00'
            && $transactionNo !== ''
            && $booking !== null
            && $merchantMatches
            && $amountMatches;

        $this->logVnpayDiagnostic(sprintf(
            'booking_return booking=%d response=%s transaction_status=%s signature=%s merchant=%s exists=%s amount_matches=%s',
            $bookingId,
            $responseCode !== '' ? $responseCode : 'missing',
            $transactionStatus !== '' ? $transactionStatus : 'missing',
            $verifyResult['is_valid'] ? 'valid' : 'invalid',
            $merchantMatches ? 'match' : 'mismatch',
            $booking !== null ? 'yes' : 'no',
            $amountMatches ? 'yes' : 'no'
        ));

        if ($isSuccess) {
            try {
                $justPaid = $bookingModel->confirmVnPayDeposit($bookingId, $transactionNo);
                if ($justPaid) {
                    $this->notifyBookingDepositPaid($booking, $expectedDeposit, $transactionNo);
                }
            } catch (Throwable $e) {
                $this->logVnpayDiagnostic('booking deposit persistence failed: ' . get_class($e) . ' ' . $e->getMessage());
                $fresh = $bookingModel->findForStaff($bookingId);
                $isSuccess = $fresh !== null
                    && !empty($fresh['deposit_received_at'])
                    && ($fresh['deposit_status'] ?? '') === 'paid';
            }

            if ($isSuccess && $currentUser !== null && (int)$currentUser['id'] === (int)$booking['user_id']) {
                $this->redirect('/account/bookings/' . $bookingId . '?message=vnpay-deposit-success');
            }
        } else {
            if (
                $verifyResult['is_valid']
                && $merchantMatches
                && $amountMatches
                && ($responseCode !== '00' || $transactionStatus !== '00')
                && $booking !== null
                && empty($booking['deposit_received_at'])
                && ($booking['status'] ?? '') === 'pending'
            ) {
                try {
                    $bookingModel->markVnPayDepositFailed($bookingId);
                    $bookingModel->transitionStatus(
                        $bookingId,
                        'cancelled',
                        (int)$booking['user_id'],
                        (int)$booking['user_id'],
                        'Thanh toán đặt cọc VNPAY thất bại / đã hủy (Mã: ' . ($responseCode !== '' ? $responseCode : '99') . '). Giải phóng giữ chỗ bàn.'
                    );
                } catch (Throwable $e) {
                    $this->logVnpayDiagnostic('booking cancel on failed vnpay failed: ' . $e->getMessage());
                }
            }

            if ($currentUser !== null && $booking !== null && (int)$currentUser['id'] === (int)$booking['user_id']) {
                $this->redirect('/account/bookings/' . $bookingId . '?message=vnpay-deposit-failed');
            }
        }

        $this->render('payment/result', [
            'pageTitle' => 'Kết Quả Đặt Cọc — Cổng Thanh Toán VNPAY',
            'currentUser' => $currentUser,
            'isSuccess' => $isSuccess,
            'orderId' => $bookingId,
            'invoiceId' => 0,
            'amount' => $amount,
            'transactionNo' => $transactionNo,
            'gateway' => 'VNPAY (Đặt cọc đặt bàn #' . $bookingId . ')',
            'responseCode' => $responseCode !== '' ? $responseCode : '99',
        ], 200, 'layouts/guest');
    }

    private function handleBookingVnPayIpn(array $verify): void
    {
        $bookingId = (int)($verify['booking_id'] ?? 0);
        $db = Database::connection();
        $bookingModel = new Booking($db);
        $booking = $bookingId > 0 ? $bookingModel->findForStaff($bookingId) : null;

        $this->logVnpayDiagnostic(sprintf(
            'booking_ipn booking=%d response=%s transaction_status=%s signature=valid transaction=%s',
            $bookingId,
            (string) ($verify['response_code'] ?? 'missing'),
            !empty($verify['is_success']) ? '00' : 'failed',
            (string) ($verify['transaction_no'] ?? '')
        ));

        if ($booking === null) {
            echo json_encode(['RspCode' => '01', 'Message' => 'Booking not found']);
            exit;
        }
        if (!empty($booking['deposit_received_at'])) {
            echo json_encode(['RspCode' => '02', 'Message' => 'Deposit already confirmed']);
            exit;
        }

        $paymentConfig = require dirname(__DIR__, 2) . '/config/payment.php';
        $matchesBooking = (float)$booking['deposit_amount'] > 0
            && abs($verify['amount'] - (float)$booking['deposit_amount']) < 0.005
            && $verify['merchant_code'] === (string)$paymentConfig['vnpay']['tmn_code'];
        if (!$matchesBooking) {
            $this->logVnpayDiagnostic(sprintf(
                'booking_ipn rejected booking=%d merchant_match=%s amount_match=%s',
                $bookingId,
                hash_equals((string) $paymentConfig['vnpay']['tmn_code'], (string) $verify['merchant_code']) ? 'yes' : 'no',
                abs((float) $verify['amount'] - (float) $booking['deposit_amount']) < 0.005 ? 'yes' : 'no'
            ));
            echo json_encode(['RspCode' => '04', 'Message' => 'Invalid Amount']);
            exit;
        }

        try {
            if ($verify['is_success']) {
                $justPaid = $bookingModel->confirmVnPayDeposit($bookingId, (string)$verify['transaction_no']);
                if ($justPaid) {
                    $this->notifyBookingDepositPaid($booking, (float)$booking['deposit_amount'], (string)$verify['transaction_no']);
                }
                echo json_encode(['RspCode' => '00', 'Message' => 'Confirm Success']);
            } else {
                $bookingModel->markVnPayDepositFailed($bookingId);
                if (($booking['status'] ?? '') === 'pending') {
                    $bookingModel->transitionStatus(
                        $bookingId,
                        'cancelled',
                        (int)$booking['user_id'],
                        (int)$booking['user_id'],
                        'Thanh toán đặt cọc VNPAY thất bại / đã hủy qua IPN.'
                    );
                }
                echo json_encode(['RspCode' => '00', 'Message' => 'Payment Cancelled or Failed']);
            }
        } catch (Throwable $exception) {
            $this->logVnpayDiagnostic('booking_ipn persistence failed: ' . get_class($exception) . ' ' . $exception->getMessage());
            http_response_code(500);
            echo json_encode(['RspCode' => '99', 'Message' => 'Unable to persist payment']);
        }
        exit;
    }

    private function notifyBookingDepositPaid(array $booking, float $amount, string $transactionNo): void
    {
        $bookingId = (int)$booking['id'];
        $data = [
            'booking_id' => $bookingId,
            'amount' => $amount,
            'transaction_no' => $transactionNo,
            'deposit_status' => 'paid',
            'payment_method' => 'VNPAY_SANDBOX',
        ];
        $notifications = new Notification(Database::connection());
        if (!empty($booking['user_id'])) {
            $notifications->create(
                (int)$booking['user_id'],
                'booking_deposit_paid',
                'Đặt cọc VNPay thành công #' . $bookingId,
                'Đặt bàn #' . $bookingId . ' đã thanh toán cọc ' . number_format($amount, 0, ',', '.') . ' ₫ qua VNPay Sandbox.',
                $data
            );
        }
        $notifications->create(
            null,
            'booking_deposit_paid',
            'Khách đã cọc VNPay #' . $bookingId,
            'Đơn đặt bàn #' . $bookingId . ' đã thanh toán cọc ' . number_format($amount, 0, ',', '.') . ' ₫ và sẵn sàng chuyển lên POS.',
            $data
        );
    }

    private function findAuthorizedOrder(Order $orders, int $orderId, array $user): ?array
    {
        if (($user['role'] ?? '') === 'customer') {
            return $orders->getCustomerOrderDetails($orderId, (int)$user['id']);
        }

        return $orders->getOrderDetails($orderId);
    }
}
