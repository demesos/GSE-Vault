<?php
// Serving productions at /gse-vault/<user>/<slug>/...
declare(strict_types=1);

const SANDBOX_CSP = 'sandbox allow-scripts allow-forms allow-popups allow-popups-to-escape-sandbox allow-modals allow-downloads allow-pointer-lock allow-orientation-lock';

function prod_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    // Opaque origin: productions cannot touch vault sessions or other apps on this host.
    header('Content-Security-Policy: ' . SANDBOX_CSP);
}

function not_found_page(string $msg, int $status = 404): never
{
    http_response_code($status);
    prod_headers();
    header('Content-Type: text/html; charset=utf-8');
    echo simple_page((string)$status, '<div class="big">' . $status . '</div><p>' . htmlspecialchars($msg) . '</p>');
    exit;
}

function simple_page(string $title, string $inner, string $extraHead = ''): string
{
    $t = htmlspecialchars($title);
    $siteName = htmlspecialchars(site_name());
    return <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>$t</title>
<style>
:root{--bg:#fff8ec;--ink:#2b2340;--muted:#6f6787;--card:#fff;--line:#eadfcb;--accent:#ff8a3d;--accent2:#6c5ce7}
@media (prefers-color-scheme:dark){:root{--bg:#1d1a2b;--ink:#f3eefe;--muted:#a69fc2;--card:#272339;--line:#3a3452}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:var(--bg);color:var(--ink);font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
  background-image:radial-gradient(var(--line) 1.5px,transparent 1.5px);background-size:22px 22px;padding:24px 16px}
.wrap{max-width:760px;margin:0 auto}
.card{background:var(--card);border:3px solid var(--ink);border-radius:14px;box-shadow:6px 6px 0 var(--ink);padding:24px;margin:20px 0}
h1{font-size:clamp(26px,6vw,40px);line-height:1.1;margin:0 0 8px;letter-spacing:-.02em}
.big{font:800 clamp(56px,14vw,110px)/1 ui-monospace,Menlo,monospace;color:var(--accent)}
.muted{color:var(--muted)}
.credits{display:grid;grid-template-columns:max-content 1fr;gap:4px 16px;margin:14px 0 0}
.credits dt{font-weight:700;color:var(--muted)} .credits dd{margin:0}
ul.files{list-style:none;padding:0;margin:0}
ul.files li{padding:8px 0;border-bottom:1px dashed var(--line);display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
ul.files a{color:var(--accent2);font-weight:600;word-break:break-all}
.gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:12px}
.gallery img{width:100%;border-radius:8px;border:2px solid var(--line);image-rendering:pixelated}
.count{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin:18px 0}
.count div{background:var(--ink);color:var(--bg);border-radius:10px;padding:10px 14px;min-width:76px;text-align:center}
.count b{display:block;font:800 30px ui-monospace,Menlo,monospace}
.count span{font-size:12px;text-transform:uppercase;letter-spacing:.1em}
.center{text-align:center}
footer{text-align:center;font-size:13px;color:var(--muted);margin-top:28px}
</style>$extraHead</head><body><div class="wrap">$inner<footer>hosted on $siteName</footer></div></body></html>
HTML;
}

function serve_production(string $user, string $slug, string $rest): never
{
    $owner = user_get($user);
    if (!$owner || $owner['status'] === 'deleted') not_found_page('This production does not exist.');
    $m = prod_meta($user, $slug);
    if (!$m) not_found_page('This production does not exist (anymore).');
    $base = cfg('base_path') . "/$user/$slug/";

    // ---- timed release: coming soon, unless a valid preview key is presented
    if ($m['publish_at'] > time()) {
        $cookie = 'gsev_pv_' . substr(hash('sha256', "$user/$slug"), 0, 12);
        $key = (string)($_GET['preview'] ?? $_COOKIE[$cookie] ?? '');
        if (!hash_equals($m['preview_key'], $key)) coming_soon($m);
        if (isset($_GET['preview'])) {
            // Cookie lets the sandboxed page load its own assets; SameSite=None because sandboxed requests are cross-site.
            setcookie($cookie, $key, ['expires' => time() + 7 * 86400, 'path' => $base, 'secure' => true, 'httponly' => true, 'samesite' => 'None']);
        }
    }

    $site = prod_dir($user, $slug) . '/site';
    $rel = ltrim($rest, '/');
    if ($rel === '' || $rel === 'index.html') {
        if (!$m['entry']) generated_page($m, $site);
        if ($rel === '' || !is_file("$site/index.html")) $rel = $m['entry'];
    } elseif (str_ends_with($rel, '/')) {
        $rel .= 'index.html';
    }
    try {
        $clean = clean_path($rel);
    } catch (VaultError $e) {
        $clean = null;
    }
    if ($clean !== $rel) not_found_page('File not found.');
    $file = "$site/$rel";
    if (is_dir($file)) {
        header('Location: ' . $base . $rel . '/', true, 301);
        exit;
    }
    if (!is_file($file) && is_file("$file.html")) $file = "$file.html";
    $real = realpath($file);
    $realSite = realpath($site);
    if (!$real || !$realSite || !str_starts_with($real, $realSite . '/') || !is_file($real)) {
        if (is_file("$site/404.html")) send_file("$site/404.html", 404, $m['publish_at'] > time());
        not_found_page('File not found in this production.');
    }
    send_file($real, 200, $m['publish_at'] > time());
}

/** $private: not yet released (preview), so shared caches must not keep it. */
function send_file(string $file, int $status, bool $private = false): never
{
    $size = filesize($file);
    $mtime = filemtime($file);
    $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
    $mime = mime_for($file);
    prod_headers();
    header('Content-Type: ' . $mime);
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Cache-Control: ' . ($private ? 'private, no-cache' : (str_starts_with($mime, 'text/html') ? 'no-cache' : 'public, max-age=300')));
    header('Accept-Ranges: bytes');
    if (!in_array(ext_of($file), ['html', 'htm', 'css', 'js', 'mjs', 'json', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'ico',
        'wav', 'mp3', 'ogg', 'mp4', 'webm', 'woff', 'woff2', 'ttf', 'otf', 'wasm', 'txt', 'md', 'nfo', 'pdf', 'xml', 'map'], true)) {
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', basename($file)) . '"');
    }
    if ($status === 200 && trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    $start = 0;
    $end = $size - 1;
    if ($status === 200 && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $r) && ($r[1] !== '' || $r[2] !== '')) {
        if ($r[1] === '') $start = max(0, $size - (int)$r[2]);
        else { $start = (int)$r[1]; if ($r[2] !== '') $end = min($end, (int)$r[2]); }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $status = 206;
        header("Content-Range: bytes $start-$end/$size");
    }
    http_response_code($status);
    header('Content-Length: ' . ($end - $start + 1));
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
    $h = fopen($file, 'rb');
    fseek($h, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($h)) {
        $chunk = fread($h, min(65536, $left));
        echo $chunk;
        $left -= strlen($chunk);
    }
    fclose($h);
    exit;
}

function credits_html(array $m): string
{
    if (empty($m['credits'])) return '';
    $h = '<dl class="credits">';
    foreach ($m['credits'] as $c) $h .= '<dt>' . htmlspecialchars($c['type']) . '</dt><dd>' . htmlspecialchars($c['names']) . '</dd>';
    return $h . '</dl>';
}

function coming_soon(array $m): never
{
    http_response_code(200);
    prod_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $t = htmlspecialchars($m['title']);
    $when = htmlspecialchars(date('j F Y, H:i', $m['publish_at']));
    $ts = (int)$m['publish_at'] * 1000;
    $inner = <<<HTML
<div class="card center">
  <div class="muted" style="text-transform:uppercase;letter-spacing:.14em;font-size:13px;font-weight:700">Coming soon</div>
  <h1>$t</h1>
  <div class="count" id="c"><div><b id="d">–</b><span>days</span></div><div><b id="h">–</b><span>hours</span></div><div><b id="m">–</b><span>min</span></div><div><b id="s">–</b><span>sec</span></div></div>
  <p class="muted">Goes online on $when (Vienna time).</p>
</div>
<script>
const T=$ts;const p=n=>String(n).padStart(2,'0');
function tick(){let r=Math.max(0,Math.floor((T-Date.now())/1000));
document.getElementById('d').textContent=Math.floor(r/86400);document.getElementById('h').textContent=p(Math.floor(r%86400/3600));
document.getElementById('m').textContent=p(Math.floor(r%3600/60));document.getElementById('s').textContent=p(r%60);
if(r<=0){setTimeout(()=>location.reload(),1500);return}setTimeout(tick,1000)}tick();
</script>
HTML;
    echo simple_page($m['title'] . ' – coming soon', $inner);
    exit;
}

function generated_page(array $m, string $site): never
{
    prod_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS)) as $f) {
        $files[substr($f->getPathname(), strlen($site) + 1)] = $f->getSize();
    }
    ksort($files, SORT_NATURAL | SORT_FLAG_CASE);
    $imgs = '';
    $list = '';
    foreach ($files as $f => $size) {
        $u = htmlspecialchars(implode('/', array_map('rawurlencode', explode('/', $f))));
        if (in_array(ext_of($f), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) $imgs .= "<a href=\"$u\"><img src=\"$u\" alt=\"\" loading=\"lazy\"></a>";
        $sz = $size > 1048576 ? round($size / 1048576, 1) . ' MB' : max(1, (int)ceil($size / 1024)) . ' KB';
        $list .= '<li><a href="' . $u . '">' . htmlspecialchars($f) . '</a><span class="muted">' . $sz . '</span></li>';
    }
    $t = htmlspecialchars($m['title']);
    $date = htmlspecialchars(date('j F Y', $m['publish_at']));
    $inner = "<div class=\"card\"><h1>$t</h1><div class=\"muted\">Released $date</div>" . credits_html($m) . '</div>'
        . ($imgs ? "<div class=\"card\"><div class=\"gallery\">$imgs</div></div>" : '')
        . "<div class=\"card\"><h2 style=\"margin-top:0;font-size:18px\">Files</h2><ul class=\"files\">$list</ul></div>";
    echo simple_page($m['title'], $inner);
    exit;
}
