CREATE DATABASE IF NOT EXISTS anantha CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE anantha;

CREATE TABLE IF NOT EXISTS admin_users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS booking_occasions (
  name VARCHAR(120) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS event_bookings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_reference VARCHAR(80) DEFAULT NULL,
  referred_by_reference VARCHAR(80) DEFAULT NULL,
  client_name VARCHAR(160) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  returning_customer_booking_id INT DEFAULT NULL,
  whatsapp_number VARCHAR(30) DEFAULT NULL,
  email VARCHAR(160) DEFAULT NULL,
  date_of_birth DATE DEFAULT NULL,
  occupation VARCHAR(160) DEFAULT NULL,
  pin_code VARCHAR(12) DEFAULT NULL,
  area_from VARCHAR(180) DEFAULT NULL,
  city_district VARCHAR(160) DEFAULT NULL,
  client_state VARCHAR(160) DEFAULT NULL,
  lead_source VARCHAR(100) DEFAULT NULL,
  aadhaar_number VARCHAR(20) DEFAULT NULL,
  aadhaar_image VARCHAR(255) DEFAULT NULL,
  event_date DATE NOT NULL,
  event_type VARCHAR(120) DEFAULT NULL,
  guests INT DEFAULT NULL,
  package_id INT DEFAULT NULL,
  note TEXT DEFAULT NULL,
  accepted_terms_snapshot TEXT DEFAULT NULL,
  booking_status ENUM('pending','proposal_sent','confirmed','event_happening','event_over','cancelled') NOT NULL DEFAULT 'pending',
  review_request_status ENUM('not_due','awaiting_request','requested','review_received') DEFAULT NULL,
  payment_status ENUM('pending','advance_paid','partial_paid','paid') NOT NULL DEFAULT 'pending',
  proposal_amount DECIMAL(12,2) DEFAULT NULL,
  discount_type ENUM('none','percent','fixed') NOT NULL DEFAULT 'none',
  discount_value DECIMAL(12,2) NOT NULL DEFAULT 0,
  rate_card_snapshot LONGTEXT DEFAULT NULL,
  proposal_note TEXT DEFAULT NULL,
  referral_eligible TINYINT(1) NOT NULL DEFAULT 0,
  referral_referrer_bonus DECIMAL(12,2) NOT NULL DEFAULT 0,
  referral_referred_bonus DECIMAL(12,2) NOT NULL DEFAULT 0,
  referral_note TEXT DEFAULT NULL,
  created_by ENUM('public','admin') NOT NULL DEFAULT 'public',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY idx_booking_reference (booking_reference),
  INDEX idx_event_date (event_date),
  INDEX idx_booking_status (booking_status)
);

