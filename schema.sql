-- =======================================================
-- LASERTAG PRO KENYA - DATABASE SCHEMA (MySQL 5.7+ / 8.0+)
-- Clean Production Schema (Zero sample data)
-- For cPanel phpMyAdmin direct import
-- =======================================================

SET NAMES utf8mb4;
SET time_zone = '+03:00';

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(191) NOT NULL UNIQUE,
  `phone` VARCHAR(50),
  `role` VARCHAR(30) DEFAULT 'marketer',
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `counties` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `county_name` VARCHAR(100) NOT NULL,
  `sub_county_name` VARCHAR(100) NOT NULL,
  `ward_area` VARCHAR(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pinned_locations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `marketer_id` INT NOT NULL,
  `business_name` VARCHAR(200) NOT NULL,
  `category` VARCHAR(50) NOT NULL,
  `county` VARCHAR(100) NOT NULL,
  `sub_county` VARCHAR(100) NOT NULL,
  `area_ward` VARCHAR(150),
  `specific_address` TEXT,
  `latitude` DECIMAL(10, 8) NOT NULL,
  `longitude` DECIMAL(11, 8) NOT NULL,
  `contact_person` VARCHAR(150),
  `phone` VARCHAR(50) NOT NULL,
  `email` VARCHAR(150),
  `commission_agreed` DECIMAL(10, 2) DEFAULT 300.00,
  `poster_issued` TINYINT(1) DEFAULT 0,
  `poster_count` INT DEFAULT 0,
  `photo_url` TEXT,
  `notes` TEXT,
  `status` VARCHAR(50) DEFAULT 'contacted',
  `leads_count` INT DEFAULT 0,
  `sales_count` INT DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_lat_lon (`latitude`, `longitude`),
  INDEX idx_phone (`phone`),
  INDEX idx_county (`county`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales_bookings` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `booking_ref` VARCHAR(50) NOT NULL UNIQUE,
  `marketer_id` INT NOT NULL,
  `referral_partner_id` INT DEFAULT NULL,
  `customer_name` VARCHAR(150) NOT NULL,
  `customer_phone` VARCHAR(50) NOT NULL,
  `customer_email` VARCHAR(150),
  `vehicle_reg` VARCHAR(30) NOT NULL,
  `vehicle_make_model` VARCHAR(100) NOT NULL,
  `vehicle_color` VARCHAR(50),
  `parts_tagged` TEXT NOT NULL,
  `tagging_location_type` VARCHAR(50) DEFAULT 'mobile_visit',
  `appointment_date` DATE,
  `appointment_time` VARCHAR(20),
  `total_amount` DECIMAL(10, 2) NOT NULL,
  `discount_amount` DECIMAL(10, 2) DEFAULT 0.00,
  `paid_amount` DECIMAL(10, 2) DEFAULT 0.00,
  `balance_amount` DECIMAL(10, 2) DEFAULT 0.00,
  `payment_status` VARCHAR(30) DEFAULT 'pending',
  `payment_method` VARCHAR(50) DEFAULT 'mpesa',
  `paystack_ref` VARCHAR(100) DEFAULT NULL,
  `commission_amount` DECIMAL(10, 2) DEFAULT 0.00,
  `commission_status` VARCHAR(30) DEFAULT 'pending',
  `order_status` VARCHAR(30) DEFAULT 'booked',
  `notes` TEXT,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reg (`vehicle_reg`),
  INDEX idx_partner (`referral_partner_id`),
  INDEX idx_marketer (`marketer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `marketer_timeline` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `marketer_id` INT NOT NULL,
  `latitude` DECIMAL(10, 8) NOT NULL,
  `longitude` DECIMAL(11, 8) NOT NULL,
  `activity_type` VARCHAR(50) DEFAULT 'ping',
  `location_label` VARCHAR(255),
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_marketer_time (`marketer_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
-- The application creates the administrator using the local configuration.

-- Seed Administrative Geographic County / Sub-county Structure
-- -------------------------------------------------------------
INSERT INTO `counties` (`county_name`, `sub_county_name`, `ward_area`) VALUES
('Nairobi', 'Westlands', 'Parklands / Highridge'),
('Nairobi', 'Westlands', 'Westlands Triangle / Mpaka Rd'),
('Nairobi', 'Starehe', 'Pangani / Ngara Auto Hub'),
('Nairobi', 'Kasarani', 'Roysambu / Zimmerman'),
('Nairobi', 'Langata', 'Karen / Galleria Hub'),
('Nairobi', 'Dagoretti North', 'Kilimani / Hurlingham'),
('Nairobi', 'Embakasi West', 'Umoja / Outer Ring Rd'),
('Kiambu', 'Thika Town', 'Section 9 / Workshop Area'),
('Kiambu', 'Ruiru', 'Kamiti Rd / Bypass Car Wash Row'),
('Kiambu', 'Kiambu Town', 'Ting\'ang\'a / Ndumberi'),
('Machakos', 'Athi River', 'Mlolongo Highway Hub'),
('Nakuru', 'Nakuru East', 'Commercial Area / Free Area'),
('Mombasa', 'Nyali', 'Links Road / City Mall Vicinity'),

-- Kisumu County Hubs
('Kisumu', 'Kisumu Central', 'Kachok / Nairobi Rd (Mega City Area)'),
('Kisumu', 'Kisumu Central', 'Kisumu CBD / Oginga Odinga St'),
('Kisumu', 'Kisumu Central', 'Kondele Auto Spares & Garage Row'),
('Kisumu', 'Kisumu Central', 'Milimani / Aga Khan Rd'),
('Kisumu', 'Kisumu Central', 'Nyalenda / Ring Rd'),
('Kisumu', 'Kisumu Central', 'Railways / Industrial Area'),
('Kisumu', 'Kisumu East', 'Nyamasaria Highway Hub'),
('Kisumu', 'Kisumu East', 'Manyatta / Car Wash Row'),
('Kisumu', 'Kisumu East', 'Kolwa Central / Kibos Rd'),
('Kisumu', 'Kisumu West', 'Otonglo / Busia Rd Auto Hub'),
('Kisumu', 'Kisumu West', 'Kisian Junction'),
('Kisumu', 'Kisumu West', 'Ojolla / Daraja Mbili'),
('Kisumu', 'Seme', 'Kombewa Town / Bondo Rd'),
('Kisumu', 'Nyando', 'Ahero Junction / Kisumu-Nairobi Highway'),
('Kisumu', 'Nyando', 'Awasi Market'),
('Kisumu', 'Muhoroni', 'Muhoroni Town'),
('Kisumu', 'Muhoroni', 'Chemelil Hub'),
('Kisumu', 'Nyakach', 'Katito Junction'),
('Kisumu', 'Nyakach', 'Sondu Market / Border'),

-- Kakamega County Hubs
('Kakamega', 'Lurambi', 'Kakamega CBD / Canon Awori St'),
('Kakamega', 'Lurambi', 'Sichirayi / Kisumu-Kakamega Rd Auto Hub'),
('Kakamega', 'Lurambi', 'Amalemba / Webuye Highway'),
('Kakamega', 'Lurambi', 'Bukhungu / Stadium Area'),
('Kakamega', 'Lurambi', 'Kefinco / Milimani'),
('Kakamega', 'Mumias West', 'Mumias CBD / Bus Park Row'),
('Kakamega', 'Mumias West', 'Ekero Junction / Auto Center'),
('Kakamega', 'Mumias West', 'Matawa'),
('Kakamega', 'Shinyalu', 'Khayega Highway Market'),
('Kakamega', 'Shinyalu', 'Shinyalu Center'),
('Kakamega', 'Ikolomani', 'Sigalagala Junction'),
('Kakamega', 'Ikolomani', 'Malinya Market'),
('Kakamega', 'Malava', 'Malava Town Center / Webuye Rd'),
('Kakamega', 'Malava', 'Butali Junction'),
('Kakamega', 'Lugari', 'Lumakanda / Eldoret Highway'),
('Kakamega', 'Lugari', 'Turbo Junction'),
('Kakamega', 'Likuyani', 'Matunda Center'),
('Kakamega', 'Likuyani', 'Kongoni'),
('Kakamega', 'Navakholo', 'Navakholo Town'),
('Kakamega', 'Butere', 'Butere Town Center'),
('Kakamega', 'Butere', 'Sabatia Market'),
('Kakamega', 'Matungu', 'Mayoni Junction'),
('Kakamega', 'Matungu', 'Koyonzo Market'),
('Kakamega', 'Khwisero', 'Khwisero Center'),
('Kakamega', 'Khwisero', 'Kisa Market'),
('Kakamega', 'Mumias East', 'Shianda Market'),
('Kakamega', 'Mumias East', 'Lusheya');
