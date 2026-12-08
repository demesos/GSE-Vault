<?php
// GSE Vault core: configuration, file storage, users, tokens, productions.
declare(strict_types=1);

date_default_timezone_set('Europe/Vienna');

const APP_ROOT = __DIR__ . '/..';
const DATA_DIR = __DIR__ . '/../../data';
const BACKUP_DIR = __DIR__ . '/../../backups';

const RESERVED_USERNAMES = ['api', 'static', 'admin', 'login', 'logout', 'index.php', 'assets', 'help', 'www', 'root'];

const MAX_HTML_BYTES = 10 * 1024 * 1024;
const MAX_ZIP_BYTES = 25 * 1024 * 1024;
const MAX_UNPACKED_BYTES = 100 * 1024 * 1024;
const MAX_FILES = 1000;
const DEFAULT_QUOTA = 1024 * 1024 * 1024;   // 1 GB
const TRASH_PROD_TTL = 24 * 3600;
const TRASH_USER_TTL = 30 * 24 * 3600;
const REMEMBER_TTL = 30 * 24 * 3600;
const INVITE_TTL = 7 * 24 * 3600;
const RESET_TTL = 3600;
const EMAIL_CONFIRM_TTL = 2 * 24 * 3600;
const STAGE_TTL = 3 * 3600;
const CREDIT_MAX = 120;
const MAX_STAGINGS = 3;          // pending uploads per user; older ones are dropped
const TRASH_FACTOR = 2;          // live + recently deleted may use at most 2× the quota

const ALLOWED_EXT = [
    // web
    'html', 'htm', 'css', 'js', 'mjs', 'json', 'wasm', 'map', 'xml', 'svg', 'ico',
    // text & docs
    'txt', 'md', 'nfo', 'pdf',
    // images
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp',
    // audio & video
    'wav', 'mp3', 'ogg', 'mp4', 'webm',
    // fonts
    'woff', 'woff2', 'ttf', 'otf',
    // retro
    'prg', 'd64', 'd71', 'd81', 'dsk', 'crt', 't64', 'tap', 'g64', 'sid', 'bin', 'p00', 'vsf', 'adf',
];

const MIME = [
    'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
    'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'map' => 'application/json; charset=utf-8',
    'xml' => 'application/xml', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'wasm' => 'application/wasm',
    'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8', 'nfo' => 'text/plain; charset=cp437',
    'pdf' => 'application/pdf',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
    'webp' => 'image/webp', 'bmp' => 'image/bmp',
    'wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
];

class VaultError extends Exception
{
    public int $status;
    public array $extra;
    public function __construct(string $msg, int $status = 400, array $extra = [])
    {
        parent::__construct($msg);
        $this->status = $status;
        $this->extra = $extra;
    }
}

// ---------------------------------------------------------------- config & json

function cfg(string $k)
{
    static $c = null;
    if ($c === null) $c = read_json(DATA_DIR . '/config.json', []);
    return $c[$k] ?? null;
}

/** Name of the installation, shown in the page, emails and production footers. */
function site_name(): string
{
    return cfg('site_name') ?: 'GSE Vault';
}

/** Whom users should turn to (quota, suspension, new invitation). */
function contact_name(): string
{
    return cfg('contact_name') ?: 'an admin';
}

function settings(): array
{
    return read_json(DATA_DIR . '/settings.json', []) + [
        'bcc_admin' => false,
        'backup_interval_days' => 7,
        'backup_keep' => 3,
        'last_backup' => 0,
    ];
}

function save_settings(array $s): void
{
    write_json(DATA_DIR . '/settings.json', $s);
}

function read_json(string $file, $default = null)
{
    if (!is_file($file)) return $default;
    $d = json_decode((string)file_get_contents($file), true);
    return is_array($d) ? $d : $default;
}

function write_json(string $file, $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
        throw new VaultError('Cannot write data', 500);
    }
    rename($tmp, $file);
}

/** Serialize all mutations through one global lock (low traffic, keeps things simple). */
function with_lock(callable $fn)
{
    static $depth = 0;
    static $h = null;
    if ($depth > 0) return $fn();
    $h = fopen(DATA_DIR . '/.lock', 'c');
    flock($h, LOCK_EX);
    $depth++;
    try {
        return $fn();
    } finally {
        $depth--;
        flock($h, LOCK_UN);
        fclose($h);
    }
}

