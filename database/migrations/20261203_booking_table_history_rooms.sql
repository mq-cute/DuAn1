-- Track both room endpoints for each chained table change.
ALTER TABLE `booking_table_histories`
  ADD COLUMN `old_room_id` bigint NULL AFTER `room_id`,
  ADD COLUMN `new_room_id` bigint NULL AFTER `old_room_id`,
  ADD INDEX `idx_booking_table_histories_old_room` (`old_room_id`),
  ADD INDEX `idx_booking_table_histories_new_room` (`new_room_id`),
  ADD CONSTRAINT `fk_booking_table_histories_old_room`
    FOREIGN KEY (`old_room_id`) REFERENCES `rooms` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_booking_table_histories_new_room`
    FOREIGN KEY (`new_room_id`) REFERENCES `rooms` (`id`) ON DELETE SET NULL;
