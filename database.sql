-- Create and select the target database in your hosting panel before importing this file.

CREATE TABLE IF NOT EXISTS admins (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(80) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS settings (
  setting_key VARCHAR(100) PRIMARY KEY,
  setting_value MEDIUMTEXT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sources (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_type ENUM('facebook_page','whatsapp_channel') NOT NULL,
  name VARCHAR(190) NOT NULL,
  external_id VARCHAR(255) NULL,
  access_token TEXT NULL,
  source_url TEXT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_cursor VARCHAR(255) NULL,
  last_checked_at DATETIME NULL,
  channel_status VARCHAR(32) NOT NULL DEFAULT 'unverified',
  monitoring_enabled TINYINT(1) NOT NULL DEFAULT 0,
  exclude_link_posts TINYINT(1) NOT NULL DEFAULT 1,
  filter_keywords TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS destinations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  destination_type ENUM('whatsapp_channel') NOT NULL DEFAULT 'whatsapp_channel',
  name VARCHAR(190) NOT NULL,
  channel_url TEXT NULL,
  channel_jid VARCHAR(255) NULL,
  metadata_verified_at DATETIME NULL,
  permission_verified_at DATETIME NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS source_destination_routes (
  source_id BIGINT UNSIGNED NOT NULL,
  destination_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (source_id, destination_id),
  KEY idx_route_destination_enabled (destination_id, enabled),
  CONSTRAINT fk_route_source FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE CASCADE,
  CONSTRAINT fk_route_destination FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS posts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_id BIGINT UNSIGNED NULL,
  external_post_id VARCHAR(255) NOT NULL,
  content_text MEDIUMTEXT NULL,
  content_data MEDIUMTEXT NULL,
  media_url TEXT NULL,
  permalink TEXT NULL,
  content_type VARCHAR(40) NOT NULL DEFAULT 'text',
  published_at DATETIME NULL,
  status ENUM('detected','downloading','queued','publishing','published','failed','skipped') NOT NULL DEFAULT 'queued',
  error_message TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_source_post (source_id, external_post_id),
  CONSTRAINT fk_posts_source FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS whatsapp_connection (
  id TINYINT UNSIGNED PRIMARY KEY,
  status ENUM('disconnected','waiting_qr','connecting','connected','connection_lost','authentication_expired') NOT NULL DEFAULT 'disconnected',
  account_name VARCHAR(190) NULL,
  account_jid VARCHAR(255) NULL,
  last_sync_at DATETIME NULL,
  last_publish_at DATETIME NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS whatsapp_sync_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(40) NOT NULL,
  status ENUM('info','warning','error') NOT NULL DEFAULT 'info',
  message TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_whatsapp_sync_source_created (source_id, created_at),
  CONSTRAINT fk_whatsapp_sync_source FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS publishing_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  destination_id BIGINT UNSIGNED NOT NULL,
  status ENUM('queued','publishing','published','failed','skipped') NOT NULL DEFAULT 'queued',
  attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  lock_token CHAR(36) NULL,
  locked_until DATETIME NULL,
  published_server_id VARCHAR(255) NULL,
  last_error TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_publish_post_destination (post_id, destination_id),
  KEY idx_publish_queue_due (status, next_attempt_at, locked_until),
  KEY idx_publish_destination_status_created (destination_id, status, created_at),
  CONSTRAINT fk_publish_queue_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_publish_queue_destination FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS whatsapp_connector_nonces (
  nonce CHAR(64) PRIMARY KEY,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_connector_nonce_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level ENUM('info','warning','error') NOT NULL DEFAULT 'info',
  message TEXT NOT NULL,
  context_json MEDIUMTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO settings(setting_key,setting_value) VALUES
('poll_interval_minutes','5'),
('auto_import_enabled','1'),
('whatsapp_channel_api_status','unofficial_connector'),
('auto_repost_enabled','0'),
('connector_retry_limit','3'),
('connector_retry_base_seconds','60'),
('connector_poll_seconds','20'),
('media_retention_days','30'),
('media_max_bytes','16777216'),
('source_destination_routes_seeded','1');

INSERT IGNORE INTO whatsapp_connection(id,status) VALUES(1,'disconnected');
