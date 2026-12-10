UPDATE rooms
SET booking_fee = 250000.00
WHERE room_type = 'vip'
  AND booking_fee <> 250000.00;
