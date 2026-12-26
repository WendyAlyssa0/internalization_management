<?php
/**
 * config/portal_guide.php: help for new users of the applicant portal (user/user_dashboard.php)
 *
 *  1. A welcome window on the first visit: what the portal is for and the four main steps.
 *     Reopen it with any element that has data-open-welcome (the "Help" button in the top bar).
 *  2. Short steps for the page that is open. They show at the top of the same window when "Help"
 *     in the top bar is pressed, so the page itself stays clean.
 *
 * portalGuideRender($page, $isInbound, $userId, $firstName, $contact) prints everything; the page
 * keeps working without JavaScript.
 */

if (!function_exists('portalGuideSteps')) {

    /** [title, [step, step, step]] for each page, or null for none. */
    function portalGuideSteps(string $page, bool $isInbound): ?array
    {
        if ($isInbound) {
            return [
                'home' => ['Your PSU stay at a glance', [
                    'Your program, dates and home institution are shown here. They are kept by the Internationalization Office.',
                    'Open Post-program to send a short report each week and, at the end, your final reports.',
                    'If a detail is wrong, contact the office. They update your record.',
                ]],
                'post_program' => ['How reporting works', [
                    'During your stay, send one short report each week: what you did and learned.',
                    'The office replies to each report here, and you get a notification.',
                    'At the end, submit your narrative report, evaluation and photos. When all are approved, your stay is completed.',
                ]],
                'notifications' => ['Your updates', [
                    'New notifications have a blue dot.',
                    'Open one to go straight to the page it is about.',
                    'Use the filters to find replies, reminders or announcements.',
                ]],
                'profile' => ['Your account', [
                    'Check that your name and contact details are right.',
                    'Your program and dates are set by the office.',
                    'Change your password under Password.',
                ]],
            ][$page] ?? null;
        }
        return [
            'home' => ['Start here', [
                'The blue box says what to do next. Press its button to go there.',
                'Your steps are under it. The yellow circle is where you are now.',
                'Decisions and replies from the office are under Updates.',
            ]],
            'available_programs' => ['Choosing a program', [
                'Only programs that match your campus, degree program and participant type are shown. Complete My Profile to see all of yours.',
                'Open a program to read its dates, slots and requirements.',
                'Press Apply when you are ready. You can apply to more than one program.',
            ]],
            'program_detail' => ['Before you apply', [
                'Check the dates, the application period and the slots left.',
                'Look at the requirements, so you can prepare them early.',
                'Press Apply to fill in your pre-registration.',
            ]],
            'apply' => ['Filling in your pre-registration', [
                'Your personal details come from My Profile. Fix them there if something is wrong.',
                'Fill in the participation details and your statement of purpose.',
                'Submit. The Internationalization Office reviews it and notifies you of the decision.',
            ]],
            'my_applications' => ['Following your applications', [
                'The bar on each application shows the step it is on now.',
                'Open "View details" to see what you submitted.',
                'When documents are needed, press "Upload documents".',
            ]],
            'application_status' => ['Following your applications', [
                'The bar on each application shows the step it is on now.',
                'Open "View details" to see what you submitted.',
                'When documents are needed, press "Upload documents".',
            ]],
            'my_application_detail' => ['Your application', [
                'The steps at the top show where your application is now.',
                'Below are the details you submitted with your pre-registration.',
                'When documents are needed, open the checklist to upload them.',
            ]],
            'documents' => ['Uploading your documents', [
                'Files to upload or fix are at the top. Files you already sent are below.',
                'If a requirement has a template, download it, fill it in and upload it as a PDF.',
                'The office checks each file. A rejected file shows the reason, so you can upload it again.',
            ]],
            'travel_information' => ['Getting ready to travel', [
                'Enter your flight details and upload your travel document.',
                'Upload the travel requirements before you leave.',
                'When you reach your host institution, press "I have arrived".',
            ]],
            'post_program' => ['Reporting during and after the program', [
                'During your program, send one short report each week.',
                'The office replies to each report here, and you get a notification.',
                'For the final reports, press Upload on one. It opens right there.',
            ]],
            'notifications' => ['Your updates', [
                'New notifications have a blue dot.',
                'Open one to go straight to the page it is about.',
                'Use the filters to find decisions, documents or deadlines.',
            ]],
            'profile' => ['Keeping your profile complete', [
                'Your profile fills in every application form, so keep it complete and correct.',
                'A few fields, like your login email and classification, are set by the office.',
                'Change your password under Password.',
            ]],
        ][$page] ?? null;
    }

    /** The office contact details staff edit on Office Role (settings.about_contact_*). */
    function portalGuideContact(PDO $pdo): array
    {
        $out = ['email' => '', 'phone' => '', 'hours' => ''];
        try {
            $st = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('about_contact_email', 'about_contact_phone', 'about_contact_hours')");
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
                $key = substr((string)$k, 14);
                $v = trim((string)$v);
                if ($key === 'email') $v = preg_split('/[\s,;]+/', $v, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
                $out[$key] = $v;
            }
        } catch (Throwable $e) { /* settings table missing: no contact line */ }
        return $out;
    }

    function portalGuideRender(string $page, bool $isInbound, int $userId, string $firstName, array $contact): void
    {
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $guide = portalGuideSteps($page, $isInbound);
        $who = trim($firstName) !== '' ? trim($firstName) : 'there';
        $steps = $isInbound
            ? [['fa-house', 'Check your program', 'Your PSU program, dates and home institution are on Home.'],
               ['fa-calendar-week', 'Send weekly reports', 'Tell the office what you did each week, under Post-program.'],
               ['fa-flag-checkered', 'Submit final reports', 'Narrative report, evaluation and photos at the end of your stay.'],
               ['fa-bell', 'Watch for replies', 'The office answers in Notifications.']]
            : [['fa-user-pen', 'Complete your profile', 'It fills in the forms for you.'],
               ['fa-globe', 'Choose a program', 'Pick one and send one form.'],
               ['fa-folder-open', 'Upload your documents', 'A checklist shows what to send.'],
               ['fa-plane-departure', 'Travel and report', 'Add your flight, then your reports.']];
        ?>
<?php /* Styles: asset/css/user/user_portal_ui.css (website) and user_portal_mobile.css (phones) */ ?>

<div class="pg-welcome" id="pgWelcome" role="dialog" aria-modal="true" aria-labelledby="pgWelcomeTitle">
    <div class="pg-welcome-box">
        <div class="pg-welcome-head">
            <small><?= $isInbound ? 'Welcome to PSU' : 'Welcome to the applicant portal' ?></small>
            <h2 id="pgWelcomeTitle">Hi <?= $e($who) ?>, here is how it works</h2>
            <p><?= $isInbound
                ? 'Follow your program at PSU and send your reports here.'
                : 'Four steps, from your profile to your trip.' ?></p>
        </div>
        <?php if ($guide): [$gTitle, $gSteps] = $guide; /* shown when "Help" is pressed, not on the first visit */ ?>
        <section class="pg-page" id="pgPage" aria-labelledby="pgPageTitle" hidden>
            <h3 id="pgPageTitle"><?= $e($gTitle) ?></h3>
            <ol><?php foreach ($gSteps as $s): ?><li><?= $e($s) ?></li><?php endforeach; ?></ol>
        </section>
        <?php endif; ?>
        <ol class="pg-welcome-steps">
            <?php foreach ($steps as $i => [$icon, $title, $text]): ?>
                <li><span class="n" aria-hidden="true"><b><?= $i + 1 ?></b><i class="fa-solid <?= $e($icon) ?>"></i></span><div><strong><?= $e($title) ?></strong><span><?= $e($text) ?></span></div></li>
            <?php endforeach; ?>
        </ol>
        <?php if ($contact['email'] !== '' || $contact['phone'] !== ''): ?>
            <p class="pg-welcome-contact"><i class="fa-regular fa-life-ring" aria-hidden="true"></i> Questions? Ask the office<?=
                $contact['email'] !== '' ? ' at <strong>' . $e($contact['email']) . '</strong>' : '' ?><?=
                $contact['phone'] !== '' ? ($contact['email'] !== '' ? ' or ' : ' at ') . '<strong>' . $e($contact['phone']) . '</strong>' : '' ?><?=
                $contact['hours'] !== '' ? ' (' . $e($contact['hours']) . ')' : '' ?>.</p>
        <?php endif; ?>
        <div class="pg-welcome-foot">
            <?php if ($isInbound): ?>
                <button type="button" class="pg-light" data-welcome-close>Close</button>
                <a class="pg-primary" href="?page=post_program" data-welcome-close><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> Go to Post-program</a>
            <?php else: ?>
                <a class="pg-light" href="?page=profile" data-welcome-close>Check my profile</a>
                <button type="button" class="pg-primary" data-welcome-close>OK, start</button>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
window.PORTAL_GUIDE_DATA = {
    uid: <?= (int)$userId ?>,
};
</script>
<script src="../asset/js/shared/portal_guide.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/shared/portal_guide.js') ?>"></script>
<?php
    }
}
