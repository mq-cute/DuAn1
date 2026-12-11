<?php
use App\Core\View;
use App\Models\Booking;

$statusLabels = [
    'pending' => 'Chờ xác nhận',
    'confirmed' => 'Đã xác nhận',
    'seated' => 'Đã nhận bàn',
    'completed' => 'Hoàn thành',
    'cancelled' => 'Đã hủy',
    'no_show' => 'Không đến',
];
$messages = [
    'created' => ['alert-success', 'Yêu cầu đặt bàn đã được gửi và đang chờ nhà hàng xác nhận.'],
    'cancelled' => ['alert-success', 'Đặt bàn đã được hủy.'],
    'deposit-pending' => ['alert-success', 'Yêu cầu đặt bàn đã được gửi. Trạng thái hiện tại: Chờ xác nhận bàn.'],
    'deposit-claimed' => ['alert-success', 'Đã gửi thông báo cho nhà hàng kiểm tra giao dịch. Tiền cọc chỉ được xác nhận sau khi nhân viên đối soát.'],
    'deposit-received' => ['alert-success', 'Đặt cọc qua VNPay Sandbox đã được xác nhận tự động.'],
    'vnpay-deposit-success' => ['alert-success', 'Thanh toán đặt cọc qua VNPAY Sandbox thành công! Lượt đặt bàn đã được xác nhận.'],
    'vnpay-deposit-failed' => ['alert-error', 'Thanh toán đặt cọc qua VNPAY không thành công hoặc đã bị hủy. Bàn giữ chỗ đã được giải phóng, vui lòng đặt lại nếu cần.'],
    'deposit-unavailable' => ['alert-error', 'Lượt đặt bàn hiện không còn ở trạng thái có thể thanh toán tiền cọc.'],
    'cannot-cancel' => ['alert-error', 'Trạng thái hiện tại không cho phép hủy đặt bàn.'],
];
?>
<section class="page-heading">
    <p class="eyebrow">TÀI KHOẢN · CHI TIẾT</p>
    <h1>Đặt bàn #<?= (int) $booking['id'] ?></h1>
    <a class="back-link" href="/account/bookings">← Quay lại lịch sử đặt bàn</a>
