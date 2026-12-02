-- Double entries: an entry is never deleted; a wrong one is withdrawn (with who, when and why) and stops counting.
ALTER TABLE wh_entries ADD COLUMN withdrawn_at DATETIME NULL;
ALTER TABLE wh_entries ADD COLUMN withdrawn_by INT NULL;
ALTER TABLE wh_entries ADD COLUMN withdrawn_reason VARCHAR(160) NULL;
-- Someone confirmed "not a double-up" (at entry, or when finance reviewed the list).
ALTER TABLE wh_entries ADD COLUMN dup_ok_by INT NULL;
ALTER TABLE wh_entries ADD COLUMN dup_reviewed_by INT NULL;  -- finance looked at a possible double and kept it