function base_url(): string
{
    return cfg('public_host') . cfg('base_path');
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($dir);
}

function dir_size(string $dir): int
{
    $n = 0;
    if (!is_dir($dir)) return 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $n += $f->getSize();
    }
    return $n;
}

// ---------------------------------------------------------------- users

function valid_username(string $u): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $u) && !in_array($u, RESERVED_USERNAMES, true);
}

function valid_email(string $e): bool
{
    return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}

function users_all(): array
{
    return read_json(DATA_DIR . '/users.json', []);
}

function user_get(string $name): ?array
{
    return users_all()[$name] ?? null;
}

function user_save(array $u): void
{
    with_lock(function () use ($u) {
        $all = users_all();
        $all[$u['username']] = $u;
        write_json(DATA_DIR . '/users.json', $all);
    });
}

function user_remove_record(string $name): void
{
    with_lock(function () use ($name) {
        $all = users_all();
        unset($all[$name]);
        write_json(DATA_DIR . '/users.json', $all);
    });
}

function user_find_login(string $login): ?array
{
    $login = strtolower(trim($login));
    foreach (users_all() as $u) {
        if ($u['username'] === $login || strtolower($u['email']) === $login) return $u;
    }
    return null;
}

function email_in_use(string $email, ?string $except = null): bool
{
    $email = strtolower($email);
    foreach (users_all() as $u) {
        if ($u['username'] === $except) continue;
        if (strtolower($u['email']) === $email || strtolower($u['pending_email'] ?? '') === $email) return true;
    }
    return false;
}

function display_name(array $u): string
{
    return trim($u['name'] ?? '') !== '' ? trim($u['name']) : $u['username'];
}

function new_user(string $username, string $email, string $name, string $role, int $quota): array
{
    return [
        'username' => $username,
        'name' => $name,
        'email' => $email,
        'role' => $role,
        'status' => 'invited',      // invited | active | suspended | deleted
        'quota' => $quota,
        'pass_hash' => '',
        'epoch' => 1,
        'created' => time(),
        'deleted_at' => null,
        'pending_email' => null,
    ];
}

// ---------------------------------------------------------------- tokens

function token_create(string $type, string $user, int $ttl, array $extra = []): string
{
    $raw = bin2hex(random_bytes(24));
    with_lock(function () use ($type, $user, $ttl, $extra, $raw) {
        $f = DATA_DIR . "/tokens/$type.json";
        $all = read_json($f, []);
        $all[hash('sha256', $raw)] = ['user' => $user, 'expires' => time() + $ttl] + $extra;
        write_json($f, $all);
    });
    return $raw;
}

function token_peek(string $type, string $raw): ?array
{
    if ($raw === '') return null;
    $rec = read_json(DATA_DIR . "/tokens/$type.json", [])[hash('sha256', $raw)] ?? null;
    return $rec && $rec['expires'] >= time() ? $rec : null;
}

function token_consume(string $type, string $raw): ?array
{
    return with_lock(function () use ($type, $raw) {
        $rec = token_peek($type, $raw);
        if ($rec) {
            $f = DATA_DIR . "/tokens/$type.json";
            $all = read_json($f, []);
            unset($all[hash('sha256', $raw)]);
            write_json($f, $all);
        }
        return $rec;
    });
}

function tokens_purge_user(string $type, string $user): void
{
    with_lock(function () use ($type, $user) {
        $f = DATA_DIR . "/tokens/$type.json";
        $all = array_filter(read_json($f, []), fn($r) => $r['user'] !== $user);
        write_json($f, $all);
    });
}

function tokens_purge_expired(): void
{
    with_lock(function () {
        foreach (glob(DATA_DIR . '/tokens/*.json') ?: [] as $f) {
            $all = read_json($f, []);
            $keep = array_filter($all, fn($r) => $r['expires'] >= time());
            if (count($keep) !== count($all)) write_json($f, $keep);
        }
    });
}

/** Simple sliding-window rate limiter. Returns false when the limit is exceeded. */
function rate_limit(string $key, int $max, int $window): bool
{
    return with_lock(function () use ($key, $max, $window) {
        $f = DATA_DIR . '/ratelimit.json';
        $all = read_json($f, []);
        $now = time();
        foreach ($all as $k => $ts) {
            $all[$k] = array_values(array_filter($ts, fn($t) => $t > $now - 86400));
            if (!$all[$k]) unset($all[$k]);
        }
        $h = hash('sha256', $key);
        $recent = array_filter($all[$h] ?? [], fn($t) => $t > $now - $window);
        if (count($recent) >= $max) { write_json($f, $all); return false; }
        $all[$h][] = $now;
        write_json($f, $all);
        return true;
    });
}

