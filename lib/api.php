<?php
// JSON API: /gse-vault/api/<route>
declare(strict_types=1);

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    static $b = null;
    if ($b !== null) return $b;
    if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $b = json_decode((string)file_get_contents('php://input'), true) ?: [];
    } else {
        $b = $_POST;
    }
    return $b;
}

function b(string $k, $default = '')
{
    $v = body()[$k] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function user_public(array $u): array
{
    return [
        'username' => $u['username'], 'name' => $u['name'] ?? '', 'email' => $u['email'],
        'pending_email' => $u['pending_email'] ?? null, 'role' => $u['role'], 'status' => $u['status'],
        'quota' => $u['quota'], 'created' => $u['created'], 'deleted_at' => $u['deleted_at'] ?? null,
    ];
}

function handle_api(string $route): never
{
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'POST') check_csrf();

    switch ("$method $route") {
        // ------------------------------------------------ session
        case 'GET me':
            $u = current_user();
            json_out(['ok' => true, 'user' => $u ? user_public($u) : null, 'csrf' => csrf_token(),
                'limits' => ['zip' => MAX_ZIP_BYTES, 'html' => MAX_HTML_BYTES, 'unpacked' => MAX_UNPACKED_BYTES, 'files' => MAX_FILES],
                'base' => base_url()]);

        case 'POST login':
            $login = strtolower((string)b('login'));
            if (!rate_limit('login-ip:' . client_ip(), 20, 900) || !rate_limit("login-user:$login", 8, 900)) {
                throw new VaultError('Too many attempts. Please wait a few minutes.', 429);
            }
            $u = user_find_login($login);
            // always run one bcrypt check, so response time does not reveal whether the account exists
            $hash = $u && $u['pass_hash'] ? $u['pass_hash'] : '$2y$12$tA.X1USzKW/HgtE6xuoS7eNtAFFMd9zVHxSrePoMLFF/h5/z13Qfa';
            if (!password_verify((string)b('password'), $hash) || !$u || !$u['pass_hash']) {
                throw new VaultError('Wrong username or password.', 401);
            }
            if ($u['status'] === 'suspended') throw new VaultError('Your account is suspended. Please contact ' . contact_name() . '.', 403);
            if ($u['status'] !== 'active') throw new VaultError('Wrong username or password.', 401);
            if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                $u['pass_hash'] = password_hash((string)b('password'), PASSWORD_DEFAULT);
                user_save($u);
            }
            login_session($u);
            if (b('remember', false)) remember_me($u);
            json_out(['ok' => true, 'user' => user_public($u), 'csrf' => csrf_token()]);

        case 'POST logout':
            logout((bool)b('everywhere', false));
            json_out(['ok' => true]);

        case 'POST forgot':
            if (!rate_limit('forgot-ip:' . client_ip(), 10, 3600)) throw new VaultError('Too many requests. Please wait a while.', 429);
            $login = strtolower((string)b('login'));
            $u = user_find_login($login);
            if ($u && in_array($u['status'], ['active', 'invited'], true) && rate_limit("forgot:{$u['username']}", 3, 900)) {
                mail_reset($u, token_create('reset', $u['username'], RESET_TTL));
            }
            json_out(['ok' => true]); // never reveal whether the account exists

        case 'GET token':
            $type = (string)($_GET['type'] ?? '');
            if (!in_array($type, ['reset', 'invite'], true)) throw new VaultError('Bad request');
            $rec = token_peek($type, (string)($_GET['t'] ?? ''));
            $u = $rec ? user_get($rec['user']) : null;
            if (!$u) throw new VaultError('This link has expired or was already used.', 410);
            json_out(['ok' => true, 'username' => $u['username'], 'name' => display_name($u), 'needs_terms' => $u['status'] === 'invited']);

        case 'POST set-password': // invite or reset
            $type = b('type');
            if (!in_array($type, ['reset', 'invite'], true)) throw new VaultError('Bad request');
            check_password_strength((string)b('password'));
            $peek = token_peek($type, (string)b('token'));
            $pu = $peek ? user_get($peek['user']) : null;
            // first password = registration: the user promises to play fair (checked before the token is used up)
            if ($pu && $pu['status'] === 'invited' && b('terms') !== true) throw new VaultError('Please tick the box to promise to play fair.');
            $rec = token_consume($type, (string)b('token'));
            $u = $rec ? user_get($rec['user']) : null;
            if (!$u || $u['status'] === 'deleted') throw new VaultError('This link has expired or was already used.', 410);
            $u['pass_hash'] = password_hash((string)b('password'), PASSWORD_DEFAULT);
            $firstPassword = $u['status'] === 'invited';
            if ($firstPassword) { $u['status'] = 'active'; $u['terms_accepted'] = time(); }
            $u['epoch']++;
            user_save($u);
            tokens_purge_user('remember', $u['username']);
            tokens_purge_user('invite', $u['username']);
            if (!$firstPassword) mail_password_changed($u);
            if ($u['status'] !== 'active') throw new VaultError('Your account is suspended. Please contact ' . contact_name() . '.', 403);
            login_session($u);
            json_out(['ok' => true, 'user' => user_public($u), 'csrf' => csrf_token()]);

        case 'POST confirm-email':
            $rec = token_consume('email', (string)b('token'));
            $u = $rec ? user_get($rec['user']) : null;
            if (!$u || ($u['pending_email'] ?? '') !== $rec['email']) throw new VaultError('This link has expired or was already used.', 410);
            $u['email'] = $rec['email'];
            $u['pending_email'] = null;
            user_save($u);
            json_out(['ok' => true, 'email' => $u['email']]);

        // ------------------------------------------------ account
        case 'POST account/password':
            $u = require_user();
            if (!password_verify((string)b('current'), $u['pass_hash'])) throw new VaultError('Your current password is not correct.');
            check_password_strength((string)b('password'));
            $u['pass_hash'] = password_hash((string)b('password'), PASSWORD_DEFAULT);
            $u['epoch']++;
            user_save($u);
            tokens_purge_user('remember', $u['username']);
            login_session($u);
            if (!empty($_COOKIE['gsev_remember'])) remember_me($u);
            mail_password_changed($u);
            json_out(['ok' => true]);

        case 'POST account/email':
            $u = require_user();
            $email = strtolower((string)b('email'));
            if (!password_verify((string)b('password'), $u['pass_hash'])) throw new VaultError('Your password is not correct.');
            if (!valid_email($email)) throw new VaultError('That does not look like an email address.');
            if (strcasecmp($email, $u['email']) === 0) throw new VaultError('That is already your email address.');
            if (email_in_use($email, $u['username'])) throw new VaultError('That email address is already used by another account.');
            if (!rate_limit("email-change:{$u['username']}", 3, 3600)) throw new VaultError('Too many email changes. Please wait a while.', 429);
            $u['pending_email'] = $email;
            user_save($u);
            mail_confirm_email($u, $email, token_create('email', $u['username'], EMAIL_CONFIRM_TTL, ['email' => $email]));
            json_out(['ok' => true, 'pending_email' => $email]);

        case 'POST account/name':
            $u = require_user();
            $u['name'] = mb_substr((string)b('name'), 0, 60);
            user_save($u);
            json_out(['ok' => true]);

        // ------------------------------------------------ productions
        case 'GET dashboard':
            $t = target_user($_GET['user'] ?? null);
            json_out(['ok' => true, 'user' => user_public($t),
                'prods' => array_map('prod_public', prods_of($t['username'])),
                'trash' => array_map('prod_public', trash_of($t['username'])),
                'usage' => user_usage($t['username'])]);

        case 'POST stage':
            $t = target_user($_GET['user'] ?? null);
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
                if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_FILES) throw new VaultError('The file is too large.', 413);
                throw new VaultError('No file received.');
            }
            if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) throw new VaultError('The file is too large.', 413);
            if ($f['error'] !== UPLOAD_ERR_OK) throw new VaultError('The upload failed. Please try again.');
            $info = stage_upload($t['username'], $f['tmp_name'], (string)$f['name']);
            $replacing = (string)($_GET['replacing'] ?? '');
            $oldBytes = $replacing !== '' && ($m = prod_meta($t['username'], $replacing)) ? (int)$m['bytes'] : 0;
            try {
                check_quota($t, $info['bytes'], $oldBytes);
            } catch (VaultError $e) {
                stage_discard($info['id']);
                throw $e;
            }
            $info['suggested_slug'] = suggest_slug($t['username'], slugify($info['title_guess']));
            json_out(['ok' => true, 'stage' => $info]);

        case 'POST stage/discard':
            $t = target_user(b('user') ?: null);
            if (stage_get((string)b('stage'), $t['username'])) stage_discard((string)b('stage'));
            json_out(['ok' => true]);

        case 'GET slug':
            $t = target_user($_GET['user'] ?? null);
            $slug = (string)($_GET['slug'] ?? '');
            $except = (string)($_GET['except'] ?? '');
            $ok = valid_slug($slug) && ($slug === $except || slug_free($t['username'], $slug));
            json_out(['ok' => true, 'available' => $ok, 'valid' => valid_slug($slug),
                'suggestion' => valid_slug($slug) ? suggest_slug($t['username'], $slug) : suggest_slug($t['username'], slugify($slug)),
                'url' => valid_slug($slug) ? prod_url($t['username'], $slug) : null]);

        case 'POST prods/save':
            $t = target_user(b('user') ?: null);
            json_out(['ok' => true, 'prod' => prod_public(save_production($t))]);

        case 'POST prods/credits':
            $t = target_user(b('user') ?: null);
            $credits = with_lock(function () use ($t) {
                $m = prod_meta($t['username'], (string)b('slug'));
                if (!$m) throw new VaultError('This production does not exist (anymore).', 404);
                $m['credits'] = parse_credits(b('credits', []));
                $m['updated'] = time();
                prod_save_meta($m);
                return $m['credits'];
            });
            json_out(['ok' => true, 'credits' => $credits]);

        case 'POST prods/delete':
            $t = target_user(b('user') ?: null);
            delete_production($t, (string)b('slug'));
            json_out(['ok' => true]);

        case 'POST prods/undo':
            $t = target_user(b('user') ?: null);
            json_out(['ok' => true, 'prod' => prod_public(undo_delete($t, (string)b('trash_id'), (string)b('slug')))]);

        // ------------------------------------------------ admin
        case 'GET admin/overview':
            require_admin();
            $users = [];
            foreach (users_all() as $u) {
                $p = user_public($u);
                $p['prods'] = count(prods_of($u['username']));
                $p['usage'] = user_usage($u['username']);
                if ($u['status'] === 'deleted') $p['restore_until'] = $u['deleted_at'] + TRASH_USER_TTL;
                $users[] = $p;
            }
            usort($users, fn($a, $b) => strcmp($a['username'], $b['username']));
            json_out(['ok' => true, 'users' => $users, 'disk' => disk_stats(), 'settings' => settings(),
                'backups' => backups_list(), 'default_quota' => DEFAULT_QUOTA, 'copy_email' => cfg('admin_copy_email')]);

        case 'POST admin/users/create':
            require_admin();
            $username = strtolower((string)b('username'));
            $email = strtolower((string)b('email'));
            if (!valid_username($username)) throw new VaultError('Usernames are 2–32 characters: a–z, 0–9 and "-". This name is part of the URL.');
            if (user_get($username)) throw new VaultError('That username is taken.');
            if (!valid_email($email)) throw new VaultError('That does not look like an email address.');
            if (email_in_use($email)) throw new VaultError('That email address is already used by another account.');
            $quota = (int)round((float)b('quota_mb', DEFAULT_QUOTA >> 20) * 1024 * 1024);
            $u = new_user($username, $email, mb_substr((string)b('name'), 0, 60), b('role') === 'admin' ? 'admin' : 'user', max($quota, 1 << 20));
            user_save($u);
            mail_invite($u, token_create('invite', $username, INVITE_TTL));
            json_out(['ok' => true, 'user' => user_public($u)]);

        case 'POST admin/users/update':
            $me = require_admin();
            $u = user_get((string)b('username'));
            if (!$u || $u['status'] === 'deleted') throw new VaultError('No such user.', 404);
            if (($q = b('quota_mb', null)) !== null && $q !== '') $u['quota'] = max(1 << 20, (int)round((float)$q * 1024 * 1024));
            $oldRole = $u['role'];
            if (($r = b('role', null)) && in_array($r, ['user', 'admin'], true)) {
                if ($u['username'] === $me['username'] && $r !== 'admin') throw new VaultError('You cannot remove your own admin role.');
                $u['role'] = $r;
            }
            if (($s = b('status', null)) && in_array($s, ['active', 'suspended'], true) && $u['status'] !== 'invited') {
                if ($u['username'] === $me['username']) throw new VaultError('You cannot suspend yourself.');
                $u['status'] = $s;
                if ($s === 'suspended') { $u['epoch']++; tokens_purge_user('remember', $u['username']); }
            }
            if (($n = b('name', null)) !== null) $u['name'] = mb_substr((string)$n, 0, 60);
            user_save($u);
            if ($u['role'] !== $oldRole) mail_role_changed($u, $me);
            json_out(['ok' => true, 'user' => user_public($u)]);

        case 'POST admin/users/invite':
            require_admin();
            $u = user_get((string)b('username'));
            if (!$u || $u['status'] !== 'invited') throw new VaultError('This user has already set a password.');
            tokens_purge_user('invite', $u['username']);
            mail_invite($u, token_create('invite', $u['username'], INVITE_TTL));
            json_out(['ok' => true]);

        case 'POST admin/users/delete':
            $me = require_admin();
            delete_user($me, (string)b('username'));
            json_out(['ok' => true]);

        case 'POST admin/users/undo':
            require_admin();
            undo_delete_user((string)b('username'));
            json_out(['ok' => true]);

        case 'POST admin/settings':
            require_admin();
            $s = settings();
            if (($v = b('bcc_admin', null)) !== null) $s['bcc_admin'] = (bool)$v;
            if (($v = b('backup_interval_days', null)) !== null) $s['backup_interval_days'] = max(0, min(365, (int)$v));
            if (($v = b('backup_keep', null)) !== null) $s['backup_keep'] = max(1, min(30, (int)$v));
            save_settings($s);
            json_out(['ok' => true, 'settings' => $s]);

        case 'POST admin/backup':
            require_admin();
            $r = with_lock(fn() => run_backup());
            json_out(['ok' => true, 'backup' => $r]);

        case 'GET admin/backup':
            require_admin();
            $f = basename((string)($_GET['file'] ?? ''));
            $path = BACKUP_DIR . "/$f";
            if (!preg_match('/^gse-vault-[\d-]+\.tar\.gz$/', $f) || !is_file($path)) throw new VaultError('Not found', 404);
            header('Content-Type: application/gzip');
            header("Content-Disposition: attachment; filename=\"$f\"");
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
    }
    throw new VaultError('Unknown API endpoint', 404);
}

