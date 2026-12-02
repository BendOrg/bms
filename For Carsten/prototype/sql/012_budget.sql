-- Budget & levies: the backbone. One budget year (May–April), lines per group/team/project and fund, the
-- carry-forward rule (levy = new budget − last year's unspent), the split by unit entitlement / per household,
-- versions (100/200/300/400…), the levy roll, changes after the AGM, and actuals from the accounting software.
-- (Level 2 – Budget & levies, 29 Nov 2026; budget-workbook-explained.md.)

CREATE TABLE IF NOT EXISTS funds (
  code    VARCHAR(10) PRIMARY KEY,           -- admin, land, cw
  name    VARCHAR(60) NOT NULL,
  levied  TINYINT(1) NOT NULL DEFAULT 1,     -- Land fund: funded from hay and produce, not levied
  sort    INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS budget_years (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  fy              VARCHAR(10) NOT NULL UNIQUE,         -- FY28 = 1 May 2027 – 30 Apr 2028
  start_date      DATE NOT NULL, end_date DATE NOT NULL,
  agm_date        DATE NULL,
  status          ENUM('draft','proposed','adopted','closed') NOT NULL DEFAULT 'draft',
  proposed_ref    VARCHAR(160) NULL,                    -- e.g. "CC agreed the draft, 12 Apr 2027"
  adopted_ref     VARCHAR(160) NULL,                    -- e.g. "AGM 15 May 2027, consensus"
  adopted_at      DATETIME NULL, adopted_by INT NULL,
  households_date DATE NULL,                            -- households counted on this day (levy roll)
  waste_total     DECIMAL(10,2) NOT NULL DEFAULT 0,     -- council waste bill for the year
  waste_na_share  DECIMAL(10,2) NOT NULL DEFAULT 0,     -- the NA's own share (in the CC budget)
  created_by      INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS budget_lines (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  year_id      INT NOT NULL,
  line_code    VARCHAR(30) NOT NULL,                 -- stays the same from year to year (links years and projects)
  group_id     INT NOT NULL,
  name         VARCHAR(120) NOT NULL,
  fund_code    VARCHAR(10) NOT NULL,
  account_code VARCHAR(20) NULL,                     -- accounting software account (actuals come in by account)
  kind         ENUM('expense','income') NOT NULL DEFAULT 'expense',   -- income (e.g. interest) reduces the levy
  split_mode   ENUM('fixed','prorata') NOT NULL DEFAULT 'fixed',
  split_ue     DECIMAL(5,4) NULL,                    -- share raised by unit entitlement (0–1); the rest per household
  prev_budget  DECIMAL(12,2) NOT NULL DEFAULT 0,     -- last year's budget (carried over, not typed)
  prev_levy    DECIMAL(12,2) NOT NULL DEFAULT 0,     -- last year's levy (carried over)
  estimate     DECIMAL(12,2) NOT NULL DEFAULT 0,     -- expected further spending before last year ends
  new_budget   DECIMAL(12,2) NOT NULL DEFAULT 0,     -- what the group asks for
  special      TINYINT(1) NOT NULL DEFAULT 0,        -- special project
  note         VARCHAR(255) NULL,
  sort         INT NOT NULL DEFAULT 0,
  UNIQUE KEY (year_id, line_code),
  UNIQUE KEY (year_id, account_code),
  FOREIGN KEY (year_id) REFERENCES budget_years(id),
  FOREIGN KEY (group_id) REFERENCES groups_tree(id),
  FOREIGN KEY (fund_code) REFERENCES funds(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Adjustments to a line's new budget, each with its reason (instead of "+5,000" hidden in a formula).
CREATE TABLE IF NOT EXISTS budget_adjustments (
  id INT AUTO_INCREMENT PRIMARY KEY, line_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL, reason VARCHAR(200) NOT NULL,
  created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (line_id) REFERENCES budget_lines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Frozen versions (like the 100/200/300/400 workbooks), to compare drafts and keep what was presented.
CREATE TABLE IF NOT EXISTS budget_versions (
  id INT AUTO_INCREMENT PRIMARY KEY, year_id INT NOT NULL, number INT NOT NULL, label VARCHAR(120) NOT NULL,
  snapshot_json MEDIUMTEXT NOT NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY (year_id, number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Changes after the AGM: moving budget between lines (or adding to one). Group convenor within a group, CC across groups.
CREATE TABLE IF NOT EXISTS budget_changes (
  id INT AUTO_INCREMENT PRIMARY KEY, year_id INT NOT NULL,
  from_line_id INT NULL, to_line_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL,
  reason VARCHAR(200) NOT NULL, approval ENUM('group','cc') NOT NULL, decision_ref VARCHAR(160) NULL,
  approved_by INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Waste: households with extra bins pay those on top.
CREATE TABLE IF NOT EXISTS waste_extras (
  id INT AUTO_INCREMENT PRIMARY KEY, year_id INT NOT NULL, household_id INT NOT NULL, amount DECIMAL(10,2) NOT NULL, note VARCHAR(160) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Actuals from the accounting software (CSV of account totals) – each import kept; the latest one per year counts.
CREATE TABLE IF NOT EXISTS budget_actual_imports (
  id INT AUTO_INCREMENT PRIMARY KEY, year_id INT NOT NULL, as_at DATE NOT NULL, source VARCHAR(80) NOT NULL,
  rows_count INT NOT NULL, total DECIMAL(12,2) NOT NULL, unmatched TEXT NULL,
  imported_by INT NOT NULL, imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS budget_actual_rows (
  import_id INT NOT NULL, account_code VARCHAR(20) NOT NULL, amount DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (import_id, account_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Projects (work hours now, expense claims later) belong to a budget line – by code, so the link carries over each year.
ALTER TABLE projects ADD COLUMN budget_line_code VARCHAR(30) NULL;
