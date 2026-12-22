DATABASE - PSU Internationalization Management System
Database name: internationalization_management

New install or reset (phpMyAdmin), run in this order:
  1. internationalization_management.sql   (no database selected: creates the database, tables and data)
  2. fix_database.sql                      (cleans the data, adds links between tables)
  3. applicant_records.sql                 (one table per applicant type: student, faculty, non-teaching)
  4. drop_unused_tables.sql                (removes tables no page uses)

Then check config/db.php: $db = 'internationalization_management';
These four files replace the old migration_*.sql files that were in config/.
