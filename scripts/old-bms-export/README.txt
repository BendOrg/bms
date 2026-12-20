Exporting the old BMS for the import
====================================

The old BMS's data leaves as eight CSV files, one per SQL file in this folder. The files hold real
personal data: never commit them, never put them on the staging site, and delete your copies when
the import is finished. Keep them in a folder outside the repository, such as ~/old-bms-csvs; the
import script copies them into storage/app/private/import/ itself, and refuses a folder there.

The eight files, and the name each CSV must have:

  people.sql          ->  people.csv
  lots.sql            ->  lots.csv
  lot_owners.sql      ->  lot_owners.csv
  households.sql      ->  households.csv
  occupants.sql       ->  occupants.csv
  work_categories.sql ->  work_categories.csv
  work_periods.sql    ->  work_periods.csv
  work_entries.sql    ->  work_entries.csv

With phpMyAdmin, for each file:

  1. Open the old BMS's database and its SQL tab.
  2. Paste the contents of the .sql file (without changing it) and press Go.
  3. Under the result, choose "Export", then "Custom".
  4. Format CSV. Tick "Put columns names in the first row". Set "Replace NULL with" to NULL.
     Leave the separator as a comma and the enclosure as ". Character set: utf-8.
  5. Save the file under the name in the list above.

With the mysql client (the batch output is tab-separated, so the export is easier in phpMyAdmin;
use this only if you can convert to CSV with the NULL, quoting and UTF-8 rules above):

  mysql --default-character-set=utf8mb4 -u USER -p DATABASE < people.sql

If a query fails with "unknown column", the old database differs from the migrations; the comment
at the top of that .sql file says what to check (SHOW COLUMNS FROM <table>; or
SHOW CREATE TABLE user; SHOW CREATE TABLE contact;).

Before importing:

  * lots.csv has an empty unit_entitlement column, because the old BMS never stored it. You may fill
    it in from the strata plan; a lot left blank is imported with 0, and you set it on its lot page
    afterwards.
  * lot_owners.csv has every owner's notes as NULL, because lot_owners.sql exports NULL AS notes.
    If SHOW COLUMNS FROM bend_lot_owner; lists a notes column, switch the query to o.notes AS notes
    (the comment at the top of lot_owners.sql says so) so the notes come across.
  * Check each file opens as UTF-8 (a name like "Zoe" with a diaeresis must not turn into
    odd characters). The old tables are latin1; if the export is not UTF-8, export it again with the
    character set set to utf-8.
