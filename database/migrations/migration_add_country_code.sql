-- Countries: add the columns admin/countries.php and database/legacy/db_init.sql expect.
-- Without country_code the admin Countries page fails with
-- "Unknown column 'country_code' in 'where clause'".
-- Safe to run more than once.

ALTER TABLE countries
    ADD COLUMN IF NOT EXISTS country_code VARCHAR(10) NULL AFTER country_name,
    ADD COLUMN IF NOT EXISTS continent VARCHAR(50) NULL AFTER country_code;
