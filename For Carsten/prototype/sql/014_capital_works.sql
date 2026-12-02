-- Capital works plan: the asset register and the yearly contribution that saves for replacing each asset.
-- (Level 2 – Capital works plan, 30 Nov 2026; cw-workbook-explained.md.)
CREATE TABLE IF NOT EXISTS assets (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  asset_no         VARCHAR(20) NOT NULL UNIQUE,
  name             VARCHAR(160) NOT NULL,
  group_id         INT NOT NULL,                    -- the group that looks after it
  category         VARCHAR(60) NOT NULL,            -- e.g. Water, Buildings, Roads (the "SF:" accounts)
  account_code     VARCHAR(20) NULL,                -- spending on it shows against this account
  acquired         DATE NOT NULL,
  cost             DECIMAL(12,2) NOT NULL DEFAULT 0,
  replacement_cost DECIMAL(12,2) NOT NULL,          -- what replacing it costs, in base_year money
  base_year        SMALLINT NOT NULL,               -- the year that replacement cost is from (indexed from there)
  life_years       DECIMAL(5,1) NOT NULL,
  replace_year     SMALLINT NOT NULL,               -- a prompt to look, not a deadline (can be extended)
  status           ENUM('active','gone') NOT NULL DEFAULT 'active',
  replaced_by      INT NULL,
  notes            VARCHAR(255) NULL,
  created_by       INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (group_id) REFERENCES groups_tree(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- What has been put aside for each asset, per budget year (provision to date carried in as one opening line).
CREATE TABLE IF NOT EXISTS asset_provisions (
  asset_id INT NOT NULL, fy VARCHAR(10) NOT NULL, amount DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (asset_id, fy), FOREIGN KEY (asset_id) REFERENCES assets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- What happened to an asset: checked, repaired, life extended, replaced, gone. Groups share what they know.
CREATE TABLE IF NOT EXISTS asset_events (
  id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT NOT NULL, event_date DATE NOT NULL,
  kind ENUM('checked','repaired','life_extended','replaced','gone','note') NOT NULL,
  detail VARCHAR(255) NOT NULL, amount DECIMAL(12,2) NULL, new_replace_year SMALLINT NULL,
  decision_ref VARCHAR(160) NULL, entered_by INT NOT NULL, entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (asset_id) REFERENCES assets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The Capital Works fund balance as at a date (from the accounts until Xero feeds it), for the check against provisions.
CREATE TABLE IF NOT EXISTS cw_fund_checks (
  id INT AUTO_INCREMENT PRIMARY KEY, as_at DATE NOT NULL, fund_balance DECIMAL(12,2) NOT NULL, committed DECIMAL(12,2) NOT NULL DEFAULT 0,
  source VARCHAR(120) NOT NULL, entered_by INT NOT NULL, entered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Budget lines handed over by the capital works plan: raised in full each year (saving, so no carry-forward of 'unspent').
ALTER TABLE budget_lines ADD COLUMN source VARCHAR(20) NULL;
