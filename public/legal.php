<?php
declare(strict_types=1);
/**
 * Terms of Service and Privacy Policy: legal.php?page=terms or legal.php?page=privacy
 * The words are in config/legal_texts.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/account_help.php';
require_once __DIR__ . '/../config/legal_texts.php';

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$texts = legal_texts();
$page = is_string($_GET['page'] ?? null) && isset($texts[$_GET['page']]) ? $_GET['page'] : 'terms';
$doc = $texts[$page];
/* [Words in brackets] are for the office to fill in */
$line = static fn(string $t): string => preg_replace('/\[(.+?)\]/u', '<mark>$1</mark>', $h($t));
$v = static fn(string $file): string => '../asset/' . $file . '?v=' . (int)@filemtime(__DIR__ . '/../asset/' . $file);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $h($doc['title']) ?> · PSU Internationalization</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $v('css/public/legal.css') ?>">
</head>
<body>
<header class="top">
    <a class="brand" href="website.php"><img src="../asset/img/psu_logo.png" alt=""><span>PSU Internationalization</span></a>
    <h1 id="docTitle"><?= $h($doc['title']) ?></h1>
    <p id="docIntro"><?= $h($doc['intro']) ?></p>
</header>

<main class="sheet">
    <nav class="tabs" aria-label="Pages">
        <?php foreach ($texts as $key => $t): ?>
        <a href="?page=<?= $h($key) ?>" data-doc="<?= $h($key) ?>"<?= $key === $page ? ' class="on" aria-current="page"' : '' ?>><?= $h($t['title']) ?></a>
        <?php endforeach; ?>
        <span class="line" aria-hidden="true"></span>
    </nav>

    <?php if (LEGAL_IS_DRAFT): ?>
    <p class="draft" role="note"><strong>Draft.</strong> This is sample text. It is not official until the Internationalization Office approves it.</p>
    <?php elseif (LEGAL_UPDATED !== ''): ?>
    <p class="updated">Updated <?= $h(LEGAL_UPDATED) ?></p>
    <?php endif; ?>

    <!-- Both texts are on the page, so changing between them needs no reload (legal.js) -->
    <div class="docs" id="docs">
    <?php foreach ($texts as $key => $t): ?>
    <div class="doc" id="doc-<?= $h($key) ?>" data-title="<?= $h($t['title']) ?>" data-intro="<?= $h($t['intro']) ?>"<?= $key === $page ? '' : ' hidden' ?>>
    <?php foreach ($t['parts'] as $heading => $lines): ?>
    <details<?= $heading === array_key_first($t['parts']) ? ' open' : '' ?>>
        <summary><h2><?= $h((string)$heading) ?></h2></summary>
        <div class="text">
        <?php $inList = false;
        foreach ($lines as $row) {
            $isPoint = str_starts_with($row, '- ');
            if ($isPoint !== $inList) { echo $isPoint ? '<ul>' : '</ul>'; $inList = $isPoint; }
            echo $isPoint ? '<li>' . $line(substr($row, 2)) . '</li>' : '<p>' . $line($row) . '</p>';
        }
        if ($inList) echo '</ul>'; ?>
        </div>
    </details>
    <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    </div>

    <?= account_help_html() ?>
    <p class="back"><a href="user_login.php">Go to login</a><a href="website.php">Go to the website</a></p>
</main>
<p class="foot">© <?= date('Y') ?> Pangasinan State University</p>
<script src="<?= $v('js/public/legal.js') ?>"></script>
</body>
</html>