CREATE TABLE IF NOT EXISTS event_packages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  package_name VARCHAR(160) NOT NULL,
  guest_range VARCHAR(120) NOT NULL,
  price DECIMAL(12,2) DEFAULT NULL,
  discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
  discount_reason VARCHAR(255) DEFAULT NULL,
  display_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS leads (
  id INT AUTO_INCREMENT PRIMARY KEY,
  import_key CHAR(64) NOT NULL UNIQUE,
  source_lead_id VARCHAR(100) DEFAULT NULL,
  created_time VARCHAR(100) DEFAULT NULL,
  ad_id VARCHAR(100) DEFAULT NULL,
  ad_name VARCHAR(255) DEFAULT NULL,
  adset_id VARCHAR(100) DEFAULT NULL,
  adset_name VARCHAR(255) DEFAULT NULL,
  campaign_id VARCHAR(100) DEFAULT NULL,
  campaign_name VARCHAR(255) DEFAULT NULL,
  form_id VARCHAR(100) DEFAULT NULL,
  form_name VARCHAR(255) DEFAULT NULL,
  is_organic VARCHAR(40) DEFAULT NULL,
  platform VARCHAR(80) DEFAULT NULL,
  lead_source VARCHAR(100) DEFAULT NULL,
  event_type VARCHAR(160) DEFAULT NULL,
  preferred_event_date DATE DEFAULT NULL,
  full_name VARCHAR(160) DEFAULT NULL,
  phone_number VARCHAR(30) DEFAULT NULL,
  email VARCHAR(160) DEFAULT NULL,
  imported_status VARCHAR(120) DEFAULT NULL,
  lead_status ENUM('new','contacted','interested','booking_ready','converted','rejected') NOT NULL DEFAULT 'new',
  follow_up_stage ENUM('24h','48h','1week','done') NOT NULL DEFAULT '24h',
  follow_up_due_at DATETIME DEFAULT NULL,
  booking_id INT DEFAULT NULL,
  imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_leads_status (lead_status),
  INDEX idx_leads_phone (phone_number),
  CONSTRAINT fk_leads_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  convenience_fee_paise BIGINT UNSIGNED NOT NULL DEFAULT 0,
  entry_type ENUM('payment','refund') NOT NULL DEFAULT 'payment',
  payment_mode ENUM('cash','upi','bank_transfer','card','other','razorpay') NOT NULL DEFAULT 'cash',
  transaction_id VARCHAR(180) DEFAULT NULL,
  paid_on DATE NOT NULL,
  note TEXT DEFAULT NULL,
  verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  verified_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_payments_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS client_razorpay_orders (
  order_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  booking_id INT NOT NULL,
  amount_paise BIGINT UNSIGNED NOT NULL,
  convenience_fee_paise BIGINT UNSIGNED NOT NULL DEFAULT 0,
  recorded_at DATETIME DEFAULT NULL,
  KEY idx_client_razorpay_booking (booking_id, recorded_at),
  FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_inspections (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL UNIQUE,
  lights_ok TINYINT(1) NOT NULL DEFAULT 0,
  rooms_ok TINYINT(1) NOT NULL DEFAULT 0,
  lawn_ok TINYINT(1) NOT NULL DEFAULT 0,
  hall_ok TINYINT(1) NOT NULL DEFAULT 0,
  washrooms_ok TINYINT(1) NOT NULL DEFAULT 0,
  cleanup_ok TINYINT(1) NOT NULL DEFAULT 0,
  inspection_note TEXT DEFAULT NULL,
  inspected_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_event_inspections_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS event_penalties (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  penalty_title VARCHAR(160) NOT NULL,
  penalty_reason TEXT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  consumed_unit_price DECIMAL(12,2) DEFAULT NULL,
  consumed_quantity INT UNSIGNED DEFAULT NULL,
  attachment_path VARCHAR(255) DEFAULT NULL,
  attachment_name VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_event_penalties_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS event_penalty_attachments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  penalty_id INT NOT NULL,
  attachment_path VARCHAR(255) NOT NULL,
  attachment_name VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_penalty_attachments_penalty FOREIGN KEY (penalty_id) REFERENCES event_penalties(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS rate_card_settings (
  setting_key VARCHAR(80) PRIMARY KEY,
  label VARCHAR(160) NOT NULL,
  setting_value DECIMAL(12,2) NOT NULL DEFAULT 0,
  suffix VARCHAR(80) DEFAULT NULL,
  display_order INT NOT NULL DEFAULT 0,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS site_terms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(180) NOT NULL,
  term_text TEXT NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  is_booking_required TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS reviews (
  id INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT DEFAULT NULL,
  client_name VARCHAR(160) NOT NULL,
  event_type VARCHAR(120) DEFAULT NULL,
  rating TINYINT NOT NULL DEFAULT 5,
  review_text TEXT NOT NULL,
  status ENUM('pending','published','hidden') NOT NULL DEFAULT 'pending',
  created_by ENUM('public','admin') NOT NULL DEFAULT 'public',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS booking_review_workflows (
  booking_id INT NOT NULL PRIMARY KEY,
  review_token CHAR(64) NOT NULL UNIQUE,
  review_id INT DEFAULT NULL,
  requested_at DATETIME DEFAULT NULL,
  submitted_at DATETIME DEFAULT NULL,
  reward_type ENUM('amount','referral') DEFAULT NULL,
  reward_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  reward_code VARCHAR(80) DEFAULT NULL,
  reward_sent_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_booking_review_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE,
  KEY idx_booking_review_submitted (submitted_at)
);

CREATE TABLE IF NOT EXISTS gallery_images (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(180) NOT NULL,
  category VARCHAR(120) NOT NULL,
  image_path VARCHAR(255) NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS gallery_categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  category_name VARCHAR(120) NOT NULL UNIQUE,
  display_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS blog_images (
  id INT AUTO_INCREMENT PRIMARY KEY,
  page_slug VARCHAR(160) NOT NULL,
  title VARCHAR(180) NOT NULL,
  alt_text VARCHAR(255) NOT NULL,
  image_path VARCHAR(255) NOT NULL,
  display_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_blog_images_page (page_slug, is_active, display_order)
);

INSERT INTO admin_users (name, email, password_hash)
SELECT 'Admin', 'admin@anantha.local', '$2y$10$2o8CePAR08n0QUoSR/zWUe31LDvdAy0icSwmZL5JCH1mUvD5HB7tO'
WHERE NOT EXISTS (SELECT 1 FROM admin_users WHERE email = 'admin@anantha.local');

INSERT INTO gallery_images (title, category, image_path, display_order, is_active)
SELECT 'Evening celebration', 'Events', 'assets/gallery-celebration-evening.png', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_images);

INSERT INTO gallery_images (title, category, image_path, display_order, is_active)
SELECT 'Day lawn', 'Venue', 'assets/gallery-day-lawn.png', 2, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_images WHERE title = 'Day lawn');

INSERT INTO gallery_images (title, category, image_path, display_order, is_active)
SELECT 'Celebration room', 'Rooms', 'assets/room-birthday-celebration.png', 3, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_images WHERE title = 'Celebration room');

INSERT INTO gallery_categories (category_name, display_order, is_active)
SELECT 'Events', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_categories WHERE category_name = 'Events');

INSERT INTO gallery_categories (category_name, display_order, is_active)
SELECT 'Venue', 2, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_categories WHERE category_name = 'Venue');

INSERT INTO gallery_categories (category_name, display_order, is_active)
SELECT 'Rooms', 3, 1
WHERE NOT EXISTS (SELECT 1 FROM gallery_categories WHERE category_name = 'Rooms');

INSERT INTO blog_images (page_slug, title, image_path, alt_text, display_order, is_active)
SELECT 'reception-venue-visakhapatnam', 'Reception lawn setup', 'assets/occasion-reception.png', 'Outdoor wedding reception setup on a private event lawn', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM blog_images WHERE page_slug = 'reception-venue-visakhapatnam' AND image_path = 'assets/occasion-reception.png');

INSERT INTO blog_images (page_slug, title, image_path, alt_text, display_order, is_active)
SELECT 'reception-venue-visakhapatnam', 'Evening reception celebration', 'assets/gallery-celebration-evening.png', 'Evening celebration setup suited for a wedding reception', 2, 1
WHERE NOT EXISTS (SELECT 1 FROM blog_images WHERE page_slug = 'reception-venue-visakhapatnam' AND image_path = 'assets/gallery-celebration-evening.png');

INSERT INTO blog_images (page_slug, title, image_path, alt_text, display_order, is_active)
SELECT 'reception-venue-visakhapatnam', 'Reception lawn and rooms', 'assets/gallery-day-lawn.png', 'Daylight lawn and rooms for a reception venue walkthrough', 3, 1
WHERE NOT EXISTS (SELECT 1 FROM blog_images WHERE page_slug = 'reception-venue-visakhapatnam' AND image_path = 'assets/gallery-day-lawn.png');

INSERT INTO event_packages (package_name, guest_range, display_order, is_active)
SELECT 'Friends Meetup', 'Up to 10 guests', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM event_packages);

INSERT INTO event_packages (package_name, guest_range, display_order, is_active)
SELECT 'Family Celebration', '11 to 100 guests', 2, 1
WHERE NOT EXISTS (SELECT 1 FROM event_packages WHERE package_name = 'Family Celebration');

INSERT INTO event_packages (package_name, guest_range, display_order, is_active)
SELECT 'Wedding Gathering', '101 to 300 guests', 3, 1
WHERE NOT EXISTS (SELECT 1 FROM event_packages WHERE package_name = 'Wedding Gathering');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'cleaning_per_guest', 'Cleaning per guest', 10, 'Rs', 1
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'cleaning_per_guest');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'cleaning_minimum', 'Cleaning minimum - up to 50', 500, 'Rs', 2
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'cleaning_minimum');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'security_deposit', 'Security deposit', 10000, 'Rs', 3
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'security_deposit');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'electricity_per_unit', 'Electricity per unit', 19, 'Rs', 4
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'electricity_per_unit');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'maximum_capacity', 'Maximum capacity', 300, 'guests', 5
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'maximum_capacity');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'advance_percent', 'First payment', 50, '% of booking total', 6
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'advance_percent');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'balance_due_days', 'Remaining payment due', 15, 'days before event', 7
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'balance_due_days');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'hold_duration_hours', 'Hold duration', 48, 'hours', 7
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'hold_duration_hours');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'referral_eligibility_days', 'Referral eligibility window', 60, 'days', 8
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'referral_eligibility_days');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'referral_bonus_amount', 'Referral completion reward', 500, 'Rs', 9
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'referral_bonus_amount');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'referral_new_member_bonus', 'New member referral bonus', 2000, 'Rs', 10
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'referral_new_member_bonus');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'referral_bonus_cap', 'Referral bonus maximum', 5000, 'Rs', 11
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'referral_bonus_cap');