// ------------------------------------------------ production actions

function parse_credits($raw): array
{
    $out = [];
    if (!is_array($raw)) return $out;
    foreach (array_slice($raw, 0, 20) as $c) {
        $type = mb_substr(trim((string)($c['type'] ?? '')), 0, 40);
        $names = mb_substr(trim((string)($c['names'] ?? '')), 0, CREDIT_MAX);
        if ($names === '' && $type === '') continue;
        $out[] = ['type' => $type ?: 'Credits', 'names' => $names];
    }
    return $out;
}

function save_production(array $owner): array
{
    $user = $owner['username'];
    $orig = (string)b('original_slug');
    $stageId = (string)b('stage');
    $title = mb_substr((string)b('title'), 0, 100);
    $slug = strtolower((string)b('slug'));
    if ($title === '') throw new VaultError('Please give your production a title.');
    if (!valid_slug($slug)) throw new VaultError('The handle may only contain a–z, 0–9 and "-", and must start with a letter or digit.');
    $publish = b('publish_at', null);
    $publishAt = is_numeric($publish) ? (int)$publish : (($p = strtotime((string)$publish)) ? $p : time());

    return with_lock(function () use ($owner, $user, $orig, $stageId, $title, $slug, $publishAt) {
        $now = time();
        $stage = $stageId !== '' ? stage_get($stageId, $user) : null;
        if ($stageId !== '' && !$stage) throw new VaultError('The upload has expired. Please drop the file again.', 410);

        if ($orig === '') {
            // ---- new production
            if (!$stage) throw new VaultError('Please upload a file first.');
            if (!slug_free($user, $slug)) throw new VaultError('You already have a production with this handle.', 409, ['suggestion' => suggest_slug($user, $slug)]);
            check_quota($owner, (int)$stage['bytes']);
            if (!is_dir(DATA_DIR . "/prods/$user")) mkdir(DATA_DIR . "/prods/$user", 0770, true);
            $m = [
                'user' => $user, 'slug' => $slug, 'title' => $title,
                'credits' => parse_credits(b('credits', [])), 'notes' => mb_substr((string)b('notes'), 0, 2000),
                'publish_at' => $publishAt, 'release_pending' => $publishAt > $now,
                'created' => $now, 'updated' => $now, 'version' => 1,
                'kind' => $stage['kind'], 'entry' => $stage['entry'], 'files' => $stage['files'], 'bytes' => $stage['bytes'],
                'source_name' => $stage['source_name'], 'preview_key' => bin2hex(random_bytes(8)),
            ];
            $dir = prod_dir($user, $slug);
            rename(DATA_DIR . "/staging/$stageId", $dir);
            @unlink("$dir/info.json");
            prod_save_meta($m);
            notify_uploaded($owner, $m);
            return $m;
        }

        // ---- edit existing production
        $m = prod_meta($user, $orig);
        if (!$m) throw new VaultError('This production does not exist (anymore).', 404);
        if ($stage) check_quota($owner, (int)$stage['bytes'], (int)$m['bytes']);
        $oldSlug = $m['slug'];
        if ($slug !== $oldSlug) {
            if (!slug_free($user, $slug)) throw new VaultError('You already have a production with this handle.', 409, ['suggestion' => suggest_slug($user, $slug)]);
            rename(prod_dir($user, $oldSlug), prod_dir($user, $slug));
            $m['slug'] = $slug;
        }
        $wasPending = !empty($m['release_pending']);
        $m['title'] = $title;
        $m['credits'] = parse_credits(b('credits', []));
        $m['notes'] = mb_substr((string)b('notes'), 0, 2000);
        $m['publish_at'] = $publishAt;
        $m['updated'] = $now;
        if ($stage) {
            $dir = prod_dir($user, $slug);
            $trash = "$dir/site.old-" . bin2hex(random_bytes(4));
            rename("$dir/site", $trash);
            rename(DATA_DIR . "/staging/$stageId/site", "$dir/site");
            rrmdir($trash);
            stage_discard($stageId);
            $m['kind'] = $stage['kind'];
            $m['entry'] = $stage['entry'];
            $m['files'] = $stage['files'];
            $m['bytes'] = $stage['bytes'];
            $m['source_name'] = $stage['source_name'];
            $m['version'] = ($m['version'] ?? 1) + 1;
        }
        $m['release_pending'] = $publishAt > $now;
        prod_save_meta($m);

        if ($stage) notify_uploaded($owner, $m, true);
        elseif ($wasPending && $publishAt <= $now) notify_released($owner, $m);
        if ($slug !== $oldSlug) notify_moved($owner, $m, $oldSlug);
        return $m;
    });
}

