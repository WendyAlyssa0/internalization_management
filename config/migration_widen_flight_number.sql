-- travel_information.flight_number: widen to 50 characters to match the
-- 50-character limit in admin/travel_information_api.php (was VARCHAR(20)).
-- Widening keeps all existing values. Safe to run more than once.

ALTER TABLE travel_information
    MODIFY COLUMN flight_number VARCHAR(50) NOT NULL;
