-- Public holidays (for business-day counts such as the AER pay-by minimum). Kept as data, checked yearly.
CREATE TABLE IF NOT EXISTS public_holidays (
  holiday_date DATE PRIMARY KEY,
  name         VARCHAR(80) NOT NULL,
  note         VARCHAR(160) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Group roles: who convenes or belongs to a group (for approving tasks and own ideas).
ALTER TABLE person_groups ADD COLUMN group_role ENUM('member','convenor') NOT NULL DEFAULT 'member';

-- Own ideas with two-member approval: the first "yes" waits for a second member.
ALTER TABLE tasks ADD COLUMN first_yes_by INT NULL;
ALTER TABLE tasks ADD COLUMN meeting_ref VARCHAR(160) NULL;

-- Carry-over: hours that count in another period than the one they were worked in.
ALTER TABLE wh_entries ADD COLUMN count_in_period DATE NULL;   -- start date of the period they count in

-- Real log-ins.
ALTER TABLE users ADD COLUMN password_hash VARCHAR(255) NULL;
ALTER TABLE users ADD COLUMN failed_logins INT NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN locked_until DATETIME NULL;

-- One-time links for choosing a password (nobody else ever sees or types it).
ALTER TABLE users ADD COLUMN setpw_token_hash CHAR(64) NULL;
ALTER TABLE users ADD COLUMN setpw_expires DATETIME NULL;
ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL;
ALTER TABLE users ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1;
