<?php
$expected = trim(@file_get_contents(__DIR__.'/token.sha256') ?: '');
if ($expected === '') { http_response_code(403); exit; }
$ok = false;
if (isset($_COOKIE['nexus_dbadmin']) && hash_equals($expected, $_COOKIE['nexus_dbadmin'])) {
    $ok = true;
}
if (!$ok && preg_match('#^/dbadmin/([A-Za-z0-9_-]{32,128})(/|$)#', $_SERVER['REQUEST_URI'] ?? '', $m)) {
    if (hash_equals($expected, hash('sha256', $m[1]))) {
        setcookie('nexus_dbadmin', $expected, ['httponly' => true, 'samesite' => 'Strict', 'path' => '/']);
        $ok = true;
    }
}
if (!$ok) { http_response_code(403); exit; }
@touch(__DIR__.'/last_access');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_ends_with($path, 'signon.php') && is_file(__DIR__.'/signon.php')) {
    require __DIR__.'/signon.php';
    return true;
}
$root = "__PMA_ROOT__";
$prefix = '';
if (preg_match('#^/dbadmin/[A-Za-z0-9_-]{32,128}#', $path, $pm)) { $prefix = $pm[0]; }
$rel = substr($path, strlen($prefix));
if ($rel === '') { header('Location: '.$prefix.'/'.(isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?'.$_SERVER['QUERY_STRING'] : '')); return true; }
if (str_ends_with($rel, '/')) { $rel .= 'index.php'; }
// no realpath: Debian links phpMyAdmin's libraries to /usr/share/javascript and /usr/share/nodejs (allowed in open_basedir)
$file = $root.$rel;
if (str_contains($rel, '..') || str_contains($rel, "\0") || !is_file($file)) { http_response_code(404); return true; }
if (str_ends_with($file, '.php')) {
    if (is_file(__DIR__.'/config.user.inc.php')) { require __DIR__.'/config.user.inc.php'; }
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $prefix.substr($file, strlen($root));
    $_SERVER['SCRIPT_FILENAME'] = $file;
    chdir($root);
    require $file;
    return true;
}
$types = ['css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json', 'map' => 'application/json',
    'svg' => 'image/svg+xml', 'png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'ico' => 'image/x-icon', 'webp' => 'image/webp',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject', 'html' => 'text/html; charset=utf-8', 'txt' => 'text/plain; charset=utf-8'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) { http_response_code(404); return true; }
header('Content-Type: '.$types[$ext]);
header('Content-Length: '.filesize($file));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
return true;

