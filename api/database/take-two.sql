-- Additive migration. Existing shoe orders and inventory are preserved.
CREATE TABLE IF NOT EXISTS service_bookings (
 id VARCHAR(40) PRIMARY KEY,
 request_id CHAR(36) NOT NULL UNIQUE,
 request_hash CHAR(64) NOT NULL,
 customer_name VARCHAR(120) NOT NULL,
 email VARCHAR(254) NOT NULL,
 phone VARCHAR(30) NOT NULL,
 service_id VARCHAR(40) NOT NULL,
 shoe_details VARCHAR(500) NOT NULL,
 pair_count TINYINT UNSIGNED NOT NULL,
 dropoff_date DATE NOT NULL,
 part_colors JSON NOT NULL,
 service_details JSON NULL,
 notes VARCHAR(1000) NOT NULL DEFAULT '',
 status VARCHAR(25) NOT NULL DEFAULT 'pending',
 email_status VARCHAR(20) NOT NULL DEFAULT 'pending',
 version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX service_queue (status, dropoff_date),
 INDEX booking_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_products (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 description VARCHAR(1000) NOT NULL,
 price DECIMAL(10,2) NULL,
 catalog_key VARCHAR(40) NULL UNIQUE,
 available BOOLEAN NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
