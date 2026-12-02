-- Partner institutions on the public website: logo and website link.
--
--   partners.logo_path    uploads/partners/<random>.png|jpg, shown on the public website
--   partners.website_url  the institution's official website (http/https)
--
-- Set both on Admin > Partner Institutions. Safe to run more than once.

ALTER TABLE partners
    ADD COLUMN IF NOT EXISTS logo_path VARCHAR(500) NULL AFTER institution_name,
    ADD COLUMN IF NOT EXISTS website_url VARCHAR(500) NULL AFTER logo_path;
