-- Select the target database in phpMyAdmin before importing this file.
SET @schema_name = DATABASE();
SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='sources' AND COLUMN_NAME='channel_status')=0,
  'ALTER TABLE sources ADD COLUMN channel_status VARCHAR(32) NOT NULL DEFAULT ''unverified''',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='sources' AND COLUMN_NAME='monitoring_enabled')=0,
  'ALTER TABLE sources ADD COLUMN monitoring_enabled TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='sources' AND COLUMN_NAME='exclude_link_posts')=0,
  'ALTER TABLE sources ADD COLUMN exclude_link_posts TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='sources' AND COLUMN_NAME='filter_keywords')=0,
  'ALTER TABLE sources ADD COLUMN filter_keywords TEXT NULL',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

UPDATE sources
SET filter_keywords='link
links
join
check post for today code
deleting in 5mins
deleting in 5 mins
follow this channel
giveaway'
WHERE source_type='whatsapp_channel' AND filter_keywords IS NULL;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='destinations' AND COLUMN_NAME='channel_jid')=0,
  'ALTER TABLE destinations ADD COLUMN channel_jid VARCHAR(255) NULL',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='destinations' AND COLUMN_NAME='metadata_verified_at')=0,
  'ALTER TABLE destinations ADD COLUMN metadata_verified_at DATETIME NULL',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='destinations' AND COLUMN_NAME='permission_verified_at')=0,
  'ALTER TABLE destinations ADD COLUMN permission_verified_at DATETIME NULL',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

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

INSERT IGNORE INTO source_destination_routes(source_id,destination_id,enabled)
SELECT s.id,d.id,1
FROM sources s
JOIN destinations d ON d.id=(
  SELECT d2.id
  FROM destinations d2
  WHERE d2.destination_type='whatsapp_channel'
    AND d2.enabled=1
    AND d2.metadata_verified_at IS NOT NULL
    AND d2.permission_verified_at IS NOT NULL
    AND d2.channel_jid<>(SELECT s2.external_id FROM sources s2 WHERE s2.id=s.id)
  ORDER BY d2.id DESC
  LIMIT 1
)
WHERE s.source_type='whatsapp_channel'
  AND s.enabled=1
  AND s.monitoring_enabled=1
  AND NOT EXISTS (
    SELECT 1 FROM settings WHERE setting_key='source_destination_routes_seeded'
  );
INSERT INTO settings(setting_key,setting_value)
VALUES('source_destination_routes_seeded','1')
ON DUPLICATE KEY UPDATE setting_value=setting_value;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='posts' AND COLUMN_NAME='content_data')=0,
  'ALTER TABLE posts ADD COLUMN content_data MEDIUMTEXT NULL AFTER content_text',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

ALTER TABLE posts
  MODIFY status ENUM('detected','downloading','queued','publishing','published','failed','skipped') NOT NULL DEFAULT 'queued';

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
  CONSTRAINT fk_publish_queue_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_publish_queue_destination FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

SET @ddl = IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@schema_name AND TABLE_NAME='publishing_queue' AND INDEX_NAME='idx_publish_destination_status_created')=0,
  'CREATE INDEX idx_publish_destination_status_created ON publishing_queue(destination_id,status,created_at)',
  'SELECT 1'
);
PREPARE upgrade_stmt FROM @ddl; EXECUTE upgrade_stmt; DEALLOCATE PREPARE upgrade_stmt;

CREATE TABLE IF NOT EXISTS whatsapp_connector_nonces (
  nonce CHAR(64) PRIMARY KEY,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY idx_connector_nonce_created (created_at)
) ENGINE=InnoDB;

INSERT IGNORE INTO settings(setting_key,setting_value) VALUES
('whatsapp_channel_api_status','unofficial_connector'),
('auto_repost_enabled','0'),
('connector_retry_limit','3'),
('connector_retry_base_seconds','60'),
('connector_poll_seconds','20'),
('media_retention_days','30'),
('media_max_bytes','16777216');

INSERT IGNORE INTO whatsapp_connection(id,status) VALUES(1,'disconnected');


-- Facebook Page watcher posts table
CREATE TABLE IF NOT EXISTS fb_posts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id VARCHAR(191) NOT NULL,
  page_url VARCHAR(512) NOT NULL,
  author_name VARCHAR(255) NULL,
  content_text MEDIUMTEXT NULL,
  post_url VARCHAR(512) NULL,
  image_url TEXT NULL,
  published_at VARCHAR(128) NULL,
  is_seed TINYINT(1) NOT NULL DEFAULT 0,
  scraped_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fb_posts_post_id (post_id),
  KEY idx_fb_posts_scraped_at (scraped_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fb_pages (
  page_id       VARCHAR(64)  PRIMARY KEY,
  page_url      VARCHAR(255) NOT NULL,
  baseline_time BIGINT       NOT NULL DEFAULT 0,
  seeded_at     DATETIME     NULL
);
