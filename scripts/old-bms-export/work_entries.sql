-- work_entries.csv.
-- Column names follow install/migrations: bend_workperiod_id and bend_work_category_id (the initial
-- migration). install/db.sql may name them differently (for example bend_workcategory_id); if this
-- query fails with an unknown column, run SHOW COLUMNS FROM bend_work_entry; and use that name.
SELECT
    e.id AS id,
    e.bend_workperiod_id AS workperiod_id,
    e.user_id AS user_id,
    e.attributed_user_id AS attributed_user_id,
    e.bend_household_id AS household_id,
    e.d_date AS d_date,
    e.hours AS hours,
    e.description AS description,
    e.bend_work_category_id AS category_id,
    e.creator_id AS creator_id
FROM bend_work_entry e
WHERE e.is_deleted = 0
ORDER BY e.id;
