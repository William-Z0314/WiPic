<?php
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/functions.php';

sendSecurityHeaders();
ensureSession();
logoutUser();
header('Location: index.php');
exit;
