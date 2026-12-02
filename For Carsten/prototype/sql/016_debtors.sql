-- Money owed to Bend: what is outstanding (from the accounting software's aged receivables, until Xero feeds it),
-- the steps the debtors policy sets, and payment plans within the Act (s 90–91A; Regulation cl 17I–19).
CREATE TABLE IF NOT EXISTS receivable_imports (
  id INT AUTO_INCREMENT PRIMARY KEY, as_at DATE NOT NULL, source VARCHAR(120) NOT NULL, rows_count INT NOT NULL, total DECIMAL(12,2) NOT NULL,
  imported_by INT NOT NULL, imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS receivables (
  id INT AUTO_INCREMENT PRIMARY KEY, import_id INT NOT NULL,
  contact VARCHAR(120) NOT NULL,                      -- as in the accounting software
  invoice_no VARCHAR(40) NOT NULL, kind ENUM('levy','electricity','workhours','other') NOT NULL DEFAULT 'other',
  issued DATE NOT NULL, due DATE NOT NULL, outstanding DECIMAL(12,2) NOT NULL,
  INDEX (import_id, contact), FOREIGN KEY (import_id) REFERENCES receivable_imports(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS debt_steps (                 -- what was done, per contact (the policy's steps, or a note)
  id INT AUTO_INCREMENT PRIMARY KEY, contact VARCHAR(120) NOT NULL, step_days INT NULL, step VARCHAR(160) NOT NULL,
  note VARCHAR(255) NULL, done_by INT NOT NULL, done_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (contact)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS payment_plans (
  id INT AUTO_INCREMENT PRIMARY KEY, contact VARCHAR(120) NOT NULL,
  amount DECIMAL(12,2) NOT NULL, instalment DECIMAL(12,2) NOT NULL, frequency ENUM('weekly','fortnightly','monthly') NOT NULL DEFAULT 'monthly',
  first_payment DATE NULL, months INT NOT NULL, interest_note VARCHAR(160) NULL,
  requested_on DATE NOT NULL, decided_on DATE NULL,
  status ENUM('requested','agreed','refused','completed','ended') NOT NULL DEFAULT 'requested',
  refusal_reason VARCHAR(255) NULL, decided_by INT NULL, decision_ref VARCHAR(160) NULL,
  created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (contact)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Longer setting values (e.g. letter texts).
ALTER TABLE policy_settings MODIFY value TEXT NOT NULL;
