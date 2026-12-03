-- =====================================================================
-- Migration: v1 -> v2
-- Run this INSTEAD of schema.sql if you already have a v1 rcb_loan_db
-- with real data in it. Safe to run once; re-running will error on the
-- duplicate-column/table statements (which is the intended guard).
-- =====================================================================
USE rcb_loan_db;

ALTER TABLE users
    ADD COLUMN phone_number VARCHAR(20) DEFAULT NULL AFTER email,
    ADD COLUMN failed_login_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER is_active,
    ADD COLUMN locked_until TIMESTAMP NULL DEFAULT NULL AFTER failed_login_attempts;

ALTER TABLE customers
    ADD COLUMN created_by INT UNSIGNED DEFAULT NULL AFTER branch_name,
    ADD CONSTRAINT fk_customer_created_by FOREIGN KEY (created_by) REFERENCES users(id);

CREATE TABLE IF NOT EXISTS password_resets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    token_hash      VARCHAR(255) NOT NULL,
    expires_at      TIMESTAMP NOT NULL,
    used_at         TIMESTAMP NULL DEFAULT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX idx_reset_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_otps (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    otp_hash        VARCHAR(255) NOT NULL,
    expires_at      TIMESTAMP NOT NULL,
    used_at         TIMESTAMP NULL DEFAULT NULL,
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX idx_otp_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS documents (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_type           ENUM('LOAN','CUSTOMER') NOT NULL,
    owner_id              INT UNSIGNED NOT NULL,
    uploaded_by            INT UNSIGNED NOT NULL,
    doc_type                VARCHAR(60) NOT NULL,
    original_filename        VARCHAR(255) NOT NULL,
    stored_filename           VARCHAR(255) NOT NULL,
    mime_type                  VARCHAR(100) NOT NULL,
    file_size_bytes              INT UNSIGNED NOT NULL,
    uploaded_at                   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_doc_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users(id),
    INDEX idx_doc_owner (owner_type, owner_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    loan_id         INT UNSIGNED DEFAULT NULL,
    channel         ENUM('EMAIL','SMS','IN_APP') NOT NULL,
    subject         VARCHAR(150) NOT NULL,
    message         TEXT NOT NULL,
    status          ENUM('SENT','FAILED') NOT NULL DEFAULT 'SENT',
    is_read         TINYINT(1) NOT NULL DEFAULT 0,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_notif_loan FOREIGN KEY (loan_id) REFERENCES loans(id),
    INDEX idx_notif_user_read (user_id, is_read),
    INDEX idx_notif_created (created_at)
) ENGINE=InnoDB;
