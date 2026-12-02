<?php
use App\Core\View;

$rooms = $rooms ?? [];
$combos = $combos ?? [];
$input = $input ?? [];
$items = $items ?? [];
$errors = $errors ?? [];
$hasMissingCartItems = $hasMissingCartItems ?? false;
$csrfToken = $csrfToken ?? '';
$today = $today ?? date('Y-m-d');
$selectedComboId = (int) ($input['combo_id'] ?? 0);
$selectedCombo = null;
foreach ($combos as $comboOption) {
    if ((int) $comboOption['id'] === $selectedComboId) {
        $selectedCombo = $comboOption;
        break;
    }
}

$canSubmit = $rooms !== []
    && !$hasMissingCartItems
    && count(array_filter($items, static fn (array $item): bool => !$item['is_orderable'])) === 0;
$preorderSubtotal = 0.0;
foreach ($items as $item) {
    if (!empty($item['is_orderable'])) {
        $preorderSubtotal += (float) $item['dish']['price'] * (int) $item['quantity'];
    }
}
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

    <?php if ($selectedCombo !== null): ?>
        <div class="alert alert-success" role="status">
            Đang áp dụng gói combo / setup: <strong><?= View::escape($selectedCombo['name']) ?></strong> (<?= View::currency((string) $selectedCombo['price']) ?>). Vui lòng chọn ngày giờ để tìm bàn phù hợp.
        </div>
    <?php endif; ?>

    <section class="booking-step">
        <div class="step-heading"><span>01</span><div><h2>Thời gian & số khách</h2><p>Thời lượng giữ bàn mặc định là 2 giờ.</p></div></div>
        <form action="/bookings/new" method="get" class="booking-search">
            <input type="hidden" name="combo_id" value="<?= $selectedComboId ?>">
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
                <span>Đang xem bàn cho <strong><?= (int) $input['number_of_guests'] ?> khách</strong></span>
                <span>·</span>
                <span>Giờ đến: <strong><?= View::escape($input['booking_time']) ?></strong></span>
                <span>·</span>
                <span>Ngày: <strong><?= View::escape(date('d/m/Y', strtotime((string) $input['booking_date']))) ?></strong></span>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($rooms !== []): ?>
        <?php $preselectedRoomId = (int) ($input['room_id'] ?? 0); ?>
        <form action="/bookings" method="post" class="booking-confirm-form">
            <input type="hidden" name="_csrf_token" value="<?= View::escape($csrfToken) ?>">
            <input type="hidden" name="booking_date" value="<?= View::escape($input['booking_date']) ?>">
            <input type="hidden" name="booking_time" value="<?= View::escape($input['booking_time']) ?>">
            <input type="hidden" name="number_of_guests" value="<?= (int) $input['number_of_guests'] ?>">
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
                            $capText = $minCap > 0
                                ? ($minCap === $maxCap ? $minCap . ' chỗ/bàn' : $minCap . '–' . $maxCap . ' chỗ/bàn')
                                : 'Chưa có bàn';
                            ?>
                            <article class="room-type-card<?= !$isSufficient ? ' is-full' : '' ?><?= $preselectedRoomId === $roomId ? ' is-selected' : '' ?>" data-room-card="<?= $roomId ?>">
                                <span class="room-area-tag"><?= View::escape($room['area_name']) ?></span>
                                <h3><?= View::escape($room['room_name']) ?></h3>
                                <p class="room-type-desc"><?= View::escape($room['room_description'] !== '' ? $room['room_description'] : 'Không gian ẩm thực sang trọng, riêng tư theo tiêu chuẩn FOODIES.') ?></p>
                                <div class="room-type-meta">
                                    <span>Loại bàn: <strong><?= View::escape($capText) ?></strong></span>
                                    <span>·</span>
                                    <span>Tổng chỗ trống: <strong><?= $availCapacity ?> chỗ</strong></span>
                                </div>
                                <div>
                                    <span class="room-availability-pill<?= !$isSufficient ? ' is-empty' : '' ?>">
                                        <?= $availCount ?> / <?= $totalTables ?> bàn còn trống
                                    </span>
                                </div>
                                <?php if (!$isSufficient): ?>
                                    <p class="room-capacity-warning">
                                        Phòng hiện chỉ còn trống tối đa <?= $availCapacity ?> chỗ, không đủ cho <?= (int) $input['number_of_guests'] ?> khách.
                                    </p>
                                <?php endif; ?>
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

                    <?php foreach ($rooms as $room): ?>
                        <?php $roomId = (int) $room['room_id']; ?>
                        <div class="available-table-grid"
                             data-room-panel="<?= $roomId ?>"
                             data-room-name="<?= View::escape($room['room_name']) ?>"
                             data-area-name="<?= View::escape($room['area_name']) ?>"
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
                                       data-fee="<?= $tableFee ?>"
                                       data-table-label="<?= View::escape($table['code'] . ' (' . (int) $table['capacity'] . ' chỗ)') ?>">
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
                                        <span class="table-status-badge <?= $isAvailable ? 'is-open' : 'is-busy' ?>">
                                            <?= $isAvailable ? 'Còn trống' : 'Không khả dụng' ?>
                                        </span>
                                        <?php if (!$isAvailable && $reason !== ''): ?>
                                            <span class="table-unavailable-reason"><?= View::escape($reason) ?></span>
                                        <?php endif; ?>
                                        <span class="capacity-label"><?= View::currency((int) round($tableFee)) ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="alert multi-table-summary-box" id="multi-table-summary" role="status">
                        <div>
                            Bàn đang chọn: <strong id="selected-table-list">Chưa chọn bàn nào</strong>
                        </div>
                        <div>
                            Đã chọn: <strong id="selected-capacity-ratio">0 / <?= (int) $input['number_of_guests'] ?> chỗ</strong>
                            · Tổng tiền bàn: <strong id="selected-table-fee">0 đ</strong>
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
                <?php if ($combos !== []): ?>
                    <label for="combo-id">Gói Combo / Setup tiệc (tùy chọn)</label>
                    <select id="combo-id" name="combo_id">
                        <option value="0">-- Không chọn gói combo / setup --</option>
                        <?php foreach ($combos as $comboOption): ?>
                            <option value="<?= (int) $comboOption['id'] ?>" <?= $selectedComboId === (int) $comboOption['id'] ? 'selected' : '' ?>>
                                <?= View::escape($comboOption['name']) ?> (<?= View::currency((string) $comboOption['price']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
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

            <div class="booking-submit">
                <p>Trạng thái ban đầu: <strong>Chờ xác nhận</strong>. Yêu cầu không tự động được xác nhận.</p>
                <div class="booking-actions">
                    <button class="button button-outline" type="submit" <?= $canSubmit ? '' : 'disabled' ?>>Đặt bàn không cọc</button>
                    <button class="button" type="submit" name="pay_deposit" value="1" <?= $canSubmit ? '' : 'disabled' ?>>Đặt cọc</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
</section>

<script>
(() => {
    const guestCount = <?= (int) $input['number_of_guests'] ?>;
    const roomStep = document.getElementById('booking-room-step');
    const tableStep = document.getElementById('booking-table-step');
    const roomInput = document.getElementById('selected-room-id');
    const backBtn = document.getElementById('btn-back-to-rooms');
    const activeAreaLabel = document.getElementById('active-area-label');
    const activeRoomLabel = document.getElementById('active-room-label');
    const roomPanels = document.querySelectorAll('[data-room-panel]');
    const roomButtons = document.querySelectorAll('[data-select-room]');
    const tableChoices = document.querySelectorAll('.table-choice');
    const submitButton = document.querySelector('.booking-submit button[type="submit"]');
    const submitButtons = document.querySelectorAll('.booking-submit button[type="submit"]');

    if (!roomStep || !tableStep || !roomInput) {
        return;
    }

    function openRoom(roomId) {
        roomInput.value = String(roomId);
        roomStep.hidden = true;
        tableStep.hidden = false;

        roomPanels.forEach((panel) => {
            const isMatch = panel.dataset.roomPanel === String(roomId);
            panel.hidden = !isMatch;
            if (isMatch) {
                if (activeAreaLabel) activeAreaLabel.textContent = panel.dataset.areaName || '';
                if (activeRoomLabel) activeRoomLabel.textContent = panel.dataset.roomName || 'Danh sách bàn';
            }
        });

        refreshSelection();
    }

    function backToRooms() {
        roomInput.value = '0';
        tableChoices.forEach((choice) => {
            choice.checked = false;
        });
        tableStep.hidden = true;
        roomStep.hidden = false;
        refreshSelection();
    }

    function refreshSelection() {
        const selectedRoom = roomInput.value;
        const labels = [];
        let count = 0;
        let capacity = 0;
        let fee = 0;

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
                fee += Number(optionEl.dataset.fee || 0);
                labels.push(optionEl.dataset.tableLabel || choice.value);
            }
        });

        // Chặn tích thừa bàn khi tổng sức chứa đã đạt số khách yêu cầu
        const hasEnoughCapacity = capacity >= guestCount;
        tableChoices.forEach((choice) => {
            const optionEl = choice.closest('.table-option');
            const isLocked = optionEl && optionEl.classList.contains('is-unavailable');
            if (choice.dataset.roomId === selectedRoom && !isLocked) {
                const capThis = !choice.checked && hasEnoughCapacity;
                choice.disabled = capThis;
                optionEl.classList.toggle('is-capped', capThis);
            }
        });

        const missing = Math.max(0, guestCount - capacity);
        const listEl = document.getElementById('selected-table-list');
        const ratioEl = document.getElementById('selected-capacity-ratio');
        const feeEl = document.getElementById('selected-table-fee');
        const hintEl = document.getElementById('capacity-hint');

        if (listEl) listEl.textContent = labels.length > 0 ? labels.join(' + ') : 'Chưa chọn bàn nào';
        if (ratioEl) ratioEl.textContent = capacity + ' / ' + guestCount + ' chỗ';
        if (feeEl) feeEl.textContent = new Intl.NumberFormat('vi-VN').format(fee) + ' đ';
        if (hintEl) {
            if (count === 0 || missing > 0) {
                hintEl.textContent = 'Vui lòng chọn thêm bàn (còn thiếu ' + missing + ' chỗ)';
                hintEl.classList.remove('is-ready');
            } else {
                hintEl.textContent = 'Đã đủ sức chứa cho ' + guestCount + ' khách. Bạn có thể bấm Đặt cọc để hoàn tất.';
                hintEl.classList.add('is-ready');
            }
        }

        if (submitButton) {
            submitButton.disabled = count === 0 || missing > 0;
        }
        document.getElementById('selected-table-count').textContent = String(count);
        document.getElementById('selected-capacity').textContent = String(capacity);
        document.getElementById('selected-table-fee').textContent = new Intl.NumberFormat('vi-VN').format(fee) + ' đ';
        document.getElementById('remaining-guests').textContent = String(Math.max(0, guestCount - capacity));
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

    if (Number(roomInput.value) > 0) {
        openRoom(roomInput.value);
    } else {
        refreshSelection();
    }
})();
</script>