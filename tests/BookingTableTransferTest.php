<?php

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once $root . '/app/Core/Environment.php';
\App\Core\Environment::load($root . '/.env');
require_once $root . '/app/Core/Database.php';

$db = \App\Core\Database::connection();
$tables = [];
$bookingId = 0;
$orderId = 0;
$tableModel = new \App\Models\Table($db);

// Recover only fixtures carrying this test's unique customer and history reason.
$staleFixtures = $db->prepare(
    'SELECT DISTINCT b.id, h.old_table_ids, h.new_table_ids
     FROM bookings b
     INNER JOIN booking_table_histories h ON h.booking_id = b.id
     WHERE b.customer_name = :customer_name AND b.customer_phone = :phone
       AND h.reason = :reason'
);
$staleFixtures->execute([
    'customer_name' => 'Isolated table transfer test',
    'phone' => '0000000000',
    'reason' => 'Automated isolated transfer test',
]);
foreach ($staleFixtures->fetchAll(PDO::FETCH_ASSOC) as $stale) {
    $staleBookingId = (int) $stale['id'];
    $staleTableIds = array_values(array_unique(array_map('intval', array_merge(
        json_decode((string) $stale['old_table_ids'], true) ?: [],
        json_decode((string) $stale['new_table_ids'], true) ?: []
    ))));
    $staleOrders = $db->prepare('SELECT id FROM orders WHERE booking_id = :booking_id');
    $staleOrders->execute(['booking_id' => $staleBookingId]);
    $staleOrderIds = array_map('intval', $staleOrders->fetchAll(PDO::FETCH_COLUMN));
    if ($staleOrderIds !== []) {
        $orderPlaceholders = implode(',', array_fill(0, count($staleOrderIds), '?'));
        $db->prepare('DELETE FROM order_items WHERE order_id IN (' . $orderPlaceholders . ')')->execute($staleOrderIds);
        $db->prepare('DELETE FROM orders WHERE id IN (' . $orderPlaceholders . ')')->execute($staleOrderIds);
    }
    $db->prepare('DELETE FROM bookings WHERE id = :id')->execute(['id' => $staleBookingId]);
    foreach ($staleTableIds as $staleTableId) {
        $db->prepare('DELETE FROM restaurant_tables WHERE id = :id AND name LIKE "Transfer test %"')
            ->execute(['id' => $staleTableId]);
    }
}

