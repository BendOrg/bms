-- lot_owners.csv.
-- Column names follow install/migrations (bend_lot_id), not install/db.sql, which is older and has
-- no address fields (the migration adds address1..country).
-- notes: neither the migrations nor db.sql create a notes column, but the BendLotOwner model has a
-- notes property. Run SHOW COLUMNS FROM bend_lot_owner; if `notes` exists, replace NULL AS notes
-- with o.notes AS notes.
SELECT
    o.id AS id,
    o.bend_lot_id AS lot_id,
    o.user_id AS user_id,
    o.d_start AS d_start,
    o.d_end AS d_end,
    o.address1 AS address1,
    o.address2 AS address2,
    o.town AS town,
    o.postcode AS postcode,
    o.state AS state,
    o.country AS country,
    NULL AS notes
FROM bend_lot_owner o
WHERE o.is_deleted = 0
ORDER BY o.id;
