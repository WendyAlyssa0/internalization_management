<?php
/* Travel Requirements page.
   Uses the same code as admin_program_requirements.php, limited to rows where
   program_requirements.requirement_category = 'travel'.
   Needs database/migrations/migration_add_requirement_category.sql. */
define('PR_PAGE_CATEGORY', 'travel');
require __DIR__ . '/admin_program_requirements.php';