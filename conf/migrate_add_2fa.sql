-- Migration: add TOTP two-factor authentication columns and recovery codes
-- Safe to run multiple times (IF NOT EXISTS)

USE serverhealthcheck;

ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_secret VARCHAR(64) NULL AFTER password_hash;
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_enabled BOOLEAN NOT NULL DEFAULT FALSE AFTER totp_secret;
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_last_step BIGINT NULL AFTER totp_enabled;

CREATE TABLE IF NOT EXISTS user_recovery_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    used_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_recovery_user (user_id)
);
