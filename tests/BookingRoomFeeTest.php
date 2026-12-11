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

use App\Models\Booking;

$assertions = [
    Booking::resolveRoomFee('standard', 100000) === 0.0,
    Booking::resolveRoomFee('standard', 500000) === 0.0,
    Booking::resolveRoomFee('standard') === 0.0,
    Booking::resolveRoomFee('vip', 250000) === 250000.0,
    Booking::resolveRoomFee('vip', 375000) === 250000.0,
    Booking::resolveRoomFee('vip', 0) === 250000.0,
    Booking::resolveRoomFee('vip') === 250000.0,
    Booking::resolveTableFees([
        ['table_fee' => 125000, 'is_vip' => 0],
        ['table_fee' => 175000, 'is_vip' => 1],
    ]) === [0.0, 0.0],
    Booking::calculateDepositAmount('standard', 100000, 0) === 50000.0,
    Booking::calculateDepositAmount('standard', 100000, 200000) === 50000.0,
    Booking::calculateDepositAmount('standard', 100000, 500000) === 125000.0,
    Booking::calculateDepositAmount('vip', 250000, 0) === 62500.0,
    Booking::calculateDepositAmount('vip', 250000, 200000) === 112500.0,
    Booking::calculateDepositAmount('vip', 250000, 500000) === 187500.0,
    Booking::feeTotalFromEstimate(675000, 0) === 675000.0,
];

foreach ($assertions as $index => $passed) {
    if (!$passed) {
        throw new RuntimeException('Booking pricing assertion failed: ' . ($index + 1));
    }
}

$input = [
    'booking_date' => date('Y-m-d', strtotime('+1 day')),
    'booking_time' => '18:30',
    'number_of_guests' => 3,
    'room_id' => 2,
    'table_ids' => [20, 21],
    'customer_name' => 'Khách kiểm thử',
    'customer_phone' => '0900000000',
    'notes' => '',
    'dish_notes' => [],
];
$rooms = [];
foreach ([
    ['id' => 1, 'type' => 'standard', 'fee' => 100000],
    ['id' => 2, 'type' => 'vip', 'fee' => 250000],
] as $room) {
    $rooms[] = [
        'room_id' => $room['id'],
        'room_name' => 'Phòng ' . $room['id'],
        'room_code' => 'R' . $room['id'],
        'room_type' => $room['type'],
        'room_type_label' => $room['type'] === 'vip' ? 'Phòng VIP' : 'Phòng Thường',
        'booking_fee' => $room['fee'],
        'area_name' => 'Khu vực',
        'room_description' => '',
        'available_count' => 2,
        'total_tables' => 2,
        'available_capacity' => 8,
        'is_sufficient' => true,
        'min_capacity' => 4,
        'max_capacity' => 4,
        'tables' => [[
            'id' => $room['id'] * 10,
            'code' => 'T' . ($room['id'] * 10),
            'name' => 'Bàn ' . $room['id'],
            'capacity' => 4,
            'table_fee_resolved' => $room['type'] === 'vip' ? 125000 : 100000,
            'is_available' => true,
            'unavailable_reason' => '',
        ], [
            'id' => ($room['id'] * 10) + 1,
            'code' => 'T' . (($room['id'] * 10) + 1),
            'name' => 'Bàn ghép ' . $room['id'],
            'capacity' => 4,
            'table_fee_resolved' => $room['type'] === 'vip' ? 175000 : 100000,
            'is_available' => true,
            'unavailable_reason' => '',
        ]],
    ];
}

$data = [
    'rooms' => $rooms,
    'input' => $input,
    'items' => [[
        'dish' => ['id' => 99, 'name' => 'Món kiểm thử', 'price' => 100000],
        'quantity' => 1,
        'is_orderable' => true,
        'note' => '',
    ]],
    'errors' => [],
    'hasMissingCartItems' => false,
    'csrfToken' => 'test-token',
    'today' => date('Y-m-d'),
];

$render = static function (array $data) use ($root): string {
    extract($data, EXTR_SKIP);
    ob_start();
    require $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'Views' . DIRECTORY_SEPARATOR . 'booking' . DIRECTORY_SEPARATOR . 'new.php';
    return (string) ob_get_clean();
};
$html = $render($data);

if (!str_contains($html, 'data-room-fee="0"')) {
    throw new RuntimeException('Standard room booking fee must remain zero even when legacy fee data is present.');
}
if (!str_contains($html, 'data-room-fee="250000"') || !str_contains($html, '250.000')) {
    throw new RuntimeException('The 250,000 VND VIP booking fee is not displayed in the booking UI.');
}
if (str_contains($html, 'data-table-fee=') || str_contains($html, 'table_fee')) {
    throw new RuntimeException('Legacy table fee must not be exposed in the booking UI.');
}
if (!str_contains($html, 'id="summary-estimated-total">350.000') || !str_contains($html, 'id="summary-deposit-amount">87.500')) {
    throw new RuntimeException('The booking UI does not total the VIP room fee and preorder food correctly.');
}

$updatedFeeData = $data;
$updatedFeeData['rooms'][1]['booking_fee'] = 375000;
if (!str_contains($render($updatedFeeData), 'data-room-fee="250000"')) {
    throw new RuntimeException('The booking UI must enforce the fixed 250,000 VND VIP room fee.');
}

echo "Booking pricing tests passed.\n";
