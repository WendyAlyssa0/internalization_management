<?php
/* Logs out of the admin portal only (config/session.php) */
require_once __DIR__ . '/../config/session.php';
portalLogout('admin');
header('Location: login.php');
exit;
