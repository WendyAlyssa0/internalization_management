<?php
/* Shown by admin_staff_guard.php when a Campus Coordinator account has no campus yet */
if (!defined('ADMIN_STAFF_GUARD')) { http_response_code(404); exit; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>No campus yet · PSU Internationalization</title>
    <link rel="stylesheet" href="../asset/css/shared/font.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/shared/font.css') ?>">
    <link rel="stylesheet" href="../asset/css/admin/admin_no_campus.css?v=<?= (int)@filemtime(__DIR__ . '/../asset/css/admin/admin_no_campus.css') ?>">
</head>
<body>
    <main>
        <img src="../asset/img/psu_logo.png" alt="">
        <h1>Your account has no campus yet</h1>
        <p>Ask the Super Admin to open User Accounts, press Edit on your name and choose your campus. Then open this page again.</p>
        <a href="admin_dashboard.php">Try again</a>
        <a class="is-line" href="../public/admin_logout.php">Log out</a>
    </main>
</body>
</html>
