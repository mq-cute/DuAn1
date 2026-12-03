ALTER TABLE `bookings`
  ADD COLUMN `deposit_status` ENUM('unpaid', 'pending', 'paid', 'failed') NOT NULL DEFAULT 'unpaid' AFTER `deposit_amount`,
  ADD COLUMN `payment_method` varchar(30) NULL AFTER `deposit_status`,
  ADD COLUMN `deposit_transaction_no` varchar(100) NULL AFTER `payment_method`;

UPDATE `bookings`
SET `deposit_status` = CASE
  WHEN `deposit_received_at` IS NOT NULL THEN 'paid'
  WHEN `deposit_amount` > 0 THEN 'pending'
  ELSE 'unpaid'
END;
