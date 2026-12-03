-- =====================================================================
-- RCB Loan Tracking & Approval System — Schema v3
-- Database Schema for Ghanaian Rural and Community Banks (RCBs)
-- Target: MySQL / MariaDB (XAMPP)
--
-- v3 adds: disbursement + repayment schedule tracking (loan_repayments),
-- configurable grace period / overdue penalty (system_settings), and
-- relaxes customers.date_of_birth / gender / ghana_post_address to
-- nullable plus drops the strict Ghana Card format CHECK so bulk CSV
-- imports of legacy customer records don't fail on missing/non-standard
-- fields. If you already ran v2's schema.sql and have data to keep, use
-- migration_v2_to_v3.sql instead of this file.
-- =====================================================================

DROP DATABASE IF EXISTS rcb_loan_db;
CREATE DATABASE rcb_loan_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE rcb_loan_db;

SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- Table: users
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    staff_id            VARCHAR(20)  NOT NULL UNIQUE,
    username            VARCHAR(50)  NOT NULL UNIQUE,
    password_hash       VARCHAR(255) NOT NULL,
    full_name           VARCHAR(120) NOT NULL,
    email               VARCHAR(150) NOT NULL UNIQUE,
    phone_number        VARCHAR(20)  DEFAULT NULL,
    role                ENUM(
                            'BRANCH_CREDIT_OFFICER',
                            'BRANCH_MANAGER',
                            'HO_CREDIT_OFFICER',
                            'RISK_COMPLIANCE',
                            'CEO',
                            'BOARD_OF_DIRECTORS',
                            'SYSTEM_ADMIN'
                        ) NOT NULL,
    branch_name         VARCHAR(100) DEFAULT NULL,
    is_active           TINYINT(1)  NOT NULL DEFAULT 1,
    failed_login_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until           TIMESTAMP NULL DEFAULT NULL,
    created_at          TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_users_role (role)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: password_resets
