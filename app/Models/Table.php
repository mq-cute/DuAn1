<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

final class Table extends BaseModel
{
    public const VALID_STATUSES = [
        'empty' => 'Trống',
        'reserved' => 'Đã đặt',
        'in_use' => 'Đang sử dụng',
        'serving' => 'Đang phục vụ',
        'awaiting_payment' => 'Chờ thanh toán',
        'cleaning' => 'Đang dọn dẹp',
        'locked' => 'Tạm khóa',
    ];

    public function findAreaById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM dining_areas WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function createArea(array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO dining_areas (name, description, sort_order, created_at, updated_at)
             VALUES (:name, :description, :sort_order, NOW(), NOW())'
        );
        $stmt->execute([
            'name' => trim((string)($data['name'] ?? '')),
            'description' => trim((string)($data['description'] ?? '')),
            'sort_order' => (int)($data['sort_order'] ?? 0),
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function updateArea(int $id, array $data): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE dining_areas
             SET name = :name, description = :description, sort_order = :sort_order, updated_at = NOW()
             WHERE id = :id'
        );

        return $stmt->execute([
            'name' => trim((string)($data['name'] ?? '')),
            'description' => trim((string)($data['description'] ?? '')),
            'sort_order' => (int)($data['sort_order'] ?? 0),
            'id' => $id,
        ]);
    }

    public function deleteArea(int $id): bool
    {
        // Kiểm tra xem khu vực có bàn trực thuộc không
        $checkStmt = $this->db->prepare('SELECT COUNT(*) FROM restaurant_tables WHERE area_id = :id');
        $checkStmt->execute(['id' => $id]);
        if ((int)$checkStmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = $this->db->prepare('DELETE FROM dining_areas WHERE id = :id');
        return $stmt->execute(['id' => $id]);
    }

    public function createTable(array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO restaurant_tables 
             (area_id, room_id, code, name, capacity, status, is_active, position_x, position_y, is_vip, table_fee, vip_privileges, description, created_at, updated_at)
             VALUES (:area_id, :room_id, :code, :name, :capacity, :status, :is_active, :position_x, :position_y, :is_vip, 0, :vip_privileges, :description, NOW(), NOW())'
        );
        $stmt->execute([
            'area_id' => (int)$data['area_id'],
            'room_id' => (int)($data['room_id'] ?? 0),
            'code' => strtoupper(trim((string)$data['code'])),
            'name' => trim((string)$data['name']),
            'capacity' => max(1, (int)$data['capacity']),
            'status' => in_array($data['status'] ?? '', array_keys(self::VALID_STATUSES), true) ? $data['status'] : 'empty',
            'is_active' => !empty($data['is_active']) ? 1 : 0,
            'position_x' => isset($data['position_x']) ? (int)$data['position_x'] : 50,
            'position_y' => isset($data['position_y']) ? (int)$data['position_y'] : 50,
            'is_vip' => !empty($data['is_vip']) ? 1 : 0,
            'vip_privileges' => trim((string)($data['vip_privileges'] ?? '')),
            'description' => trim((string)($data['description'] ?? '')),
        ]);

        return (int)$this->db->lastInsertId();
    }

    public function updateTable(int $id, array $data): bool
    {
        $status = in_array($data['status'] ?? '', array_keys(self::VALID_STATUSES), true)
            ? (string) $data['status']
            : 'empty';
        $stmt = $this->db->prepare(
            'UPDATE restaurant_tables
             SET area_id = :area_id,
                 room_id = :room_id,
                 code = :code,
                 name = :name,
                 capacity = :capacity,
                 status = :status,
                 is_active = :is_active,
                 position_x = :position_x,
                 position_y = :position_y,
                 is_vip = :is_vip,
                 table_fee = 0,
                 vip_privileges = :vip_privileges,
                 description = :description,
                 updated_at = NOW()
             WHERE id = :id
               AND (status <> "cleaning" OR :requested_status = "cleaning")'
        );

        return $stmt->execute([
            'area_id' => (int)$data['area_id'],
            'room_id' => (int)($data['room_id'] ?? 0),
            'code' => strtoupper(trim((string)$data['code'])),
            'name' => trim((string)$data['name']),
            'capacity' => max(1, (int)$data['capacity']),
            'status' => $status,
            'requested_status' => $status,
            'is_active' => !empty($data['is_active']) ? 1 : 0,
            'position_x' => isset($data['position_x']) ? (int)$data['position_x'] : 50,
            'position_y' => isset($data['position_y']) ? (int)$data['position_y'] : 50,
            'is_vip' => !empty($data['is_vip']) ? 1 : 0,
            'vip_privileges' => trim((string)($data['vip_privileges'] ?? '')),
            'description' => trim((string)($data['description'] ?? '')),
            'id' => $id,
        ]);
    }

