<?php
/**
 * admin/admin_module_map.php: where the work done on each admin page shows up.
 *
 *   admin   - Admin Portal only (staff)
 *   portal  - User / Applicant Portal (after login, and the sign-up page)
 *   website - Public Website (no login)
 *
 * Used by admin/admin_sidebar.php (the small badges on each menu item) and by
 * admin/admin_dashboard.php (the "Where this appears" strip above every page).
 * When you add an admin page, add it here too.
 */

if (!function_exists('adminAudiences')) {

    /** audience => [label, short label, icon] */
    function adminAudiences(): array
    {
        return [
            'admin'   => ['Admin Portal only', 'Admin',   'fa-solid fa-lock'],
            'portal'  => ['User Portal',       'Portal',  'fa-solid fa-user-graduate'],
            'website' => ['Public Website',    'Website', 'fa-solid fa-globe'],
        ];
    }

    /** page => list of [audience, where exactly] */
    function adminPageAppearsIn(): array
    {
        return [
            'home' => [['admin', 'Dashboard for staff: work waiting and totals']],
            'reports' => [['admin', 'Files for reports: PDF and Excel']],

            // Program & Location
            'programs' => [
                ['website', 'Student / Faculty / Non-teaching Programs'],
                ['portal',  'Available Programs, program details and Apply'],
            ],
            'partners' => [
                ['website', 'Partner Institutions'],
                ['portal',  'Partner Directory and program details'],
            ],
            'agreement_types'  => [['admin', 'Partner records (MOA / MOU type)']],
            'program_category' => [
                ['website', 'Program type filters and labels'],
                ['portal',  'Program type on Available Programs'],
            ],
            'degree_programs' => [
                ['portal', 'Sign-up page and My Profile (programs offered per campus)'],
                ['admin',  'Program eligibility'],
            ],
            'countries_addresses' => [
                ['website', 'Partner country and full address'],
                ['admin',   'Partner and program forms'],
            ],

            // Applications
            'applications' => [
                ['admin',  'Review, approve or reject applications'],
                ['portal', 'My Applications: status and decision'],
            ],
            'documents' => [
                ['admin',  'Check uploaded documents'],
                ['portal', 'Documents: review status and remarks'],
            ],
            'requirements' => [['portal', 'Documents checklist (master list of requirements)']],
            'program_requirements' => [
                ['portal',  'Apply (initial materials) and the Documents checklist per program'],
                ['website', 'How to apply, in each program\'s details'],
            ],
            'forms' => [['portal', 'Forms & Templates and Post-program templates']],

            // Mobility
            'inbound_students'   => [['admin', 'Add inbound participants'], ['portal', 'Inbound participant home page']],
            'outbound_students'  => [['admin', 'Outbound applicant list']],
            'student_management' => [['admin', 'Applicant directory']],
            'approved_students'  => [['admin', 'Approved participants']],
            'travel_information' => [
                ['admin',  'Flight and travel records'],
                ['portal', 'Mobility & Travel'],
            ],
            'activity_reports' => [['admin', 'Post-program: weekly reports and final reports']],

            // Communication
            'notifications' => [['admin', 'Staff notifications']],
            'announcements' => [
                ['website', 'Announcements / Invitations'],
                ['portal',  'Notifications'],
            ],

            // Website & Portal Content
            'office_role' => [['website', 'About Us: Role of the Office, Contact Information, Functional Organization']],
            'website_content' => [['website', 'Home photos, Photos, History and Officials']],
            'site_content' => [
                ['website', 'Home banner, About Us intro, FAQ, sign-up band, footer'],
                ['portal',  'Page introductions, profile options, post-program items, passport reminder'],
            ],

            // Administration
            'users' => [
                ['admin',  'Staff and applicant accounts'],
                ['portal', 'Who can log in to the User Portal'],
            ],
            'audit_trail' => [['admin', 'Log of staff actions']],
            'settings' => [
                ['admin',   'System, security and e-mail settings'],
                ['website', 'About Us: background and history, vision and mission'],
            ],
        ];
    }

    /** Distinct audiences of a page, in admin / portal / website order. */
    function adminPageAudienceKeys(string $page): array
    {
        $keys = array_unique(array_column(adminPageAppearsIn()[$page] ?? [], 0));
        return array_values(array_intersect(array_keys(adminAudiences()), $keys));
    }
}
