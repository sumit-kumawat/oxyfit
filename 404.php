<?php
http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
$home = function_exists('oxyfit_base_path') ? (oxyfit_base_path() . '/') : (rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/');
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Page not found</title>
  <style>
    body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f8fafc;color:#0f172a;display:grid;place-items:center;min-height:100vh;margin:0}
    main{text-align:center;padding:24px;max-width:420px}
    .code{font-size:12px;font-weight:700;letter-spacing:.12em;color:#d90429;text-transform:uppercase}
    h1{font-size:22px;margin:8px 0}
    p{color:#64748b;margin:0 0 20px;line-height:1.5}
    a{display:inline-block;background:#d90429;color:#fff;text-decoration:none;padding:10px 18px;border-radius:10px;font-weight:600;font-size:14px}
  </style>
</head>
<body>
  <main>
    <div class="code">Error 404</div>
    <h1>Page not found</h1>
    <p>The address you opened doesn't exist or has moved.</p>
    <a href="<?= htmlspecialchars($home, ENT_QUOTES, 'UTF-8') ?>">Go to OxyFit</a>
  </main>
</body>
</html>
