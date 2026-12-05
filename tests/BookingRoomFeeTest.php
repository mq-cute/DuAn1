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
    Booking::resolveRoomFee('vip', 375000) === 375000.0,
    Booking::resolveRoomFee('vip', 0) === 0.0,
    Booking::resolveRoomFee('vip') === 250000.0,
];

foreach ($assertions as $index => $passed) {
    if (!$passed) {
        throw new RuntimeException('Room fee rule assertion failed: ' . ($index + 1));
    }
}

$input = [
    'booking_date' => date('Y-m-d', strtotime('+1 day')),
    'booking_time' => '18:30',
    'number_of_guests' => 2,
    'room_id' => 0,
    'table_ids' => [],
    'customer_name' => 'Khách kiểm thử',
    'customer_phone' => '0900000000',
    'notes' => '',
    'dish_notes' => [],
];
$rooms = [];
foreach ([
    ['id' => 1, 'type' => 'standard', 'fee' => 100000],
    ['id' => 2, 'type' => 'vip', 'fee' => 375000],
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
        'available_count' => 1,
        'total_tables' => 1,
        'available_capacity' => 4,
        'is_sufficient' => true,
        'min_capacity' => 4,
        'max_capacity' => 4,
        'tables' => [[
            'id' => $room['id'],
            'code' => 'T' . $room['id'],
            'name' => 'Bàn ' . $room['id'],
            'capacity' => 4,
            'is_available' => true,
            'unavailable_reason' => '',
        ]],
    ];
}

$data = [
    'rooms' => $rooms,
    'input' => $input,
    'items' => [],
    'errors' => [],
    'hasMissingCartItems' => false,
    'csrfToken' => 'test-token',
    'today' => date('Y-m-d'),
];

$render = static function () use ($root, $data): string {
    extract($data, EXTR_SKIP);
    ob_start();
    require $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'Views' . DIRECTORY_SEPARATOR . 'booking' . DIRECTORY_SEPARATOR . 'new.php';
    return (string) ob_get_clean();
};
$html = $render();

if (!str_contains($html, 'data-room-fee="0"') || !str_contains($html, 'Miễn phí')) {
    throw new RuntimeException('Standard room is not displayed as free in the booking UI.');
}
if (!str_contains($html, 'data-room-fee="375000"') || !str_contains($html, '375.000 ₫')) {
    throw new RuntimeException('Configured VIP room fee is not displayed in the booking UI.');
}

echo "Booking room fee tests passed.\n";