function delete_production(array $owner, string $slug): void
{
    with_lock(function () use ($owner, $slug) {
        $user = $owner['username'];
        $m = prod_meta($user, $slug);
        if (!$m) throw new VaultError('This production does not exist (anymore).', 404);
        $m['deleted_at'] = time();
        $tdir = DATA_DIR . "/trash/prods/$user";
        if (!is_dir($tdir)) mkdir($tdir, 0770, true);
        $tid = $slug . '~' . time();
        write_json(prod_dir($user, $slug) . '/meta.json', $m);
        rename(prod_dir($user, $slug), "$tdir/$tid");
        notify_deleted($owner, $m);
    });
}

function undo_delete(array $owner, string $trashId, string $newSlug): array
{
    return with_lock(function () use ($owner, $trashId, $newSlug) {
        $user = $owner['username'];
        if (!preg_match('/^[a-z0-9-]+~\d+$/', $trashId)) throw new VaultError('Bad request');
        $tdir = DATA_DIR . "/trash/prods/$user/$trashId";
        $m = read_json("$tdir/meta.json");
        if (!$m) throw new VaultError('This production can no longer be restored.', 410);
        $slug = $newSlug !== '' ? strtolower($newSlug) : $m['slug'];
        if (!slug_free($user, $slug)) {
            throw new VaultError("The handle \"$slug\" is taken in the meantime. Please choose a new one.", 409,
                ['conflict' => true, 'suggestion' => suggest_slug($user, $m['slug'])]);
        }
        if (user_usage($user) + $m['bytes'] > $owner['quota']) throw new VaultError('Restoring this would exceed the storage quota.', 413);
        unset($m['deleted_at']);
        $m['slug'] = $slug;
        $m['updated'] = time();
        if (!is_dir(DATA_DIR . "/prods/$user")) mkdir(DATA_DIR . "/prods/$user", 0770, true);
        rename($tdir, prod_dir($user, $slug));
        prod_save_meta($m);
        return $m;
    });
}

