<?php
// Single-page app shell.
$B = htmlspecialchars(cfg('base_path'));
$N = htmlspecialchars(site_name());
$foot = cfg('footer_note');
$v = fn($f) => filemtime(__DIR__ . "/../public/static/$f");
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src " . cfg('public_host') . cfg('base_path') . "/static/; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $N ?></title>
<meta name="theme-color" content="#fff8ec">
<link rel="icon" href="<?= $B ?>/static/icon.svg">
<link rel="stylesheet" href="<?= $B ?>/static/app.css?v=<?= $v('app.css') ?>">
</head>
<body data-base="<?= $B ?>" data-site="<?= $N ?>" data-contact="<?= htmlspecialchars(contact_name()) ?>">
<div id="sprites" aria-hidden="true"></div>
<div id="territory" class="territory-bar" hidden></div>
<div class="app">
  <header class="topbar">
    <a class="brand" href="#/"><img id="brandIcon" alt=""><b><?= $N ?></b></a>
    <nav class="nav" id="nav"></nav>
  </header>
  <main id="main"><p class="muted">Loading…</p></main>
  <footer class="foot"><?= $N ?><?= $foot ? ' · ' . htmlspecialchars($foot) : '' ?></footer>
</div>
<script src="<?= $B ?>/static/app.js?v=<?= $v('app.js') ?>"></script>
</body>
</html>
