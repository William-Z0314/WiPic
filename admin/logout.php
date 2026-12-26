<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';

sendSecurityHeaders();
logoutAdmin();
header('Location: login.php');
exit;
