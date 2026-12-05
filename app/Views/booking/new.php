<?php
use App\Core\View;
use App\Models\Booking;

$rooms = $rooms ?? [];
$input = $input ?? [];
$items = $items ?? [];
$errors = $errors ?? [];
$hasMissingCartItems = $hasMissingCartItems ?? false;
$csrfToken = $csrfToken ?? '';
$today = $today ?? date('Y-m-d');

$canSubmit = $rooms !== []
    && !$hasMissingCartItems
    && count(array_filter($items, static fn (array $item): bool => !$item['is_orderable'])) === 0;
$preorderSubtotal = 0.0;
foreach ($items as $item) {
    if (!empty($item['is_orderable'])) {
        $preorderSubtotal += (float) $item['dish']['price'] * (int) $item['quantity'];
    }
}
$preselectedRoomId = (int) ($input['room_id'] ?? 0);
$preselectedTableIds = array_map('intval', $input['table_ids'] ?? []);
$initialTableFee = 0.0;
$initialRoomFee = 0.0;
foreach ($rooms as $room) {
    if ((int) $room['room_id'] !== $preselectedRoomId) {
        continue;
    }

    foreach ($room['tables'] as $table) {
        if (
            !empty($table['is_available'])
            && in_array((int) $table['id'], $preselectedTableIds, true)
        ) {
            $initialTableFee += (float) ($table['table_fee_resolved'] ?? 0);
        }
    }
    if ($initialTableFee > 0) {
        $initialRoomFee = Booking::resolveRoomFee(
            (string) ($room['room_type'] ?? 'standard'),
            $room['booking_fee'] ?? null
        );
    }
    break;
}
$initialEstimatedTotal = $initialTableFee + $initialRoomFee + $preorderSubtotal;
$initialDepositAmount = Booking::calculateDepositAmount($initialTableFee, $initialRoomFee, $preorderSubtotal);
?>
<section class="page-heading">
    <p class="eyebrow">RÉSERVATION · L'EXPÉRIENCE</p>
    <h1>Đặt bàn trực tuyến</h1>
    <p class="muted">Chọn thời gian, số khách và bàn mong muốn. Yêu cầu sẽ ở trạng thái chờ nhà hàng xác nhận.</p>
