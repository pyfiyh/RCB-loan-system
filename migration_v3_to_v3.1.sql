-- =====================================================================
-- Migration: v3 -> v3.1 (hardening pass)
-- Run this INSTEAD of schema.sql if you already have a v3 rcb_loan_db
-- with real data. Purely additive: one new table, one widened ENUM.
-- Nothing here touches existing rows.
-- =====================================================================
USE rcb_loan_db;

-- ---- loan_audit_logs: add PAYMENT as a valid action (closes an audit
-- coverage gap - repayments previously had no immutable ledger entry)
ALTER TABLE loan_audit_logs
    MODIFY action_taken ENUM('SUBMIT','APPROVE','RETURN','REJECT','DISBURSE','PAYMENT') NOT NULL;

-- ---- payment_idempotency_keys: new table for duplicate-payment protection
CREATE TABLE IF NOT EXISTS payment_idempotency_keys (
    idempotency_key VARCHAR(64) PRIMARY KEY,
    repayment_id    INT UNSIGNED NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_idempotency_repayment FOREIGN KEY (repayment_id) REFERENCES loan_repayments(id),
    INDEX idx_idempotency_repayment (repayment_id)
) ENGINE=InnoDB;
