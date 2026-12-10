-- Table fees are disabled; room pricing is configured on rooms.booking_fee.
UPDATE restaurant_tables
SET table_fee = 0.00
WHERE table_fee IS NULL OR table_fee <= 0;
