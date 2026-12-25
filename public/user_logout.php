<?php
/* Logs out of the applicant portal only (config/session.php) */
require_once __DIR__ . '/../config/session.php';
portalLogout('user');
header('Location: website.php');
exit;
