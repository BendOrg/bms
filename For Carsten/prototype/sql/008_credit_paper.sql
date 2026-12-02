-- Electricity: credit for net producers, carried to later bills or refunded (setting elec.net_credit).
ALTER TABLE elec_bills ADD COLUMN credit_in DECIMAL(10,2) NOT NULL DEFAULT 0;   -- credit from earlier bills used on this one
ALTER TABLE elec_bills ADD COLUMN due DECIMAL(10,2) NULL;                         -- net − credit_in; below 0 = credit left
ALTER TABLE elec_bills ADD COLUMN refunded_at DATETIME NULL;                      -- credit paid out: stops it carrying forward
ALTER TABLE elec_bills ADD COLUMN refunded_by INT NULL;
ALTER TABLE elec_bills ADD COLUMN refund_ref VARCHAR(80) NULL;

-- Work hours on paper: each sheet handed in is logged, its lines entered against it, then checked off.
CREATE TABLE IF NOT EXISTS wh_paper_sheets (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  ref           VARCHAR(20) NOT NULL UNIQUE,            -- e.g. P-2027-004, written on the sheet
  person_id     INT NOT NULL,                           -- whose sheet
  received_date DATE NOT NULL,                          -- counts for the cut-off, not the typing date
  received_by   INT NOT NULL,
  hours_on_sheet DECIMAL(6,2) NULL,                     -- total written on the sheet, to check against
  status        ENUM('to_enter','entered') NOT NULL DEFAULT 'to_enter',
  checked_by    INT NULL, checked_at DATETIME NULL,
  scan          VARCHAR(120) NULL,                      -- optional photo or scan of the sheet
  note          VARCHAR(255) NULL,
  FOREIGN KEY (person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE wh_entries ADD COLUMN paper_sheet_id INT NULL;
