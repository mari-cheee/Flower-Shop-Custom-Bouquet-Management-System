<?php
declare(strict_types=1);

/**
 * Copy this file to database.php and set these environment variables for
 * the Apache/PHP process:
 * DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD
 */

$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DB_PORT') ?: '3306';
$dbName = getenv('DB_NAME') ?: 'bouquet_system';
$dbUser = getenv('DB_USER') ?: 'bouquet_app';
$dbPassword = getenv('DB_PASSWORD');

if ($dbPassword === false || $dbPassword === '') {
    throw new RuntimeException('DB_PASSWORD must be configured for the application.');
}

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
    $dbHost,
    $dbPort,
    $dbName
);

$pdo = new PDO($dsn, $dbUser, $dbPassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
