-- Bend BMS prototype: core tables shared by all modules.
-- MySQL 5.7+ / MariaDB 10.3+. Character set utf8mb4.

CREATE TABLE IF NOT EXISTS modules (
  code        VARCHAR(40)  PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  enabled     TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  INT          NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Everyone the BMS knows about: residents, owners, contact people.
CREATE TABLE IF NOT EXISTS people (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  first_name  VARCHAR(80)  NOT NULL,
  last_name   VARCHAR(80)  NOT NULL,
  email       VARCHAR(160) NULL,
  phone       VARCHAR(40)  NULL,
  postal_address VARCHAR(255) NULL,
  notes       TEXT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Log-ins. Prototype only: no passwords; the role is chosen in the header.
CREATE TABLE IF NOT EXISTS users (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  person_id   INT NULL,
  username    VARCHAR(60) NOT NULL UNIQUE,
  role        ENUM('neighbour','group','finance','secretary','admin') NOT NULL DEFAULT 'neighbour',
  FOREIGN KEY (person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Audit trail: every change, who made it, before and after.
CREATE TABLE IF NOT EXISTS audit_log (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  happened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id     INT NULL,
  module      VARCHAR(40) NOT NULL,
  action      VARCHAR(40) NOT NULL,
  table_name  VARCHAR(60) NOT NULL,
  record_id   INT NULL,
  summary     VARCHAR(255) NOT NULL,
  before_json TEXT NULL,
  after_json  TEXT NULL,
  INDEX (table_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Focus groups and teams (the top of the category tree; projects and tasks
-- belong to the budget module later).
CREATE TABLE IF NOT EXISTS groups_tree (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  parent_id   INT NULL,
  kind        ENUM('focus_group','team','committee') NOT NULL,
  name        VARCHAR(100) NOT NULL,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (parent_id) REFERENCES groups_tree(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
