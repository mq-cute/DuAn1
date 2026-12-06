<?php

declare(strict_types=1);

namespace App\Models;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;
use App\Models\Notification;

final class Order extends BaseModel
{
    public const SERVICE_CHARGE_RATE = 0.05; // 5%
    public const TAX_RATE = 0.08; // 8%

    public const ORDER_STATUSES = [
        'pending' => 'Chờ tiếp nhận',
        'confirmed' => 'Đã tiếp nhận',
        'preparing' => 'Đang chế biến',
        'ready' => 'Sẵn sàng ra món',
        'served' => 'Đã lên bàn',
        'completed' => 'Hoàn tất',
        'cancelled' => 'Đã hủy',
    ];

    public const ITEM_STATUSES = [
        'pending' => 'Chờ tiếp nhận',
        'confirmed' => 'Đã tiếp nhận',
        'preparing' => 'Đang chế biến',
        'ready' => 'Đã chế biến xong',
        'served' => 'Đã phục vụ',
        'cancelled' => 'Đã hủy',
    ];

    public function allOrders(?string $status = null, ?string $date = null): array
    {
        $conditions = [];
        $params = [];

        if ($status !== null && $status !== '') {
            $conditions[] = 'o.status = :status';
            $params['status'] = $status;
        }

        if ($date !== null && $date !== '') {
            $conditions[] = 'DATE(o.created_at) = :order_date';
            $params['order_date'] = $date;
        }

        $sql = 'SELECT o.*, t.code AS table_code, t.name AS table_name, a.name AS area_name,
                       u.name AS staff_name,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id AND oi.status = "served") AS served_count
                FROM orders o
                INNER JOIN restaurant_tables t ON t.id = o.table_id
                INNER JOIN dining_areas a ON a.id = t.area_id
                LEFT JOIN users u ON u.id = o.created_by'
            . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY o.id DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markPendingVerification(int $orderId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
             SET payment_status = 'pending_verification',
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id
               AND payment_status = 'unpaid'"
        );
        $stmt->execute(['id' => $orderId]);

