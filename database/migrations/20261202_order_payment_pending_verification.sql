ALTER TABLE `orders`
  MODIFY COLUMN `payment_status` ENUM ('unpaid', 'pending_verification', 'paid', 'refunded') NOT NULL DEFAULT 'unpaid';
