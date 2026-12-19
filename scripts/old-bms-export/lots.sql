-- lots.csv: unit_entitlement is empty on purpose; fill it in from the strata plan before importing.
-- households_count counts the households that are not deleted (bend_lot.occupancy, "the number of
-- possible households", is not the same thing).
SELECT
    l.id AS id,
    l.lot_number AS lot_number,
    (SELECT COUNT(*) FROM bend_household h WHERE h.bend_lot_id = l.id AND h.is_deleted = 0) AS households_count,
    '' AS unit_entitlement
FROM bend_lot l
WHERE l.is_deleted = 0
ORDER BY l.id;
