<?php
declare(strict_types=1);

const ORDER_SLOT_CAPACITY = 10;
const MAX_BOOKING_DAYS = 30;

function booking_date_bounds(PDO $pdo): array
{
    $today = (string) $pdo->query('SELECT CURRENT_DATE')->fetchColumn();
    $todayObject = new DateTimeImmutable($today);
    $lastBookingDate = $todayObject->modify('+' . MAX_BOOKING_DAYS . ' days');

    return [
        'first' => $today,
        'last' => $lastBookingDate->format('Y-m-d'),
    ];
}

function booking_date_is_valid(string $date, array $bounds): bool
{
    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($dateErrors === false) {
        $noDateErrors = true;
    } else {
        $noDateErrors = $dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0;
    }
    $dateIsWellFormed = $dateObject !== false
        && $noDateErrors
        && $dateObject->format('Y-m-d') === $date;

    return $dateIsWellFormed
        && $date >= $bounds['first']
        && $date <= $bounds['last'];
}
