-- Reporting: fund statements, the interest share-out by a written rule, and the check that funds = net assets.
-- (Level 2 – Reporting, 29 Nov 2026.)
CREATE TABLE IF NOT EXISTS account_map (            -- which fund each account belongs to, and what kind it is
  account_code VARCHAR(20) PRIMARY KEY,
  name         VARCHAR(120) NOT NULL,
  fund_code    VARCHAR(10) NOT NULL,
  kind         ENUM('income','expense','interest') NOT NULL,
  FOREIGN KEY (fund_code) REFERENCES funds(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS fund_openings (           -- each fund's balance at the start of a year (from the AGM accounts)
  fy VARCHAR(10) NOT NULL, fund_code VARCHAR(10) NOT NULL, amount DECIMAL(12,2) NOT NULL, source VARCHAR(160) NOT NULL,
  entered_by INT NOT NULL, entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (fy, fund_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS balance_checks (          -- balance sheet figures from the accounts, for "funds = net assets (excluding sapphs)"
  id INT AUTO_INCREMENT PRIMARY KEY, as_at DATE NOT NULL,
  cash DECIMAL(12,2) NOT NULL, debtors DECIMAL(12,2) NOT NULL, other_assets DECIMAL(12,2) NOT NULL DEFAULT 0,
  creditors DECIMAL(12,2) NOT NULL, tax_payable DECIMAL(12,2) NOT NULL, other_liabilities DECIMAL(12,2) NOT NULL DEFAULT 0,
  source VARCHAR(160) NOT NULL, entered_by INT NOT NULL, entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