</section>
<section class="booking-detail-shell">
    <?php if (isset($messages[$message])): ?>
        <div class="alert <?= View::escape($messages[$message][0]) ?>" role="status">
            <?= View::escape($messages[$message][1]) ?>
            <?php if ($message === 'vnpay-deposit-failed'): ?>
                <a class="text-link" href="/bookings/new" style="margin-left: 8px;">Đặt bàn lại →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="booking-detail-grid">
        <article class="booking-step">
            <div class="history-card-top">
                <h2>Thông tin đặt bàn</h2>
                <span class="status-pill status-<?= View::escape($booking['status']) ?>"><?= $booking['status'] === 'pending' ? 'Chờ xác nhận bàn' : View::escape($statusLabels[$booking['status']] ?? $booking['status']) ?></span>
            </div>
            <dl class="booking-data">
                <div><dt>Thời gian</dt><dd><?= View::escape(date('d/m/Y', strtotime($booking['booking_date']))) ?> · <?= View::escape(substr((string) $booking['booking_time'], 0, 5)) ?></dd></div>
                <div><dt>Số khách</dt><dd><?= (int) $booking['number_of_guests'] ?></dd></div>
                <?php
                $bookedTables = $bookedTables ?? [];
                $tableSummary = $bookedTables !== []
                    ? implode(', ', array_map(
                        static fn (array $t): string => ($t['name'] ?? $t['code'] ?? '') . ' (' . (int) ($t['capacity'] ?? 0) . ' chỗ)',
                        $bookedTables
                    ))
                    : (string) ($booking['table_code'] ?? 'Chưa xếp');
                $roomTypeLabel = ($booking['room_type'] ?? 'standard') === 'vip' ? 'Phòng VIP' : 'Phòng Thường';
                $preorderSubtotal = 0.0;
                foreach ($details ?? [] as $detail) {
                    $preorderSubtotal += (float) $detail['unit_price'] * (int) $detail['quantity'];
                }
                $savedEstimate = (float) ($booking['estimated_total'] ?? 0);
                $bookingFeeTotal = $savedEstimate > 0
                    ? max(0.0, round($savedEstimate - $preorderSubtotal, 2))
                    : Booking::resolveRoomFee((string) ($booking['room_type'] ?? 'standard'), $booking['room_booking_fee'] ?? null);
                $bookingFeeLabel = 'Phí phòng';
                $bookingEstimatedTotal = $bookingFeeTotal + $preorderSubtotal;
                ?>
                <div><dt>Phòng &amp; bàn</dt><dd><?= View::escape($booking['room_name'] ?? $booking['area_name'] ?? 'Chưa xếp') ?> (<?= View::escape($roomTypeLabel) ?>) · <?= View::escape($tableSummary) ?></dd></div>
                <?php if ($bookingFeeTotal > 0): ?><div><dt><?= View::escape($bookingFeeLabel) ?></dt><dd><?= View::currency((int) round($bookingFeeTotal)) ?></dd></div><?php endif; ?>
                <?php if ($bookingEstimatedTotal > 0): ?><div><dt>Tổng dự kiến</dt><dd><strong><?= View::currency((int) round($bookingEstimatedTotal)) ?></strong></dd></div><?php endif; ?>
                <div><dt>Tiền đặt cọc</dt><dd><?= View::currency($booking['deposit_amount'] ?? 0) ?></dd></div>
                <div><dt>Trạng thái thanh toán cọc</dt><dd><?= View::escape(match ((string) ($booking['deposit_status'] ?? 'unpaid')) {
                    'paid' => 'Đã thanh toán',
                    'pending' => 'Chờ thanh toán',
                    'failed' => 'Thanh toán thất bại',
                    default => 'Chưa thanh toán',
                }) ?></dd></div>
                <div><dt>Người đặt</dt><dd><?= View::escape($booking['customer_name']) ?></dd></div>
                <div><dt>Số điện thoại</dt><dd><?= View::escape($booking['customer_phone']) ?></dd></div>
                <div><dt>Ghi chú</dt><dd><?= nl2br(View::escape($booking['notes'] ?? 'Không có')) ?></dd></div>
            </dl>
            <?php if ((float) ($booking['deposit_amount'] ?? 0) > 0 && empty($booking['deposit_received_at']) && ($booking['deposit_status'] ?? '') !== 'paid' && in_array($booking['status'], ['pending', 'confirmed'], true)): ?>
                <a class="button button-small" href="/bookings/<?= (int) $booking['id'] ?>/deposit">Thanh toán cọc qua VNPay (Sandbox)</a>
            <?php elseif (!empty($booking['deposit_received_at']) || ($booking['deposit_status'] ?? '') === 'paid'): ?>
                <p class="alert alert-success" role="status"><?= ($booking['payment_method'] ?? '') === 'VNPAY_SANDBOX' ? 'Đã thanh toán cọc qua VNPay Sandbox.' : 'Tiền cọc đã được xác nhận.' ?></p>
            <?php endif; ?>
            <?php if (in_array($booking['status'], ['pending', 'confirmed'], true)): ?>
                <form action="/account/bookings/<?= (int) $booking['id'] ?>/cancel" method="post" onsubmit="return confirm('Bạn có chắc muốn hủy lượt đặt bàn này? Tiền đặt cọc đã thanh toán sẽ không được hoàn lại.')">
                    <input type="hidden" name="_csrf_token" value="<?= View::escape($csrfToken) ?>">
                    <button class="button button-outline" type="submit">Hủy đặt bàn</button>
                </form>
            <?php endif; ?>
        </article>
        <article class="booking-step">
            <h2>Món đặt trước</h2>
            <?php if ($details === []): ?>
                <p class="muted">Không có món đặt trước.</p>
            <?php else: ?>
                <ul class="booking-dish-list">
                    <?php foreach ($details as $detail): ?>
                        <li><div><strong><?= View::escape($detail['dish_name']) ?></strong><span><?= (int) $detail['quantity'] ?> × <?= View::currency($detail['unit_price']) ?></span><?php if ($detail['note'] !== null && $detail['note'] !== ''): ?><small><?= View::escape($detail['note']) ?></small><?php endif; ?></div><strong><?= View::currencyFromCents((int) round((float) $detail['unit_price'] * 100) * (int) $detail['quantity']) ?></strong></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </article>
        <article class="booking-step">
            <h2>Lịch sử trạng thái</h2>
            <ol class="status-history">
                <?php foreach ($histories as $history): ?>
                    <li>
                        <span class="history-dot"></span>
                        <div><strong><?= View::escape($statusLabels[$history['new_status']] ?? $history['new_status']) ?></strong><span><?= View::escape(date('d/m/Y H:i', strtotime($history['created_at']))) ?></span><?php if (!empty($history['changed_by_name'])): ?><small><?= View::escape($history['changed_by_name']) ?></small><?php endif; ?><?php if (!empty($history['note'])): ?><small><?= View::escape($history['note']) ?></small><?php endif; ?></div>
                    </li>
                <?php endforeach; ?>
            </ol>
        </article>
    </div>
</section>
