CREATE DATABASE IF NOT EXISTS recap_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE recap_db;

CREATE TABLE IF NOT EXISTS recaps (
  id VARCHAR(64) NOT NULL PRIMARY KEY,
  title VARCHAR(500) NOT NULL,
  overview TEXT NOT NULL,
  transcript LONGTEXT NOT NULL,
  summary_json LONGTEXT NOT NULL,
  usage_json TEXT NULL,
  source VARCHAR(64) NOT NULL DEFAULT 'Text',
  caller_name VARCHAR(255) NULL,
  caller_number VARCHAR(64) NULL,
  call_duration INT NULL,
  created_at VARCHAR(64) NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS todos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recap_id VARCHAR(64) NOT NULL,
  position INT NOT NULL DEFAULT 0,
  task TEXT NOT NULL,
  owner VARCHAR(255) NULL,
  deadline VARCHAR(255) NULL,
  priority ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
  completed TINYINT(1) NOT NULL DEFAULT 0,
  INDEX idx_todos_recap_position (recap_id, position),
  CONSTRAINT fk_todos_recap FOREIGN KEY (recap_id)
    REFERENCES recaps(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
