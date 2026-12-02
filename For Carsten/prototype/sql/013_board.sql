-- Job board: stand-alone jobs posted by a group (or suggested by anyone), taken on by a neighbour, then checked.
-- A board job is a task with board=1. Its hours show as "waiting" until the group checks the job was done;
-- then the task is closed and the hours count (the same rule as own ideas).
ALTER TABLE tasks
  ADD COLUMN board       TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN board_state ENUM('suggested','open','taken','claimed','checked','withdrawn') NULL,
  ADD COLUMN est_hours   DECIMAL(5,2) NULL,
  ADD COLUMN needed_by   DATE NULL,
  ADD COLUMN posted_by   INT NULL,
  ADD COLUMN posted_at   DATETIME NULL,
  ADD COLUMN taken_by    INT NULL,            -- person
  ADD COLUMN taken_at    DATETIME NULL,
  ADD COLUMN claimed_at  DATETIME NULL,
  ADD COLUMN claim_photo VARCHAR(120) NULL,   -- optional photo of the finished job
  ADD COLUMN checked_by  INT NULL,            -- user
  ADD COLUMN checked_at  DATETIME NULL,
  ADD COLUMN check_note  VARCHAR(255) NULL;