    public function deleteTable(int $id): bool
    {
        // Kiểm tra xem bàn có đang phục vụ hoặc có đơn hàng active / booking không
        $orderStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM orders WHERE table_id = :id AND status NOT IN ('completed', 'cancelled')"
        );
        $orderStmt->execute(['id' => $id]);
        if ((int)$orderStmt->fetchColumn() > 0) {
            return false;
        }

        $bookingStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM bookings WHERE table_id = :id AND status IN ('pending', 'confirmed', 'seated')"
        );
        $bookingStmt->execute(['id' => $id]);
        if ((int)$bookingStmt->fetchColumn() > 0) {
            return false;
        }

        $stmt = $this->db->prepare('DELETE FROM restaurant_tables WHERE id = :id');
        return $stmt->execute(['id' => $id]);
    }

    public function updatePositions(array $positions): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE restaurant_tables SET position_x = :x, position_y = :y, updated_at = NOW() WHERE id = :id'
        );

        foreach ($positions as $pos) {
            if (isset($pos['id'], $pos['x'], $pos['y'])) {
                $stmt->execute([
                    'id' => (int)$pos['id'],
                    'x' => (int)$pos['x'],
                    'y' => (int)$pos['y'],
                ]);
            }
        }

        return true;
    }

    public function allAreas(): array
    {
        $stmt = $this->db->query(
            'SELECT id, name, description, sort_order, is_active
             FROM dining_areas
             ORDER BY sort_order ASC, name ASC'
        );

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function allRooms(?int $roomTypeId = null): array
    {
        $sql = 'SELECT r.*, a.name AS room_type_name
                FROM rooms r
                INNER JOIN dining_areas a ON a.id = r.room_type_id';
        $params = [];
        if ($roomTypeId !== null) {
            $sql .= ' WHERE r.room_type_id = :room_type_id';
            $params['room_type_id'] = $roomTypeId;
        }
        $sql .= ' ORDER BY r.sort_order ASC, r.name ASC';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createRoom(array $data): int
    {
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        $stmt = $this->db->prepare(
            'INSERT INTO rooms
                (room_type_id, code, name, description, room_type, booking_fee, is_active, sort_order, created_at, updated_at)
             VALUES
                (:room_type_id, :code, :name, :description, :room_type, :booking_fee, :is_active, :sort_order, NOW(), NOW())'
        );
        $stmt->execute([
            'room_type_id' => (int)$data['room_type_id'],
            'code' => $code,
            'name' => trim((string)$data['name']),
            'description' => trim((string)($data['description'] ?? '')),
            'room_type' => ($data['room_type'] ?? 'standard') === 'vip' ? 'vip' : 'standard',
            'booking_fee' => ($data['room_type'] ?? 'standard') === 'vip' ? max(0, (float)($data['booking_fee'] ?? 250000)) : 0,
            'is_active' => !empty($data['is_active']) ? 1 : 0,
            'sort_order' => (int)($data['sort_order'] ?? 0),
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function updateRoom(int $id, array $data): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE rooms
             SET room_type_id = :room_type_id,
                 code = :code,
                 name = :name,
                 description = :description,
                 room_type = :room_type,
                 booking_fee = CASE
                     WHEN :fee_room_type = :vip_room_type THEN COALESCE(:booking_fee, booking_fee)
                     ELSE 0
                 END,
                 is_active = :is_active,
                 sort_order = :sort_order,
                 updated_at = NOW()
             WHERE id = :id'
        );
        return $stmt->execute([
            'room_type_id' => (int)$data['room_type_id'],
            'code' => strtoupper(trim((string)$data['code'])),
            'name' => trim((string)$data['name']),
            'description' => trim((string)($data['description'] ?? '')),
            'room_type' => ($data['room_type'] ?? 'standard') === 'vip' ? 'vip' : 'standard',
            'fee_room_type' => ($data['room_type'] ?? 'standard') === 'vip' ? 'vip' : 'standard',
            'vip_room_type' => 'vip',
            'booking_fee' => isset($data['booking_fee']) ? max(0, (float)$data['booking_fee']) : null,
            'is_active' => !empty($data['is_active']) ? 1 : 0,
            'sort_order' => (int)($data['sort_order'] ?? 0),
            'id' => $id,
        ]);
    }

    public function allWithAreas(?int $areaId = null, ?string $status = null): array
    {
        $conditions = [];
        $params = [];

        if ($areaId !== null) {
            $conditions[] = 't.area_id = :area_id';
            $params['area_id'] = $areaId;
        }

        if ($status !== null && $status !== '') {
            $conditions[] = 't.status = :status';
            $params['status'] = $status;
        }

        $sql = 'SELECT t.*, a.name AS area_name, a.sort_order AS area_sort,
                       r.code AS room_code, r.name AS room_name
                FROM restaurant_tables t
                INNER JOIN dining_areas a ON a.id = t.area_id
                LEFT JOIN rooms r ON r.id = t.room_id'
            . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY a.sort_order ASC, t.code ASC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT t.*, a.name AS area_name,
                    r.name AS room_name, r.code AS room_code,
                    r.room_type, r.booking_fee
             FROM restaurant_tables t
             INNER JOIN dining_areas a ON a.id = t.area_id
             LEFT JOIN rooms r ON r.id = t.room_id
             WHERE t.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findByCode(string $code): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT t.*, a.name AS area_name
             FROM restaurant_tables t
             INNER JOIN dining_areas a ON a.id = t.area_id
             WHERE t.code = :code
             LIMIT 1'
        );
        $stmt->execute(['code' => $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Return the live booking/order context for one table, following booking_tables. */
    public function adminDetails(int $tableId): ?array
    {
        $table = $this->findById($tableId);
        if ($table === null) {
            return null;
        }
        $table['table_fee'] = 0.0;
        $table['booking_fee'] = strtolower((string) ($table['room_type'] ?? 'standard')) === 'vip'
            ? max(0.0, (float) ($table['booking_fee'] ?? 250000))
            : 0.0;

        $bookingStmt = $this->db->prepare(
            "SELECT b.id, b.user_id, b.customer_name, b.customer_phone, b.customer_email,
                    b.booking_date, b.booking_time, b.number_of_guests, b.status,
                    b.created_at, b.actual_arrival_at, b.room_id, r.name AS booking_room_name,
                    (SELECT u.name FROM booking_status_histories h
                     LEFT JOIN users u ON u.id = h.changed_by
                     WHERE h.booking_id = b.id AND h.new_status = 'seated'
                     ORDER BY h.created_at DESC, h.id DESC LIMIT 1) AS staff_name
             FROM bookings b
             LEFT JOIN booking_tables bt ON bt.booking_id = b.id
             LEFT JOIN rooms r ON r.id = b.room_id
             WHERE (b.table_id = :primary_table OR bt.table_id = :linked_table)
               AND b.status IN ('pending', 'confirmed', 'seated', 'waiting_pending')
               AND (b.booking_date >= CURRENT_DATE OR b.status = 'seated')
             ORDER BY CASE b.status WHEN 'seated' THEN 0 WHEN 'confirmed' THEN 1 ELSE 2 END,
                      b.booking_date, b.booking_time, b.id DESC
             LIMIT 1"
        );
        $bookingStmt->execute(['primary_table' => $tableId, 'linked_table' => $tableId]);
        $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($booking !== null) {
            $booking['id'] = (int)$booking['id'];
            $booking['tables'] = $this->tablesForBooking($booking['id']);
        }

        $orderStmt = $this->db->prepare(
            "SELECT o.id, o.booking_id, o.customer_name, o.status, o.payment_status,
                    o.grand_total, o.created_at, o.created_by,
                    u.name AS staff_name, i.id AS invoice_id, i.invoice_number,
                    i.status AS invoice_status, i.total AS invoice_total, i.issued_at
             FROM orders o
             LEFT JOIN booking_tables bt ON bt.booking_id = o.booking_id AND bt.table_id = :linked_table
             LEFT JOIN users u ON u.id = o.created_by
             LEFT JOIN invoices i ON i.order_id = o.id
             WHERE (o.table_id = :primary_table OR bt.table_id IS NOT NULL)
               AND o.status NOT IN ('completed', 'cancelled')
             ORDER BY o.id DESC LIMIT 1"
        );
        $orderStmt->execute(['primary_table' => $tableId, 'linked_table' => $tableId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($order !== null) {
            $order['id'] = (int)$order['id'];
            $order['booking_id'] = $order['booking_id'] === null ? null : (int)$order['booking_id'];
            $order['tables'] = $order['booking_id'] === null ? [] : $this->tablesForBooking($order['booking_id']);
        }

        return ['table' => $table, 'booking' => $booking, 'order' => $order];
    }

    private function tablesForBooking(int $bookingId): array
    {
        $stmt = $this->db->prepare(
            'SELECT t.id, t.code, t.name, t.status, a.name AS area_name
             FROM booking_tables bt
             INNER JOIN restaurant_tables t ON t.id = bt.table_id
             LEFT JOIN dining_areas a ON a.id = t.area_id
             WHERE bt.booking_id = :booking_id
             ORDER BY t.code'
        );
        $stmt->execute(['booking_id' => $bookingId]);
        $tables = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Preserve compatibility with bookings created before booking_tables existed.
        if ($tables === []) {
            $stmt = $this->db->prepare(
                'SELECT t.id, t.code, t.name, t.status, a.name AS area_name
                 FROM bookings b
                 INNER JOIN restaurant_tables t ON t.id = b.table_id
                 LEFT JOIN dining_areas a ON a.id = t.area_id WHERE b.id = :booking_id'
            );
            $stmt->execute(['booking_id' => $bookingId]);
            $tables = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $this->db->prepare(
                'SELECT t.id, t.code, t.name, t.status, a.name AS area_name
                 FROM bookings b
                 INNER JOIN restaurant_tables t ON t.id = b.table_id
                 LEFT JOIN dining_areas a ON a.id = t.area_id WHERE b.id = :booking_id'
            );
            $stmt->execute(['booking_id' => $bookingId]);
            $primaryTable = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($primaryTable !== false) {
                $knownIds = array_map(static fn(array $table): int => (int)$table['id'], $tables);
                if (!in_array((int)$primaryTable['id'], $knownIds, true)) {
                    $tables[] = $primaryTable;
                    usort($tables, static fn(array $left, array $right): int => strcmp((string)$left['code'], (string)$right['code']));
                }
            }
        }

        return $tables;
    }

    public function updateStatus(int $tableId, string $status): bool
    {
        if (!array_key_exists($status, self::VALID_STATUSES)) {
            return false;
        }

        if ($status === 'empty') {
            $this->db->beginTransaction();
            try {
                $lock = $this->db->prepare('SELECT status FROM restaurant_tables WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $tableId]);
                $currentStatus = $lock->fetchColumn();
                if ($currentStatus === false || $currentStatus === 'cleaning') {
                    $this->db->rollBack();
                    return false;
                }
                if ($this->hasLiveTableUsage($tableId)) {
                    $this->db->rollBack();
                    return false;
                }
                $release = $this->db->prepare(
                    "UPDATE restaurant_tables SET status = 'empty', updated_at = CURRENT_TIMESTAMP WHERE id = :id"
                );
                $release->execute(['id' => $tableId]);
                $this->db->commit();
                return true;
            } catch (\Throwable $exception) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $exception;
            }
        }

        $stmt = $this->db->prepare(
            'UPDATE restaurant_tables
             SET status = :status, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id
               AND (status <> "cleaning" OR :requested_status = "cleaning")'
        );

        $executed = $stmt->execute([
            'status' => $status,
            'id' => $tableId,
            'requested_status' => $status,
        ]);
        if (!$executed) {
            return false;
        }
        if ($stmt->rowCount() === 1) {
            return true;
        }

        $current = $this->db->prepare('SELECT status FROM restaurant_tables WHERE id = :id');
        $current->execute(['id' => $tableId]);
        return $current->fetchColumn() === $status;
    }

    public function completeCleaning(int $tableId): bool
    {
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare(
                'SELECT id, status FROM restaurant_tables WHERE id = :id FOR UPDATE'
            );
            $lock->execute(['id' => $tableId]);
            $table = $lock->fetch(PDO::FETCH_ASSOC);
            if ($table === false || $table['status'] !== 'cleaning') {
                $this->db->rollBack();
                return false;
            }

            if ($this->cleaningCompletionBlockReason($tableId) !== null) {
                $this->db->rollBack();
                return false;
            }

            $release = $this->db->prepare(
                "UPDATE restaurant_tables SET status = 'empty', updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'cleaning'"
            );
            $release->execute(['id' => $tableId]);
            $updated = $release->rowCount() === 1;
            $this->db->commit();
            return $updated;
        } catch (\Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function cleaningCompletionBlockReason(int $tableId): ?string
    {
        $status = $this->db->prepare('SELECT status FROM restaurant_tables WHERE id = :id');
        $status->execute(['id' => $tableId]);
        if ($status->fetchColumn() !== 'cleaning') {
            return 'table_not_cleaning';
        }

        return $this->hasLiveTableUsage($tableId) ? 'table_has_active_usage' : null;
    }

    private function hasLiveTableUsage(int $tableId): bool
    {
        $activeBooking = $this->db->prepare(
            "SELECT 1 FROM bookings b
             WHERE b.status = 'seated'
               AND (
                   EXISTS (SELECT 1 FROM booking_tables bt
                           WHERE bt.booking_id = b.id AND bt.table_id = :linked_table)
                   OR (b.table_id = :primary_table AND NOT EXISTS (
                       SELECT 1 FROM booking_tables current_bt WHERE current_bt.booking_id = b.id
                   ))
               )
             LIMIT 1"
        );
        $activeBooking->execute(['primary_table' => $tableId, 'linked_table' => $tableId]);
        if ($activeBooking->fetchColumn() !== false) {
            return true;
        }

        $activeOrder = $this->db->prepare(
            "SELECT 1 FROM orders o
             WHERE o.status NOT IN ('completed', 'cancelled')
               AND (
                   (o.booking_id IS NULL AND o.table_id = :unbooked_table)
                   OR EXISTS (SELECT 1 FROM booking_tables bt
                              WHERE bt.booking_id = o.booking_id AND bt.table_id = :linked_table)
                   OR (o.booking_id IS NOT NULL AND o.table_id = :legacy_table
                       AND EXISTS (SELECT 1 FROM bookings current_booking
                                   WHERE current_booking.id = o.booking_id
                                     AND current_booking.table_id = o.table_id)
                       AND NOT EXISTS (
                           SELECT 1 FROM booking_tables current_bt WHERE current_bt.booking_id = o.booking_id
                       ))
               )
             LIMIT 1"
        );
        $activeOrder->execute([
            'unbooked_table' => $tableId,
            'linked_table' => $tableId,
            'legacy_table' => $tableId,
        ]);
        return $activeOrder->fetchColumn() !== false;
    }

    public function getFloorPlanData(?int $areaId = null): array
    {
        $areas = $this->allAreas();
        $tables = $this->allWithAreas($areaId);

        // Fetch active order information for non-empty tables
        $activeOrdersStmt = $this->db->query(
            "SELECT o.id AS order_id, o.booking_id, o.table_id, o.customer_name, o.grand_total, o.created_at, o.status AS order_status,
                    bt.table_id AS linked_table_id
             FROM orders o
             LEFT JOIN booking_tables bt ON bt.booking_id = o.booking_id
             WHERE o.status NOT IN ('completed', 'cancelled')
               AND o.payment_status IN ('unpaid', 'pending_verification')
             ORDER BY o.id DESC, bt.table_id ASC"
        );
        $activeOrders = [];
        foreach ($activeOrdersStmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
            $tableIds = [(int)$order['table_id']];
            if (!empty($order['linked_table_id'])) {
                $tableIds[] = (int)$order['linked_table_id'];
            }
            foreach (array_unique($tableIds) as $tId) {
                if (!isset($activeOrders[$tId])) {
                    $activeOrders[$tId] = $order;
                }
            }
        }

        $tablesByArea = [];
        foreach ($areas as $area) {
            $tablesByArea[$area['id']] = [
                'area' => $area,
                'tables' => [],
            ];
        }

        foreach ($tables as $table) {
            $tId = (int) $table['id'];
            $aId = (int) $table['area_id'];
            $table['active_order'] = $activeOrders[$tId] ?? null;

            if (isset($tablesByArea[$aId])) {
                $tablesByArea[$aId]['tables'][] = $table;
            }
        }

        return [
            'areas' => $areas,
            'tablesByArea' => $tablesByArea,
            'totalTables' => count($tables),
            'counts' => $this->getStatusCounts(),
        ];
    }

    public function getStatusCounts(): array
    {
        $stmt = $this->db->query(
            'SELECT status, COUNT(*) AS count
             FROM restaurant_tables
             GROUP BY status'
        );
        $counts = array_fill_keys(array_keys(self::VALID_STATUSES), 0);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[$row['status']] = (int) $row['count'];
        }

        return $counts;
    }

    public function getActiveTablesForPos(?int $areaId = null, ?string $statusFilter = null): array
    {
        $conditions = [];
        $params = [];

        if ($areaId !== null) {
            $conditions[] = 't.area_id = :area_id';
            $params['area_id'] = $areaId;
        }

        if ($statusFilter !== null && $statusFilter !== '') {
            $conditions[] = 't.status = :status';
            $params['status'] = $statusFilter;
        }

        $sql = 'SELECT t.id, t.code, t.name, t.capacity, t.status, a.name AS area_name,
                       o.id AS active_order_id, o.customer_name, o.grand_total, o.created_at AS order_created_at,
                       o.status AS order_status, o.payment_status
                FROM restaurant_tables t
                INNER JOIN dining_areas a ON a.id = t.area_id
                LEFT JOIN orders o ON (o.table_id = t.id OR EXISTS (
                    SELECT 1 FROM booking_tables bt WHERE bt.booking_id = o.booking_id AND bt.table_id = t.id
                )) AND o.status NOT IN ("completed", "cancelled") AND o.payment_status IN ("unpaid", "pending_verification")'
            . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY CASE 
                    WHEN t.status IN ("serving", "in_use", "awaiting_payment") THEN 1
                    WHEN t.status = "reserved" THEN 2
                    WHEN t.status = "cleaning" THEN 3
                    ELSE 4
                END ASC, a.sort_order ASC, t.code ASC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $tables = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Enrich tables that have active orders with item progress
        foreach ($tables as &$tbl) {
            if (!empty($tbl['active_order_id'])) {
                $orderId = (int) $tbl['active_order_id'];
                $itemStmt = $this->db->prepare(
                    'SELECT id, dish_name, quantity, status, note
                     FROM order_items
                     WHERE order_id = :order_id'
                );
                $itemStmt->execute(['order_id' => $orderId]);
                $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
                $tbl['items'] = $items;

                $servedCount = 0;
                $totalCount = count($items);
                foreach ($items as $item) {
                    if ($item['status'] === 'served') {
                        $servedCount++;
                    }
                }
                $tbl['progress_served'] = $servedCount;
                $tbl['progress_total'] = $totalCount;

                // Duration in minutes
                $createdTimestamp = strtotime((string) $tbl['order_created_at']);
                $tbl['minutes_seated'] = max(1, (int) round((time() - $createdTimestamp) / 60));
            } else {
                $tbl['items'] = [];
                $tbl['progress_served'] = 0;
                $tbl['progress_total'] = 0;
                $tbl['minutes_seated'] = 0;
            }
        }
        unset($tbl);

        return $tables;
    }
}