INSERT INTO rate_card_settings (setting_key, label, setting_value, suffix, display_order)
SELECT 'referral_max_count', 'Maximum paid referrals', 5, 'referrals', 12
WHERE NOT EXISTS (SELECT 1 FROM rate_card_settings WHERE setting_key = 'referral_max_count');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Date hold', 'A requested date is held for 48 hours. Confirmation follows an advance of 50% of the booking amount.', 1, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms);

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Capacity', 'Maximum venue capacity is 300 guests. Only one event is held per day.', 2, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Capacity');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Check-in and check-out', 'Check-in is 11:00 AM. Check-out is 10:00 AM the following day. Late checkout is Rs. 5,000 per hour or part thereof, subject to availability.', 3, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Check-in and check-out');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Payments', 'Any payment submitted online or by transaction ID is pending until verified by the admin team.', 4, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Payments');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Security deposit', 'A refundable deposit of Rs. 10,000 applies to every booking and is refunded within 48 hours after inspection, subject to damages or recoverable charges.', 5, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Security deposit');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Cancellation', 'More than 30 days before the event: full advance refund. Between 30 and 15 days: 50% advance refund. Within 15 days: advance is not refundable. One reschedule is permitted, subject to availability.', 6, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Cancellation');

INSERT INTO site_terms (title, term_text, display_order, is_booking_required, is_active)
SELECT 'Property rules', 'The host is responsible for guests and vendors. Lawn protection, sound, alcohol permit, fire safety and vendor clearance rules must be followed.', 7, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM site_terms WHERE title = 'Property rules');

INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by)
SELECT 'Sravani K.', 'Wedding', 5, 'The lawn felt private, fresh and beautifully maintained. Our wedding evening looked elegant, and the team helped our families settle in comfortably.', 'published', 'admin'
WHERE NOT EXISTS (SELECT 1 FROM reviews WHERE client_name = 'Sravani K.' AND event_type = 'Wedding');

INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by)
SELECT 'Rahul Varma', 'Reception', 5, 'A peaceful venue with enough space for guests, food counters and photos. The one-event-per-day approach made everything feel relaxed.', 'published', 'admin'
WHERE NOT EXISTS (SELECT 1 FROM reviews WHERE client_name = 'Rahul Varma' AND event_type = 'Reception');

INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by)
SELECT 'Mounika Reddy', 'Birthday Celebration', 5, 'We hosted a family birthday here and loved the clean rooms, open lawn and warm support. It felt personal from start to finish.', 'published', 'admin'
WHERE NOT EXISTS (SELECT 1 FROM reviews WHERE client_name = 'Mounika Reddy' AND event_type = 'Birthday Celebration');

INSERT INTO reviews (client_name, event_type, rating, review_text, status, created_by)
SELECT 'Kiran & Deepthi', 'Engagement', 4, 'The location was easy for our guests, and the outdoor setup looked lovely in the evening lights. A very pleasant experience.', 'published', 'admin'
WHERE NOT EXISTS (SELECT 1 FROM reviews WHERE client_name = 'Kiran & Deepthi' AND event_type = 'Engagement');


-- Referral lifecycle: retired codes and audit records are retained permanently.
CREATE TABLE IF NOT EXISTS issued_reference_codes (code VARCHAR(80) NOT NULL PRIMARY KEY, kind VARCHAR(20) NOT NULL, issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS referral_codes (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        booking_id INT NOT NULL,
        code VARCHAR(80) NOT NULL,
        active_booking_id INT DEFAULT NULL,
        status ENUM('active','exhausted','retired') NOT NULL DEFAULT 'active',
        usage_limit INT NOT NULL,
        usage_count INT NOT NULL DEFAULT 0,
        expires_on DATE DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        retired_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY uq_referral_code(code), UNIQUE KEY uq_active_referral(active_booking_id), KEY idx_referral_owner(booking_id)
    ) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS referral_uses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code_id BIGINT UNSIGNED NOT NULL,
        referrer_booking_id INT NOT NULL,
        referred_booking_id INT NOT NULL,
        status ENUM('applied','removed') NOT NULL DEFAULT 'applied',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_referred_booking(referred_booking_id), KEY idx_referrer(referrer_booking_id), KEY idx_used_code(code_id)
    ) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS referral_logs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        event_type VARCHAR(40) NOT NULL,
        code_id BIGINT UNSIGNED DEFAULT NULL,
        referrer_booking_id INT DEFAULT NULL,
        referred_booking_id INT DEFAULT NULL,
        actor VARCHAR(100) NOT NULL,
        details TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_referral_log_owner(referrer_booking_id), KEY idx_referral_log_created(created_at)
    ) ENGINE=InnoDB;