try {
    $room = $db->query(
        'SELECT id, room_type_id FROM rooms WHERE is_active = 1 ORDER BY id LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if ($room === false) {
        throw new RuntimeException('No active room is available for the isolated transfer test.');
    }
    $userId = (int) $db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    if ($userId < 1) {
        throw new RuntimeException('No user is available to attribute the transfer history.');
    }

    $suffix = strtoupper(bin2hex(random_bytes(3)));
    $insertTable = $db->prepare(
        'INSERT INTO restaurant_tables (area_id, room_id, code, name, capacity, status, is_active)
         VALUES (:area_id, :room_id, :code, :name, 4, :status, 1)'
    );
    foreach ([['OLD1', 'serving'], ['OLD2', 'serving'], ['NEW1', 'empty'], ['NEW2', 'empty']] as [$label, $status]) {
        $code = 'XT' . $suffix . $label;
        $insertTable->execute([
            'area_id' => (int) $room['room_type_id'],
            'room_id' => (int) $room['id'],
            'code' => $code,
            'name' => 'Transfer test ' . $label,
            'status' => $status,
        ]);
        $tables[$label] = (int) $db->lastInsertId();
    }

    $insertBooking = $db->prepare(
        'INSERT INTO bookings
            (customer_name, customer_phone, booking_date, booking_time, number_of_guests,
             area_id, room_id, table_id, status)
         VALUES (:name, :phone, CURRENT_DATE, CURRENT_TIME, 4, :area_id, :room_id, :table_id, "seated")'
    );
    $insertBooking->execute([
        'name' => 'Isolated table transfer test',
        'phone' => '0000000000',
        'area_id' => (int) $room['room_type_id'],
        'room_id' => (int) $room['id'],
        'table_id' => $tables['OLD1'],
    ]);
    $bookingId = (int) $db->lastInsertId();

    $linkTable = $db->prepare(
        'INSERT INTO booking_tables (booking_id, table_id, table_fee_snapshot)
         VALUES (:booking_id, :table_id, 0)'
    );
    foreach ([$tables['OLD1'], $tables['OLD2']] as $tableId) {
        $linkTable->execute(['booking_id' => $bookingId, 'table_id' => $tableId]);
    }

    $insertOrder = $db->prepare(
        'INSERT INTO orders (booking_id, table_id, customer_name, status, payment_status)
         VALUES (:booking_id, :table_id, :customer_name, "confirmed", "unpaid")'
    );
    $insertOrder->execute([
        'booking_id' => $bookingId,
        'table_id' => $tables['OLD1'],
        'customer_name' => 'Isolated table transfer test',
    ]);
    $orderId = (int) $db->lastInsertId();

    $dish = $db->query('SELECT id, name, price FROM dishes ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($dish !== false) {
        $db->prepare(
            'INSERT INTO order_items (order_id, dish_id, dish_name, quantity, unit_price, subtotal, status)
             VALUES (:order_id, :dish_id, :dish_name, 2, :unit_price, :subtotal, "preparing")'
        )->execute([
            'order_id' => $orderId,
            'dish_id' => (int) $dish['id'],
            'dish_name' => (string) $dish['name'],
            'unit_price' => (float) $dish['price'],
            'subtotal' => (float) $dish['price'] * 2,
        ]);
    }

    $result = (new \App\Models\Booking($db))->replaceBookingTables(
        $bookingId,
        [$tables['NEW1'], $tables['NEW2']],
        (int) $room['id'],
        $userId,
        'Automated isolated transfer test'
    );
    if ($result['old_table_ids'] !== [$tables['OLD1'], $tables['OLD2']]) {
        throw new RuntimeException('Transfer did not return the original table set.');
    }

    foreach (['OLD1', 'OLD2'] as $label) {
        if ($tableModel->findById($tables[$label])['status'] !== 'cleaning') {
            throw new RuntimeException($label . ' was not moved to cleaning.');
        }
    }
    foreach (['NEW1', 'NEW2'] as $label) {
        if ($tableModel->findById($tables[$label])['status'] !== 'serving') {
            throw new RuntimeException($label . ' was not moved to serving.');
        }
    }

    $db->prepare('UPDATE restaurant_tables SET status = "in_use" WHERE id IN (?, ?)')
        ->execute([$tables['NEW1'], $tables['NEW2']]);
    $checkinResult = (new \App\Models\Booking($db))->checkinAndOpenTable($bookingId, $userId);
    if ($checkinResult['order_id'] !== $orderId) {
        throw new RuntimeException('Confirming the seated booking created a duplicate POS order.');
    }
    foreach (['NEW1', 'NEW2'] as $label) {
        if ($tableModel->findById($tables[$label])['status'] !== 'serving') {
            throw new RuntimeException($label . ' was not synchronized to serving on POS check-in.');
        }
    }

    $order = $db->prepare('SELECT table_id, booking_id FROM orders WHERE id = :id');
    $order->execute(['id' => $orderId]);
    $orderRow = $order->fetch(PDO::FETCH_ASSOC);
    if ((int) $orderRow['table_id'] !== $tables['NEW1'] || (int) $orderRow['booking_id'] !== $bookingId) {
        throw new RuntimeException('The live POS order was not linked to the new table and same booking.');
    }
    $posOrder = (new \App\Models\Order($db))->getActiveOrderByTableId($tables['NEW2']);
    if ($posOrder === null || (int) $posOrder['id'] !== $orderId) {
        throw new RuntimeException('POS did not resolve the active order through the new multi-table booking link.');
    }
    $oldTableDetails = $tableModel->adminDetails($tables['OLD1']);
    $newTableDetails = $tableModel->adminDetails($tables['NEW2']);
    if (($oldTableDetails['booking'] ?? null) !== null || ($oldTableDetails['order'] ?? null) !== null
        || (int) ($newTableDetails['booking']['id'] ?? 0) !== $bookingId
        || (int) ($newTableDetails['order']['id'] ?? 0) !== $orderId) {
        throw new RuntimeException('Admin table detail did not reflect the post-transfer booking/order state.');
    }
    if ($dish !== false) {
        $item = $db->prepare('SELECT order_id, quantity, status FROM order_items WHERE order_id = :order_id');
        $item->execute(['order_id' => $orderId]);
        $itemRow = $item->fetch(PDO::FETCH_ASSOC);
        if ($itemRow === false || (int) $itemRow['order_id'] !== $orderId
            || (int) $itemRow['quantity'] !== 2 || $itemRow['status'] !== 'preparing') {
            throw new RuntimeException('The transfer changed or lost the in-progress order item.');
        }
    }

    $bookingTables = $db->prepare(
        'SELECT table_id FROM booking_tables WHERE booking_id = :booking_id ORDER BY table_id'
    );
    $bookingTables->execute(['booking_id' => $bookingId]);
    $actualNewTables = array_map('intval', $bookingTables->fetchAll(PDO::FETCH_COLUMN));
    $expectedNewTables = [$tables['NEW1'], $tables['NEW2']];
    sort($expectedNewTables, SORT_NUMERIC);
    if ($actualNewTables !== $expectedNewTables) {
        throw new RuntimeException('Booking table links do not match the new table set.');
    }

    $history = $db->prepare(
        'SELECT old_table_ids, new_table_ids FROM booking_table_histories
         WHERE booking_id = :booking_id ORDER BY id DESC LIMIT 1'
    );
    $history->execute(['booking_id' => $bookingId]);
    $historyRow = $history->fetch(PDO::FETCH_ASSOC);
    if ($historyRow === false
        || json_decode($historyRow['old_table_ids'], true) !== [$tables['OLD1'], $tables['OLD2']]
        || json_decode($historyRow['new_table_ids'], true) !== [$tables['NEW1'], $tables['NEW2']]) {
        throw new RuntimeException('Transfer history did not preserve old and new table IDs.');
    }

    if ($tableModel->updateStatus($tables['OLD1'], 'empty')) {
        throw new RuntimeException('A cleaning table was allowed to bypass cleaning confirmation.');
    }
    if (!$tableModel->completeCleaning($tables['OLD1'])
        || $tableModel->findById($tables['OLD1'])['status'] !== 'empty'
        || $tableModel->findById($tables['OLD2'])['status'] !== 'cleaning') {
        throw new RuntimeException('Cleaning confirmation affected the wrong table or failed.');
    }

    try {
        (new \App\Models\Booking($db))->replaceBookingTables(
            $bookingId,
            [$tables['OLD2']],
            (int) $room['id'],
            $userId,
            'Expected busy-table failure'
        );
        throw new RuntimeException('A cleaning destination was incorrectly accepted.');
    } catch (DomainException $exception) {
        if ($exception->getMessage() !== 'table_busy') {
            throw $exception;
        }
    }

    $bookingTables->execute(['booking_id' => $bookingId]);
    if (array_map('intval', $bookingTables->fetchAll(PDO::FETCH_COLUMN)) !== $actualNewTables) {
        throw new RuntimeException('Failed transfer changed the current booking links.');
    }

    echo "Booking table transfer integration test passed.\n";
} finally {
    if ($orderId > 0) {
        $db->prepare('DELETE FROM order_items WHERE order_id = :id')->execute(['id' => $orderId]);
        $db->prepare('DELETE FROM orders WHERE id = :id')->execute(['id' => $orderId]);
    }
    if ($bookingId > 0) {
        $db->prepare('DELETE FROM bookings WHERE id = :id')->execute(['id' => $bookingId]);
    }
    foreach ($tables as $tableId) {
        $db->prepare('DELETE FROM restaurant_tables WHERE id = :id')->execute(['id' => $tableId]);
    }
}
