-- work_periods.csv. monthly_person_hours and sapphs_per_hour come from later migrations.
SELECT
    p.id AS id,
    p.d_start AS d_start,
    p.d_end AS d_end,
    p.is_closed AS is_closed,
    p.monthly_person_hours AS monthly_person_hours,
    p.sapphs_per_hour AS sapphs_per_hour
FROM bend_work_period p
WHERE p.is_deleted = 0
ORDER BY p.id;
