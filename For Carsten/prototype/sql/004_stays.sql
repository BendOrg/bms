-- How someone lives in a household. Temporary stays (visitor, house-sitter) are
-- ordinary occupancies with an expected end date; whether a role owes work hours
-- is a policy setting (wh.roles_owing), not code.
ALTER TABLE occupancies MODIFY role ENUM('owner','tenant','family','visitor','housesitter','other') NOT NULL;
ALTER TABLE occupancies ADD COLUMN expected_until DATE NULL;
