SET NAMES utf8mb4;

ALTER TABLE `rooms`
  ADD COLUMN `room_type` enum('standard','vip') NOT NULL DEFAULT 'standard' AFTER `description`,
  ADD COLUMN `booking_fee` decimal(12,2) NOT NULL DEFAULT 100000.00 AFTER `room_type`;

UPDATE `rooms` r
INNER JOIN `dining_areas` a ON a.id = r.room_type_id
SET
  r.room_type = CASE
    WHEN LOWER(r.name) LIKE '%vip%' OR LOWER(a.name) LIKE '%vip%' THEN 'vip'
    ELSE 'standard'
  END,
  r.booking_fee = CASE
    WHEN LOWER(r.name) LIKE '%vip%' OR LOWER(a.name) LIKE '%vip%' THEN 250000.00
    ELSE 100000.00
  END;
