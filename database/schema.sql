-- AI Voice & Text-to-Speech Platform — MySQL 8 / InnoDB / utf8mb4
-- Clean install only. Never run against a database with live data you want to keep.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  price_monthly DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  monthly_chars INT UNSIGNED NOT NULL DEFAULT 5000,
  max_chars_per_job INT UNSIGNED NOT NULL DEFAULT 1000,
  can_download TINYINT(1) NOT NULL DEFAULT 0,
  can_custom_voice TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  plan_id BIGINT UNSIGNED NULL,
  credit_balance INT NOT NULL DEFAULT 0, -- character credits; ledger is source of truth for history
  locale VARCHAR(20) NOT NULL DEFAULT 'en-IN',
  timezone VARCHAR(60) NOT NULL DEFAULT 'Asia/Kolkata',
  email_verified_at TIMESTAMP NULL,
  last_login_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_users_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE SET NULL,
  INDEX idx_users_role_status (role, status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  plan_id BIGINT UNSIGNED NOT NULL,
  status ENUM('active','past_due','cancelled','expired') NOT NULL DEFAULT 'active',
  provider VARCHAR(50) NULL,           -- NULL = assigned manually by admin (no gateway configured)
  provider_ref VARCHAR(190) NULL,
  current_period_start TIMESTAMP NULL,
  current_period_end TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_sub_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT,
  INDEX idx_sub_user_status (user_id, status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS voice_profiles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_id BIGINT UNSIGNED NULL,       -- NULL = system voice; set = user's custom voice
  name VARCHAR(120) NOT NULL,
  locale VARCHAR(20) NOT NULL,         -- BCP-47, e.g. en-IN, hi-IN
  language_name VARCHAR(80) NOT NULL,
  provider ENUM('browser','api') NOT NULL DEFAULT 'browser',
  provider_voice_id VARCHAR(190) NULL, -- ID at the TTS provider; required for downloadable audio
  gender_label VARCHAR(30) NULL,
  description VARCHAR(255) NULL,
  is_custom TINYINT(1) NOT NULL DEFAULT 0,
  is_downloadable TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_voice_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_voice_locale_active (locale, is_active),
  INDEX idx_voice_owner (owner_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS consent_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  voice_profile_id BIGINT UNSIGNED NULL,
  subject_name VARCHAR(120) NOT NULL,  -- person whose voice it is
  relationship ENUM('self','authorized_representative','licensed') NOT NULL,
  attestation TEXT NOT NULL,
  evidence_ref VARCHAR(255) NULL,      -- owner-held reference (contract/file id), never a public URL requirement
  status ENUM('active','revoked','expired') NOT NULL DEFAULT 'active',
  granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at TIMESTAMP NULL,
  revoked_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_consent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_consent_voice FOREIGN KEY (voice_profile_id) REFERENCES voice_profiles(id) ON DELETE SET NULL,
  INDEX idx_consent_user_status (user_id, status),
  INDEX idx_consent_voice_status (voice_profile_id, status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS speech_projects (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,
  body_text MEDIUMTEXT NOT NULL,
  voice_profile_id BIGINT UNSIGNED NULL,
  rate DECIMAL(3,2) NOT NULL DEFAULT 1.00,
  pitch DECIMAL(3,2) NOT NULL DEFAULT 1.00,
  status ENUM('draft','archived') NOT NULL DEFAULT 'draft',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_project_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_voice FOREIGN KEY (voice_profile_id) REFERENCES voice_profiles(id) ON DELETE SET NULL,
  INDEX idx_project_user_updated (user_id, updated_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pronunciation_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  written_form VARCHAR(120) NOT NULL,  -- e.g. Nagpur
  spoken_form VARCHAR(190) NOT NULL,   -- e.g. Naag-poor
  locale VARCHAR(20) NULL,             -- NULL = all locales
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pron_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY uq_pron_user_written_locale (user_id, written_form, locale)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS synthesis_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NULL,
  voice_profile_id BIGINT UNSIGNED NOT NULL,
  input_text MEDIUMTEXT NOT NULL,      -- text after pronunciation substitution, as sent to provider
  char_count INT UNSIGNED NOT NULL,
  credits_charged INT UNSIGNED NOT NULL DEFAULT 0,
  rate DECIMAL(3,2) NOT NULL DEFAULT 1.00,
  pitch DECIMAL(3,2) NOT NULL DEFAULT 1.00,
  output_format ENUM('mp3','wav') NOT NULL DEFAULT 'mp3',
  status ENUM('queued','processing','completed','failed','cancelled') NOT NULL DEFAULT 'queued',
  idempotency_key VARCHAR(80) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  error_code VARCHAR(80) NULL,         -- e.g. provider_not_configured, provider_error, consent_revoked
  error_message VARCHAR(500) NULL,     -- safe message only; never provider secrets
  queued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at TIMESTAMP NULL,
  completed_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_job_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_job_project FOREIGN KEY (project_id) REFERENCES speech_projects(id) ON DELETE SET NULL,
  CONSTRAINT fk_job_voice FOREIGN KEY (voice_profile_id) REFERENCES voice_profiles(id) ON DELETE RESTRICT,
  UNIQUE KEY uq_job_user_idempotency (user_id, idempotency_key),
  INDEX idx_job_status_queued (status, queued_at),
  INDEX idx_job_user_created (user_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audio_assets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  job_id BIGINT UNSIGNED NOT NULL UNIQUE,
  storage_name VARCHAR(190) NOT NULL,  -- random name inside storage/private/audio; never user input
  original_label VARCHAR(190) NOT NULL,
  mime_type VARCHAR(80) NOT NULL,
  byte_size BIGINT UNSIGNED NOT NULL,
  duration_seconds DECIMAL(10,2) NULL,
  download_count INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_asset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_asset_job FOREIGN KEY (job_id) REFERENCES synthesis_jobs(id) ON DELETE CASCADE,
  INDEX idx_asset_user_created (user_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS usage_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  job_id BIGINT UNSIGNED NULL,
  entry_type ENUM('grant','reserve','refund','admin_adjust','plan_grant') NOT NULL,
  chars_delta INT NOT NULL,            -- negative = charged, positive = granted/refunded
  balance_after INT NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ledger_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ledger_job FOREIGN KEY (job_id) REFERENCES synthesis_jobs(id) ON DELETE SET NULL,
  INDEX idx_ledger_user_created (user_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE, -- sha256 of the emailed token; raw token never stored
  expires_at TIMESTAMP NOT NULL,
  used_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  succeeded TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_email_time (email, created_at),
  INDEX idx_login_ip_time (ip_address, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS settings (
  setting_key VARCHAR(100) PRIMARY KEY,
  setting_value TEXT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(60) NULL,
  entity_id BIGINT UNSIGNED NULL,
  details VARCHAR(500) NULL,           -- no secrets, no full input text
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_audit_created (created_at),
  INDEX idx_audit_actor (actor_id, created_at)
) ENGINE=InnoDB;
