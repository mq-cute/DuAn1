<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/app/Core/Environment.php';
require_once $root . '/app/Core/Database.php';
App\Core\Environment::load($root . '/.env');

final class BookingPaymentMethodColumnMigration
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function up(): void
    {
        $this->rename('deposit_payment_method', 'payment_method');
    }

    public function down(): void
    {
        $this->rename('payment_method', 'deposit_payment_method');
    }

    private function rename(string $source, string $target): void
    {
        $hasSource = $this->hasColumn($source);
        $hasTarget = $this->hasColumn($target);

        if (!$hasSource && $hasTarget) {
            return;
        }
        if (!$hasSource && !$hasTarget) {
            throw new RuntimeException('Neither booking payment method column exists.');
        }

        if ($hasSource && !$hasTarget) {
            $this->db->exec(sprintf(
                'ALTER TABLE `bookings` CHANGE COLUMN `%s` `%s` varchar(30) NULL',
                $source,
                $target
            ));
            return;
        }

        $conflicts = $this->db->prepare(
            'SELECT COUNT(*) FROM bookings
             WHERE NULLIF(payment_method, "") IS NOT NULL
               AND NULLIF(deposit_payment_method, "") IS NOT NULL
               AND payment_method <> deposit_payment_method'
        );
        $conflicts->execute();
        if ((int)$conflicts->fetchColumn() > 0) {
            throw new RuntimeException('Both booking columns contain conflicting values; resolve them before renaming.');
        }

        if ($target === 'payment_method') {
            $this->db->exec(
                'UPDATE bookings SET payment_method = COALESCE(NULLIF(payment_method, ""), deposit_payment_method)'
            );
        } else {
            $this->db->exec(
                'UPDATE bookings SET deposit_payment_method = COALESCE(NULLIF(deposit_payment_method, ""), payment_method)'
            );
        }
        $this->db->exec(sprintf('ALTER TABLE `bookings` DROP COLUMN `%s`', $source));
    }

    private function hasColumn(string $column): bool
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
        );
        $statement->execute(['table_name' => 'bookings', 'column_name' => $column]);
        return (int)$statement->fetchColumn() > 0;
    }
}

$migration = new BookingPaymentMethodColumnMigration(App\Core\Database::connection());
if (($argv[1] ?? 'up') === 'down') {
    $migration->down();
    echo "Booking payment method column rolled back.\n";
} else {
    $migration->up();
    echo "Booking payment method column synchronized.\n";
}
