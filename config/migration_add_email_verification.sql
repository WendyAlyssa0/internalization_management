-- Email verification for self-registered applicants
-- (Admin > General Settings > Registration > Require Email Verification).
--
--   users.email_verified_at        When the applicant confirmed their email. NULL = not confirmed.
--   users.email_verify_token       SHA-256 of the link token sent by email; NULL once confirmed.
--                                  Only accounts with a pending token are kept out of the portal, so
--                                  existing accounts, staff-created accounts and inbound participants
--                                  are never blocked.
--   users.email_verify_expires     The link stops working after this time (24 hours).
--
-- Safe to run more than once (MariaDB / XAMPP).

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email_verified_at    DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_verify_token   CHAR(64) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS email_verify_expires DATETIME NULL DEFAULT NULL;

ALTER TABLE users ADD INDEX IF NOT EXISTS idx_users_email_verify_token (email_verify_token);
