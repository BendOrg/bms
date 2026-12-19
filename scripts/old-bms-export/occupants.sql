-- occupants.csv.
SELECT
    o.id AS id,
    o.bend_household_id AS household_id,
    o.user_id AS user_id,
    o.d_start AS d_start,
    o.d_end AS d_end,
    o.pays_electricity AS pays_electricity,
    o.does_workhours AS does_workhours
FROM bend_household_occupant o
WHERE o.is_deleted = 0
ORDER BY o.id;
