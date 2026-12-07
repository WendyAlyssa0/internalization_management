<?php
/**
 * The participant's whole journey, not only the requirements:
 *
 *   Approved -> Documents completed -> Travel -> Ongoing -> Travel completed -> Program completed
 *
 * journeyStages() takes one application row and what is known about it:
 *   status, start_date, end_date               (applications + programs)
 *   req_total, req_approved                    required documents and how many are approved
 *   documents_status                           applications.documents_status
 *   travel_review                              travel_information.review_status ('' when none)
 *   travel_status                              travel_information.travel_status ('' when none)
 * Each stage: ['key', 'title', 'caption', 'state' (done|current|locked|error), 'icon'].
 */
require_once __DIR__ . '/application_workflow.php';

if (!function_exists('journeyStages')) {

    function journeyStages(array $a): array {
        $s        = wfNormalize($a['status'] ?? '');
        $approved = wfPassedApproval($s);
        $rejected = $s === 'rejected';
        $today    = strtotime('today');
        $start    = !empty($a['start_date']) ? strtotime((string)$a['start_date']) : null;
        $end      = !empty($a['end_date']) ? strtotime((string)$a['end_date']) : null;

        $reqTotal    = (int)($a['req_total'] ?? 0);
        $reqApproved = (int)($a['req_approved'] ?? 0);
        $travelRev   = strtolower((string)($a['travel_review'] ?? ''));
        $travelStat  = strtolower((string)($a['travel_status'] ?? ''));

        $completed      = $s === 'completed';
        $docsDone       = $approved && ($completed || ($reqTotal > 0 ? $reqApproved >= $reqTotal : strtolower((string)($a['documents_status'] ?? '')) === 'complete' || $reqTotal === 0));
        $travelDone     = $approved && ($completed || $travelRev === 'approved' || in_array($travelStat, ['traveling', 'completed'], true));
        $ongoing        = $approved && ($completed || $s === 'traveling' || in_array($travelStat, ['traveling', 'completed'], true)
                                       || ($travelDone && $start !== null && $start <= $today));
        $travelFinished = $approved && ($completed || $travelStat === 'completed' || ($end !== null && $end < $today));

        $st = [];
        $st[] = ['approved', 'Approved',
            $approved ? 'Application approved' : ($rejected ? 'Not approved' : ($s === 'under_review' ? 'Under review' : 'Waiting for review')),
            $approved ? 'done' : ($rejected ? 'error' : 'current'), 'fa-circle-check'];

        $st[] = ['documents', 'Documents completed',
            !$approved ? 'Opens after approval'
                : ($docsDone ? 'All required documents approved'
                    : ($reqTotal > 0 ? "{$reqApproved} of {$reqTotal} approved" : 'Upload your requirements')),
            $docsDone ? 'done' : ($approved ? 'current' : 'locked'), 'fa-folder-open'];

        $travelCaption = match (true) {
            $travelDone             => 'Travel requirements approved',
            $travelRev === 'pending'    => 'Submitted, under review',
            $travelRev === 'incomplete' => 'Incomplete – please comply',
            default                 => 'Submit travel details',
        };
        $st[] = ['travel', 'Travel', $approved ? $travelCaption : 'Opens after approval',
            $travelDone ? 'done' : ($rejected || !$approved ? 'locked' : ($travelRev === 'incomplete' ? 'error' : ($docsDone ? 'current' : 'locked'))), 'fa-plane-departure'];

        $st[] = ['ongoing', 'Ongoing',
            $ongoing ? ($travelFinished ? 'Program period finished' : 'You are on your program')
                : ($start ? ($start <= $today ? 'Program started ' : 'Starts ') . date('M j, Y', $start) : 'Program dates pending'),
            $ongoing ? ($travelFinished ? 'done' : 'current') : 'locked', 'fa-earth-asia'];

        $st[] = ['returned', 'Travel completed',
            $travelFinished ? 'Back home' : ($end ? 'Ends ' . date('M j, Y', $end) : 'After the program'),
            $travelFinished ? 'done' : 'locked', 'fa-plane-arrival'];

        $st[] = ['completed', 'Program completed',
            $completed ? 'All post-program requirements approved' : ($travelFinished ? 'Submit post-program requirements' : 'After your return'),
            $completed ? 'done' : ($travelFinished ? 'current' : 'locked'), 'fa-flag-checkered'];

        // Only one "current" step: the first one that is not done.
        $seenCurrent = false;
        foreach ($st as &$x) {
            if ($x[3] === 'current') {
                if ($seenCurrent) $x[3] = 'locked';
                $seenCurrent = true;
            }
        }
        unset($x);
        return $st;
    }

    /** Ongoing / Completed / ... label for the participant's current state: [label, tone]. */
    function journeyStatusLabel(array $a): array {
        $stages = journeyStages($a);
        if (wfNormalize($a['status'] ?? '') === 'rejected') return ['Not approved', 'red'];
        if ($stages[5][3] === 'done') return ['Completed', 'navy'];
        if ($stages[4][3] === 'done') return ['Travel completed', 'green'];
        if ($stages[3][3] === 'current') return ['Ongoing', 'green'];
        if ($stages[0][3] !== 'done') return [wfStatusLabel($a['status'] ?? ''), 'gold'];
        return ['Preparing to travel', 'blue'];
    }

    function journeyRender(array $a): string {
        $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $html = '<ol class="journey" aria-label="Your journey">';
        foreach (journeyStages($a) as $i => [$key, $title, $caption, $state, $icon]) {
            $glyph = $state === 'done' ? 'fa-check' : ($state === 'error' ? 'fa-exclamation' : $icon);
            $html .= '<li class="journey-step j-' . $e($state) . '"' . ($state === 'current' ? ' aria-current="step"' : '') . '>'
                   . '<span class="journey-dot"><i class="fa-solid ' . $e($glyph) . '" aria-hidden="true"></i></span>'
                   . '<span class="journey-text"><strong>' . $e($title) . '</strong><small>' . $e($caption) . '</small></span></li>';
        }
        return $html . '</ol>';
    }
}
