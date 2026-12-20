-- people.csv: Cmfive's user joined to contact.
--
-- Columns checked against cmfive-core (system/modules/auth/install/migrations: AuthInitialMigration,
-- AuthContactTitles, AuthExternalUser): user(id, login, contact_id, is_admin, is_active, is_group,
-- dt_lastlogin, is_deleted, dt_created, ...); contact(id, firstname, lastname, homephone, workphone,
-- mobile, email, ...). The old BMS's own database could still differ; if this query fails, compare it
-- with SHOW CREATE TABLE user; SHOW CREATE TABLE contact; and fix the names here.
--
-- Unlike the other files this one keeps deleted users: it holds every user that is active and not
-- deleted, plus every user that any exported bend_* row (not deleted) refers to.
SELECT
    u.id AS id,
    u.login AS login,
    COALESCE(NULLIF(c.firstname, ''), u.login) AS first_name,
    c.lastname AS last_name,
    c.email AS email,
    c.homephone AS phone,
    c.mobile AS mobile,
    u.is_active AS is_active,
    u.is_group AS is_group,
    u.is_deleted AS is_deleted
FROM `user` u
LEFT JOIN contact c ON c.id = u.contact_id
WHERE (u.is_active = 1 AND u.is_deleted = 0)
   OR u.id IN (SELECT user_id FROM bend_lot_owner WHERE is_deleted = 0)
   OR u.id IN (SELECT user_id FROM bend_household_occupant WHERE is_deleted = 0)
   OR u.id IN (SELECT user_id FROM bend_work_entry WHERE is_deleted = 0)
   OR u.id IN (SELECT attributed_user_id FROM bend_work_entry WHERE is_deleted = 0 AND attributed_user_id IS NOT NULL)
   OR u.id IN (SELECT creator_id FROM bend_work_entry WHERE is_deleted = 0)
ORDER BY u.id;
