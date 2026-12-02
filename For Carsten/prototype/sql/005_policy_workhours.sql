-- Policy settings: every rule that can change (policy, rates, ages, even legal limits)
-- lives here with the date it starts and the decision it came from. Never in the code.
CREATE TABLE IF NOT EXISTS policy_settings (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  setting_key     VARCHAR(60) NOT NULL,
  value           VARCHAR(255) NOT NULL,     -- empty string = "not set / no limit"
  effective_from  DATE NOT NULL,
  decision_ref    VARCHAR(255) NULL,         -- e.g. "GM 19 Nov 2016", "AGM 2022"
  created_by      INT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (setting_key, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- What each setting means (shown on the settings page).
CREATE TABLE IF NOT EXISTS policy_setting_defs (
  setting_key  VARCHAR(60) PRIMARY KEY,
  module       VARCHAR(40) NOT NULL,
  label        VARCHAR(160) NOT NULL,
  kind         ENUM('number','money','yesno','choice','text') NOT NULL,
  choices      VARCHAR(255) NULL,           -- for kind=choice: value=Label|value=Label
  help         VARCHAR(400) NULL,
  sort_order   INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- People: birthdate (private) and, for children, their carer.
ALTER TABLE people ADD COLUMN birth_date DATE NULL;
ALTER TABLE people ADD COLUMN carer_person_id INT NULL;

-- Projects and tasks under the groups (shared later with the budget module).
CREATE TABLE IF NOT EXISTS projects (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  group_id   INT NOT NULL,
  name       VARCHAR(120) NOT NULL,
  status     ENUM('active','completed') NOT NULL DEFAULT 'active',
  FOREIGN KEY (group_id) REFERENCES groups_tree(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tasks (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  project_id    INT NOT NULL,
  name          VARCHAR(160) NOT NULL,
  description   VARCHAR(400) NULL,
  status        ENUM('listed','waiting','declined','closed') NOT NULL DEFAULT 'listed',
  own_idea      TINYINT(1) NOT NULL DEFAULT 0,   -- proposed by someone while recording time
  proposed_by   INT NULL,
  decided_by    INT NULL,
  decided_at    DATETIME NULL,
  decision_note VARCHAR(255) NULL,
  FOREIGN KEY (project_id) REFERENCES projects(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Work hours. worker = who did it; credit_to = whose hours they count as.
CREATE TABLE IF NOT EXISTS wh_entries (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  worker_id     INT NOT NULL,
  credit_to_id  INT NOT NULL,
  task_id       INT NOT NULL,
  work_date     DATE NOT NULL,
  hours         DECIMAL(5,2) NOT NULL,
  note          VARCHAR(255) NULL,
  entered_by    INT NULL,                         -- user who typed it (paper sheet, organiser)
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (worker_id) REFERENCES people(id),
  FOREIGN KEY (credit_to_id) REFERENCES people(id),
  FOREIGN KEY (task_id) REFERENCES tasks(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Exemptions approved by the CC, exceptions by the finance team. No reasons stored, only the decision.
CREATE TABLE IF NOT EXISTS wh_exemptions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  person_id     INT NOT NULL,
  from_date     DATE NOT NULL,
  to_date       DATE NULL,
  share         DECIMAL(4,2) NOT NULL DEFAULT 1.00,  -- 1 = fully exempt, 0.5 = half
  decision_ref  VARCHAR(255) NOT NULL,
  FOREIGN KEY (person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
