-- work_categories.csv. parent_id comes from the BendCategoryParentAndWorkEntryDescription migration.
SELECT
    c.id AS id,
    c.parent_id AS parent_id,
    c.title AS title,
    c.description AS description
FROM bend_work_category c
WHERE c.is_deleted = 0
ORDER BY c.id;
