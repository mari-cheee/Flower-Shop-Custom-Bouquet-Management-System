<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/order_rules.php';
require_once __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$date = $_GET['date'] ?? '';
$date = is_string($date) ? $date : '';
$bounds = booking_date_bounds($pdo);
if (!booking_date_is_valid($date, $bounds)) {
    http_response_code(400);
    echo json_encode(['error' => 'Choose a date within the next 30 days.']);
    exit;
}

$statement = $pdo->prepare(
    "SELECT time_slot, COUNT(*) AS order_count
     FROM orders
     WHERE delivery_date = :delivery_date
       AND order_status <> 'cancelled'
     GROUP BY time_slot"
);
$statement->execute(['delivery_date' => $date]);
$bookedCounts = [
    'morning' => 0,
    'afternoon' => 0,
    'evening' => 0,
];
foreach ($statement->fetchAll() as $row) {
    if (isset($bookedCounts[$row['time_slot']])) {
        $bookedCounts[$row['time_slot']] = (int) $row['order_count'];
    }
}

$slots = [];
foreach ($bookedCounts as $slot => $bookedCount) {
    $slots[$slot] = [
        'available' => $bookedCount < ORDER_SLOT_CAPACITY,
        'remaining' => max(0, ORDER_SLOT_CAPACITY - $bookedCount),
    ];
}

echo json_encode(['date' => $date, 'slots' => $slots], JSON_THROW_ON_ERROR);
