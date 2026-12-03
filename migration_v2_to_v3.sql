-- =====================================================================
-- Migration: v2 -> v3
-- Run this INSTEAD of schema.sql if you already have a v2 rcb_loan_db
-- with real data. Safe to run once.
-- =====================================================================
USE rcb_loan_db;

-- ---- customers: relax required fields for CSV import, add employment_status
ALTER TABLE customers
    MODIFY date_of_birth DATE NULL,
    MODIFY gender ENUM('MALE','FEMALE') NULL,
    MODIFY ghana_post_address VARCHAR(15) NULL,
    MODIFY ghana_card_pin VARCHAR(30) NOT NULL,
    ADD COLUMN employment_status VARCHAR(60) DEFAULT NULL AFTER occupation;

-- Drop the strict Ghana Card format CHECK so bulk-imported legacy IDs
-- (which may not match GHA-123456789-0) don't reject the whole import.
-- MariaDB names CHECK constraints as given at CREATE TABLE time; if this
-- errors with "check constraint does not exist", your server may have
-- ignored CHECK constraints entirely pre-10.2 - safe to skip in that case.
ALTER TABLE customers DROP CHECK chk_ghana_card_format;

-- ---- loans: disbursement + expected-repayment snapshot columns
ALTER TABLE loans
    ADD COLUMN disbursed_at DATETIME NULL AFTER requires_board_approval,
    ADD COLUMN disbursed_by INT UNSIGNED NULL AFTER disbursed_at,
    ADD COLUMN total_interest_expected DECIMAL(15,2) NULL AFTER disbursed_by,
    ADD COLUMN total_repayment_expected DECIMAL(15,2) NULL AFTER total_interest_expected,
    ADD COLUMN monthly_installment DECIMAL(15,2) NULL AFTER total_repayment_expected,
    ADD CONSTRAINT fk_loans_disbursed_by FOREIGN KEY (disbursed_by) REFERENCES users(id),
    ADD INDEX idx_loans_disbursed_at (disbursed_at);

-- ---- loan_audit_logs: add DISBURSE as a valid action
ALTER TABLE loan_audit_logs
    MODIFY action_taken ENUM('SUBMIT','APPROVE','RETURN','REJECT','DISBURSE') NOT NULL;

-- ---- loan_repayments: new table
CREATE TABLE IF NOT EXISTS loan_repayments (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_id             INT UNSIGNED NOT NULL,
    installment_number  SMALLINT UNSIGNED NOT NULL,
    due_date            DATE NOT NULL,
    principal_due       DECIMAL(15,2) NOT NULL,
    interest_due        DECIMAL(15,2) NOT NULL,
    amount_due          DECIMAL(15,2) NOT NULL,
    amount_paid         DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    penalty_amount       DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    paid_date             DATE NULL,
    status                 ENUM('PENDING','PARTIAL','PAID','OVERDUE') NOT NULL DEFAULT 'PENDING',
    recorded_by             INT UNSIGNED NULL,
    created_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_repayment_loan FOREIGN KEY (loan_id) REFERENCES loans(id),
    CONSTRAINT fk_repayment_recorded_by FOREIGN KEY (recorded_by) REFERENCES users(id),
    UNIQUE KEY uq_loan_installment (loan_id, installment_number),
    INDEX idx_repayment_status (status),
    INDEX idx_repayment_due_date (due_date)
) ENGINE=InnoDB;

-- ---- system_settings: new table + defaults
CREATE TABLE IF NOT EXISTS system_settings (
    setting_key     VARCHAR(60) PRIMARY KEY,
    setting_value   VARCHAR(255) NOT NULL,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by      INT UNSIGNED NULL,
    CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
('grace_period_days', '7'),
('overdue_penalty_rate_percent', '2.00');