// ------------------------------------------------ user deletion

function delete_user(array $me, string $name): void
{
    with_lock(function () use ($me, $name) {
        $u = user_get($name);
        if (!$u || $u['status'] === 'deleted') throw new VaultError('No such user.', 404);
        if ($u['username'] === $me['username']) throw new VaultError('You cannot delete yourself.');
        if (is_dir(DATA_DIR . "/prods/$name")) {
            rename(DATA_DIR . "/prods/$name", DATA_DIR . "/trash/users/$name~" . time());
        }
        $u['prev_status'] = $u['status'];
        $u['status'] = 'deleted';
        $u['deleted_at'] = time();
        $u['epoch']++;
        user_save($u);
        foreach (['remember', 'invite', 'reset', 'email'] as $t) tokens_purge_user($t, $name);
    });
}

function undo_delete_user(string $name): void
{
    with_lock(function () use ($name) {
        $u = user_get($name);
        if (!$u || $u['status'] !== 'deleted') throw new VaultError('No such deleted user.', 404);
        $dirs = glob(DATA_DIR . "/trash/users/$name~*", GLOB_ONLYDIR) ?: [];
        rsort($dirs);
        if ($dirs && !is_dir(DATA_DIR . "/prods/$name")) rename($dirs[0], DATA_DIR . "/prods/$name");
        $u['status'] = ($u['prev_status'] ?? 'active') === 'invited' ? 'invited' : ($u['prev_status'] ?? 'active');
        $u['deleted_at'] = null;
        unset($u['prev_status']);
        user_save($u);
    });
}