</section>
<section class="booking-shell">
    <?php if ($errors !== []): ?>
        <div class="alert alert-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= View::escape($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($hasMissingCartItems): ?>
        <div class="alert alert-error" role="alert">Một số món trong giỏ không còn tồn tại. Vui lòng kiểm tra lại giỏ chọn món.</div>
    <?php endif; ?>

    <section class="booking-step">
        <div class="step-heading"><span>01</span><div><h2>Thời gian & số khách</h2><p>Thời lượng giữ bàn mặc định là 2 giờ.</p></div></div>
        <form action="/bookings/new" method="get" class="booking-search">
            <div class="form-row">
                <div>
                    <label for="booking-date">Ngày đến</label>
                    <input id="booking-date" type="date" name="date" min="<?= View::escape($today) ?>" required value="<?= View::escape($input['booking_date']) ?>">
                </div>
                <div>
                    <label for="booking-time">Giờ đến</label>
                    <input id="booking-time" type="time" name="time" required value="<?= View::escape($input['booking_time']) ?>">
                </div>
                <div>
                    <label for="guest-count">Số lượng khách</label>
                    <input id="guest-count" type="number" name="number_of_guests" min="1" max="100" step="1" required value="<?= (int) $input['number_of_guests'] ?>">
                </div>
            </div>
            <button class="button button-outline" type="submit">Tìm bàn còn trống</button>
        </form>
        <?php if ($input['booking_time'] !== ''): ?>
            <div class="booking-filter-summary" role="status">
                <span>Đang xem bàn cho <strong id="booking-guest-summary"><?= (int) $input['number_of_guests'] ?> khách</strong></span>
                <span>·</span>
                <span>Giờ đến: <strong><?= View::escape($input['booking_time']) ?></strong></span>
                <span>·</span>
                <span>Ngày: <strong><?= View::escape(date('d/m/Y', strtotime((string) $input['booking_date']))) ?></strong></span>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($rooms !== []): ?>
        <form action="/bookings" method="post" class="booking-confirm-form">
            <input type="hidden" name="_csrf_token" value="<?= View::escape($csrfToken) ?>">
            <input type="hidden" name="booking_date" value="<?= View::escape($input['booking_date']) ?>">
            <input type="hidden" name="booking_time" value="<?= View::escape($input['booking_time']) ?>">
            <input type="hidden" name="number_of_guests" id="booking-guest-count" value="<?= (int) $input['number_of_guests'] ?>">
            <section class="booking-step">
                <div class="step-heading"><span>02</span><div><h2>Chọn loại bàn &amp; bàn cụ thể</h2><p>Bước 1: Chọn khu vực / loại bàn phù hợp. Bước 2: Chọn bàn còn trống (hoặc ghép nhiều bàn cùng phòng).</p></div></div>
                <input type="hidden" name="room_id" id="selected-room-id" value="<?= $preselectedRoomId ?>">

                <!-- Bước 2A: Danh sách Loại bàn / Khu vực -->
                <div id="booking-room-step"<?= $preselectedRoomId > 0 ? ' hidden' : '' ?>>
                    <div class="room-type-grid">
                        <?php foreach ($rooms as $room): ?>
                            <?php
                            $roomId = (int) $room['room_id'];
                            $availCount = (int) ($room['available_count'] ?? 0);
                            $totalTables = (int) ($room['total_tables'] ?? 0);
                            $availCapacity = (int) ($room['available_capacity'] ?? 0);
                            $isSufficient = !empty($room['is_sufficient']);
                            $minCap = (int) ($room['min_capacity'] ?? 0);
                            $maxCap = (int) ($room['max_capacity'] ?? 0);
                            $roomType = (string) ($room['room_type'] ?? 'standard');
                            $roomTypeLabel = (string) ($room['room_type_label'] ?? ($roomType === 'vip' ? 'Phòng VIP' : 'Phòng Thường'));
                            $roomFee = Booking::resolveRoomFee($roomType, $room['booking_fee'] ?? null);
                            $capText = $minCap > 0
                                ? ($minCap === $maxCap ? $minCap . ' chỗ/bàn' : $minCap . '–' . $maxCap . ' chỗ/bàn')
                                : 'Chưa có bàn';
                            ?>
                            <article class="room-type-card<?= !$isSufficient ? ' is-full' : '' ?><?= $preselectedRoomId === $roomId ? ' is-selected' : '' ?>" data-room-card="<?= $roomId ?>" data-available-capacity="<?= $availCapacity ?>">
                                <div class="room-type-top">
                                    <span class="room-area-tag"><?= View::escape($room['area_name']) ?></span>
                                    <span class="room-type-badge <?= $roomType === 'vip' ? 'is-vip' : 'is-standard' ?>"><?= View::escape($roomTypeLabel) ?></span>
                                </div>
                                <h3><?= View::escape($room['room_name']) ?></h3>
                                <p class="room-type-desc"><?= View::escape($room['room_description'] !== '' ? $room['room_description'] : 'Không gian ẩm thực sang trọng, riêng tư theo tiêu chuẩn FOODIES.') ?></p>
                                <div class="room-type-meta">
                                    <span>Loại bàn: <strong><?= View::escape($capText) ?></strong></span>
                                    <span>·</span>
                                    <span>Tổng chỗ trống: <strong><?= $availCapacity ?> chỗ</strong></span>
                                </div>
                                <div class="room-fee-row">
                                    <span class="room-availability-pill<?= !$isSufficient ? ' is-empty' : '' ?>">
                                        <?= $availCount ?> / <?= $totalTables ?> bàn còn trống
                                    </span>
                                    <span class="room-fee-tag"><?= $roomFee > 0 ? 'Phí phòng: ' : '' ?><strong><?= $roomFee > 0 ? View::currency((int) round($roomFee)) : 'Miễn phí' ?></strong></span>
                                </div>
                                <p class="room-capacity-warning" data-capacity-warning<?= $isSufficient ? ' hidden' : '' ?>>
                                    Phòng hiện chỉ còn trống tối đa <?= $availCapacity ?> chỗ, không đủ sức chứa cho nhóm hiện tại.
                                </p>
                                <button type="button"
                                        class="btn-room-select<?= !$isSufficient ? ' is-secondary' : '' ?>"
                                        data-select-room="<?= $roomId ?>"
                                        data-room-name="<?= View::escape($room['room_name']) ?>"
                                        data-area-name="<?= View::escape($room['area_name']) ?>"
                                        <?= $isSufficient ? '' : 'disabled' ?>>
                                    <?= $isSufficient ? 'Xem &amp; chọn ghép bàn →' : 'Không đủ sức chứa' ?>
                                </button>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Bước 2B: Danh sách Bàn cụ thể thuộc Loại bàn đã chọn -->
                <div id="booking-table-step"<?= $preselectedRoomId > 0 ? '' : ' hidden' ?>>
                    <div class="booking-table-toolbar">
                        <button type="button" class="btn-booking-back" id="btn-back-to-rooms">← Quay lại chọn loại bàn</button>
                        <div class="booking-table-toolbar-info">
                            <span class="room-area-tag" id="active-area-label"></span>
                            <h3 id="active-room-label">Danh sách bàn</h3>
                        </div>
                    </div>
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        <p id="party-table-rule" class="font-semibold">Nhóm từ 1–2 khách chỉ được chọn 1 bàn.</p>
                        <button type="button" id="select-all-tables" class="hidden rounded-lg border border-amber-300 bg-white px-3 py-1.5 font-bold hover:bg-amber-100">Chọn tất cả bàn trống trong phòng</button>
                    </div>

                    <?php foreach ($rooms as $room): ?>
                        <?php
                        $roomId = (int) $room['room_id'];
                        $roomType = (string) ($room['room_type'] ?? 'standard');
                        $roomTypeLabel = (string) ($room['room_type_label'] ?? ($roomType === 'vip' ? 'Phòng VIP' : 'Phòng Thường'));
                        $roomFee = Booking::resolveRoomFee($roomType, $room['booking_fee'] ?? null);
                        ?>
                        <div class="available-table-grid"
                             data-room-panel="<?= $roomId ?>"
                             data-room-name="<?= View::escape($room['room_name']) ?>"
                             data-area-name="<?= View::escape($room['area_name']) ?>"
                             data-room-type-label="<?= View::escape($roomTypeLabel) ?>"
                             data-room-fee="<?= (int) round($roomFee) ?>"
                             <?= $preselectedRoomId === $roomId ? '' : 'hidden' ?>>
                            <?php foreach ($room['tables'] as $table): ?>
                                <?php
                                $tableId = (int) $table['id'];
                                $isAvailable = !empty($table['is_available']);
                                $reason = (string) ($table['unavailable_reason'] ?? '');
                                $tableFee = (float) ($table['table_fee_resolved'] ?? 0);
                                $isChecked = $isAvailable && in_array($tableId, $input['table_ids'], true);
                                ?>
                                <label class="available-table table-option<?= $isAvailable ? '' : ' is-unavailable' ?>"
                                       data-room-id="<?= $roomId ?>"
                                       data-capacity="<?= (int) $table['capacity'] ?>"
                                       data-table-fee="<?= (int) round($tableFee) ?>"
                                       data-table-label="<?= View::escape($table['name'] . ' (' . (int) $table['capacity'] . ' chỗ)') ?>">
                                    <input type="checkbox"
                                           name="table_ids[]"
                                           value="<?= $tableId ?>"
                                           class="table-choice"
                                           data-room-id="<?= $roomId ?>"
                                           <?= $isAvailable ? '' : 'disabled' ?>
                                           <?= $isChecked ? 'checked' : '' ?>>
                                    <span class="available-table-body">
                                        <span class="table-code"><?= View::escape($table['code']) ?></span>
                                        <strong><?= View::escape($table['name']) ?></strong>
                                        <span class="table-cap-tag">Bàn <?= (int) $table['capacity'] ?> chỗ</span>
                                        <span class="table-fee-tag">Phí bàn: <?= View::currency((int) round($tableFee)) ?></span>
                                        <span class="table-status-badge <?= $isAvailable ? 'is-open' : 'is-busy' ?>">
                                            <?= $isAvailable ? 'Còn trống' : 'Không khả dụng' ?>
                                        </span>
                                        <?php if (!$isAvailable && $reason !== ''): ?>
                                            <span class="table-unavailable-reason"><?= View::escape($reason) ?></span>
                                        <?php endif; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="alert multi-table-summary-box" id="multi-table-summary" role="status">
                        <div>
                            Đã chọn <strong id="selected-table-count">0 bàn</strong>: <strong id="selected-table-list">Chưa chọn bàn nào</strong>
                        </div>
                        <div>
                            Sức chứa: <strong id="selected-capacity-ratio">0 / <?= (int) $input['number_of_guests'] ?> khách</strong>
                            · Phí bàn: <strong id="selected-table-fee">0 ₫</strong>
                            · Phí phòng (<span id="selected-room-type-label">—</span>): <strong id="selected-room-fee">0 ₫</strong>
                        </div>
                        <div class="multi-table-summary-hint" id="capacity-hint">
                            Vui lòng chọn thêm bàn (còn thiếu <?= (int) $input['number_of_guests'] ?> chỗ)
                        </div>
                    </div>
                </div>
            </section>

            <section class="booking-step">
                <div class="step-heading"><span>03</span><div><h2>Thông tin người đặt</h2><p>Chúng tôi dùng thông tin này để liên hệ xác nhận.</p></div></div>
                <div class="form-row">
                    <div>
                        <label for="customer-name">Họ tên</label>
                        <input id="customer-name" name="customer_name" type="text" maxlength="150" required value="<?= View::escape($input['customer_name']) ?>">
                    </div>
                    <div>
                        <label for="customer-phone">Số điện thoại</label>
                        <input id="customer-phone" name="customer_phone" type="tel" maxlength="20" required value="<?= View::escape($input['customer_phone']) ?>" placeholder="090 123 4567">
                    </div>
                </div>
                <label for="booking-notes">Ghi chú chung</label>
                <textarea id="booking-notes" name="notes" rows="3" maxlength="5000" placeholder="Dị ứng, dịp đặc biệt hoặc yêu cầu khác..."><?= View::escape($input['notes']) ?></textarea>
            </section>

            <section class="booking-step">
                <div class="step-heading"><span>04</span><div><h2>Món đặt trước</h2><p>Giá được lấy lại từ CSDL và lưu thành snapshot khi xác nhận yêu cầu.</p></div></div>
                <?php if ($items === []): ?>
                    <p class="muted">Bạn chưa chọn món trước. Có thể đặt bàn mà không cần món.</p>
                    <a class="text-link" href="/menu">Xem thực đơn</a>
                <?php else: ?>
                    <div class="preorder-list">
                        <?php foreach ($items as $item): ?>
                            <?php $dish = $item['dish']; ?>
                            <div class="preorder-row">
                                <div>
                                    <strong><?= View::escape($dish['name']) ?></strong>
                                    <span><?= (int) $item['quantity'] ?> × <?= View::currency($dish['price']) ?></span>
                                </div>
                                <?php if ($item['is_orderable']): ?>
                                    <label for="dish-note-<?= (int) $dish['id'] ?>">Ghi chú món</label>
                                    <textarea id="dish-note-<?= (int) $dish['id'] ?>" name="dish_notes[<?= (int) $dish['id'] ?>]" rows="2" maxlength="2000" placeholder="Yêu cầu chế biến riêng..."><?= View::escape($item['note']) ?></textarea>
                                <?php else: ?>
                                    <span class="status-unavailable">Món hiện không thể đặt</span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="booking-step booking-cost-summary">
                <div class="step-heading"><span>05</span><div><h2>Tóm tắt chi phí đặt bàn</h2><p>Phí bàn tính theo từng bàn đã chọn; phí phòng chỉ tính một lần nếu chọn phòng VIP.</p></div></div>
                <dl class="booking-cost-list">
                    <div>
                        <dt>Phí bàn đã chọn</dt>
                        <dd id="summary-table-fee"><?= View::currency((int) round($initialTableFee)) ?></dd>
                    </div>
                    <div>
                        <dt>Phí phòng (<span id="summary-room-type">Chưa chọn phòng</span>)</dt>
                        <dd id="summary-room-fee"><?= View::currency((int) round($initialRoomFee)) ?></dd>
                    </div>
                    <div>
                        <dt>Món đặt trước</dt>
                        <dd id="summary-food-fee"><?= View::currency((int) round($preorderSubtotal)) ?></dd>
                    </div>
                    <div class="is-total">
                        <dt>Tổng dự kiến</dt>
                        <dd id="summary-estimated-total"><?= View::currency((int) round($initialEstimatedTotal)) ?></dd>
                    </div>
                    <div>
                        <dt>Tiền đặt cọc (25% tổng dự kiến)</dt>
                        <dd id="summary-deposit-amount"><?= View::currency((int) round($initialDepositAmount)) ?></dd>
                    </div>
                </dl>
            </section>

            <div class="booking-submit">
                <p>Đặt bàn được xác nhận tự động sau khi thanh toán cọc thành công qua <strong>VNPay Sandbox</strong>.</p>
                <div class="booking-actions">
                    <button class="button" type="submit" name="pay_deposit" value="vnpay" <?= $canSubmit ? '' : 'disabled' ?>>Đặt cọc qua VNPay Sandbox</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
