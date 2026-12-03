<?php use App\Core\View; ?>
<section class="deposit-page">
  <div class="deposit-card">
    <p class="eyebrow">THANH TOÁN · ĐẶT CỌC BÀN</p>
    <h1>Hoàn tất tiền đặt cọc</h1>
    <p class="muted">Đặt bàn #<?= (int) $booking['id'] ?> · <?= View::escape($booking['table_code'] ?? '') ?></p>
    <div class="deposit-total"><?= View::currency($booking['deposit_amount']) ?></div>
    <?php if (($_GET['error'] ?? '') === 'vnpay_unavailable'): ?>
      <div class="alert alert-error" role="alert">Cổng VNPay Sandbox chưa được cấu hình đầy đủ. Vui lòng liên hệ nhà hàng để được hỗ trợ.</div>
    <?php endif; ?>
    <p class="muted">Thanh toán bảo mật qua cổng VNPay Sandbox. Đặt cọc sẽ được xác nhận tự động sau khi VNPay báo giao dịch thành công.</p>
    <form action="/bookings/<?= (int) $booking['id'] ?>/deposit/vnpay" method="post">
      <input type="hidden" name="_csrf_token" value="<?= View::escape($csrfToken) ?>">
      <button class="button" type="submit">Thanh toán cọc qua VNPay (Sandbox)</button>
    </form>
    <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm">
      <strong>Thẻ kiểm thử VNPay Sandbox</strong>
      <p class="mt-1">Ngân hàng NCB · 9704198526191432198 · NGUYEN VAN A · Ngày phát hành 07/15 · OTP 123456</p>
    </div>
    <a class="text-link" href="/account/bookings/<?= (int) $booking['id'] ?>">Quay lại chi tiết đặt bàn</a>
  </div>
</section>
