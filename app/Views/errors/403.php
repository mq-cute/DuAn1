<section class="status-page">
    <p class="status-page__code">403</p>
    <h1>Bạn không có quyền truy cập</h1>
    <p>Tài khoản hiện tại không được phép thực hiện thao tác này.</p>
    <?php
    $role = $currentUser['role'] ?? '';
    $returnUrl = match ($role) {
        'kitchen' => '/kitchen',
        'admin' => '/admin/dashboard',
        'staff' => '/staff/pos',
        default => '/',
    };
    $returnLabel = match ($role) {
        'kitchen' => 'Quay lại màn hình bếp',
        'admin' => 'Quay lại trang quản trị',
        'staff' => 'Quay lại POS',
        default => 'Về trang chủ',
    };
    ?>
    <a class="status-page__action status-page__action--outline" href="<?= \App\Core\View::escape($returnUrl) ?>"><?= \App\Core\View::escape($returnLabel) ?></a>
</section>
