<?php
// Sessions, remember-me cookies, CSRF.
declare(strict_types=1);

function cookie_opts(int $expires = 0): array
{
    return ['expires' => $expires, 'path' => cfg('base_path') . '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_save_path(DATA_DIR . '/sessions');
    session_name('GSEVAULT');
    ini_set('session.gc_maxlifetime', '86400');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(cookie_opts());
    session_start();
}

/** The logged-in user record, or null. Restores from the remember-me cookie when needed. */
function current_user(): ?array
{
    static $cached = false;
    if ($cached !== false) return $cached;
    start_session();
    $u = null;
    if (!empty($_SESSION['user'])) {
        $u = user_get($_SESSION['user']);
        if (!$u || $u['status'] !== 'active' || ($_SESSION['epoch'] ?? 0) !== $u['epoch']) {
            $u = null;
            unset($_SESSION['user']);
        }
    }
    if (!$u && !empty($_COOKIE['gsev_remember'])) {
        $rec = token_peek('remember', (string)$_COOKIE['gsev_remember']);
        $cand = $rec ? user_get($rec['user']) : null;
        if ($cand && $cand['status'] === 'active' && ($rec['epoch'] ?? 0) === $cand['epoch']) {
            login_session($cand);
            $u = $cand;
        } else {
            setcookie('gsev_remember', '', cookie_opts(1));
        }
    }
    return $cached = $u;
}

function login_session(array $u): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['user'] = $u['username'];
    $_SESSION['epoch'] = $u['epoch'];
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function remember_me(array $u): void
{
    $t = token_create('remember', $u['username'], REMEMBER_TTL, ['epoch' => $u['epoch']]);
    setcookie('gsev_remember', $t, cookie_opts(time() + REMEMBER_TTL));
}

function logout(bool $everywhere = false): void
{
    start_session();
    $name = $_SESSION['user'] ?? null;
    if (!empty($_COOKIE['gsev_remember'])) token_consume('remember', (string)$_COOKIE['gsev_remember']);
    if ($everywhere && $name && ($u = user_get($name))) {
        $u['epoch']++;
        user_save($u);
        tokens_purge_user('remember', $name);
    }
    setcookie('gsev_remember', '', cookie_opts(1));
    $_SESSION = [];
    session_destroy();
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function check_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    // the fresh token lets the page retry once (after a logout or an expired session); other sites can't read it
    if (!hash_equals(csrf_token(), (string)$sent)) throw new VaultError('Your session has expired. Please reload the page.', 403, ['code' => 'csrf', 'csrf' => csrf_token()]);
}

function require_user(): array
{
    $u = current_user();
    if (!$u) throw new VaultError('Please log in.', 401);
    return $u;
}

function require_admin(): array
{
    $u = require_user();
    if ($u['role'] !== 'admin') throw new VaultError('Admins only.', 403);
    return $u;
}

/** The user whose territory is addressed: yourself, or anyone if you are an admin. */
function target_user(?string $name): array
{
    $me = require_user();
    if ($name === null || $name === '' || $name === $me['username']) return $me;
    if ($me['role'] !== 'admin') throw new VaultError('Not allowed.', 403);
    $u = user_get($name);
    if (!$u || $u['status'] === 'deleted') throw new VaultError('No such user.', 404);
    return $u;
}

function check_password_strength(string $p): void
{
    $missing = [];
    if (mb_strlen($p) < 12) $missing[] = 'at least 12 characters';
    if (!preg_match('/[a-z]/', $p)) $missing[] = 'a lower-case letter';
    if (!preg_match('/[A-Z]/', $p)) $missing[] = 'an upper-case letter';
    if (!preg_match('/[0-9]/', $p)) $missing[] = 'a digit';
    if (!preg_match('/[^A-Za-z0-9]/', $p)) $missing[] = 'a symbol';
    if ($missing) throw new VaultError('Your password needs ' . implode(', ', $missing) . '.');
    if (strlen($p) > 200) throw new VaultError('That password is too long.');
}
