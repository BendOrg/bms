-- Tax: interest received (for the July–June return), term deposits (so no interest is missed), PAYG instalments, returns.
-- (Level 2 – Tax, 30 Nov 2026.) Strata/community bodies: only interest is assessable under the principle of mutuality.
CREATE TABLE IF NOT EXISTS interest_receipts (
  id INT AUTO_INCREMENT PRIMARY KEY, received DATE NOT NULL, amount DECIMAL(12,2) NOT NULL, source VARCHAR(120) NOT NULL,
  term_deposit_id INT NULL, entered_by INT NOT NULL, entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (received)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS term_deposits (
  id INT AUTO_INCREMENT PRIMARY KEY, bank VARCHAR(80) NOT NULL, amount DECIMAL(12,2) NOT NULL, rate DECIMAL(6,3) NOT NULL,
  start_date DATE NOT NULL, maturity DATE NOT NULL, status ENUM('running','matured','rolled_over','closed') NOT NULL DEFAULT 'running',
  note VARCHAR(160) NULL, entered_by INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS payg_instalments (
  id INT AUTO_INCREMENT PRIMARY KEY, tax_year VARCHAR(9) NOT NULL, quarter TINYINT NOT NULL, due DATE NOT NULL,
  amount DECIMAL(12,2) NULL, paid_on DATE NULL, paid_ref VARCHAR(80) NULL, UNIQUE KEY (tax_year, quarter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS tax_returns (
  tax_year VARCHAR(9) PRIMARY KEY, interest DECIMAL(12,2) NULL, other_income DECIMAL(12,2) NULL, tax_payable DECIMAL(12,2) NULL,
  lodged_on DATE NULL, method VARCHAR(40) NULL, lodged_by VARCHAR(80) NULL, note VARCHAR(255) NULL, entered_by INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