-- ---------------------------------------------------------------------
CREATE TABLE password_resets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    token_hash      VARCHAR(255) NOT NULL,
    expires_at      TIMESTAMP NOT NULL,
    used_at         TIMESTAMP NULL DEFAULT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX idx_reset_user (user_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: login_otps
-- Kept for schema completeness / future re-enabling of the second
-- factor; login.php currently signs a user in directly after the
-- password check without issuing one (disabled at the bank's request).
-- ---------------------------------------------------------------------
CREATE TABLE login_otps (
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

-- ---------------------------------------------------------------------
-- Table: customers
-- date_of_birth / gender / ghana_post_address are nullable as of v3 so
-- bulk CSV imports of legacy customers (which won't have full KYC on
-- day one) don't fail; they can be completed later via customers.php.
-- ---------------------------------------------------------------------
CREATE TABLE customers (
    id                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_code           VARCHAR(20)  NOT NULL UNIQUE,
    full_name               VARCHAR(150) NOT NULL,
    date_of_birth           DATE         NULL,
    gender                  ENUM('MALE','FEMALE') NULL,
    ghana_card_pin          VARCHAR(30)  NOT NULL UNIQUE
                             COMMENT 'Format GHA-123456789-0 for new KYC intake; bulk-imported legacy IDs may not match',
    ghana_post_address      VARCHAR(15)  NULL
                             COMMENT 'Format CC-123-4567',
    phone_number             VARCHAR(20)  NOT NULL,
    email                    VARCHAR(150) DEFAULT NULL,
    residential_address      VARCHAR(255) NOT NULL,
    occupation                VARCHAR(100) DEFAULT NULL,
    employment_status          VARCHAR(60) DEFAULT NULL COMMENT 'e.g. Employed, Self-Employed, Unemployed - from CSV import',
    monthly_income            DECIMAL(15,2) DEFAULT NULL,
    next_of_kin_name           VARCHAR(150) DEFAULT NULL,
    next_of_kin_phone          VARCHAR(20)  DEFAULT NULL,
    branch_name                 VARCHAR(100) NOT NULL,
    created_by                  INT UNSIGNED DEFAULT NULL,
    created_at                  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                          ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_customer_created_by FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT chk_ghana_post_format
        CHECK (ghana_post_address REGEXP '^[A-Z]{2}-[0-9]{3}-[0-9]{4}$'),
    INDEX idx_customers_name (full_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: loans
-- v3 adds disbursement tracking and the expected-repayment figures
-- captured once at disbursement time (so KPI totals never drift from
-- what the amortization schedule said on the day the loan went live).
-- ---------------------------------------------------------------------
CREATE TABLE loans (
    id                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_reference          VARCHAR(30)  NOT NULL UNIQUE
                             COMMENT 'e.g. RCB-LN-2026-0001',
    customer_id             INT UNSIGNED NOT NULL,
    principal_amount        DECIMAL(15,2) NOT NULL,
    interest_rate           DECIMAL(5,2)  NOT NULL COMMENT 'Annual percentage',
    duration_months         SMALLINT UNSIGNED NOT NULL,
    loan_purpose             VARCHAR(255) NOT NULL,
    collateral_description    TEXT DEFAULT NULL,

    status                   ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    current_stage_role        ENUM(
                                'BRANCH_CREDIT_OFFICER',
                                'BRANCH_MANAGER',
                                'HO_CREDIT_OFFICER',
                                'RISK_COMPLIANCE',
                                'CEO',
                                'BOARD_OF_DIRECTORS'
                             ) NOT NULL,
    requires_board_approval    TINYINT(1) NOT NULL DEFAULT 0,

    disbursed_at                DATETIME NULL,
    disbursed_by                 INT UNSIGNED NULL COMMENT 'Staff member who recorded disbursement',
    total_interest_expected       DECIMAL(15,2) NULL COMMENT 'Snapshotted from the amortization schedule at disbursement',
    total_repayment_expected       DECIMAL(15,2) NULL,
    monthly_installment              DECIMAL(15,2) NULL,

    branch_name                VARCHAR(100) NOT NULL,
    created_by                 INT UNSIGNED NOT NULL COMMENT 'Originating BCO user id',
    created_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_loans_customer FOREIGN KEY (customer_id) REFERENCES customers(id),
    CONSTRAINT fk_loans_created_by FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT fk_loans_disbursed_by FOREIGN KEY (disbursed_by) REFERENCES users(id),
    CONSTRAINT chk_principal_positive CHECK (principal_amount > 0),
    INDEX idx_loans_status_stage (status, current_stage_role),
    INDEX idx_loans_branch (branch_name),
    INDEX idx_loans_created_at (created_at),
    INDEX idx_loans_disbursed_at (disbursed_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: loan_audit_logs — append-only, non-repudiation ledger
-- v3.1 adds PAYMENT as a sixth action type, closing an audit-coverage
-- gap: recording a repayment previously updated loan_repayments only,
-- with no immutable trail in this ledger.
-- ---------------------------------------------------------------------
CREATE TABLE loan_audit_logs (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_id             INT UNSIGNED NOT NULL,
    action_by_user_id   INT UNSIGNED NOT NULL,
    action_by_role      VARCHAR(30)  NOT NULL,
    action_taken        ENUM('SUBMIT','APPROVE','RETURN','REJECT','DISBURSE','PAYMENT') NOT NULL,
    previous_status      VARCHAR(30) NOT NULL,
    new_status            VARCHAR(30) NOT NULL,
    comments               TEXT NOT NULL,
    action_timestamp        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_audit_loan FOREIGN KEY (loan_id) REFERENCES loans(id),
    CONSTRAINT fk_audit_user FOREIGN KEY (action_by_user_id) REFERENCES users(id),
    INDEX idx_audit_loan (loan_id),
    INDEX idx_audit_timestamp (action_timestamp)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: loan_repayments
-- One row per installment, generated from the amortization schedule at
-- disbursement time. status is refreshed lazily (see
-- RepaymentService::refreshOverdueStatuses()) rather than via a cron -
-- any page that reads repayment data recalculates OVERDUE first.
-- ---------------------------------------------------------------------
CREATE TABLE loan_repayments (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_id             INT UNSIGNED NOT NULL,
    installment_number  SMALLINT UNSIGNED NOT NULL,
    due_date            DATE NOT NULL,
    principal_due       DECIMAL(15,2) NOT NULL,
    interest_due        DECIMAL(15,2) NOT NULL,
    amount_due          DECIMAL(15,2) NOT NULL,
    amount_paid         DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    penalty_amount       DECIMAL(15,2) NOT NULL DEFAULT 0.00
                          COMMENT 'Applied once an installment passes the grace period unpaid',
    paid_date             DATE NULL,
    status                 ENUM('PENDING','PARTIAL','PAID','OVERDUE') NOT NULL DEFAULT 'PENDING',
    recorded_by             INT UNSIGNED NULL COMMENT 'Staff member who last recorded a payment on this installment',
    created_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_repayment_loan FOREIGN KEY (loan_id) REFERENCES loans(id),
    CONSTRAINT fk_repayment_recorded_by FOREIGN KEY (recorded_by) REFERENCES users(id),
    UNIQUE KEY uq_loan_installment (loan_id, installment_number),
    INDEX idx_repayment_status (status),
    INDEX idx_repayment_due_date (due_date)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: payment_idempotency_keys
-- v3.1. Closes a real duplicate-payment gap: row-level locking
-- (SELECT ... FOR UPDATE) already prevents concurrent double-processing,
-- but not a genuine duplicate submission (double-click, retried request)
-- arriving as two separate, sequential, individually-valid transactions.
-- The client generates one key per rendered "Record Payment" action;
-- the server inserts it here FIRST, inside the same transaction as the
-- payment - a second submission with the same key hits the PRIMARY KEY
-- and is recognized as a duplicate rather than applied twice.
-- ---------------------------------------------------------------------
CREATE TABLE payment_idempotency_keys (
    idempotency_key VARCHAR(64) PRIMARY KEY,
    repayment_id    INT UNSIGNED NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_idempotency_repayment FOREIGN KEY (repayment_id) REFERENCES loan_repayments(id),
    INDEX idx_idempotency_repayment (repayment_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: system_settings
-- Simple key/value configuration store, editable from settings.php
-- (SYSTEM_ADMIN only) rather than hard-coded in the application.
-- ---------------------------------------------------------------------
CREATE TABLE system_settings (
    setting_key     VARCHAR(60) PRIMARY KEY,
    setting_value   VARCHAR(255) NOT NULL,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by      INT UNSIGNED NULL,
    CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: documents
-- ---------------------------------------------------------------------
CREATE TABLE documents (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    owner_type           ENUM('LOAN','CUSTOMER') NOT NULL,
    owner_id              INT UNSIGNED NOT NULL,
    uploaded_by            INT UNSIGNED NOT NULL,
    doc_type                VARCHAR(60) NOT NULL COMMENT 'e.g. GHANA_CARD_FRONT, COLLATERAL_VALUATION',
    original_filename        VARCHAR(255) NOT NULL,
    stored_filename           VARCHAR(255) NOT NULL COMMENT 'Randomized name on disk - never trust original_filename for paths',
    mime_type                  VARCHAR(100) NOT NULL,
    file_size_bytes              INT UNSIGNED NOT NULL,
    uploaded_at                   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_doc_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users(id),
    INDEX idx_doc_owner (owner_type, owner_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Table: notifications
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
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

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- SEED DATA — password for every seeded user below is: Password@123
-- =====================================================================
INSERT INTO users (staff_id, username, password_hash, full_name, email, phone_number, role, branch_name) VALUES
('BCO-001', 'ama.owusu',    '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Ama Owusu',      'ama.owusu@rcb.gh',      '0244000101', 'BRANCH_CREDIT_OFFICER', 'Kumasi Branch'),
('BM-001',  'kojo.mensah',  '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Kojo Mensah',    'kojo.mensah@rcb.gh',    '0244000102', 'BRANCH_MANAGER',        'Kumasi Branch'),
('HOC-001', 'efua.asante',  '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Efua Asante',    'efua.asante@rcb.gh',    '0244000103', 'HO_CREDIT_OFFICER',     'Head Office'),
('RC-001',  'yaw.boateng',  '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Yaw Boateng',    'yaw.boateng@rcb.gh',    '0244000104', 'RISK_COMPLIANCE',       'Head Office'),
('CEO-001', 'abena.darko',  '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Abena Darko',    'abena.darko@rcb.gh',    '0244000105', 'CEO',                   'Head Office'),
('BOD-001', 'kwame.addo',   '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'Kwame Addo',     'kwame.addo@rcb.gh',     '0244000106', 'BOARD_OF_DIRECTORS',    'Head Office'),
('ADM-001', 'admin',        '$2b$12$XjB77FHdZTDHBxQafXXwBu.G9p2xsQ/xycG4lHOBPWgCWDbGesbXq', 'System Admin',  'admin@rcb.gh',          '0244000107', 'SYSTEM_ADMIN',          'Head Office');

INSERT INTO customers
    (customer_code, full_name, date_of_birth, gender, ghana_card_pin, ghana_post_address,
     phone_number, email, residential_address, occupation, employment_status, monthly_income,
     next_of_kin_name, next_of_kin_phone, branch_name, created_by)
VALUES
('CUST-0001', 'Kwabena Osei',  '1985-04-12', 'MALE',   'GHA-123456789-0', 'AK-039-5028',
 '0244000111', 'kwabena.osei@example.com', 'Ashtown, Kumasi', 'Trader', 'Self-Employed', 3500.00,
 'Adjoa Osei', '0244000222', 'Kumasi Branch', 1),
('CUST-0002', 'Adwoa Serwaa',  '1990-11-02', 'FEMALE', 'GHA-987654321-1', 'CC-123-4567',
 '0209000333', 'adwoa.serwaa@example.com', 'Osu, Accra', 'Seamstress', 'Self-Employed', 2200.00,
 'Yaw Serwaa', '0209000444', 'Kumasi Branch', 1);

INSERT INTO loans
    (loan_reference, customer_id, principal_amount, interest_rate, duration_months,
     loan_purpose, collateral_description, status, current_stage_role,
     requires_board_approval, branch_name, created_by)
VALUES
('RCB-LN-2026-0001', 1, 15000.00, 24.00, 12, 'Working capital for trading business',
 'Shop inventory valued at GHS 20,000', 'PENDING', 'BRANCH_MANAGER', 0, 'Kumasi Branch', 1),
('RCB-LN-2026-0002', 2, 75000.00, 22.50, 36, 'Purchase of industrial sewing equipment',
 'Equipment + landed property title deed', 'PENDING', 'BRANCH_MANAGER', 1, 'Kumasi Branch', 1);

INSERT INTO loan_audit_logs
    (loan_id, action_by_user_id, action_by_role, action_taken, previous_status, new_status, comments)
VALUES
(1, 1, 'BRANCH_CREDIT_OFFICER', 'SUBMIT', 'DRAFT', 'PENDING:BRANCH_MANAGER',
 'Initial submission. All KYC documents verified and attached.'),
(2, 1, 'BRANCH_CREDIT_OFFICER', 'SUBMIT', 'DRAFT', 'PENDING:BRANCH_MANAGER',
 'Initial submission. Collateral valuation report attached, exceeds board threshold.');

INSERT INTO system_settings (setting_key, setting_value) VALUES
('grace_period_days', '7'),
('overdue_penalty_rate_percent', '2.00');
