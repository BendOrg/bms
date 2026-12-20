-- households.csv.
SELECT
    h.id AS id,
    h.bend_lot_id AS lot_id,
    h.streetnumber AS streetnumber,
    h.is_chl AS is_chl,
    h.is_occupied AS is_occupied
FROM bend_household h
WHERE h.is_deleted = 0
ORDER BY h.id;
