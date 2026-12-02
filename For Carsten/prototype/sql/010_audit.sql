-- Audit trail an external auditor can rely on:
-- 1. a hash chain: each entry carries a fingerprint of itself and the entry before, so any change, deletion or
--    insertion in the middle shows up when the chain is checked (tools/verify_audit.php, or the Audit trail page);
-- 2. the database refuses to change or delete entries (triggers);
-- 3. the IP address of each change, for security reviews.
ALTER TABLE audit_log ADD COLUMN ip VARCHAR(45) NULL;
ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL;
ALTER TABLE audit_log ADD COLUMN row_hash CHAR(64) NULL;

DROP TRIGGER IF EXISTS audit_log_no_update;
DROP TRIGGER IF EXISTS audit_log_no_delete;
CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit trail cannot be changed';
CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit trail cannot be deleted';

-- Read-only log-in for the external auditor.
ALTER TABLE users MODIFY role ENUM('neighbour','group','finance','secretary','admin','auditor') NOT NULL DEFAULT 'neighbour';

-- Keeping the audit trail light as it grows:
CREATE INDEX audit_action_time ON audit_log (action, happened_at);
-- the page checks only entries added since the last checked point; the full chain is checked nightly (tools/verify_audit.php)
CREATE TABLE IF NOT EXISTS audit_checkpoints (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  last_id    BIGINT NOT NULL,
  last_hash  CHAR(64) NOT NULL,
  full_check TINYINT(1) NOT NULL DEFAULT 0,
  checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
