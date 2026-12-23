<?php
require_once __DIR__ . '/staff_guard.php'; // user portal boundary: admin portal staff only
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/roles.php';
require_once __DIR__ . '/role_helpers.php';

/* =========================
   AUTHENTICATION
========================= */
if (!isset($_SESSION['user_id'])) {
    header('Location: ../public/login.php');
    exit();
}

/* =========================
   AUTHORIZATION
========================= */
if (!canManageAnnouncements()) {
    http_response_code(403);
    exit('Forbidden — you do not have permission to manage announcements.');
}

/* CSRF TOKEN */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$limit  = 6; // rows per page (paging runs in the browser)

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

/* FETCH */
$announcements = [];
$loadError = '';
try {
    $pdo = db();
    $announcements = $pdo->query("
        SELECT id, title, announcement, publish_date, expiry_date, attachment_path, status
        FROM announcements
        ORDER BY publish_date DESC, id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('announcements load: ' . $e->getMessage());
    $loadError = 'Announcements could not be loaded. Please refresh the page.';
}

/* Where each announcement stands on the public website
   (the website shows status ongoing/Published, already posted, not yet expired). */
$today = date('Y-m-d');
$stateInfo = [
    'live'      => ['Live on website', 'ti-broadcast'],
    'scheduled' => ['Scheduled', 'ti-calendar-time'],
    'ended'     => ['Ended', 'ti-archive'],
];
$counts = ['all' => count($announcements), 'live' => 0, 'scheduled' => 0, 'ended' => 0];
foreach ($announcements as &$row) {
    $status  = strtolower(trim((string)$row['status']));
    $pub     = substr((string)$row['publish_date'], 0, 10);
    $exp     = $row['expiry_date'] ? substr((string)$row['expiry_date'], 0, 10) : '';
    if ($status === 'completed' || ($exp !== '' && $exp < $today)) $row['state'] = 'ended';
    elseif ($pub > $today)                                          $row['state'] = 'scheduled';
    else                                                            $row['state'] = 'live';
    $counts[$row['state']]++;

    $row['days_left'] = ($row['state'] === 'live' && $exp !== '') ? (int)floor((strtotime($exp) - strtotime($today)) / 86400) : null;
    $ext = strtolower(pathinfo((string)$row['attachment_path'], PATHINFO_EXTENSION));
    $row['file_icon'] = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? 'ti-photo'
                      : ($ext === 'pdf' ? 'ti-file-type-pdf' : (in_array($ext, ['doc', 'docx'], true) ? 'ti-file-type-doc' : 'ti-paperclip'));
}
unset($row);

$fmt = static fn($d) => $d ? date('M j, Y', strtotime((string)$d)) : '—';
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<link rel="stylesheet" href="../asset/css/admin/announcements.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/announcements.css') ?>">

<div class="content an-page apps-page">
    <header class="pp-head">
        <h2 class="pp-head-title">Announcement Management</h2>
        <p class="pp-head-sub">Create and manage announcements and invitations shown on the public website.</p>
    </header>

    <?php if ($loadError): ?>
        <div class="an-error" role="alert"><i class="ti ti-alert-circle"></i> <?= h($loadError) ?></div>
    <?php endif; ?>


    <div class="apps-toolbar">
        <div class="search-wrap">
            <i class="fa fa-search"></i>
            <input type="search" id="searchAnnouncement" placeholder="Search by title / content" aria-label="Search announcements">
        </div>
        <div class="apps-toolbar-right">
            <div class="apps-tabs" role="tablist" aria-label="Filter announcements">
                <?php foreach (['all' => ['All', 'ti-list']] + $stateInfo as $key => [$label, $icon]): ?>
                    <button type="button" class="an-tab<?= $key === 'all' ? ' active' : '' ?>" data-filter="<?= h($key) ?>" role="tab" aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>">
                        <?= h($label) ?><?php if ((int)$counts[$key]): ?><span class="tab-count"><?= (int)$counts[$key] ?></span><?php endif; ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="apps-filter">
        <span style="flex:1;color:#64748b;font-size:.85rem"><i class="ti ti-world"></i> Live announcements show on the public website.</span>
        <a class="apps-btn is-light" href="../public/website.php#announcements" target="_blank" rel="noopener noreferrer"><i class="fa fa-arrow-up-right-from-square"></i> View on website</a>
        <button type="button" class="apps-btn" onclick="openAddModal()"><i class="fa fa-plus"></i> New Announcement</button>
    </div>

    <div class="an-card">
        <div class="an-table-wrap">
            <table class="an-table">
                <thead>
                    <tr>
                        <th>Announcement</th>
                        <th>Dates</th>
                        <th>Attachment</th>
                        <th>Status</th>
                        <th style="width:1%">Actions</th>
                    </tr>
                </thead>
                <tbody id="announcementTable">
                <?php foreach ($announcements as $row):
                    $state = $row['state'];
                    $tone  = ['live' => 'tone-live', 'scheduled' => 'tone-scheduled', 'ended' => 'tone-ended'][$state];
                    $editData = [
                        'id' => (int)$row['id'], 'title' => $row['title'], 'announcement' => $row['announcement'],
                        'publish_date' => substr((string)$row['publish_date'], 0, 10),
                        'expiry_date' => $row['expiry_date'] ? substr((string)$row['expiry_date'], 0, 10) : '',
                        'status' => strtolower((string)$row['status']) === 'completed' ? 'completed' : 'ongoing',
                        'attachment_path' => (string)$row['attachment_path'],
                    ];
                ?>
                    <tr data-state="<?= h($state) ?>" data-search="<?= h(mb_strtolower($row['title'] . ' ' . $row['announcement'])) ?>">
                        <td>
                            <div class="an-main">
                                <span class="an-ic <?= $tone ?>"><i class="ti ti-speakerphone"></i></span>
                                <div style="min-width:0">
                                    <div class="an-title"><?= h($row['title']) ?></div>
                                    <div class="an-snippet"><?= h($row['announcement']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="an-dates">
                            <div><b>Posted</b><?= h($fmt($row['publish_date'])) ?></div>
                            <div><b>Until</b><?= h($fmt($row['expiry_date'])) ?></div>
                            <?php if ($row['days_left'] !== null && $row['days_left'] <= 7): ?>
                                <span class="an-left"><?= $row['days_left'] === 0 ? 'Ends today' : 'Ends in ' . $row['days_left'] . ' day' . ($row['days_left'] === 1 ? '' : 's') ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['attachment_path']): ?>
                                <a class="an-file" href="../<?= h($row['attachment_path']) ?>" target="_blank" rel="noopener noreferrer"><i class="ti <?= h($row['file_icon']) ?>"></i> View file</a>
                            <?php else: ?><span class="an-none">—</span><?php endif; ?>
                        </td>
                        <td><span class="an-badge is-<?= h($state) ?>"><?= h($stateInfo[$state][0]) ?></span></td>
                        <td>
                            <div class="an-actions">
                                <button type="button" class="an-icon edit" title="Edit" aria-label="Edit <?= h($row['title']) ?>"
                                        onclick='openEditModal(<?= json_encode($editData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>)'>
                                    <i class="ti ti-pencil"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="an-empty" id="anEmpty" <?= $announcements ? 'hidden' : '' ?>>
            <i class="ti ti-speakerphone"></i>
            <h3 id="anEmptyTitle"><?= $announcements ? 'Nothing matches' : 'No announcements yet' ?></h3>
            <p id="anEmptyText"><?= $announcements ? 'Try another filter or search word.' : 'Post your first announcement and it will appear on the public website.' ?></p>
            <?php if (!$announcements): ?><button type="button" class="an-btn is-primary" onclick="openAddModal()"><i class="ti ti-plus"></i> New Announcement</button><?php endif; ?>
        </div>
        <!-- Same paging bar as User Management -->
        <div class="an-foot" id="anFoot">
            <span id="anPageInfo"></span>
            <div class="an-pages" id="anPageButtons"></div>
        </div>
    </div>
</div>

<!-- ===================== ADD / EDIT MODAL ===================== -->
<div class="an-overlay" id="announcementModal">
  <div class="an-modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <form id="announcementForm" enctype="multipart/form-data" novalidate>
      <div class="an-mhead">
        <span class="an-ic"><i class="ti ti-speakerphone" id="modalIcon"></i></span>
        <div>
          <h3 id="modalTitle">New Announcement</h3>
          <p id="modalSubtitle">Create a new announcement</p>
        </div>
        <button type="button" class="an-x" id="modalClose" aria-label="Close">&times;</button>
      </div>

      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <input type="hidden" name="action" id="formAction" value="save">
      <input type="hidden" name="id" id="formId" value="">

      <div class="an-mbody">
        <div class="an-field">
          <label for="title">Title *</label>
          <input type="text" id="title" name="title" class="an-input" placeholder="e.g. Application Deadline Extended" required maxlength="255">
        </div>

        <div class="an-field">
          <label for="announcement">Announcement content *</label>
          <textarea id="announcement" name="announcement" class="an-input" placeholder="Write your announcement here. Line breaks are kept on the website." required maxlength="5000"></textarea>
          <div class="an-hint"><span>Shown on the website with &ldquo;Read more&rdquo; when it is long.</span><span id="contentCount">0 / 5,000</span></div>
        </div>

        <div class="an-row">
          <div class="an-field">
            <label for="publish_date">Posting date *</label>
            <input type="date" id="publish_date" name="publish_date" class="an-input" required>
          </div>
          <div class="an-field">
            <label for="expiry_date">Expiry date *</label>
            <input type="date" id="expiry_date" name="expiry_date" class="an-input" required>
          </div>
          <div class="an-field">
            <label for="status">Status</label>
            <select id="status" name="status" class="an-input">
              <option value="ongoing">Ongoing</option>
              <option value="completed">Completed</option>
            </select>
          </div>
        </div>
        <div class="an-hint" id="dateHint" style="margin-top:-8px"><span id="dateHintText"></span></div>

        <div class="an-field">
          <label>Brochure or attachment <small>(optional: PDF, Word, JPG or PNG)</small></label>
          <label class="an-drop" id="dropZone">
            <i class="ti ti-cloud-upload"></i>
            <div><strong id="dropTitle">Choose a file or drop it here</strong><span id="dropHint">Leave empty to keep the current attachment when editing.</span></div>
            <input type="file" id="attachment" name="attachment" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">
          </label>
          <div class="an-current" id="currentFile"><i class="ti ti-paperclip"></i> Current file: <a href="#" target="_blank" rel="noopener noreferrer" id="currentFileLink">View</a></div>
        </div>
      </div>

      <div class="an-mfoot">
        <span class="an-note" id="liveNote"></span>
        <div class="an-mbtns">
          <button type="button" class="an-btn" id="modalCancel">Cancel</button>
          <button type="submit" class="an-btn is-primary" id="formSubmit"><i class="ti ti-check"></i> <span id="formSubmitLabel">Save Announcement</span></button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="an-toast" id="toast" role="status" aria-live="polite"><i class="ti ti-circle-check"></i><span id="toastMessage"></span></div>

<script>
window.ANNOUNCEMENTS_DATA = {
    PAGE_SIZE: <?= max(1, (int)$limit) ?>,
};
</script>
<script src="../asset/js/admin/announcements.js?v=<?= (int)@filemtime(__DIR__ . '/../asset/js/admin/announcements.js') ?>"></script>