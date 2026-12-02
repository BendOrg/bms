-- Electricity module.
ALTER TABLE households ADD COLUMN elec_meter_id VARCHAR(40) NULL;          -- meter identifier, printed on the bill
ALTER TABLE households ADD COLUMN elec_solar TINYINT(1) NOT NULL DEFAULT 0;  -- has an inverter; credited for production
ALTER TABLE households ADD COLUMN elec_shared_credit TINYINT(1) NOT NULL DEFAULT 0; -- credited a share of the shared (BENCH) solar and batteries instead of own production
ALTER TABLE households ADD COLUMN elec_portal TINYINT(1) NOT NULL DEFAULT 0; -- read from an inverter portal export (e.g. Solax)

-- Community meters: part of the balance, not invoiced.
CREATE TABLE IF NOT EXISTS elec_community (
  code           VARCHAR(20) PRIMARY KEY,     -- e.g. NH, Shed
  label          VARCHAR(80) NOT NULL,
  has_meter      TINYINT(1) NOT NULL DEFAULT 1,
  has_inverter   TINYINT(1) NOT NULL DEFAULT 1,
  inverter_unit  ENUM('kWh','MWh') NOT NULL DEFAULT 'kWh'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Every reading, as entered (never changed: a correction is a new reading).
CREATE TABLE IF NOT EXISTS elec_readings (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  household_id    INT NULL,
  community_code  VARCHAR(20) NULL,
  read_date       DATE NOT NULL,
  meter_kwh       DECIMAL(12,2) NULL,
  inverter_kwh    DECIMAL(12,3) NULL,
  estimated       TINYINT(1) NOT NULL DEFAULT 0,
  photo           VARCHAR(120) NULL,          -- file name under storage/photos
  note            VARCHAR(255) NULL,
  entered_by      INT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (read_date), INDEX (household_id), INDEX (community_code),
  FOREIGN KEY (household_id) REFERENCES households(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A quarter: the Origin bill as confirmed, the Green Power cost, and a saved snapshot
-- of every input, setting and result (so any quarter can be checked later).
CREATE TABLE IF NOT EXISTS elec_quarters (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  label          VARCHAR(40) NOT NULL,
  prev_date      DATE NOT NULL,
  read_date      DATE NOT NULL,
  origin_json    TEXT NOT NULL,
  gp_cost        DECIMAL(10,2) NOT NULL DEFAULT 0,
  status         ENUM('draft','signed_off') NOT NULL DEFAULT 'draft',
  snapshot_json  MEDIUMTEXT NULL,
  calculated_by  INT NULL,
  calculated_at  DATETIME NULL,
  signed_off_by  INT NULL,
  signed_off_at  DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bills released to households after sign-off.
CREATE TABLE IF NOT EXISTS elec_bills (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  quarter_id    INT NOT NULL,
  household_id  INT NOT NULL,
  meter_prev    DECIMAL(12,2) NULL, meter_now DECIMAL(12,2) NULL,
  inv_prev      DECIMAL(12,3) NULL, inv_now DECIMAL(12,3) NULL,
  estimated     TINYINT(1) NOT NULL DEFAULT 0,
  used          DECIMAL(10,0) NOT NULL, produced DECIMAL(10,0) NOT NULL,
  price         DECIMAL(8,4) NOT NULL, fit DECIMAL(8,4) NOT NULL,
  bill          DECIMAL(10,2) NOT NULL, credit DECIMAL(10,2) NOT NULL, net DECIMAL(10,2) NOT NULL,
  issue_date    DATE NOT NULL, pay_by DATE NOT NULL,
  FOREIGN KEY (quarter_id) REFERENCES elec_quarters(id),
  FOREIGN KEY (household_id) REFERENCES households(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
