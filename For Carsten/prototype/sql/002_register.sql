-- Register module: who lives where. Records facts only; each rule
-- (levies, electricity, work hours) applies its own definition of "resident".

CREATE TABLE IF NOT EXISTS lots (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  lot_no           VARCHAR(20) NOT NULL UNIQUE,
  street_no        VARCHAR(20) NOT NULL,
  unit_entitlement DECIMAL(8,2) NOT NULL,
  households_count TINYINT NOT NULL DEFAULT 1,  -- registered number of households (1 or 2)
  notes            TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Organisations that own lots (e.g. the housing co-operative), with a contact person.
CREATE TABLE IF NOT EXISTS organisations (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  name              VARCHAR(120) NOT NULL,
  contact_person_id INT NULL,
  FOREIGN KEY (contact_person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ownership over time: a person or an organisation.
CREATE TABLE IF NOT EXISTS lot_owners (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  lot_id          INT NOT NULL,
  person_id       INT NULL,
  organisation_id INT NULL,
  owned_from      DATE NOT NULL,
  owned_to        DATE NULL,
  FOREIGN KEY (lot_id) REFERENCES lots(id),
  FOREIGN KEY (person_id) REFERENCES people(id),
  FOREIGN KEY (organisation_id) REFERENCES organisations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS households (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  lot_id            INT NOT NULL,
  label             VARCHAR(60) NOT NULL,   -- e.g. "12" or "12b"
  pays_electricity  TINYINT(1) NOT NULL DEFAULT 1,
  does_work_hours   TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (lot_id) REFERENCES lots(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who lived in which household, and when. Never deleted: moving out sets moved_out.
CREATE TABLE IF NOT EXISTS occupancies (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  person_id     INT NOT NULL,
  household_id  INT NOT NULL,
  role          ENUM('owner','tenant','family','other') NOT NULL,
  moved_in      DATE NOT NULL,
  moved_out     DATE NULL,
  FOREIGN KEY (person_id) REFERENCES people(id),
  FOREIGN KEY (household_id) REFERENCES households(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS person_groups (
  person_id  INT NOT NULL,
  group_id   INT NOT NULL,
  PRIMARY KEY (person_id, group_id),
  FOREIGN KEY (person_id) REFERENCES people(id),
  FOREIGN KEY (group_id) REFERENCES groups_tree(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Electricity Agreement signed per household (AER Retail Exempt Selling Guideline).
CREATE TABLE IF NOT EXISTS electricity_agreements (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  household_id  INT NOT NULL,
  version       VARCHAR(20) NOT NULL,
  signed_on     DATE NOT NULL,
  info_pack_given_on DATE NULL,
  FOREIGN KEY (household_id) REFERENCES households(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A move-out raises a to-do for the final account (levies, electricity, unworked hours).
CREATE TABLE IF NOT EXISTS final_accounts (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  occupancy_id  INT NOT NULL,
  raised_on     DATE NOT NULL,
  done_on       DATE NULL,
  notes         TEXT NULL,
  FOREIGN KEY (occupancy_id) REFERENCES occupancies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
