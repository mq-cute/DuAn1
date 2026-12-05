-- Support staff booking lookup by customer name and phone without full table scans.
ALTER TABLE bookings
  ADD INDEX idx_bookings_customer_name (customer_name),
  ADD INDEX idx_bookings_customer_phone (customer_phone);
