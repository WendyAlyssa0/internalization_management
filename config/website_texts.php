<?php
/**
 * config/website_texts.php
 *
 * Section headings and fixed texts of the public website (public/website.php)
 * that admins can edit on Admin > Texts & Options, under
 * "Public Website: Section headings & texts".
 *
 * Values are saved in the settings table (keys start with webx_).
 * A blank value means "use the default text" below, so the website always
 * has something to show.
 *
 * Needs config/db.php (db()) to be loaded first.
 */

/** The editable texts, grouped the way they appear on the website. */
function website_text_sections(): array
{
    $heading = static fn(string $prefix, string $eyebrow, string $title, string $highlight, string $intro): array => [
        $prefix . '_eyebrow'   => ['label' => 'Small label above the heading', 'type' => 'text', 'default' => $eyebrow],
        $prefix . '_title'     => ['label' => 'Heading', 'type' => 'text', 'default' => $title],
        $prefix . '_highlight' => ['label' => 'Highlighted word(s) after the heading', 'type' => 'text', 'default' => $highlight],
        $prefix . '_intro'     => ['label' => 'Intro line', 'type' => 'textarea', 'default' => $intro],
    ];

    return [
        'webx_photos' => [
            'title'  => 'Photos section heading',
            'where'  => 'Public Website › Photos',
            'fields' => $heading('webx_photos', 'Photos', 'Internationalization', 'in Action',
                'Activities, visits and programs of PSU with its partners around the world.') + [
                'webx_photos_empty' => ['label' => 'Text when there are no photos yet', 'type' => 'text',
                    'default' => 'Photos of our activities will be posted here soon.'],
            ],
        ],
        'webx_announce' => [
            'title'  => 'Announcements section heading',
            'where'  => 'Public Website › Announcements',
            'fields' => $heading('webx_announce', 'Latest updates', 'Announcements &', 'Invitations',
                'News, calls for participants and invitations from the Office of International Affairs.') + [
                'webx_announce_empty' => ['label' => 'Text when there are no announcements', 'type' => 'text',
                    'default' => 'There are no current announcements. Check back soon.'],
            ],
        ],
        'webx_programs' => [
            'title'  => 'Programs section heading',
            'where'  => 'Public Website › Programs',
            'fields' => $heading('webx_programs', 'Programs', 'Open', 'programs',
                'Choose who you are to see the programs you can apply for, then open a program for its requirements and how to apply.'),
        ],
        'webx_banners' => [
            'title'  => 'Program banners (one per participant group)',
            'where'  => 'Public Website › Programs tabs',
            'fields' => [
                'webx_banner_student_title'     => ['label' => 'Students: banner title', 'type' => 'text', 'default' => 'Programs for Students'],
                'webx_banner_student_text'      => ['label' => 'Students: banner text', 'type' => 'textarea',
                    'default' => 'Internships, exchanges, research, and training opportunities open to currently enrolled PSU students.'],
                'webx_banner_faculty_title'     => ['label' => 'Faculty: banner title', 'type' => 'text', 'default' => 'Programs for Faculty'],
                'webx_banner_faculty_text'      => ['label' => 'Faculty: banner text', 'type' => 'textarea',
                    'default' => 'Teaching exchanges, research collaborations, and faculty development opportunities with our partner institutions.'],
                'webx_banner_nonteaching_title' => ['label' => 'Non-teaching: banner title', 'type' => 'text', 'default' => 'Programs for Non-teaching Personnel'],
                'webx_banner_nonteaching_text'  => ['label' => 'Non-teaching: banner text', 'type' => 'textarea',
                    'default' => 'Training, exchanges, internships, and development opportunities open to PSU non-teaching personnel and staff.'],
            ],
        ],
        'webx_partners' => [
            'title'  => 'Partner Institutions section heading',
            'where'  => 'Public Website › Partner Institutions',
            'fields' => $heading('webx_partners', 'Our Partners', 'Partner', 'Institutions',
                "Our partner universities and institutions around the world. Click a logo to learn more about the partner."),
        ],
        'webx_apply' => [
            'title'  => 'How to apply (in every program window)',
            'where'  => 'Public Website › Program details window',
            'fields' => [
                'webx_apply_1_title' => ['label' => 'Step 1: title', 'type' => 'text', 'default' => 'Check eligibility'],
                'webx_apply_1_text'  => ['label' => 'Step 1: text', 'type' => 'textarea', 'default' => 'Make sure you are an eligible participant and note the application period above.'],
                'webx_apply_2_title' => ['label' => 'Step 2: title', 'type' => 'text', 'default' => 'Pre-register'],
                'webx_apply_2_text'  => ['label' => 'Step 2: text', 'type' => 'textarea', 'default' => 'Create an account with your PSU email and choose this program.'],
                'webx_apply_3_title' => ['label' => 'Step 3: title', 'type' => 'text', 'default' => 'Wait for review'],
                'webx_apply_3_text'  => ['label' => 'Step 3: text', 'type' => 'textarea', 'default' => 'The International Affairs office reviews your application. You are notified in your portal.'],
                'webx_apply_4_title' => ['label' => 'Step 4: title', 'type' => 'text', 'default' => 'Upload requirements'],
                'webx_apply_4_text'  => ['label' => 'Step 4: text', 'type' => 'textarea', 'default' => 'Once approved, upload the requirements listed above from your portal.'],
                'webx_apply_note'    => ['label' => 'Note under the Pre-register button', 'type' => 'textarea',
                    'default' => 'Creating an account is pre-registration only. The International Affairs office reviews and approves your application before you can upload requirements. Use your PSU email address.'],
            ],
        ],
    ];
}

/** All fields in one list: key => field. */
function website_text_fields(): array
{
    $all = [];
    foreach (website_text_sections() as $section) $all += $section['fields'];
    return $all;
}

/** What is saved in the settings table (blank = default). Cached per request; pass true to reload. */
function website_text_saved(bool $reload = false): array
{
    static $saved = null;
    if ($saved !== null && !$reload) return $saved;
    $saved = [];
    $keys = array_keys(website_text_fields());
    try {
        $st = db()->prepare('SELECT setting_key, setting_value FROM settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $st->execute($keys);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $saved[$row['setting_key']] = (string)$row['setting_value'];
    } catch (Throwable $e) {
        error_log('website_text_saved: ' . $e->getMessage());
    }
    return $saved;
}

/** The text to show: the saved text, or the default when nothing is saved. */
function website_text(string $key): string
{
    $fields = website_text_fields();
    $v = trim(website_text_saved()[$key] ?? '');
    return $v !== '' ? $v : (string)($fields[$key]['default'] ?? '');
}