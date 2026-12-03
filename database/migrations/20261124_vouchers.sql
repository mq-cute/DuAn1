-- Migration: Create the vouchers table
CREATE TABLE IF NOT EXISTS `vouchers` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(50) NOT NULL UNIQUE,
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT NULL,
    `discount_type` ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
    `discount_value` DECIMAL(12,2) NOT NULL,
    `min_order_amount` DECIMAL(12,2) DEFAULT 0,
    `max_discount_amount` DECIMAL(12,2) NULL,
    `start_date` DATETIME NOT NULL,
    `end_date` DATETIME NOT NULL,
    `usage_limit` INT DEFAULT NULL,
    `used_count` INT DEFAULT 0,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Thêm dữ liệu mẫu vouchers
INSERT INTO `vouchers` (`code`, `title`, `description`, `discount_type`, `discount_value`, `min_order_amount`, `max_discount_amount`, `start_date`, `end_date`, `usage_limit`, `used_count`, `is_active`) VALUES
('FOODIESFIRST15', 'Tặng Voucher Ưu Đãi 15% Cho Lần Đặt Bàn Đầu Tiên', 'Nhập mã đặc quyền khi đặt chỗ trực tuyến qua website để nhận ưu đãi khấu trừ trực tiếp trên tổng hóa đơn ẩm thực và miễn phí khai vị Champagne cao cấp.', 'percentage', 15.00, 2000000.00, 500000.00, '2026-01-01 00:00:00', '2027-12-31 23:59:59', 500, 28, 1),
('EPICUREVIP10', 'Giảm 10% Cho Hội Viên Đặt Bàn VIP', 'Ưu đãi dành cho thành viên đặt phòng VIP Hoàng Gia hoặc tiệc doanh nhân cuối tuần.', 'percentage', 10.00, 3000000.00, 1000000.00, '2026-01-01 00:00:00', '2027-12-31 23:59:59', 200, 15, 1),
('CHAMPAGNEFREE', 'Miễn Phí 02 Ly Champagne Pháp', 'Tặng kèm 02 ly Champagne hảo hạng khi đặt bàn kỷ niệm hoặc sinh nhật vào buổi tối.', 'fixed', 350000.00, 1500000.00, 350000.00, '2026-01-01 00:00:00', '2027-12-31 23:59:59', 1000, 64, 1);