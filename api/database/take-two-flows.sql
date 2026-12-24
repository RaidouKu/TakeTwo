-- Additive Take Two 3D Flow Integration migration.
-- Preserves all existing bookings, client products, owner accounts, and legacy KickCraft tables.
-- Run via: php tools/update-take-two-flows.php

ALTER TABLE users MODIFY role ENUM('customer','owner','seller','staff') NOT NULL DEFAULT 'customer';

ALTER TABLE service_bookings
  ADD COLUMN IF NOT EXISTS service_option_id VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS fulfillment_type VARCHAR(16) NOT NULL DEFAULT 'dropoff',
  ADD COLUMN IF NOT EXISTS slot_id VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS slot_locked TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS silhouette_id VARCHAR(80) NULL,
  ADD COLUMN IF NOT EXISTS preview_snapshot_path VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS intake_status VARCHAR(25) NULL,
  ADD COLUMN IF NOT EXISTS intake_revision INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS intake_notes VARCHAR(1000) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS review_notes VARCHAR(1000) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS intake_reviewer_id INT NULL,
  ADD COLUMN IF NOT EXISTS intake_reviewed_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS receipt_no VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS total_php DECIMAL(10,2) NULL,
  ADD COLUMN IF NOT EXISTS history_json JSON NULL;

CREATE INDEX IF NOT EXISTS idx_tt_bookings_receipt ON service_bookings(receipt_no);
CREATE INDEX IF NOT EXISTS idx_tt_bookings_slot ON service_bookings(dropoff_date, slot_id);

