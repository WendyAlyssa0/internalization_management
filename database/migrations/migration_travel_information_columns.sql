-- travel_information: connects the applicant's "Mobility & Travel" page with the
-- office's Travel Information page (admin/travel_information.php).
--
--   * flight_number and arrival_date become optional, so an applicant can submit
--     travel details before the flight number is known (the insert failed before).
--   * Adds the fields the office fills in (destination, airline, booking reference,
--     return flight, notes). The applicant sees them on their Mobility & Travel page.
--
-- MariaDB. Safe to run more than once.

ALTER TABLE travel_information
    MODIFY flight_number VARCHAR(50) NULL,
    MODIFY arrival_date DATE NULL,
    ADD COLUMN IF NOT EXISTS destination_country  VARCHAR(100)  NULL AFTER applicant_name,
    ADD COLUMN IF NOT EXISTS destination_city     VARCHAR(100)  NULL AFTER destination_country,
    ADD COLUMN IF NOT EXISTS host_institution     VARCHAR(191)  NULL AFTER destination_city,
    ADD COLUMN IF NOT EXISTS airline              VARCHAR(100)  NULL AFTER host_institution,
    ADD COLUMN IF NOT EXISTS booking_reference    VARCHAR(30)   NULL AFTER flight_number,
    ADD COLUMN IF NOT EXISTS return_flight_number VARCHAR(50)   NULL AFTER arrival_airport,
    ADD COLUMN IF NOT EXISTS return_date          DATE          NULL AFTER return_flight_number,
    ADD COLUMN IF NOT EXISTS return_time          TIME          NULL AFTER return_date,
    ADD COLUMN IF NOT EXISTS remarks              TEXT          NULL AFTER return_time,
    ADD COLUMN IF NOT EXISTS updated_at           DATETIME      NULL AFTER created_at;
