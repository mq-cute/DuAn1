SET NAMES utf8mb4;

ALTER TABLE `rooms`
  MODIFY `booking_fee` decimal(12,2) NOT NULL DEFAULT 0.00;

UPDATE `rooms`
SET `booking_fee` = 0.00
WHERE `room_type` <> 'vip';

ALTER TABLE `restaurant_tables`
  MODIFY `table_fee` decimal(12,2) NOT NULL DEFAULT 0.00;

UPDATE `restaurant_tables`
SET `table_fee` = 0.00
WHERE `table_fee` <> 0.00;

UPDATE `booking_tables`
SET `table_fee_snapshot` = 0.00
WHERE `table_fee_snapshot` <> 0.00;
