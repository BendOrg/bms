-- First log-in: people check and confirm the details we preloaded.
ALTER TABLE people ADD COLUMN details_confirmed_at DATETIME NULL;

-- Things a neighbour can't change themselves (e.g. which house they live in)
-- go to the Secretary as a correction to check.
CREATE TABLE IF NOT EXISTS change_requests (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  person_id       INT NOT NULL,
  field           VARCHAR(40) NOT NULL,
  current_value   VARCHAR(255) NULL,
  requested_value VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  done_on         DATE NULL,
  done_note       VARCHAR(255) NULL,
  FOREIGN KEY (person_id) REFERENCES people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