</section>

<script>
(() => {
    let guestCount = <?= (int) $input['number_of_guests'] ?>;
    const guestCountInput = document.getElementById('guest-count');
    const bookingGuestCount = document.getElementById('booking-guest-count');
    const foodSubtotal = <?= (int) round($preorderSubtotal) ?>;
    const roomStep = document.getElementById('booking-room-step');
    const tableStep = document.getElementById('booking-table-step');
    const roomInput = document.getElementById('selected-room-id');
    const backBtn = document.getElementById('btn-back-to-rooms');
    const activeAreaLabel = document.getElementById('active-area-label');
    const activeRoomLabel = document.getElementById('active-room-label');
    const roomPanels = document.querySelectorAll('[data-room-panel]');
    const roomButtons = document.querySelectorAll('[data-select-room]');
    const tableChoices = document.querySelectorAll('.table-choice');
    const selectAllTablesButton = document.getElementById('select-all-tables');
    const partyTableRule = document.getElementById('party-table-rule');
    const submitButtons = document.querySelectorAll('.booking-submit button[type="submit"]');
    let activeRoomFee = 0;
    let activeTableFee = 0;
    let activeSelectedCount = 0;
    let activeRoomTypeLabel = '—';

    if (!roomStep || !tableStep || !roomInput) {
        return;
    }

    const formatVnd = (amount) => new Intl.NumberFormat('vi-VN').format(amount) + ' ₫';

    function openRoom(roomId) {
        const nextRoomId = String(roomId);
        if (roomInput.value !== nextRoomId) {
            tableChoices.forEach((choice) => {
                choice.checked = false;
            });
        }
        roomInput.value = nextRoomId;
        roomStep.hidden = true;
        tableStep.hidden = false;

        roomPanels.forEach((panel) => {
            const isMatch = panel.dataset.roomPanel === nextRoomId;
            panel.hidden = !isMatch;
            if (isMatch) {
                if (activeAreaLabel) activeAreaLabel.textContent = panel.dataset.areaName || '';
                if (activeRoomLabel) activeRoomLabel.textContent = panel.dataset.roomName || 'Danh sách bàn';
                activeRoomFee = Number(panel.dataset.roomFee || 0);
                activeRoomTypeLabel = panel.dataset.roomTypeLabel || 'Phòng Thường';
            }
        });

        refreshSelection();
    }

    function backToRooms() {
        roomInput.value = '0';
        activeRoomFee = 0;
        activeRoomTypeLabel = '—';
        tableChoices.forEach((choice) => {
            choice.checked = false;
        });
        tableStep.hidden = true;
        roomStep.hidden = false;
        refreshSelection();
    }

    function updateCostSummary() {
        const selectedRoomFee = activeSelectedCount > 0 ? activeRoomFee : 0;
        const estimatedTotal = activeTableFee + selectedRoomFee + foodSubtotal;
        const depositAmount = Math.round(estimatedTotal * 0.25);

        const sumRoomType = document.getElementById('summary-room-type');
        const sumTableFee = document.getElementById('summary-table-fee');
        const sumRoomFee = document.getElementById('summary-room-fee');
        const sumTotal = document.getElementById('summary-estimated-total');
        const sumDeposit = document.getElementById('summary-deposit-amount');

        const hasSelectedRoom = Number(roomInput.value) > 0;
        if (sumRoomType) sumRoomType.textContent = hasSelectedRoom ? activeRoomTypeLabel : 'Chưa chọn phòng';
        if (sumTableFee) sumTableFee.textContent = formatVnd(activeTableFee);
        if (sumRoomFee) sumRoomFee.textContent = hasSelectedRoom && selectedRoomFee === 0 ? 'Miễn phí' : formatVnd(selectedRoomFee);
        if (sumTotal) sumTotal.textContent = formatVnd(estimatedTotal);
        if (sumDeposit) sumDeposit.textContent = formatVnd(depositAmount);
    }

    function refreshSelection() {
        const selectedRoom = roomInput.value;
        const labels = [];
        let count = 0;
        let capacity = 0;
        let tableFeeTotal = 0;

        tableChoices.forEach((choice) => {
            const optionEl = choice.closest('.table-option');
            const isLocked = optionEl && optionEl.classList.contains('is-unavailable');
            if (choice.dataset.roomId !== selectedRoom || isLocked) {
                choice.checked = false;
                if (isLocked) choice.disabled = true;
                return;
            }
            if (choice.checked) {
                count++;
                capacity += Number(optionEl.dataset.capacity || 0);
                tableFeeTotal += Number(optionEl.dataset.tableFee || 0);
                labels.push(optionEl.dataset.tableLabel || choice.value);
            }
        });
        activeTableFee = tableFeeTotal;
        activeSelectedCount = count;

        const hasEnoughCapacity = capacity >= guestCount;
        tableChoices.forEach((choice) => {
            const optionEl = choice.closest('.table-option');
            const isLocked = optionEl && optionEl.classList.contains('is-unavailable');
            if (choice.dataset.roomId === selectedRoom && !isLocked) {
                const capThis = guestCount <= 2 && count > 0 && !choice.checked;
                choice.disabled = capThis;
                optionEl.classList.toggle('is-capped', capThis);
            }
        });

        if (selectAllTablesButton) selectAllTablesButton.classList.toggle('hidden', guestCount <= 2 || !selectedRoom || selectedRoom === '0');
        if (partyTableRule) partyTableRule.textContent = guestCount <= 2
            ? 'Nhóm từ 1–2 khách chỉ được chọn 1 bàn.'
            : 'Nhóm từ 3 khách trở lên được chọn nhiều bàn hoặc tất cả bàn trống trong cùng phòng.';

        const missing = Math.max(0, guestCount - capacity);
        const countEl = document.getElementById('selected-table-count');
        const listEl = document.getElementById('selected-table-list');
        const ratioEl = document.getElementById('selected-capacity-ratio');
        const roomTypeEl = document.getElementById('selected-room-type-label');
        const tableFeeEl = document.getElementById('selected-table-fee');
        const feeEl = document.getElementById('selected-room-fee');
        const hintEl = document.getElementById('capacity-hint');

        if (countEl) countEl.textContent = count + ' bàn';
        if (listEl) listEl.textContent = labels.length > 0 ? labels.join(', ') : 'Chưa chọn bàn nào';
        if (ratioEl) ratioEl.textContent = capacity + ' / ' + guestCount + ' khách' + (hasEnoughCapacity && count > 0 ? ' — Đã đủ chỗ' : '');
        if (roomTypeEl) roomTypeEl.textContent = activeRoomTypeLabel;
        if (tableFeeEl) tableFeeEl.textContent = formatVnd(activeTableFee);
        const selectedRoomFee = count > 0 ? activeRoomFee : 0;
        if (feeEl) feeEl.textContent = Number(roomInput.value) > 0 && selectedRoomFee === 0
            ? 'Miễn phí'
            : formatVnd(selectedRoomFee);
        if (hintEl) {
            if (count === 0 || missing > 0) {
                hintEl.textContent = 'Vui lòng chọn thêm bàn (còn thiếu ' + missing + ' chỗ)';
                hintEl.classList.remove('is-ready');
            } else {
                hintEl.textContent = 'Đã đủ sức chứa cho ' + guestCount + ' khách. Thanh toán cọc qua VNPay Sandbox để hoàn tất đặt bàn.';
                hintEl.classList.add('is-ready');
            }
        }

        updateCostSummary();
        submitButtons.forEach((btn) => {
            btn.disabled = count === 0 || capacity < guestCount;
        });
    }

    roomButtons.forEach((btn) => {
        btn.addEventListener('click', () => openRoom(btn.dataset.selectRoom));
    });

    if (backBtn) {
        backBtn.addEventListener('click', backToRooms);
    }

    tableChoices.forEach((choice) => choice.addEventListener('change', refreshSelection));

    if (guestCountInput) {
        guestCountInput.addEventListener('input', () => {
            const nextCount = Number.parseInt(guestCountInput.value, 10);
            if (!Number.isInteger(nextCount) || nextCount < 1) return;
            guestCount = nextCount;
            if (bookingGuestCount) bookingGuestCount.value = String(guestCount);
            const guestSummary = document.getElementById('booking-guest-summary');
            if (guestSummary) guestSummary.textContent = guestCount + ' khách';
            if (guestCount <= 2) {
                let keptOne = false;
                tableChoices.forEach((choice) => {
                    if (!choice.checked) return;
                    if (!keptOne) keptOne = true;
                    else choice.checked = false;
                });
            }
            document.querySelectorAll('[data-room-card]').forEach((card) => {
                const fits = Number(card.dataset.availableCapacity || 0) >= guestCount;
                const button = card.querySelector('[data-select-room]');
                const warning = card.querySelector('[data-capacity-warning]');
                if (button) {
                    button.disabled = !fits;
                    button.textContent = fits ? 'Xem & chọn ghép bàn →' : 'Không đủ sức chứa';
                }
                if (warning) warning.hidden = fits;
                card.classList.toggle('is-full', !fits);
            });
            refreshSelection();
        });
    }

    if (selectAllTablesButton) {
        selectAllTablesButton.addEventListener('click', () => {
            const selectedRoom = roomInput.value;
            tableChoices.forEach((choice) => {
                const option = choice.closest('.table-option');
                if (choice.dataset.roomId === selectedRoom && option && !option.classList.contains('is-unavailable')) {
                    choice.checked = true;
                }
            });
            refreshSelection();
        });
    }

    if (Number(roomInput.value) > 0) {
        openRoom(roomInput.value);
    } else {
        refreshSelection();
    }
})();
</script>
