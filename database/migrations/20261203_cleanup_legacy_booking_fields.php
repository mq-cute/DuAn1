<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/app/Core/Environment.php';
App\Core\Environment::load($root . '/.env');
require_once $root . '/app/Core/Database.php';

$pdo = App\Core\Database::connection();

$foreignKeys = $pdo->prepare(
    "SELECT CONSTRAINT_NAME
     FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'bookings'
       AND COLUMN_NAME = 'combo_id'
       AND REFERENCED_TABLE_NAME IS NOT NULL"
);
$foreignKeys->execute();
foreach ($foreignKeys->fetchAll(PDO::FETCH_COLUMN) as $constraintName) {
    $quotedConstraint = '`' . str_replace('`', '``', (string) $constraintName) . '`';
    $pdo->exec('ALTER TABLE `bookings` DROP FOREIGN KEY ' . $quotedConstraint);
}

$column = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
);
foreach ([['bookings', 'combo_id'], ['orders', 'setup_fee']] as [$tableName, $columnName]) {
    $column->execute(['table_name' => $tableName, 'column_name' => $columnName]);
    if ((int) $column->fetchColumn() > 0) {
        $pdo->exec('ALTER TABLE `' . $tableName . '` DROP COLUMN `' . $columnName . '`');
    }
}

$pdo->exec('DROP TABLE IF EXISTS `combo_setups`');
echo "Legacy booking and order fields removed.\n";
