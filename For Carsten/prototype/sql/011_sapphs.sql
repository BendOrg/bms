-- Sapphs (BVLETS sapphires). Sapphs stay out of the accounting software: the BMS keeps the list of what's due and
-- paid, the sapphs keeper records each transaction in BVLETS (in LETS the one owed records it) and checks the BVLETS
-- statement against the BMS every quarter. (Level 2 – Sapphs, 29 Nov 2026.)

-- Each person's choice for paying unworked hours: dollars (default, no row needed) or sapphs. Dated, so a period
-- uses the choice in force at its end, and history is kept.
CREATE TABLE IF NOT EXISTS payment_choices (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  person_id    INT NOT NULL,
  currency     ENUM('dollars','sapphs') NOT NULL,
  lets_account VARCHAR(20) NULL,           -- their BVLETS account, needed to record the transaction
  from_date    DATE NOT NULL,
  entered_by   INT NOT NULL,
  entered_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bend's sapphs: every movement, positive = to Bend, negative = from Bend.
CREATE TABLE IF NOT EXISTS sapphs_ledger (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  tx_date       DATE NOT NULL,
  kind          ENUM('opening','wh_shortfall','charge','work_contract','levy','membership','adjustment') NOT NULL,
  person_id     INT NULL,
  amount        DECIMAL(10,2) NOT NULL,
  description   VARCHAR(255) NOT NULL,
  period_start  DATE NULL,                 -- work-hours period, for shortfall charges
  project_id    INT NULL,                  -- what a work contract was for (project reporting)
  decision_ref  VARCHAR(160) NULL,         -- approval for work contracts and adjustments
  bvlets_status ENUM('to_record','recorded') NOT NULL DEFAULT 'to_record',
  bvlets_ref    VARCHAR(60) NULL,
  recorded_by   INT NULL, recorded_at DATETIME NULL,
  related_id    INT NULL,                  -- e.g. the levy belongs to this entry
  created_by    INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  withdrawn_at  DATETIME NULL, withdrawn_by INT NULL, withdrawn_reason VARCHAR(160) NULL,
  INDEX (bvlets_status), INDEX (person_id), INDEX (tx_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quarterly check of the BVLETS statement against the BMS.
CREATE TABLE IF NOT EXISTS sapphs_reconciliations (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  statement_date    DATE NOT NULL,
  statement_balance DECIMAL(10,2) NOT NULL,
  bms_balance       DECIMAL(10,2) NOT NULL,
  note              VARCHAR(255) NULL,
  checked_by        INT NOT NULL, checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users MODIFY role ENUM('neighbour','group','finance','secretary','admin','auditor','sapphs') NOT NULL DEFAULT 'neighbour';
