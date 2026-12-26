<?php
/**
 * config/site_content_data.php: admin-managed text and option lists for the public
 * website and the user / applicant portal.
 *
 * site_content_registry() is the single list of every editable item: its default,
 * its form label and where it appears. Admin > Website & Portal Content
 * (admin/admin_site_content.php) builds its form from it, and the pages read the values
 * with site_text() / site_list() / site_faq() / site_number().
 *
 * Values live in the settings table (setting_key / setting_value). A blank or
 * missing value falls back to the default below, so the pages never show empty text.
 */

require_once __DIR__ . '/db.php';

if (!function_exists('site_content_registry')) {

    /**
     * module => [label, icon, sections => [id => [title, where, fields => [key => field]]]]
     * field types: text, textarea, list (one item per line), faq (blocks), number.
     */
    function site_content_registry(): array
    {
        return [
            'website' => [
                'label' => 'Public Website',
                'icon'  => 'fa-solid fa-globe',
                'about' => 'Seen by every visitor of the public website, no login needed.',
                'sections' => [
                    'web_hero' => [
                        'title' => 'Home banner',
                        'where' => ['Public Website › Home (top banner)'],
                        'fields' => [
                            'web_hero_eyebrow'   => ['label' => 'Small label above the title', 'type' => 'text',
                                'default' => 'Student, Faculty & Staff Mobility Portal'],
                            'web_hero_title'     => ['label' => 'Title', 'type' => 'text',
                                'default' => 'Find your next program,'],
                            'web_hero_highlight' => ['label' => 'Highlighted words (gold, after the title)', 'type' => 'text',
                                'default' => 'abroad.'],
                            'web_hero_desc'      => ['label' => 'Introduction', 'type' => 'textarea',
                                'default' => 'Discover opportunities for PSU students, faculty, and non-teaching personnel — from internships and exchanges to research collaborations and teaching programs with our partner institutions worldwide.'],
                        ],
                    ],
                    'web_about' => [
                        'title' => 'About Us introduction',
                        'where' => ['Public Website › About Us (line under the heading)'],
                        'fields' => [
                            'web_about_intro' => ['label' => 'Introduction line', 'type' => 'textarea',
                                'default' => 'Building global opportunities for Pangasinan State University students, faculty, and non-teaching personnel.'],
                        ],
                    ],
                    'web_faq' => [
                        'title' => 'Frequently asked questions',
                        'where' => ['Public Website › FAQ'],
                        'fields' => [
                            'web_faq' => ['label' => 'Questions and answers', 'type' => 'faq',
                                'help' => 'First line is the question, the lines under it are the answer. Leave one blank line between questions.',
                                'default' => "Who can apply?\nCurrently enrolled PSU students, full-time PSU faculty, and PSU non-teaching personnel. Each program lists which groups are eligible.\n\n"
                                    . "How do I apply?\nCreate an account with your PSU email (pre-registration). The Internationalization Office then reviews and approves your application, and once approved you upload your requirements in your portal.\n\n"
                                    . "Does creating an account mean I am accepted?\nNo. Creating an account is pre-registration only. Your application must be reviewed and approved by the Internationalization Office first.\n\n"
                                    . "Which email should I use?\nUse your PSU email address when you register.\n\n"
                                    . "When do I upload my requirements?\nAfter your application is approved. The upload option becomes available in your portal.\n\n"
                                    . "I am a foreign / inbound participant coming to PSU. Do I register here?\nNo. Account registration on this site is for PSU students, faculty, and non-teaching personnel applying to outbound programs. Inbound participants are added by the Internationalization Office, which gives you your login details."],
                        ],
                    ],
                    'web_cta' => [
                        'title' => 'Sign-up call to action',
                        'where' => ['Public Website › band above the footer'],
                        'fields' => [
                            'web_cta_title'   => ['label' => 'Title', 'type' => 'text',
                                'default' => 'Ready to take your next step abroad?'],
                            'web_cta_text'    => ['label' => 'Text for PSU applicants', 'type' => 'textarea',
                                'default' => 'PSU students, faculty, and non-teaching personnel: pre-register with your PSU email and the Internationalization Office will take it from there.'],
                            'web_cta_inbound' => ['label' => 'Note for inbound (foreign) participants', 'type' => 'textarea',
                                'default' => 'Inbound (foreign) participants: your account is created by the Internationalization Office. Log in with the details they gave you.'],
                        ],
                    ],
                    'web_registration' => [
                        'title' => 'Registration closed message',
                        'where' => ['Public Website › Sign-up page, Create Account buttons and the login page (only while registration is closed)'],
                        'fields' => [
                            'web_registration_closed' => ['label' => 'Message', 'type' => 'textarea',
                                'help' => 'Registration is opened and closed in System & Settings › General Settings › Allow Applicant Registration.',
                                'default' => 'Online registration is closed at the moment. Please check back later or contact the Internationalization Office.'],
                        ],
                    ],
                    'web_footer' => [
                        'title' => 'Footer',
                        'where' => ['Public Website › footer'],
                        'fields' => [
                            'web_footer_about'     => ['label' => 'Text under the logo', 'type' => 'textarea',
                                'default' => "The official student and faculty mobility portal of Pangasinan State University's Internationalization Office."],
                            'web_instagram_url'    => ['label' => 'Instagram link', 'type' => 'url', 'default' => '',
                                'help' => 'Leave blank to hide. The Facebook link comes from Role of the Office › Contact Information.'],
                            'web_handbook_url'     => ['label' => 'Student handbook link', 'type' => 'url', 'default' => '',
                                'help' => 'Leave blank to hide.'],
                        ],
                    ],
                ],
            ],

            'portal' => [
                'label' => 'User Portal',
                'icon'  => 'fa-solid fa-user-graduate',
                'about' => 'Seen by applicants and participants after they log in (and on the sign-up page).',
                'sections' => [
                    'portal_options' => [
                        'title' => 'Participant detail options',
                        'where' => ['Sign-up page › Participant details', 'User Portal › My Profile'],
                        'fields' => [
                            'portal_year_levels'   => ['label' => 'Year levels (students)', 'type' => 'list',
                                'help' => 'One per line.',
                                'default' => "1st Year\n2nd Year\n3rd Year\n4th Year\n5th Year\nGraduate Student"],
                            'portal_faculty_ranks' => ['label' => 'Academic ranks (faculty)', 'type' => 'list',
                                'help' => 'One per line.',
                                'default' => "Instructor\nAssistant Professor\nAssociate Professor\nProfessor\nLecturer / Part-time Faculty"],
                        ],
                    ],
                    'portal_intros' => [
                        'title' => 'Page introductions',
                        'where' => ['User Portal › the line under each page title'],
                        'fields' => [
                            'portal_intro_home'          => ['label' => 'Home', 'type' => 'text',
                                'default' => "Here's an overview of your international application activity."],
                            'portal_intro_programs'      => ['label' => 'Available Programs', 'type' => 'text',
                                'default' => 'Browse programs you can apply to. Open a program to see its requirements and apply.'],
                            'portal_intro_applications'  => ['label' => 'My Applications', 'type' => 'text',
                                'default' => 'Track the status of your mobility program applications.'],
                            'portal_intro_travel'        => ['label' => 'Mobility & Travel', 'type' => 'text',
                                'default' => 'Your approved mobility details, travel information, and progress through the mobility process.'],
                            'portal_intro_schedule'      => ['label' => 'Mobility Schedule', 'type' => 'text',
                                'default' => 'Review the dates, locations, and progress of your international programs.'],
                            'portal_intro_partners'      => ['label' => 'Partner Directory', 'type' => 'text',
                                'default' => 'Explore the institutions in our active exchange network.'],
                            'portal_intro_notifications' => ['label' => 'Notifications', 'type' => 'text',
                                'default' => 'Application decisions, missing requirements, document reviews, announcements and deadlines, and mobility updates.'],
                        ],
                    ],
                    'portal_post_program' => [
                        'title' => 'Post-program submissions',
                        'where' => ['User Portal › Post-program', 'User Portal › Home (pending items)', 'Admin › Submitted Documents'],
                        'fields' => [
                            'pp_narrative_report_label' => ['label' => 'Narrative report: name', 'type' => 'text', 'default' => 'Narrative report'],
                            'pp_narrative_report_help'  => ['label' => 'Narrative report: instructions', 'type' => 'textarea',
                                'default' => 'Describe your activities, what you learned, and how the program benefits you and the university.'],
                            'pp_evaluation_label'       => ['label' => 'Evaluation: name', 'type' => 'text', 'default' => 'Program evaluation'],
                            'pp_evaluation_help'        => ['label' => 'Evaluation: instructions', 'type' => 'textarea',
                                'default' => 'Complete the evaluation form for the program and the host institution, sign it, and upload it.'],
                            'pp_certificate_label'      => ['label' => 'Certificate: name', 'type' => 'text',
                                'default' => 'Certificate of participation / completion'],
                            'pp_certificate_help'       => ['label' => 'Certificate: instructions', 'type' => 'textarea',
                                'default' => 'Scan the certificate issued by the host institution.'],
                            'pp_documentation_label'    => ['label' => 'Photos and documentation: name', 'type' => 'text',
                                'default' => 'Photos and documentation'],
                            'pp_documentation_help'     => ['label' => 'Photos and documentation: instructions', 'type' => 'textarea',
                                'default' => 'Photos of activities and other documentation requested by the university (attendance sheets, programs, outputs). Add a short caption to each.'],
                        ],
                    ],
                    'portal_post_program_inbound' => [
                        'title' => 'Post-program submissions for inbound participants',
                        'where' => ['User Portal (inbound participants) › Home and Post-program'],
                        'fields' => [
                            'pp_in_narrative_report_help' => ['label' => 'Narrative report: instructions', 'type' => 'textarea',
                                'default' => 'Describe your stay at PSU: your activities, what you learned, and your experience with the university.'],
                            'pp_in_evaluation_help'       => ['label' => 'Evaluation: instructions', 'type' => 'textarea',
                                'default' => 'Complete the evaluation of the program and your stay at PSU, sign it, and upload it.'],
                            'pp_in_documentation_label'   => ['label' => 'Photos and documentation: name', 'type' => 'text',
                                'default' => 'Photos and other requested documentation'],
                            'pp_in_documentation_help'    => ['label' => 'Photos and documentation: instructions', 'type' => 'textarea',
                                'default' => 'Photos of your activities and any other documentation the university asked you for. Add a short caption to each.'],
                        ],
                    ],
                    'portal_rules' => [
                        'title' => 'Passport reminder',
                        'where' => ['User Portal › Documents (passport)', 'User Portal › Mobility & Travel'],
                        'fields' => [
                            'portal_passport_months' => ['label' => 'Warn when the passport expires within this many months of the program end date',
                                'type' => 'number', 'min' => 1, 'max' => 24, 'default' => '6'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** key => field definition (with module and section ids), flattened. */
    function site_content_fields(): array
    {
        static $flat = null;
        if ($flat === null) {
            $flat = [];
            foreach (site_content_registry() as $module => $m) {
                foreach ($m['sections'] as $sid => $s) {
                    foreach ($s['fields'] as $key => $f) {
                        $flat[$key] = $f + ['module' => $module, 'section' => $sid];
                    }
                }
            }
        }
        return $flat;
    }

    /** Saved values for every registry key (missing keys are absent). Cached per request. */
    function site_content_saved(bool $refresh = false): array
    {
        static $saved = null;
        if ($saved === null || $refresh) {
            $saved = [];
            $keys = array_keys(site_content_fields());
            try {
                $st = db()->prepare('SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('
                    . implode(',', array_fill(0, count($keys), '?')) . ')');
                $st->execute($keys);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $saved[$row['setting_key']] = (string)$row['setting_value'];
                }
            } catch (Throwable $e) {
                error_log('site_content: ' . $e->getMessage());
            }
        }
        return $saved;
    }

    /** The text for $key: the saved value, or the default when blank. */
    function site_text(string $key): string
    {
        $saved = site_content_saved();
        $value = trim($saved[$key] ?? '');
        return $value !== '' ? $value : (string)(site_content_fields()[$key]['default'] ?? '');
    }

    /** A one-item-per-line list. */
    function site_list(string $key): array
    {
        $items = array_map('trim', preg_split('/\R/', site_text($key)) ?: []);
        return array_values(array_unique(array_filter($items, static fn($i) => $i !== '')));
    }

    /** FAQ blocks: [['q' => ..., 'a' => ...], ...] */
    function site_faq(string $key): array
    {
        $out = [];
        foreach (preg_split('/\R\s*\R/', site_text($key)) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', trim($block)) ?: []), static fn($l) => $l !== ''));
            if (!$lines) continue;
            $out[] = ['q' => array_shift($lines), 'a' => implode(' ', $lines)];
        }
        return $out;
    }

    /** A whole number inside the field's min / max. */
    function site_number(string $key): int
    {
        $f = site_content_fields()[$key] ?? [];
        $n = (int)site_text($key);
        return max((int)($f['min'] ?? PHP_INT_MIN), min((int)($f['max'] ?? PHP_INT_MAX), $n));
    }
}
