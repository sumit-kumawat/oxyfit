<?php
require __DIR__ . '/_layout.php';
// Public "Log in" links always open the live OxyFit application sign-in page.
header('Cache-Control: no-store, max-age=0');
header('Location: ' . OXY_LOGIN_URL, true, 302);
exit;