ALTER TABLE take_two_products
  ADD COLUMN IF NOT EXISTS sku VARCHAR(40) NULL UNIQUE,
  ADD COLUMN IF NOT EXISTS category VARCHAR(40) NOT NULL DEFAULT 'care',
  ADD COLUMN IF NOT EXISTS stock INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS low_stock_threshold INT UNSIGNED NOT NULL DEFAULT 5,
  ADD COLUMN IF NOT EXISTS size_label VARCHAR(80) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS image_path VARCHAR(500) NULL,
  ADD COLUMN IF NOT EXISTS deleted_at TIMESTAMP NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS take_two_settings (
  id TINYINT UNSIGNED PRIMARY KEY,
  shop_name VARCHAR(120) NOT NULL,
  tagline VARCHAR(200) NOT NULL,
  address VARCHAR(300) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  email VARCHAR(254) NOT NULL,
  hours_label VARCHAR(160) NOT NULL,
  max_capacity_per_slot TINYINT UNSIGNED NOT NULL DEFAULT 2,
  closed_dates_json JSON NOT NULL,
  slot_windows_json JSON NOT NULL,
  payment_channels_json JSON NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_services_meta (
  service_id VARCHAR(40) PRIMARY KEY,
  requires_intake TINYINT(1) NOT NULL DEFAULT 0,
  requires_3d_preview TINYINT(1) NOT NULL DEFAULT 0,
  allowed_zones_json JSON NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_services (
  id VARCHAR(40) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(300) NOT NULL DEFAULT '',
  detail VARCHAR(500) NOT NULL DEFAULT '',
  icon VARCHAR(24) NOT NULL DEFAULT 'clean',
  options_json JSON NOT NULL,
  requires_intake TINYINT(1) NOT NULL DEFAULT 0,
  requires_3d_preview TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 10,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_silhouettes (
  id VARCHAR(80) PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  subtitle VARCHAR(160) NOT NULL DEFAULT '',
  category VARCHAR(40) NOT NULL DEFAULT 'lifestyle',
  source_type ENUM('builtin','upload') NOT NULL DEFAULT 'builtin',
  model_url VARCHAR(500) NOT NULL,
  is_single_mesh TINYINT(1) NOT NULL DEFAULT 0,
  mesh_map_json JSON NOT NULL,
  locked_materials_json JSON NOT NULL,
  default_zone_colors_json JSON NOT NULL,
  notes VARCHAR(500) NOT NULL DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 10,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_slot_locks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lock_key VARCHAR(40) NOT NULL,
  slot_date DATE NOT NULL,
  slot_id VARCHAR(20) NOT NULL,
  ticket_id VARCHAR(40) NOT NULL UNIQUE,
  fulfillment_type VARCHAR(16) NOT NULL DEFAULT 'dropoff',
  locked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tt_slot_lock_key (lock_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_orders (
  id VARCHAR(40) PRIMARY KEY,
  request_id CHAR(36) NULL,
  customer_name VARCHAR(120) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  items_json JSON NOT NULL,
  subtotal_php DECIMAL(10,2) NOT NULL,
  discount_php DECIMAL(10,2) NOT NULL DEFAULT 0,
  total_php DECIMAL(10,2) NOT NULL,
  status VARCHAR(25) NOT NULL DEFAULT 'pending',
  receipt_no VARCHAR(40) NOT NULL,
  stock_restored TINYINT(1) NOT NULL DEFAULT 0,
  history_json JSON NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_tt_orders_email (email),
  INDEX idx_tt_orders_receipt (receipt_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_payments (
  receipt_no VARCHAR(40) PRIMARY KEY,
  request_id CHAR(36) NULL UNIQUE,
  request_hash CHAR(64) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'pending_verification',
  channel_id VARCHAR(40) NOT NULL,
  channel_label VARCHAR(80) NOT NULL,
  reference_raw VARCHAR(120) NOT NULL,
  reference_normalized VARCHAR(120) NOT NULL,
  customer_name VARCHAR(120) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  subtotal_php DECIMAL(10,2) NOT NULL,
  discount_php DECIMAL(10,2) NOT NULL DEFAULT 0,
  promo_code VARCHAR(32) NULL,
  total_php DECIMAL(10,2) NOT NULL,
  ticket_ids_json JSON NOT NULL,
  proof_path VARCHAR(255) NOT NULL,
  proof_mime VARCHAR(40) NOT NULL DEFAULT 'image/jpeg',
  rejection_reason VARCHAR(500) NOT NULL DEFAULT '',
  verified_by INT NULL,
  verified_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_tt_payments_ref (reference_normalized),
  INDEX idx_tt_payments_status (status),
  INDEX idx_tt_payments_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_promos (
  id VARCHAR(40) PRIMARY KEY,
  code VARCHAR(32) NOT NULL UNIQUE,
  title VARCHAR(120) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  type ENUM('percent','fixed','bundle') NOT NULL DEFAULT 'percent',
  value DECIMAL(10,2) NOT NULL,
  max_discount_php DECIMAL(10,2) NULL,
  min_spend_php DECIMAL(10,2) NOT NULL DEFAULT 0,
  applicable_to ENUM('all','services','products') NOT NULL DEFAULT 'all',
  required_service_ids_json JSON NOT NULL,
  required_product_ids_json JSON NOT NULL,
  starts_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  usage_limit INT NULL,
  usage_count INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_intake_photos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id VARCHAR(40) NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  angle ENUM('side','top','midsole','detail') NOT NULL,
  storage_path VARCHAR(255) NOT NULL,
  mime_type VARCHAR(40) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tt_intake_ticket (ticket_id, revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_subscribers (
  id VARCHAR(40) PRIMARY KEY,
  email VARCHAR(254) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  subscribed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_broadcasts (
  id VARCHAR(40) PRIMARY KEY,
  subject VARCHAR(200) NOT NULL,
  promo_code VARCHAR(32) NULL,
  body_text TEXT NOT NULL,
  recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
  sent_by INT NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS take_two_email_logs (
  id VARCHAR(40) PRIMARY KEY,
  template_key VARCHAR(40) NOT NULL,
  to_email VARCHAR(254) NOT NULL,
  to_name VARCHAR(120) NOT NULL DEFAULT '',
  subject VARCHAR(255) NOT NULL,
  body_text TEXT NOT NULL,
  cta_route VARCHAR(255) NOT NULL DEFAULT '#track',
  ticket_id VARCHAR(40) NULL,
  receipt_no VARCHAR(40) NULL,
  promo_code VARCHAR(32) NULL,
  delivery_status ENUM('sent','not_configured','failed','queued') NOT NULL DEFAULT 'queued',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tt_email_to (to_email),
  INDEX idx_tt_email_ticket (ticket_id),
  INDEX idx_tt_email_tpl (template_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