INSERT IGNORE INTO rate_card_settings(setting_key,label,setting_value,suffix,display_order) VALUES ('referral_code_usage_limit','Uses allowed per referral code',5,'uses',13);
INSERT IGNORE INTO rate_card_settings(setting_key,label,setting_value,suffix,display_order) VALUES ('convenience_fee_percent','Full payment convenience fee',0,'%',16);

CREATE TABLE IF NOT EXISTS booking_pricing_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, booking_id INT NOT NULL,
        snapshot LONGTEXT NOT NULL, actor VARCHAR(100) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_pricing_booking(booking_id,id)
    ) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS booking_documents (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        booking_id INT NOT NULL,
        document_type ENUM('quotation','invoice') NOT NULL,
        document_number VARCHAR(40) NOT NULL,
        issued_at DATETIME NOT NULL,
        UNIQUE KEY uq_booking_document_type (booking_id, document_type),
        UNIQUE KEY uq_booking_document_number (document_number),
        CONSTRAINT fk_booking_documents_booking FOREIGN KEY (booking_id) REFERENCES event_bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dashboard_preferences (
    owner_type ENUM('admin','client') NOT NULL,
    owner_key VARCHAR(80) NOT NULL,
    preferences_json TEXT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (owner_type, owner_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_accounts (
    phone CHAR(10) NOT NULL PRIMARY KEY,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME DEFAULT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    starter_expires_at DATETIME DEFAULT NULL,
    session_version INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_password_links (
    token_hash CHAR(64) PRIMARY KEY,
    phone CHAR(10) NOT NULL,
    email_hash CHAR(64) NOT NULL,
    session_version INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_client_password_link_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_auth_limits (
    bucket CHAR(64) PRIMARY KEY,
    window_start DATETIME NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    INDEX idx_client_auth_limit_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_login_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    phone CHAR(10) NOT NULL,
    result ENUM('otp_sent','login_success','login_failed','not_registered','otp_error','rate_limited') NOT NULL,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_client_login_phone_time (phone, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vendors (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vendor_name VARCHAR(120) NOT NULL,
  business_name VARCHAR(160) NOT NULL DEFAULT '',
  service_category VARCHAR(100) NOT NULL,
  phone VARCHAR(32) NOT NULL DEFAULT '',
  email VARCHAR(160) NOT NULL DEFAULT '',
  gstin CHAR(15) DEFAULT NULL,
  aadhaar_last_four CHAR(4) DEFAULT NULL,
  address VARCHAR(500) NOT NULL DEFAULT '',
  notes TEXT NOT NULL,
  status ENUM('active','inactive','pending') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_vendors_service_status (service_category, status),
  KEY idx_vendors_name (vendor_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vendor_documents (
  vendor_id INT UNSIGNED NOT NULL,
  kind ENUM('profile','gst','aadhaar','pan') NOT NULL,
  mime VARCHAR(24) NOT NULL,
  image_data MEDIUMBLOB NOT NULL,
  PRIMARY KEY (vendor_id, kind),
  FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS employees (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL UNIQUE,
  designation VARCHAR(120) NOT NULL DEFAULT '',
  phone VARCHAR(32) NOT NULL DEFAULT '',
  address VARCHAR(500) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  session_version INT UNSIGNED NOT NULL DEFAULT 1,
  permissions TEXT NOT NULL,
  last_login_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_documents (
  employee_id INT UNSIGNED NOT NULL,
  kind ENUM('profile','aadhaar') NOT NULL,
  mime VARCHAR(24) NOT NULL,
  image_data MEDIUMBLOB NOT NULL,
  PRIMARY KEY (employee_id, kind),
  FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB;