// ---------------------------------------------------------------- productions

function valid_slug(string $s): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $s);
}

function slugify(string $title): string
{
    $s = strtr(mb_strtolower(trim($title)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false) $s = strtolower($t);
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    $s = substr($s, 0, 48);
    return rtrim($s, '-') ?: 'production';
}

function prod_dir(string $user, string $slug): string
{
    return DATA_DIR . "/prods/$user/$slug";
}

function prod_meta(string $user, string $slug): ?array
{
    if (!valid_username($user) || !valid_slug($slug)) return null;
    return read_json(prod_dir($user, $slug) . '/meta.json');
}

function prod_save_meta(array $m): void
{
    write_json(prod_dir($m['user'], $m['slug']) . '/meta.json', $m);
}

function slug_free(string $user, string $slug): bool
{
    return valid_slug($slug) && !file_exists(prod_dir($user, $slug));
}

function suggest_slug(string $user, string $base): string
{
    $base = valid_slug($base) ? $base : slugify($base);
    if (slug_free($user, $base)) return $base;
    for ($i = 2; ; $i++) {
        $s = substr($base, 0, 58) . $i;
        if (slug_free($user, $s)) return $s;
    }
}

function prod_url(string $user, string $slug): string
{
    return base_url() . "/$user/$slug/";
}

function prods_of(string $user): array
{
    $out = [];
    foreach (glob(DATA_DIR . "/prods/$user/*/meta.json") ?: [] as $f) {
        $m = read_json($f);
        if ($m) $out[] = $m;
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
}

function trash_of(string $user): array
{
    $out = [];
    foreach (glob(DATA_DIR . "/trash/prods/$user/*/meta.json") ?: [] as $f) {
        $m = read_json($f);
        if (!$m) continue;
        $m['trash_id'] = basename(dirname($f));
        $out[] = $m;
    }
    usort($out, fn($a, $b) => $b['deleted_at'] <=> $a['deleted_at']);
    return $out;
}

function user_usage(string $user): int
{
    return array_sum(array_map(fn($m) => (int)$m['bytes'], prods_of($user)));
}

function trash_usage(string $user): int
{
    return array_sum(array_map(fn($m) => (int)$m['bytes'], trash_of($user)));
}

/** Throws unless $user can grow by $add bytes (net of $freed, the bytes a replaced upload gives back). */
function check_quota(array $owner, int $add, int $freed = 0): void
{
    $usage = user_usage($owner['username']);
    if ($usage - $freed + $add > $owner['quota']) {
        throw new VaultError('This upload would exceed the storage quota. Delete something first, or ask ' . contact_name() . ' for more space.', 413);
    }
    if ($usage + trash_usage($owner['username']) + $add > TRASH_FACTOR * $owner['quota']) {
        throw new VaultError('Your recently deleted productions still take up a lot of space. They are removed for good 24 hours after deletion; please try again later, or ask ' . contact_name() . ' for more space.', 413);
    }
}

function prod_public(array $m): array
{
    $now = time();
    $out = [
        'title' => $m['title'],
        'slug' => $m['slug'],
        'user' => $m['user'],
        'url' => prod_url($m['user'], $m['slug']),
        'credits' => $m['credits'] ?? [],
        'notes' => $m['notes'] ?? '',
        'publish_at' => $m['publish_at'],
        'scheduled' => $m['publish_at'] > $now,
        'created' => $m['created'],
        'updated' => $m['updated'],
        'bytes' => $m['bytes'],
        'files' => $m['files'],
        'kind' => $m['kind'],
        'entry' => $m['entry'],
        'source_name' => $m['source_name'] ?? '',
        'preview_url' => prod_url($m['user'], $m['slug']) . '?preview=' . $m['preview_key'],
    ];
    if (isset($m['trash_id'])) {
        $out['trash_id'] = $m['trash_id'];
        $out['deleted_at'] = $m['deleted_at'];
        $out['expires_at'] = $m['deleted_at'] + TRASH_PROD_TTL;
    }
    return $out;
}

// ---------------------------------------------------------------- upload staging

/** Normalise a path from an upload; null = skip silently. Throws on traversal / bad names. */
function clean_path(string $p): ?string
{
    $p = str_replace('\\', '/', $p);
    if (preg_match('/[\x00-\x1f]/', $p)) throw new VaultError('Invalid file name (control characters)');
    $out = [];
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') throw new VaultError("Invalid path: $p");
        $out[] = $seg;
    }
    if (!$out) return null;
    $last = end($out);
    if ($out[0] === '__MACOSX' || $out[0] === '.git' || in_array($last, ['.DS_Store', 'Thumbs.db', 'desktop.ini'], true)) return null;
    $clean = implode('/', $out);
    if (strlen($clean) > 255) throw new VaultError("Path too long: $clean");
    return $clean;
}

function ext_of(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

function mime_for(string $file): string
{
    return MIME[ext_of($file)] ?? 'application/octet-stream';
}

/**
 * Stage an uploaded file (zip or html) for a user. Returns the stage info.
 * Nothing goes live until commit.
 */
function stage_upload(string $user, string $tmpFile, string $origName): array
{
    $ext = ext_of($origName);
    $size = (int)filesize($tmpFile);
    if (!in_array($ext, ['zip', 'html', 'htm'], true)) throw new VaultError('Please upload a .zip or an .html file.');
    if ($ext === 'zip' && $size > MAX_ZIP_BYTES) throw new VaultError('The ZIP is larger than ' . (MAX_ZIP_BYTES >> 20) . ' MB.', 413);
    if ($ext !== 'zip' && $size > MAX_HTML_BYTES) throw new VaultError('The HTML file is larger than ' . (MAX_HTML_BYTES >> 20) . ' MB.', 413);

    // keep at most MAX_STAGINGS pending uploads per user (each may unpack to 100 MB)
    $mine = array_values(array_filter(array_map(fn($f) => read_json($f), glob(DATA_DIR . '/staging/*/info.json') ?: []),
        fn($i) => is_array($i) && ($i['user'] ?? '') === $user));
    usort($mine, fn($a, $b) => $b['created'] <=> $a['created']);
    foreach (array_slice($mine, MAX_STAGINGS - 1) as $old) stage_discard($old['id']);

    $id = bin2hex(random_bytes(12));
    $dir = DATA_DIR . "/staging/$id";
    mkdir("$dir/site", 0770, true);
    try {
        $files = [];
        $bytes = 0;
        if ($ext === 'zip') {
            [$files, $bytes] = unpack_zip($tmpFile, "$dir/site");
            $entry = guess_entry($files);
            $kind = 'zip';
        } else {
            $name = clean_path(basename($origName)) ?? 'index.html';
            if (!copy($tmpFile, "$dir/site/$name")) throw new VaultError('Cannot store file', 500);
            $files = [$name => $size];
            $bytes = $size;
            $entry = $name;
            $kind = 'html';
        }
        $title = '';
        if ($entry && preg_match('#<title[^>]*>(.*?)</title>#is', (string)file_get_contents("$dir/site/$entry", false, null, 0, 65536), $mm)) {
            $title = trim(html_entity_decode(strip_tags($mm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($title === '') $title = ucwords(str_replace(['-', '_'], ' ', pathinfo($origName, PATHINFO_FILENAME)));
        $info = [
            'id' => $id, 'user' => $user, 'created' => time(), 'kind' => $kind, 'entry' => $entry,
            'files' => count($files), 'bytes' => $bytes, 'source_name' => basename($origName),
            'title_guess' => mb_substr($title, 0, 100),
            'file_list' => array_slice(array_keys($files), 0, 200),
        ];
        write_json("$dir/info.json", $info);
        return $info;
    } catch (Throwable $e) {
        rrmdir($dir);
        throw $e;
    }
}

function stage_get(string $id, string $user): ?array
{
    if (!preg_match('/^[a-f0-9]{24}$/', $id)) return null;
    $info = read_json(DATA_DIR . "/staging/$id/info.json");
    return $info && $info['user'] === $user ? $info : null;
}

function stage_discard(string $id): void
{
    if (preg_match('/^[a-f0-9]{24}$/', $id)) rrmdir(DATA_DIR . "/staging/$id");
}

function unpack_zip(string $zipFile, string $dest): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) throw new VaultError('This is not a valid ZIP file.');
    $entries = [];
    $bad = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $st = $zip->statIndex($i);
        if (!$st || str_ends_with($st['name'], '/')) continue;
        $path = clean_path($st['name']);
        if ($path === null) continue;
        $ext = ext_of($path);
        if ($ext !== '' && !in_array($ext, ALLOWED_EXT, true)) $bad[] = $path;
        $entries[] = [$i, $path];
    }
    if ($bad) {
        throw new VaultError('These file types are not allowed: ' . implode(', ', array_slice($bad, 0, 10)) . (count($bad) > 10 ? ' …' : ''), 422);
    }
    if (!$entries) throw new VaultError('The ZIP is empty.');
    if (count($entries) > MAX_FILES) throw new VaultError('Too many files (max ' . MAX_FILES . ').', 413);
    // A single shared root folder (e.g. "dist/") is stripped
    $roots = array_unique(array_map(fn($e) => str_contains($e[1], '/') ? explode('/', $e[1])[0] : '', $entries));
    if (count($roots) === 1 && $roots[0] !== '') {
        $cut = strlen($roots[0]) + 1;
        foreach ($entries as &$e) $e[1] = substr($e[1], $cut);
        unset($e);
    }
    $files = [];
    $total = 0;
    foreach ($entries as [$i, $path]) {
        if (isset($files[$path])) throw new VaultError("Duplicate file in ZIP: $path");
        $t = "$dest/$path";
        if (!is_dir(dirname($t))) mkdir(dirname($t), 0770, true);
        $in = $zip->getStream($zip->getNameIndex($i));
        if (!$in) throw new VaultError("Cannot read $path from the ZIP.");
        $out = fopen($t, 'wb');
        $n = 0;
        // count real bytes; header sizes cannot be trusted (zip bombs)
        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false || $chunk === '') break;
            $n += strlen($chunk);
            $total += strlen($chunk);
            if ($total > MAX_UNPACKED_BYTES) {
                fclose($in); fclose($out);
                throw new VaultError('Unpacked, the ZIP is larger than ' . (MAX_UNPACKED_BYTES >> 20) . ' MB.', 413);
            }
            fwrite($out, $chunk);
        }
        fclose($in);
        fclose($out);
        $files[$path] = $n;
    }
    $zip->close();
    return [$files, $total];
}

function guess_entry(array $files): ?string
{
    foreach (['index.html', 'index.htm'] as $c) if (isset($files[$c])) return $c;
    $html = array_values(array_filter(array_keys($files), fn($f) => preg_match('/\.html?$/i', $f) && !str_contains($f, '/')));
    return count($html) === 1 ? $html[0] : null;
}

// ---------------------------------------------------------------- disk & dashboard numbers

function disk_stats(): array
{
    $vault = 0;
    foreach (array_keys(users_all()) as $u) $vault += user_usage($u);
    return [
        'vault_bytes' => $vault,
        'trash_bytes' => dir_size(DATA_DIR . '/trash'),
        'backup_bytes' => dir_size(BACKUP_DIR),
        'disk_free' => (int)disk_free_space(DATA_DIR),
        'disk_total' => (int)disk_total_space(DATA_DIR),
    ];
}

function backups_list(): array
{
    $out = [];
    foreach (glob(BACKUP_DIR . '/gse-vault-*.tar.gz') ?: [] as $f) {
        $out[] = ['file' => basename($f), 'bytes' => filesize($f), 'created' => filemtime($f)];
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
}

function run_backup(): array
{
    $name = 'gse-vault-' . date('Y-m-d-His') . '.tar.gz';
    $target = BACKUP_DIR . "/$name";
    $cmd = sprintf(
        'tar -czf %s -C %s --exclude=./sessions --exclude=./staging --exclude=./.lock . 2>&1',
        escapeshellarg($target),
        escapeshellarg(realpath(DATA_DIR))
    );
    exec($cmd, $out, $rc);
    if ($rc > 1 || !is_file($target)) { // tar exit 1 = "file changed while reading", acceptable
        @unlink($target);
        throw new VaultError('Backup failed: ' . implode(' ', $out), 500);
    }
    $s = settings();
    $s['last_backup'] = time();
    save_settings($s);
    $keep = max(1, (int)$s['backup_keep']);
    foreach (array_slice(backups_list(), $keep) as $old) @unlink(BACKUP_DIR . '/' . $old['file']);
    return ['file' => $name, 'bytes' => filesize($target)];
}
