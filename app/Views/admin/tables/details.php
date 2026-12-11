<?php

declare(strict_types=1);

use App\Core\View;

$table = $table ?? null;
$statusLabels = [
    'empty' => 'Trống',
    'reserved' => 'Đã đặt',
    'in_use' => 'Đang sử dụng',
    'serving' => 'Đang phục vụ',
    'awaiting_payment' => 'Chờ thanh toán',
    'cleaning' => 'Đang dọn',
    'locked' => 'Tạm khóa',
];
?>
<div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-xs font-bold uppercase tracking-widest text-gold-dark">Sơ đồ bàn / Chi tiết</p>
            <h1 class="mt-1 font-headline text-2xl font-bold text-slate-900">Chi tiết bàn</h1>
        </div>
        <a href="/admin/tables" class="inline-flex items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 hover:bg-slate-50">
            <span class="material-symbols-outlined text-base">arrow_back</span>Quay lại sơ đồ bàn
        </a>
    </div>

    <?php if ($table === null): ?>
        <section class="rounded-2xl border border-rose-200 bg-white p-8 text-center shadow-sm">
            <span class="material-symbols-outlined text-4xl text-rose-500">search_off</span>
            <h2 class="mt-3 font-headline text-xl font-bold text-slate-900">Không tìm thấy bàn</h2>
            <p class="mt-2 text-sm text-slate-600">Bàn không tồn tại hoặc ID không hợp lệ.</p>
            <a href="/admin/tables" class="mt-5 inline-flex rounded-xl bg-admin-navy px-4 py-2.5 text-xs font-bold text-gold">Quay lại sơ đồ bàn</a>
        </section>
    <?php else: ?>
        <?php
        $isVipRoom = strtolower((string) ($table['room_type'] ?? 'standard')) === 'vip';
        $roomFee = $isVipRoom ? max(0, (float) ($table['booking_fee'] ?? 250000)) : 0;
        $status = (string) ($table['status'] ?? '');
        $statusClass = match ($status) {
            'reserved' => 'border-amber-200 bg-amber-50 text-amber-900',
            'in_use', 'serving' => 'border-gold/40 bg-admin-navy text-gold',
            'awaiting_payment' => 'border-orange-200 bg-orange-50 text-orange-900',
            'cleaning' => 'border-slate-300 bg-slate-100 text-slate-700',
            'locked' => 'border-rose-200 bg-rose-50 text-rose-800',
            default => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        };
        ?>
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-100 pb-5">
                <div>
                    <p class="font-mono text-xs font-bold uppercase tracking-widest text-gold-dark"><?= View::escape($table['code'] ?? ('ID ' . (int) $table['id'])) ?> · ID <?= (int) $table['id'] ?></p>
                    <h2 class="mt-1 font-headline text-2xl font-bold text-slate-900"><?= View::escape($table['name']) ?></h2>
                </div>
                <span class="rounded-full border px-3 py-1.5 text-xs font-bold <?= $statusClass ?>"><?= View::escape($statusLabels[$status] ?? $status) ?></span>
            </div>

            <dl class="mt-5 grid gap-x-6 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Sức chứa tối đa</dt><dd class="mt-1 text-sm font-semibold text-slate-800"><?= (int) $table['capacity'] ?> khách</dd></div>
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Khu vực</dt><dd class="mt-1 text-sm font-semibold text-slate-800"><?= View::escape($table['area_name'] ?? '—') ?></dd></div>
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Phòng</dt><dd class="mt-1 text-sm font-semibold text-slate-800"><?= View::escape($table['room_name'] ?? 'Chưa gán phòng') ?><?= !empty($table['room_code']) ? ' · ' . View::escape($table['room_code']) : '' ?></dd></div>
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Loại phòng</dt><dd class="mt-1 text-sm font-semibold text-slate-800"><?= $isVipRoom ? 'Phòng VIP' : 'Phòng thường' ?></dd></div>
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Phí phòng</dt><dd class="mt-1 text-sm font-semibold text-slate-800"><?= $roomFee > 0 ? View::currency((string) (int) $roomFee) : 'Miễn phí' ?></dd></div>
                <div><dt class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Phí bàn</dt><dd class="mt-1 text-sm font-semibold text-slate-800">0đ</dd></div>
            </dl>

            <?php if (trim((string) ($table['description'] ?? '')) !== ''): ?>
                <div class="mt-6 border-t border-slate-100 pt-4">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500">Mô tả</h3>
                    <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700"><?= View::escape($table['description']) ?></p>
                </div>
            <?php endif; ?>

            <div class="mt-6 flex flex-wrap gap-3 border-t border-slate-100 pt-5">
                <a href="/admin/tables?edit_table=<?= (int) $table['id'] ?>" class="inline-flex items-center gap-2 rounded-xl bg-admin-navy px-4 py-2.5 text-xs font-bold text-gold hover:bg-slate-800">
                    <span class="material-symbols-outlined text-base">edit</span>Chỉnh sửa bàn
                </a>
                <a href="/admin/tables" class="inline-flex items-center gap-2 rounded-xl border border-slate-300 px-4 py-2.5 text-xs font-bold text-slate-700 hover:bg-slate-50">Quay lại sơ đồ bàn</a>
            </div>
        </section>
    <?php endif; ?>
</div>
