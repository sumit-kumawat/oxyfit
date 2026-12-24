<?php
// Lets /api/* work when the PHP built-in server is started without router.php
// (it falls back to the nearest index.php) and on hosts without mod_rewrite.
require __DIR__ . '/router.php';