        return $stmt->rowCount() > 0;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.*, t.code AS table_code, t.name AS table_name, t.capacity AS table_capacity,
                    a.name AS area_name, u.name AS staff_name
             FROM orders o
             INNER JOIN restaurant_tables t ON t.id = o.table_id
             INNER JOIN dining_areas a ON a.id = t.area_id
             LEFT JOIN users u ON u.id = o.created_by
             WHERE o.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        return $order === false ? null : $order;
    }

    public function getActiveOrderByTableId(int $tableId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT o.*, t.code AS table_code, t.name AS table_name, a.name AS area_name
             FROM orders o
             INNER JOIN restaurant_tables t ON t.id = o.table_id
             INNER JOIN dining_areas a ON a.id = t.area_id
             WHERE (o.table_id = :table_id OR EXISTS (
                    SELECT 1 FROM booking_tables bt WHERE bt.booking_id = o.booking_id AND bt.table_id = :linked_table_id
               ))
               AND o.status NOT IN ('completed', 'cancelled')
               AND o.payment_status IN ('unpaid', 'pending_verification')
             ORDER BY o.id DESC
             LIMIT 1"
        );
        $stmt->execute(['table_id' => $tableId, 'linked_table_id' => $tableId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        return $order === false ? null : $order;
    }

    public function getOrderItems(int $orderId): array
    {
        $stmt = $this->db->prepare(
            'SELECT oi.*, d.image AS dish_image, d.preparation_time, c.name AS category_name
             FROM order_items oi
             INNER JOIN dishes d ON d.id = oi.dish_id
             LEFT JOIN categories c ON c.id = d.category_id
             WHERE oi.order_id = :order_id
             ORDER BY oi.id ASC'
        );
        $stmt->execute(['order_id' => $orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getOrderDetails(int $orderId): ?array
    {
        $order = $this->findById($orderId);
        if ($order === null) {
            return null;
        }

        $order['items'] = $this->getOrderItems($orderId);

        // Fetch invoice if exists
        $invStmt = $this->db->prepare(
            'SELECT * FROM invoices WHERE order_id = :order_id LIMIT 1'
        );
        $invStmt->execute(['order_id' => $orderId]);
        $order['invoice'] = $invStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Fetch status histories
        $histStmt = $this->db->prepare(
            'SELECT h.*, u.name AS changed_by_name
             FROM order_status_histories h
             LEFT JOIN users u ON u.id = h.changed_by
             WHERE h.order_id = :order_id
             ORDER BY h.id ASC'
        );
        $histStmt->execute(['order_id' => $orderId]);
        $order['histories'] = $histStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    public function createOrderAtTable(
        int $tableId,
        ?string $customerName,
        ?int $createdBy,
        array $items,
        ?string $notes = null,
        ?int $bookingId = null
    ): int {
        if ($items === []) {
            throw new DomainException('Danh sách món gọi không được để trống.');
        }

        $this->db->beginTransaction();
        try {
            // Verify table and lock it
            $tblStmt = $this->db->prepare(
                'SELECT id, status, code, name FROM restaurant_tables WHERE id = :id FOR UPDATE'
            );
            $tblStmt->execute(['id' => $tableId]);
            $table = $tblStmt->fetch(PDO::FETCH_ASSOC);
            if ($table === false) {
                throw new DomainException('Bàn không tồn tại.');
            }
            if (in_array($table['status'], ['locked', 'cleaning'], true)) {
                throw new DomainException($table['status'] === 'cleaning'
                    ? 'Bàn đang được dọn dẹp, chưa thể mở đơn.'
                    : 'Bàn đang bị khóa, không thể mở đơn.');
            }

            // Check if there is already an active unpaid order on this table
            $checkStmt = $this->db->prepare(
                "SELECT id FROM orders 
                 WHERE table_id = :table_id 
                   AND status NOT IN ('completed', 'cancelled') 
                   AND payment_status IN ('unpaid', 'pending_verification') 
                 LIMIT 1 
                 FOR UPDATE"
            );
            $checkStmt->execute(['table_id' => $tableId]);
            if ($checkStmt->fetch()) {
                throw new DomainException('Bàn này đang có một đơn gọi món chưa hoàn tất.');
            }

            // Calculate total from dishes in DB
            $preparedItems = $this->validateAndPrepareItems($items);
            $subtotal = 0.0;
            foreach ($preparedItems as $pi) {
                $subtotal += $pi['subtotal'];
            }

            $pricing = $this->getPricingRates();
            $serviceCharge = round($subtotal * $pricing['service_charge_rate']);
            $tax = round($subtotal * $pricing['tax_rate']);
            $grandTotal = $subtotal + $serviceCharge + $tax;

            // Insert into orders
            $orderStmt = $this->db->prepare(
                'INSERT INTO orders (booking_id, table_id, created_by, customer_name, status, payment_status,
                                     total_amount, discount, service_charge, tax, grand_total, notes)
                 VALUES (:booking_id, :table_id, :created_by, :customer_name, "confirmed", "unpaid",
                         :total_amount, 0, :service_charge, :tax, :grand_total, :notes)'
            );
            $orderStmt->execute([
                'booking_id' => $bookingId,
                'table_id' => $tableId,
                'created_by' => $createdBy,
                'customer_name' => $customerName ?: 'Khách tại bàn ' . $table['code'],
                'total_amount' => $subtotal,
                'service_charge' => $serviceCharge,
                'tax' => $tax,
                'grand_total' => $grandTotal,
                'notes' => $notes,
            ]);
            $orderId = (int) $this->db->lastInsertId();

            // Insert order items
            $itemInsertStmt = $this->db->prepare(
                'INSERT INTO order_items (order_id, dish_id, dish_name, quantity, unit_price, subtotal, note, status)
                 VALUES (:order_id, :dish_id, :dish_name, :quantity, :unit_price, :subtotal, :note, "confirmed")'
            );

            // Generate kitchen ticket
            $ticketNumber = 'KT-' . date('Ymd') . '-' . sprintf('%04d', $orderId);
            $ticketStmt = $this->db->prepare(
                'INSERT INTO kitchen_tickets (order_id, ticket_number, status)
                 VALUES (:order_id, :ticket_number, "pending")'
            );
            $ticketStmt->execute([
                'order_id' => $orderId,
                'ticket_number' => $ticketNumber,
            ]);
            $ticketId = (int) $this->db->lastInsertId();

            $kItemStmt = $this->db->prepare(
                'INSERT INTO kitchen_ticket_items (ticket_id, order_item_id, status)
                 VALUES (:ticket_id, :order_item_id, "confirmed")'
            );

            foreach ($preparedItems as $pi) {
                $itemInsertStmt->execute([
                    'order_id' => $orderId,
                    'dish_id' => $pi['dish_id'],
                    'dish_name' => $pi['dish_name'],
                    'quantity' => $pi['quantity'],
                    'unit_price' => $pi['unit_price'],
                    'subtotal' => $pi['subtotal'],
                    'note' => $pi['note'],
                ]);
                $orderItemId = (int) $this->db->lastInsertId();

                $kItemStmt->execute([
                    'ticket_id' => $ticketId,
                    'order_item_id' => $orderItemId,
                ]);
            }

            // Update table status to 'serving'
            $updateTableStmt = $this->db->prepare(
                'UPDATE restaurant_tables SET status = "serving", updated_at = CURRENT_TIMESTAMP WHERE id = :id'
            );
            $updateTableStmt->execute(['id' => $tableId]);

            // Log status history
            $histStmt = $this->db->prepare(
                'INSERT INTO order_status_histories (order_id, old_status, new_status, changed_by, note)
                 VALUES (:order_id, "pending", "confirmed", :changed_by, "Nhân viên tạo đơn gọi món tại bàn")'
            );
            $histStmt->execute([
                'order_id' => $orderId,
                'changed_by' => $createdBy,
            ]);

            $this->db->commit();

            return $orderId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function addItemsToOrder(int $orderId, array $items, ?int $userId = null): void
    {
        if ($items === []) {
            throw new DomainException('Danh sách món gọi thêm không được để trống.');
        }

        $this->db->beginTransaction();
        try {
            $order = $this->findById($orderId);
            if ($order === null || in_array($order['status'], ['completed', 'cancelled'], true)) {
                throw new DomainException('Đơn hàng không hợp lệ hoặc đã kết thúc.');
            }

            $preparedItems = $this->validateAndPrepareItems($items);

            // Generate supplementary kitchen ticket
            $ticketNumber = 'KT-' . date('Ymd') . '-' . sprintf('%04d', $orderId) . '-A' . rand(10, 99);
            $ticketStmt = $this->db->prepare(
                'INSERT INTO kitchen_tickets (order_id, ticket_number, status)
                 VALUES (:order_id, :ticket_number, "pending")'
            );
            $ticketStmt->execute([
                'order_id' => $orderId,
                'ticket_number' => $ticketNumber,
            ]);
            $ticketId = (int) $this->db->lastInsertId();

            $itemInsertStmt = $this->db->prepare(
                'INSERT INTO order_items (order_id, dish_id, dish_name, quantity, unit_price, subtotal, note, status)
                 VALUES (:order_id, :dish_id, :dish_name, :quantity, :unit_price, :subtotal, :note, "confirmed")'
            );

            $kItemStmt = $this->db->prepare(
                'INSERT INTO kitchen_ticket_items (ticket_id, order_item_id, status)
                 VALUES (:ticket_id, :order_item_id, "confirmed")'
            );

            foreach ($preparedItems as $pi) {
                $itemInsertStmt->execute([
                    'order_id' => $orderId,
                    'dish_id' => $pi['dish_id'],
                    'dish_name' => $pi['dish_name'],
                    'quantity' => $pi['quantity'],
                    'unit_price' => $pi['unit_price'],
                    'subtotal' => $pi['subtotal'],
                    'note' => $pi['note'],
                ]);
                $orderItemId = (int) $this->db->lastInsertId();

                $kItemStmt->execute([
                    'ticket_id' => $ticketId,
                    'order_item_id' => $orderItemId,
                ]);
            }

            // Recalculate totals
            $this->recalculateOrderTotals($orderId);

            // If order was served, set back to preparing/confirmed
            if ($order['status'] === 'served') {
                $this->db->prepare('UPDATE orders SET status = "confirmed" WHERE id = :id')->execute(['id' => $orderId]);
            }

            // Ensure all tables of the order/booking are still serving
            $this->syncOrderTablesStatus((int) $order['table_id'], !empty($order['booking_id']) ? (int) $order['booking_id'] : null, 'serving');

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function updateOrderItemStatus(int $itemId, string $newStatus, ?int $changedBy = null): bool
    {
        if (!array_key_exists($newStatus, self::ITEM_STATUSES)) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT order_id, status FROM order_items WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $itemId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($item === false) {
                $this->db->rollBack();
                return false;
            }

            if ($newStatus === 'served' && $item['status'] !== 'ready') {
                throw new DomainException('item_not_ready');
            }

            $orderId = (int) $item['order_id'];

            // Update item status
            $this->db->prepare('UPDATE order_items SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute(['status' => $newStatus, 'id' => $itemId]);

            // Sync with kitchen ticket items
            $this->db->prepare('UPDATE kitchen_ticket_items SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE order_item_id = :id')
                ->execute(['status' => $newStatus, 'id' => $itemId]);

            // Check if all items are served
            $checkItemsStmt = $this->db->prepare('SELECT status FROM order_items WHERE order_id = :order_id');
            $checkItemsStmt->execute(['order_id' => $orderId]);
            $statuses = $checkItemsStmt->fetchAll(PDO::FETCH_COLUMN);

            $allServed = true;
            $allReadyOrServed = true;
            $hasPreparing = false;
            foreach ($statuses as $s) {
                if ($s !== 'served' && $s !== 'cancelled') {
                    $allServed = false;
                }
                if ($s !== 'ready' && $s !== 'served' && $s !== 'cancelled') {
                    $allReadyOrServed = false;
                }
                if ($s === 'preparing') {
                    $hasPreparing = true;
                }
            }

            if ($allServed && count($statuses) > 0) {
                $this->updateOrderStatusInternal($orderId, 'served', $changedBy, 'Tất cả các món đã được phục vụ ra bàn');
            } elseif ($allReadyOrServed && count($statuses) > 0) {
                $this->updateOrderStatusInternal($orderId, 'ready', $changedBy, 'Tất cả các món đã chế biến xong, sẵn sàng lên bàn');
            } elseif ($hasPreparing) {
                $this->updateOrderStatusInternal($orderId, 'preparing', $changedBy, 'Nhà bếp đang chế biến món ăn');
            }

            $this->db->commit();
            return true;
        } catch (DomainException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } catch (Throwable $e) {
            $this->db->rollBack();
            return false;
        }
    }

    public function updateOrderStatus(int $orderId, string $newStatus, ?int $changedBy = null, ?string $note = null): bool
    {
        if (!array_key_exists($newStatus, self::ORDER_STATUSES)) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            $success = $this->updateOrderStatusInternal($orderId, $newStatus, $changedBy, $note);
            $this->db->commit();
            return $success;
        } catch (Throwable $e) {
            $this->db->rollBack();
            return false;
        }
    }

    private function updateOrderStatusInternal(int $orderId, string $newStatus, ?int $changedBy = null, ?string $note = null): bool
    {
        $stmt = $this->db->prepare('SELECT status, table_id FROM orders WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            return false;
        }

        $oldStatus = (string) $order['status'];
        if ($oldStatus === $newStatus) {
            return true;
        }

        $upd = $this->db->prepare('UPDATE orders SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $upd->execute(['status' => $newStatus, 'id' => $orderId]);

        // Sync all tables linked to this order/booking if order completed or cancelled
        $bookingId = !empty($order['booking_id']) ? (int) $order['booking_id'] : null;
        if ($newStatus === 'completed') {
            $this->syncOrderTablesStatus((int) $order['table_id'], $bookingId, 'cleaning');
        } elseif ($newStatus === 'cancelled') {
            $this->syncOrderTablesStatus((int) $order['table_id'], $bookingId, 'empty');
        }

        // Log history
        $hist = $this->db->prepare(
            'INSERT INTO order_status_histories (order_id, old_status, new_status, changed_by, note)
             VALUES (:order_id, :old_status, :new_status, :changed_by, :note)'
        );
        $hist->execute([
            'order_id' => $orderId,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'changed_by' => $changedBy,
            'note' => $note ?: 'Cập nhật trạng thái sang ' . self::ORDER_STATUSES[$newStatus],
        ]);

        try {
            $cStmt = $this->db->prepare(
                'SELECT o.booking_id, o.customer_name, b.user_id, t.code AS table_code
                 FROM orders o
                 INNER JOIN restaurant_tables t ON t.id = o.table_id
                 LEFT JOIN bookings b ON b.id = o.booking_id
                 WHERE o.id = :id'
            );
            $cStmt->execute(['id' => $orderId]);
            $orderInfo = $cStmt->fetch(PDO::FETCH_ASSOC);
            if ($orderInfo && !empty($orderInfo['user_id'])) {
                $notif = new Notification($this->db);
                $statusText = self::ORDER_STATUSES[$newStatus] ?? $newStatus;
                $notif->create(
                    (int) $orderInfo['user_id'],
                    'order_' . $newStatus,
                    'Cập nhật tiến độ đơn hàng #' . $orderId,
                    'Đơn gọi món tại bàn ' . $orderInfo['table_code'] . ' hiện đang ở trạng thái: ' . $statusText . '.',
                    ['order_id' => $orderId, 'status' => $newStatus, 'table' => $orderInfo['table_code']]
                );
            }
        } catch (\Throwable) {}

        return true;
    }

    public function checkinBooking(int $bookingId, int $staffUserId): int
    {
        $this->db->beginTransaction();
        try {
            $bStmt = $this->db->prepare(
                'SELECT * FROM bookings WHERE id = :id FOR UPDATE'
            );
            $bStmt->execute(['id' => $bookingId]);
            $booking = $bStmt->fetch(PDO::FETCH_ASSOC);

            if ($booking === false) {
                throw new DomainException('Không tìm thấy thông tin đặt bàn.');
            }

            if (!in_array($booking['status'], ['pending', 'confirmed'], true)) {
                throw new DomainException('Lượt đặt bàn này đã được xử lý (trạng thái: ' . $booking['status'] . ').');
            }

            if (empty($booking['table_id'])) {
                throw new DomainException('Lượt đặt bàn này chưa được xếp bàn cụ thể.');
            }

            $tableId = (int) $booking['table_id'];

            // Fetch table
            $tStmt = $this->db->prepare('SELECT * FROM restaurant_tables WHERE id = :id FOR UPDATE');
            $tStmt->execute(['id' => $tableId]);
            $table = $tStmt->fetch(PDO::FETCH_ASSOC);
            if ($table === false) {
                throw new DomainException('Bàn xếp cho khách không tồn tại.');
            }

            $roomId = (int) ($booking['room_id'] ?? 0);
            if ($roomId < 1) {
                $roomId = (int) ($table['room_id'] ?? 0);
            }
            $roomRow = false;
            if ($roomId > 0) {
                $roomStmt = $this->db->prepare('SELECT * FROM rooms WHERE id = :id LIMIT 1');
                $roomStmt->execute(['id' => $roomId]);
                $roomRow = $roomStmt->fetch(PDO::FETCH_ASSOC);
            }

            if ($roomRow !== false && array_key_exists('room_type', $roomRow)) {
                $roomType = (string) $roomRow['room_type'];
                $tableFee = Booking::resolveRoomFee($roomType, $roomRow['booking_fee'] ?? null);
            } else {
                $roomType = !empty($table['is_vip']) ? 'vip' : 'standard';
                $tableFee = $roomType === 'vip'
                    ? Booking::resolveTableFee($table['table_fee'] ?? 0, true)
                    : 0.0;
            }

            $snapshotStmt = $this->db->prepare(
                'SELECT COALESCE(SUM(table_fee_snapshot), 0)
                 FROM booking_tables
                 WHERE booking_id = :booking_id'
            );
            $snapshotStmt->execute(['booking_id' => $bookingId]);
            $snapshotFee = (float) $snapshotStmt->fetchColumn();
            if ($snapshotFee > 0) {
                $tableFee = $snapshotFee;
            }

            // Fetch pre-ordered dishes
            $dStmt = $this->db->prepare(
                'SELECT bd.*, d.name AS dish_name, d.price AS current_price, d.is_available
                 FROM booking_details bd
                 INNER JOIN dishes d ON d.id = bd.dish_id
                 WHERE bd.booking_id = :booking_id'
            );
            $dStmt->execute(['booking_id' => $bookingId]);
            $preorders = $dStmt->fetchAll(PDO::FETCH_ASSOC);

            // Calculate total
            $subtotal = 0.0;
            foreach ($preorders as $po) {
                $unitPrice = (float) $po['unit_price'];
                $subtotal += $unitPrice * (int) $po['quantity'];
            }
            $estimatedFeeTotal = Booking::feeTotalFromEstimate(
                (float) ($booking['estimated_total'] ?? 0),
                $subtotal
            );
            if ($estimatedFeeTotal !== null) {
                $tableFee = $estimatedFeeTotal;
            }

            $discount = 0.0;
            $billableSubtotal = $subtotal + $tableFee;

            $pricing = $this->getPricingRates();
            $serviceCharge = round($billableSubtotal * $pricing['service_charge_rate']);
            $tax = round($billableSubtotal * $pricing['tax_rate']);
            $grandTotal = $billableSubtotal + $serviceCharge + $tax;

            // Create Order
            $orderStmt = $this->db->prepare(
                'INSERT INTO orders (booking_id, table_id, created_by, customer_name, status, payment_status,
                                     total_amount, table_fee, discount, service_charge, tax, grand_total, notes)
                 VALUES (:booking_id, :table_id, :created_by, :customer_name, "confirmed", "unpaid",
                         :total_amount, :table_fee, :discount, :service_charge, :tax, :grand_total, :notes)'
            );
            $orderStmt->execute([
                'booking_id' => $bookingId,
                'table_id' => $tableId,
                'created_by' => $staffUserId,
                'customer_name' => $booking['customer_name'],
                'total_amount' => $subtotal,
                'table_fee' => $tableFee,
                'discount' => $discount,
                'service_charge' => $serviceCharge,
                'tax' => $tax,
                'grand_total' => $grandTotal,
                'notes' => 'Tiếp nhận từ Đặt bàn #' . $bookingId . ($booking['notes'] ? ': ' . $booking['notes'] : ''),
            ]);
            $orderId = (int) $this->db->lastInsertId();

            if ($preorders !== []) {
                $ticketNumber = 'KT-' . date('Ymd') . '-' . sprintf('%04d', $orderId);
                $ticketStmt = $this->db->prepare(
                    'INSERT INTO kitchen_tickets (order_id, ticket_number, status)
                     VALUES (:order_id, :ticket_number, "pending")'
                );
                $ticketStmt->execute([
                    'order_id' => $orderId,
                    'ticket_number' => $ticketNumber,
                ]);
                $ticketId = (int) $this->db->lastInsertId();

                $itemInsertStmt = $this->db->prepare(
                    'INSERT INTO order_items (order_id, dish_id, dish_name, quantity, unit_price, subtotal, note, status)
                     VALUES (:order_id, :dish_id, :dish_name, :quantity, :unit_price, :subtotal, :note, "confirmed")'
                );

                $kItemStmt = $this->db->prepare(
                    'INSERT INTO kitchen_ticket_items (ticket_id, order_item_id, status)
                     VALUES (:ticket_id, :order_item_id, "confirmed")'
                );

                foreach ($preorders as $po) {
                    $itemSubtotal = (float) $po['unit_price'] * (int) $po['quantity'];
                    $itemInsertStmt->execute([
                        'order_id' => $orderId,
                        'dish_id' => $po['dish_id'],
                        'dish_name' => $po['dish_name'],
                        'quantity' => $po['quantity'],
                        'unit_price' => $po['unit_price'],
                        'subtotal' => $itemSubtotal,
                        'note' => $po['note'],
                    ]);
                    $orderItemId = (int) $this->db->lastInsertId();

                    $kItemStmt->execute([
                        'ticket_id' => $ticketId,
                        'order_item_id' => $orderItemId,
                    ]);
                }
            }

            // Update booking status to seated
            $this->db->prepare('UPDATE bookings SET status = "seated", updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute(['id' => $bookingId]);

            // Log booking status history
            $this->db->prepare(
                'INSERT INTO booking_status_histories (booking_id, old_status, new_status, changed_by, note)
                 VALUES (:booking_id, :old_status, "seated", :changed_by, "Khách đến nhận bàn và tạo đơn phục vụ")'
            )->execute([
                'booking_id' => $bookingId,
                'old_status' => $booking['status'],
                'changed_by' => $staffUserId,
            ]);

            // Update all tables of booking/order to serving
            $this->syncOrderTablesStatus($tableId, $bookingId, 'serving');

            $this->db->commit();
            return $orderId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function validateAndPrepareItems(array $rawItems): array
    {
        $dishIds = [];
        foreach ($rawItems as $item) {
            $dishId = (int) ($item['dish_id'] ?? 0);
            if ($dishId > 0) {
                $dishIds[] = $dishId;
            }
        }

        if ($dishIds === []) {
            throw new DomainException('Danh sách món không hợp lệ.');
        }

        $placeholders = implode(',', array_fill(0, count($dishIds), '?'));
        $stmt = $this->db->prepare("SELECT id, name, price, is_available FROM dishes WHERE id IN ($placeholders)");
        $stmt->execute($dishIds);
        $dishes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $dishes[(int) $d['id']] = $d;
        }

        $prepared = [];
        foreach ($rawItems as $item) {
            $dishId = (int) ($item['dish_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);
            $note = isset($item['note']) && is_string($item['note']) ? trim($item['note']) : null;

            if ($qty <= 0) {
                continue;
            }

            if (!isset($dishes[$dishId])) {
                throw new DomainException("Món ăn với mã #$dishId không tồn tại.");
            }

            $dish = $dishes[$dishId];
            if (!$dish['is_available']) {
                throw new DomainException("Món '{$dish['name']}' hiện đã hết hàng, không thể đặt thêm.");
            }

            $unitPrice = (float) $dish['price'];
            $prepared[] = [
                'dish_id' => $dishId,
                'dish_name' => $dish['name'],
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'subtotal' => $unitPrice * $qty,
                'note' => $note,
            ];
        }

        if ($prepared === []) {
            throw new DomainException('Vui lòng chọn ít nhất một món ăn với số lượng hợp lệ.');
        }

        return $prepared;
    }

    private function recalculateOrderTotals(int $orderId): void
    {
        $stmt = $this->db->prepare(
            'SELECT SUM(subtotal) AS total FROM order_items WHERE order_id = :order_id AND status <> "cancelled"'
        );
        $stmt->execute(['order_id' => $orderId]);
        $foodSubtotal = (float) ($stmt->fetchColumn() ?: 0.0);

        // Chỉ voucher được nhân viên chọn tại hóa đơn mới được áp dụng.
        $ordStmt = $this->db->prepare(
            'SELECT o.table_fee, o.discount, o.voucher_code,
                    v.discount_type, v.discount_value, v.min_order_amount, v.max_discount_amount
             FROM orders o
             LEFT JOIN vouchers v ON v.id = o.voucher_id
             WHERE o.id = :id LIMIT 1'
        );
        $ordStmt->execute(['id' => $orderId]);
        $ordData = $ordStmt->fetch(PDO::FETCH_ASSOC);

        $tableFee = !empty($ordData['table_fee']) ? (float)$ordData['table_fee'] : 0.0;
        $discount = !empty($ordData['discount']) ? (float)$ordData['discount'] : 0.0;
        if (!empty($ordData['voucher_code']) && !empty($ordData['discount_type'])) {
            $discount = Voucher::calculateDiscount([
                'code' => $ordData['voucher_code'],
                'discount_type' => $ordData['discount_type'],
                'discount_value' => $ordData['discount_value'],
                'min_order_amount' => $ordData['min_order_amount'],
                'max_discount_amount' => $ordData['max_discount_amount'],
            ], $foodSubtotal);
        } else {
            $discount = 0.0;
        }

        // Tổng phụ thu + đồ ăn trước thuế & phí dịch vụ
        $billableSubtotal = max(0.0, ($foodSubtotal + $tableFee) - $discount);

        $pricing = $this->getPricingRates();
        $serviceCharge = round($billableSubtotal * $pricing['service_charge_rate']);
        $tax = round($billableSubtotal * $pricing['tax_rate']);
        $grandTotal = $billableSubtotal + $serviceCharge + $tax;

        $upd = $this->db->prepare(
            'UPDATE orders
             SET total_amount = :food_total,
                 discount = :discount,
                 service_charge = :service_charge,
                 tax = :tax,
                 grand_total = :grand_total,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $upd->execute([
            'food_total' => $foodSubtotal,
            'discount' => $discount,
            'service_charge' => $serviceCharge,
            'tax' => $tax,
            'grand_total' => $grandTotal,
            'id' => $orderId,
        ]);
    }

    private function getPricingRates(): array
    {
        try {
            $settingModel = new RestaurantSetting($this->db);
            return $settingModel->getPricingRates();
        } catch (\Throwable) {
            return [
                'vat_enabled' => true,
                'tax_rate' => self::TAX_RATE,
                'service_charge_enabled' => true,
                'service_charge_rate' => self::SERVICE_CHARGE_RATE,
            ];
        }
    }

    public function getOrdersByCustomer(int $userId, ?string $customerName = null, ?string $customerEmail = null, ?string $customerPhone = null): array
    {
        $conditions = ['b.user_id = :user_id'];
        $params = ['user_id' => $userId];

        if (!empty($customerName)) {
            $conditions[] = 'o.customer_name = :customer_name';
            $params['customer_name'] = $customerName;
        }

        if (!empty($customerEmail)) {
            $conditions[] = 'b.customer_email = :customer_email';
            $params['customer_email'] = $customerEmail;
        }

        if (!empty($customerPhone)) {
            $conditions[] = 'b.customer_phone = :customer_phone';
            $params['customer_phone'] = $customerPhone;
        }

        $sql = 'SELECT o.*, 
                       t.code AS table_code, t.name AS table_name, 
                       a.name AS area_name,
                       b.booking_date, b.booking_time, b.number_of_guests,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                       (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id AND oi.status = "served") AS served_count
                FROM orders o
                INNER JOIN restaurant_tables t ON t.id = o.table_id
                INNER JOIN dining_areas a ON a.id = t.area_id
                LEFT JOIN bookings b ON b.id = o.booking_id
                WHERE (' . implode(' OR ', $conditions) . ')
                ORDER BY o.id DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCustomerOrderDetails(int $orderId, int $userId, ?string $customerName = null, ?string $customerEmail = null, ?string $customerPhone = null): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.*, 
                    t.code AS table_code, t.name AS table_name, t.capacity AS table_capacity,
                    a.name AS area_name,
                    b.id AS booking_id, b.user_id AS booking_user_id, b.booking_date, b.booking_time, b.number_of_guests,
                    b.customer_phone, b.customer_email,
                    u.name AS staff_name
             FROM orders o
             INNER JOIN restaurant_tables t ON t.id = o.table_id
             INNER JOIN dining_areas a ON a.id = t.area_id
             LEFT JOIN bookings b ON b.id = o.booking_id
             LEFT JOIN users u ON u.id = o.created_by
             WHERE o.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($order === false) {
            return null;
        }

        $belongsToUser = (
            (!empty($order['booking_user_id']) && (int) $order['booking_user_id'] === $userId)
            || (!empty($customerName) && !empty($order['customer_name']) && $order['customer_name'] === $customerName)
            || (!empty($customerEmail) && !empty($order['customer_email']) && $order['customer_email'] === $customerEmail)
            || (!empty($customerPhone) && !empty($order['customer_phone']) && $order['customer_phone'] === $customerPhone)
        );

        if (!$belongsToUser) {
            return null;
        }

        $order['items'] = $this->getOrderItems($orderId);

        // Fetch invoice if exists
        $invStmt = $this->db->prepare(
            'SELECT * FROM invoices WHERE order_id = :order_id LIMIT 1'
        );
        $invStmt->execute(['order_id' => $orderId]);
        $order['invoice'] = $invStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Fetch status histories
        $histStmt = $this->db->prepare(
            'SELECT h.*, u.name AS changed_by_name
             FROM order_status_histories h
             LEFT JOIN users u ON u.id = h.changed_by
             WHERE h.order_id = :order_id
             ORDER BY h.id ASC'
        );
        $histStmt->execute(['order_id' => $orderId]);
        $order['histories'] = $histStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    public function getKitchenItems(?string $statusFilter = null): array
    {
        $sql = 'SELECT oi.id AS item_id, oi.order_id, oi.dish_id, oi.dish_name, oi.quantity, oi.unit_price, oi.subtotal, oi.note,
                       oi.status AS item_status, oi.created_at AS item_created_at, oi.updated_at AS item_updated_at,
                       o.table_id, o.customer_name, o.notes AS order_notes, o.status AS order_status, o.created_at AS order_created_at,
                       t.code AS table_code, t.name AS table_name, t.capacity AS table_capacity,
                       a.id AS area_id, a.name AS area_name,
                       d.image AS dish_image, c.name AS category_name,
                       COALESCE(kt.ticket_number, CONCAT("KT-", DATE_FORMAT(o.created_at, "%Y%m%d"), "-", LPAD(o.id, 4, "0"))) AS ticket_number,
                       kt.id AS ticket_id
                FROM order_items oi
                INNER JOIN orders o ON o.id = oi.order_id
                INNER JOIN restaurant_tables t ON t.id = o.table_id
                INNER JOIN dining_areas a ON a.id = t.area_id
                LEFT JOIN dishes d ON d.id = oi.dish_id
                LEFT JOIN categories c ON c.id = d.category_id
                LEFT JOIN kitchen_ticket_items kti ON kti.order_item_id = oi.id
                LEFT JOIN kitchen_tickets kt ON kt.id = kti.ticket_id
                WHERE o.status NOT IN ("completed", "cancelled")';

        $params = [];
        if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
            $sql .= ' AND oi.status = :status';
            $params['status'] = $statusFilter;
        } else {
            $sql .= ' AND oi.status IN ("pending", "confirmed", "preparing", "ready")';
        }

        $sql .= ' ORDER BY oi.id ASC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        foreach ($items as &$item) {
            $itemTime = !empty($item['item_created_at']) ? strtotime((string) $item['item_created_at']) : strtotime((string) $item['order_created_at']);
            $item['elapsed_minutes'] = max(0, (int) floor(($now - $itemTime) / 60));
            $item['is_urgent'] = ($item['elapsed_minutes'] >= 15 && in_array($item['item_status'], ['pending', 'confirmed', 'preparing'], true));
        }

        return $items;
    }

    public function getKitchenTickets(?string $statusFilter = null): array
    {
        $items = $this->getKitchenItems($statusFilter);
        $tickets = [];

        foreach ($items as $item) {
            $orderId = (int) $item['order_id'];
            if (!isset($tickets[$orderId])) {
                $tickets[$orderId] = [
                    'order_id' => $orderId,
                    'ticket_id' => $item['ticket_id'],
                    'ticket_number' => $item['ticket_number'],
                    'table_id' => (int) $item['table_id'],
                    'table_code' => $item['table_code'],
                    'table_name' => $item['table_name'],
                    'area_name' => $item['area_name'],
                    'customer_name' => $item['customer_name'] ?: 'Khách tại bàn',
                    'order_notes' => $item['order_notes'],
                    'order_status' => $item['order_status'],
                    'order_created_at' => $item['order_created_at'],
                    'elapsed_minutes' => $item['elapsed_minutes'],
                    'is_urgent' => false,
                    'items' => [],
                    'counts' => [
                        'pending' => 0,
                        'confirmed' => 0,
                        'preparing' => 0,
                        'ready' => 0,
                        'total' => 0,
                    ],
                ];
            }

            $tickets[$orderId]['items'][] = $item;
            $st = $item['item_status'];
            if (isset($tickets[$orderId]['counts'][$st])) {
                $tickets[$orderId]['counts'][$st]++;
            }
            $tickets[$orderId]['counts']['total']++;

            if ($item['is_urgent']) {
                $tickets[$orderId]['is_urgent'] = true;
            }
            if ($item['elapsed_minutes'] > $tickets[$orderId]['elapsed_minutes']) {
                $tickets[$orderId]['elapsed_minutes'] = $item['elapsed_minutes'];
            }
        }

        return array_values($tickets);
    }

    public function getKitchenSummary(): array
    {
        $items = $this->getKitchenItems();
        $summary = [];

        foreach ($items as $item) {
            $dishName = (string) $item['dish_name'];
            if (!isset($summary[$dishName])) {
                $summary[$dishName] = [
                    'dish_id' => (int) $item['dish_id'],
                    'dish_name' => $dishName,
                    'category_name' => $item['category_name'] ?? 'Món ăn',
                    'dish_image' => $item['dish_image'] ?? null,
                    'total_qty' => 0,
                    'pending_qty' => 0,
                    'confirmed_qty' => 0,
                    'preparing_qty' => 0,
                    'ready_qty' => 0,
                    'tables' => [],
                ];
            }

            $qty = (int) $item['quantity'];
            $summary[$dishName]['total_qty'] += $qty;
            $st = $item['item_status'];
            if ($st === 'pending') {
                $summary[$dishName]['pending_qty'] += $qty;
            } elseif ($st === 'confirmed') {
                $summary[$dishName]['confirmed_qty'] += $qty;
            } elseif ($st === 'preparing') {
                $summary[$dishName]['preparing_qty'] += $qty;
            } elseif ($st === 'ready') {
                $summary[$dishName]['ready_qty'] += $qty;
            }

            $tbl = $item['table_code'] . ' (x' . $qty . ')';
            if (!in_array($tbl, $summary[$dishName]['tables'], true)) {
                $summary[$dishName]['tables'][] = $tbl;
            }
        }

        usort($summary, static fn (array $a, array $b): int => $b['total_qty'] <=> $a['total_qty']);
        return array_values($summary);
    }

    public function getKitchenStats(): array
    {
        $stmt = $this->db->query(
            'SELECT oi.status, COUNT(*) AS cnt, SUM(oi.quantity) AS total_qty
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             WHERE o.status NOT IN ("completed", "cancelled")
             GROUP BY oi.status'
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stats = [
            'total_active' => 0,
            'pending_count' => 0,
            'confirmed_count' => 0,
            'preparing_count' => 0,
            'ready_count' => 0,
            'served_today_count' => 0,
            'urgent_count' => 0,
        ];

        foreach ($rows as $r) {
            $st = $r['status'];
            $qty = (int) $r['total_qty'];
            if ($st === 'pending') {
                $stats['pending_count'] += $qty;
                $stats['total_active'] += $qty;
            } elseif ($st === 'confirmed') {
                $stats['confirmed_count'] += $qty;
                $stats['total_active'] += $qty;
            } elseif ($st === 'preparing') {
                $stats['preparing_count'] += $qty;
                $stats['total_active'] += $qty;
            } elseif ($st === 'ready') {
                $stats['ready_count'] += $qty;
                $stats['total_active'] += $qty;
            }
        }

        // Served today
        $servedStmt = $this->db->query(
            'SELECT COALESCE(SUM(quantity), 0) FROM order_items
             WHERE status = "served" AND DATE(updated_at) = CURRENT_DATE'
        );
        $stats['served_today_count'] = (int) $servedStmt->fetchColumn();

        // Urgent items (over 15 minutes)
        $urgentStmt = $this->db->query(
            'SELECT COUNT(*) FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             WHERE o.status NOT IN ("completed", "cancelled")
               AND oi.status IN ("pending", "confirmed", "preparing")
               AND oi.created_at <= (NOW() - INTERVAL 15 MINUTE)'
        );
        $stats['urgent_count'] = (int) $urgentStmt->fetchColumn();

        return $stats;
    }

    public function advanceKitchenItemStatus(int $itemId, ?string $targetStatus = null, ?int $changedBy = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT oi.*, o.table_id, t.code AS table_code, t.name AS table_name,
                    b.user_id AS booking_user_id
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id
             INNER JOIN restaurant_tables t ON t.id = o.table_id
             LEFT JOIN bookings b ON b.id = o.booking_id
             WHERE oi.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($item === false) {
            return ['success' => false, 'error' => 'Món không tồn tại trong hệ thống.'];
        }

        $currentStatus = (string) $item['status'];
        if ($targetStatus === null || $targetStatus === '') {
            $nextMap = [
                'pending' => 'confirmed',
                'confirmed' => 'preparing',
                'preparing' => 'ready',
                'ready' => 'served',
            ];
            $targetStatus = $nextMap[$currentStatus] ?? 'ready';
        }

        $allowedKitchenTransitions = [
            'pending' => ['confirmed', 'preparing'],
            'confirmed' => ['preparing'],
            'preparing' => ['ready'],
        ];
        if (!in_array($targetStatus, $allowedKitchenTransitions[$currentStatus] ?? [], true)) {
            return ['success' => false, 'error' => 'Trạng thái món đã thay đổi hoặc không đúng bước xử lý.'];
        }

        $success = $this->updateOrderItemStatus($itemId, $targetStatus, $changedBy);
        if (!$success) {
            return ['success' => false, 'error' => 'Không thể cập nhật trạng thái món.'];
        }

        // Dispatch notifications if dish is ready or served
        try {
            $notif = new Notification($this->db);
            $dishName = (string) $item['dish_name'];
            $tableCode = (string) $item['table_code'];

            if ($targetStatus === 'ready') {
                // Notify staff/waiters
                $notif->create(
                    null,
                    'item_ready',
                    'Món ăn sẵn sàng: ' . $dishName,
                    'Món ' . $dishName . ' (Bàn ' . $tableCode . ') đã hoàn thành chế biến, sẵn sàng phục vụ.',
                    ['order_id' => (int) $item['order_id'], 'item_id' => $itemId, 'table_id' => (int) $item['table_id'], 'status' => 'ready']
                );

                // Notify customer if associated with account
                if (!empty($item['booking_user_id'])) {
                    $notif->create(
                        (int) $item['booking_user_id'],
                        'item_ready',
                        'Món ăn của bạn đã hoàn thành: ' . $dishName,
                        'Đầu bếp vừa hoàn tất món ' . $dishName . ' cho bàn của bạn. Nhân viên đang chuẩn bị mang ra bàn.',
                        ['order_id' => (int) $item['order_id'], 'item_id' => $itemId, 'status' => 'ready']
                    );
                }
            } elseif ($targetStatus === 'served') {
                if (!empty($item['booking_user_id'])) {
                    $notif->create(
                        (int) $item['booking_user_id'],
                        'item_served',
                        'Món ăn đã được phục vụ: ' . $dishName,
                        'Món ' . $dishName . ' đã lên bàn. Chúc bạn có một bữa ăn ngon miệng!',
                        ['order_id' => (int) $item['order_id'], 'item_id' => $itemId, 'status' => 'served']
                    );
                }
            }
        } catch (Throwable) {
            // Notification dispatch should not block status update
        }

        return [
            'success' => true,
            'item_id' => $itemId,
            'old_status' => $currentStatus,
            'new_status' => $targetStatus,
            'dish_name' => $item['dish_name'],
            'table_code' => $item['table_code'],
        ];
    }

    public function advanceKitchenTicketStatus(int $orderId, string $targetStatus, ?int $changedBy = null): array
    {
        if (!in_array($targetStatus, ['preparing', 'ready'], true)) {
            return ['success' => false, 'error' => 'Trạng thái phiếu bếp không hợp lệ.'];
        }
        $stmt = $this->db->prepare(
            'SELECT id, status FROM order_items
             WHERE order_id = :order_id AND status IN (' . ($targetStatus === 'preparing' ? '"pending", "confirmed"' : '"preparing"') . ')'
        );
        $stmt->execute(['order_id' => $orderId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updatedCount = 0;
        foreach ($items as $it) {
            $itemId = (int) $it['id'];
            $res = $this->advanceKitchenItemStatus($itemId, $targetStatus, $changedBy);
            if ($res['success']) {
                $updatedCount++;
            }
        }

        return [
            'success' => $updatedCount > 0,
            'order_id' => $orderId,
            'target_status' => $targetStatus,
            'updated_count' => $updatedCount,
        ];
    }

    private function syncOrderTablesStatus(int $primaryTableId, ?int $bookingId, string $status): void
    {
        $tableIds = [$primaryTableId];
        if ($bookingId !== null && $bookingId > 0) {
            $btStmt = $this->db->prepare('SELECT table_id FROM booking_tables WHERE booking_id = :bid');
            $btStmt->execute(['bid' => $bookingId]);
            foreach ($btStmt->fetchAll(PDO::FETCH_COLUMN) as $linkedTableId) {
                $tableIds[] = (int) $linkedTableId;
            }
        }
        $updStmt = $this->db->prepare(
            'UPDATE restaurant_tables SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        foreach (array_values(array_unique(array_filter($tableIds))) as $tid) {
            $updStmt->execute(['status' => $status, 'id' => $tid]);
        }
    }
}
