<?php
// GSE Vault front controller. Apache rewrites every non-file path under base_path here.
declare(strict_types=1);

require __DIR__ . '/../lib/core.php';
require __DIR__ . '/../lib/mail.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/api.php';
require __DIR__ . '/../lib/serve.php';

$base = cfg('base_path');
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$path = str_starts_with($uri, $base) ? substr($uri, strlen($base)) : $uri;

try {
    if ($path === '') {
        header("Location: $base/", true, 301);
        exit;
    }
    if ($path === '/') {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') { // login forms post here after the API call, for the browser's password manager
            header("Location: $base/", true, 303);
            exit;
        }
        require __DIR__ . '/../lib/ui.php';
        exit;
    }
    if (preg_match('#^/api/([a-z/-]+)$#', $path, $mm)) {
        handle_api($mm[1]);
    }
    if (preg_match('#^/([a-z0-9][a-z0-9-]{1,31})/([a-z0-9][a-z0-9-]{0,62})(/.*)?$#', $path, $mm)) {
        if (!isset($mm[3])) {
            $qs = $_SERVER['QUERY_STRING'] ?? '';
            header("Location: $base/{$mm[1]}/{$mm[2]}/" . ($qs !== '' ? "?$qs" : ''), true, 301);
            exit;
        }
        serve_production($mm[1], $mm[2], $mm[3]);
    }
    not_found_page('Nothing here.');
} catch (VaultError $e) {
    if (str_starts_with($path, '/api/')) json_out(['ok' => false, 'error' => $e->getMessage()] + $e->extra, $e->status);
    not_found_page($e->getMessage(), $e->status);
} catch (Throwable $e) {
    error_log('gse-vault: ' . $e);
    if (str_starts_with($path, '/api/')) json_out(['ok' => false, 'error' => 'Something went wrong on the server.'], 500);
    not_found_page('Something went wrong on the server.', 500);
}
