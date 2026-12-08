<?php
// GSE Vault housekeeping. Runs every 5 minutes as www-data (see deploy/gse-vault.cron).
declare(strict_types=1);
require __DIR__ . '/../lib/core.php';
require __DIR__ . '/../lib/mail.php';

$now = time();
$log = fn(string $m) => print(date('c') . " $m\n");

// 1. timed releases going online
foreach (users_all() as $u) {
    if ($u['status'] === 'deleted') continue;
    foreach (prods_of($u['username']) as $m) {
        if (!empty($m['release_pending']) && $m['publish_at'] <= $now) {
            with_lock(function () use ($m, $u, $log) {
                $cur = prod_meta($m['user'], $m['slug']);
                if (!$cur || empty($cur['release_pending'])) return;
                $cur['release_pending'] = false;
                prod_save_meta($cur);
                notify_released($u, $cur);
                $log("released {$m['user']}/{$m['slug']}");
            });
        }
    }
}

// 2. deleted productions older than 24 h
foreach (glob(DATA_DIR . '/trash/prods/*/*/meta.json') ?: [] as $f) {
    $m = read_json($f);
    if ($m && ($m['deleted_at'] ?? 0) + TRASH_PROD_TTL < $now) {
        rrmdir(dirname($f));
        $log("purged production {$m['user']}/{$m['slug']}");
    }
}

// 3. deleted users older than 30 days
foreach (users_all() as $u) {
    if ($u['status'] === 'deleted' && $u['deleted_at'] + TRASH_USER_TTL < $now) {
        foreach (glob(DATA_DIR . "/trash/users/{$u['username']}~*", GLOB_ONLYDIR) ?: [] as $d) rrmdir($d);
        foreach (glob(DATA_DIR . "/trash/prods/{$u['username']}", GLOB_ONLYDIR) ?: [] as $d) rrmdir($d);
        user_remove_record($u['username']);
        $log("purged user {$u['username']}");
    }
}

// 4. stale uploads, expired tokens, old sessions
foreach (glob(DATA_DIR . '/staging/*', GLOB_ONLYDIR) ?: [] as $d) {
    if (filemtime($d) < $now - STAGE_TTL) rrmdir($d);
}
tokens_purge_expired();
foreach (glob(DATA_DIR . '/sessions/sess_*') ?: [] as $f) {
    if (filemtime($f) < $now - 86400) @unlink($f);
}

// 5. scheduled backup
$s = settings();
if ($s['backup_interval_days'] > 0 && $s['last_backup'] + $s['backup_interval_days'] * 86400 - 600 <= $now) {
    $r = with_lock(fn() => run_backup());
    $log("backup {$r['file']} (" . round($r['bytes'] / 1048576, 1) . ' MB)');
}
