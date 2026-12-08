<?php
// =============================================================================
// pagepotter editor: a small in-browser code editor for one website folder
// https://github.com/amin2783/pagepotter
// =============================================================================
// GET / shows the editor; GET|POST ?api=... is the JSON API it talks to; ?asset=css|js
// serves the editor's own CSS and JS; ?download=zip sends the whole site as a .zip. The code
// editor libraries are in assets/.
//
// Safety, in layers:
//   - a login page; a signed cookie keeps the browser logged in for 30 days after the
//     last visit (see "login" below). Nothing else answers without it.
//   - every path is checked to stay inside the site folder (no "..", no symlinks out),
//     and the php-fpm pool's open_basedir only lets PHP touch that folder, this editor's
//     folder, its two settings files and its state folder.
//   - API calls need the X-Editor header, so another site can't post forms here
//     with the browser's login cookie (custom headers need a CORS preflight).
//   - a Content-Security-Policy: the page only runs its own scripts and only frames the site.
//
// Settings: the pagepotter command writes editor.json (site_root, site_url, version, state,
// logs) and login.json in /etc/pagepotter, which this editor can read but not change. What it
// writes itself (wrong-password counts, typing-help settings, file history) goes to its state
// folder, /var/lib/pagepotter. The php-fpm pool can point PAGEPOTTER_CONFIG somewhere else (one
// folder per learner); PAGEPOTTER_STATE is for local testing.
// =============================================================================
declare(strict_types=1);

const PROJECT_URL    = 'https://github.com/amin2783/pagepotter';   // where the pagepotter name and logo link to
const MAX_EDIT_BYTES = 2 * 1024 * 1024;   // bigger text files aren't opened in the editor
const MAX_TREE_ITEMS = 5000;
const KEEP_VERSIONS  = 20;   // file history: the newest versions of each file, plus one a day for a month
const BINARY_EXT     = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'tif', 'tiff',
                        'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'webm', 'mov', 'mkv', 'avi',
                        'pdf', 'zip', 'gz', 'tgz', '7z', 'rar', 'woff', 'woff2', 'ttf', 'otf', 'eot',
                        'exe', 'dll', 'so', 'bin', 'iso', 'psd', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
                        'db', 'sqlite', 'sqlite3'];
const IMAGE_EXT      = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp'];

$CONF_DIR   = rtrim((string)(getenv('PAGEPOTTER_CONFIG') ?: '/etc/pagepotter'), '/');
$STATE      = rtrim((string)(getenv('PAGEPOTTER_STATE') ?: '/var/lib/pagepotter'), '/');
$CONFIG     = json_decode((string)@file_get_contents("$CONF_DIR/editor.json"), true);
$LOGIN_FILE = "$CONF_DIR/login.json";
if (!is_array($CONFIG)) {   // pagepotter 0.1 kept both in the state folder; used until an update has finished
    $CONFIG = json_decode((string)@file_get_contents("$STATE/config.json"), true);
    $LOGIN_FILE = "$STATE/login.json";
}
if (!is_array($CONFIG) || !is_string($CONFIG['site_root'] ?? null) || !is_string($CONFIG['site_url'] ?? null)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("pagepotter isn't set up yet. Run on the server: sudo pagepotter setup\n");
}
$ROOT = rtrim($CONFIG['site_root'], '/');
$SITE = rtrim($CONFIG['site_url'], '/');
$ROOT_REAL = realpath($ROOT);
$VERSION = is_string($CONFIG['version'] ?? null) ? $CONFIG['version'] : '';
if (!getenv('PAGEPOTTER_STATE') && is_string($CONFIG['state'] ?? null)) {
    $STATE = rtrim($CONFIG['state'], '/');
}
// The site's error logs, shown in the editor's Errors drawer: {"php": "/var/log/...", ...}
$LOGS = array_filter(is_array($CONFIG['logs'] ?? null) ? $CONFIG['logs'] : [], 'is_string');
// What the site uses besides files: a private/ folder for its data, a Python app, packages from a list.
$FEATURES = ['private' => !empty($CONFIG['private']), 'python' => !empty($CONFIG['python']),
             'packages' => !empty($CONFIG['packages']), 'backups' => backup_dir() !== null];

// --- branding -----------------------------------------------------------------------------
// The pagepotter name and a small clay pot, on the login page and in the editor's top bar,
// linking to the project. The learner's own site never shows it.
const LOGO_SHAPES = '<rect x="6.5" y="2.5" width="11" height="3.5" rx="1.2" fill="#9a4a26"/>'
    . '<path d="M8 6H16C16 8 19.5 9.5 19.5 14C19.5 18.5 16 21.5 12 21.5C8 21.5 4.5 18.5 4.5 14C4.5 9.5 8 8 8 6Z" fill="#c8643a"/>'
    . '<path d="M8.2 13.2Q12 15.2 15.8 13.2" fill="none" stroke="#f6d2b5" stroke-width="1.3" stroke-linecap="round"/>';

function brand_link(int $size): string
{
    global $VERSION;
    $title = htmlspecialchars(trim("pagepotter $VERSION") . ': open the project page in a new tab');
    return '<a class="pp-brand" href="' . PROJECT_URL . '" target="_blank" rel="noopener" title="' . $title . '">'
        . '<svg class="pp-logo" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
        . LOGO_SHAPES . '</svg><span>pagepotter</span></a>';
}

function favicon_href(): string
{
    return 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">' . LOGO_SHAPES . '</svg>');
}

// --- colours --------------------------------------------------------------------------------
// GitHub's colours (Primer), light and dark, the same as the code's. The page follows the
// computer's setting, unless the Theme button picked one: that's a cookie, so the page has the
// right colours from the first paint (the login page too).
const LIGHT_COLOURS = '--bg: #ffffff; --panel: #f6f8fa; --overlay: #ffffff; --button: #f6f8fa; --button-hover: #eef1f4; '
    . '--line: #d0d7de; --text: #1f2328; --muted: #656d76; --accent: #0969da; --accent-text: #ffffff; --hover: #eaeef2; '
    . '--active: #ddf4ff; --ok: #1a7f37; --warn: #9a6700; --err: #d1242f; --err-bg: #ffebe9; '
    . '--lint-line: rgba(209, 36, 47, .12); --mark: rgba(9, 105, 218, .14); color-scheme: light;';
const DARK_COLOURS = '--bg: #0d1117; --panel: #010409; --overlay: #161b22; --button: #21262d; --button-hover: #30363d; '
    . '--line: #30363d; --text: #e6edf3; --muted: #7d8590; --accent: #1f6feb; --accent-text: #ffffff; --hover: #161b22; '
    . '--active: rgba(56, 139, 253, .18); --ok: #3fb950; --warn: #d29922; --err: #f85149; --err-bg: #25171c; '
    . '--lint-line: rgba(248, 81, 73, .15); --mark: rgba(56, 139, 253, .22); color-scheme: dark;';

function theme_css(): string
{
    return ':root { ' . LIGHT_COLOURS . " }\n"
        . '@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) { ' . DARK_COLOURS . " } }\n"
        . ':root[data-theme="dark"] { ' . DARK_COLOURS . " }\n";
}

/** data-theme for <html> when the Theme button picked light or dark. */
function theme_attr(): string
{
    $t = $_COOKIE['pp_theme'] ?? '';
    return in_array($t, ['light', 'dark'], true) ? " data-theme=\"$t\"" : '';
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
// Only this editor's own scripts run here (even if a file name or file ever slipped HTML into
// the page), and the only page it frames is the learner's site, for the preview.
$siteOrigin = preg_replace('#^(https?://[^/]+).*$#', '$1', $SITE);
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' data:; frame-src $siteOrigin; connect-src 'self'; form-action 'self'; "
    . "frame-ancestors 'none'; base-uri 'none'; object-src 'none'");

// --- login --------------------------------------------------------------------------------
// A login page and a signed cookie. With "Remember me" ticked (the default), the computer stays
// logged in: the cookie runs out SESSION_DAYS after the last visit, and every visit renews it.
// Without it, the cookie goes when the browser closes, and the server stops accepting it
// SHORT_HOURS after the last visit. login.json (written by the pagepotter command) holds the
// username, a bcrypt hash of the password and a random secret. The cookie's signature covers
// the password hash, so setting a new password signs out every browser.
const SESSION_DAYS = 30;
const SHORT_HOURS  = 12;
const RENEW_AFTER  = 600;   // seconds; re-issue the cookie at most this often
const MAX_FAILS    = 10;    // wrong passwords allowed per IP address...
const FAIL_WINDOW  = 900;   // ...in this many seconds

$HTTPS  = !in_array((string)($_SERVER['HTTPS'] ?? ''), ['', 'off'], true);
$COOKIE = $HTTPS ? '__Host-pp_login' : 'pp_login';   // __Host-: only this site, https only

function login_config(): ?array
{
    global $LOGIN_FILE;
    $raw = @file_get_contents($LOGIN_FILE);
    $c = $raw === false ? null : json_decode($raw, true);
    $ok = is_array($c) && is_string($c['user'] ?? null) && is_string($c['hash'] ?? null)
        && is_string($c['secret'] ?? null) && strlen($c['secret']) >= 32;
    return $ok ? $c : null;
}

/** How long a login lasts after the last visit, in seconds. */
function login_lifetime(bool $remember): int
{
    return $remember ? SESSION_DAYS * 86400 : SHORT_HOURS * 3600;
}

function token_sig(array $c, string $user, int $exp, bool $remember): string
{
    return hash_hmac('sha256', "$user|$exp|{$c['hash']}" . ($remember ? '' : '|short'), $c['secret']);
}

/** A valid login cookie's [expiry (unix time), remember me], or null. Remembered logins are
 *  "user.expiry.signature" (as before 0.6, so those cookies keep working); the others end in ".s". */
function token_check(array $c, string $token): ?array
{
    $p = explode('.', $token);
    $remember = count($p) === 3;
    if (!($remember || (count($p) === 4 && $p[3] === 's')) || !ctype_digit($p[1])) {
        return null;
    }
    $user = base64_decode(strtr($p[0], '-_', '+/'), true);
    $exp = (int)$p[1];
    if ($user !== $c['user'] || $exp < time() || $exp > time() + login_lifetime($remember) + 60) {
        return null;
    }
    return hash_equals(token_sig($c, $user, $exp, $remember), $p[2]) ? [$exp, $remember] : null;
}

function set_login_cookie(string $value, int $expires): void
{
    global $COOKIE, $HTTPS;
    setcookie($COOKIE, $value, ['expires' => $expires, 'path' => '/', 'secure' => $HTTPS,
                                'httponly' => true, 'samesite' => 'Lax']);
}

/** A new login cookie; without $remember it is a browser-session cookie (no expiry date). */
function issue_login_cookie(array $c, bool $remember): void
{
    $exp = time() + login_lifetime($remember);
    $user = rtrim(strtr(base64_encode($c['user']), '+/', '-_'), '=');
    set_login_cookie($user . '.' . $exp . '.' . token_sig($c, $c['user'], $exp, $remember) . ($remember ? '' : '.s'),
                     $remember ? $exp : 0);
}

/** Wrong passwords from this IP in the last FAIL_WINDOW seconds (after adding one, if $add). */
function recent_fails(string $ip, bool $add = false): int
{
    global $STATE;
    $f = @fopen("$STATE/fails.json", 'c+');
    if (!$f) {
        return 0;
    }
    flock($f, LOCK_EX);
    $all = json_decode((string)stream_get_contents($f), true);
    $all = is_array($all) ? $all : [];
    $cutoff = time() - FAIL_WINDOW;
    foreach ($all as $k => $times) {
        $all[$k] = array_values(array_filter((array)$times, fn($t) => is_int($t) && $t > $cutoff));
        if (!$all[$k]) {
            unset($all[$k]);
        }
    }
    if ($add) {
        $all[$ip][] = time();
    }
    ftruncate($f, 0);
    rewind($f);
    fwrite($f, json_encode($all));
    flock($f, LOCK_UN);
    fclose($f);
    return count($all[$ip] ?? []);
}

$login = login_config();
if ($login === null) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("The editor login isn't set up. Run on the server: sudo pagepotter password\n");
}

if (isset($_GET['logout'])) {
    set_login_cookie('', 1);
    header('Location: ./', true, 303);
    exit;
}

$user = '';
$loginError = '';
$token = token_check($login, (string)($_COOKIE[$COOKIE] ?? ''));
if ($token !== null) {
    [$exp, $remember] = $token;
    $user = $login['user'];
    if (time() - ($exp - login_lifetime($remember)) > RENEW_AFTER) {
        issue_login_cookie($login, $remember);   // counted again from now
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['login'])) {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url("//$host", PHP_URL_HOST)) {
        $loginError = 'Please log in from this page.';
    } elseif (recent_fails($ip) >= MAX_FAILS) {
        $loginError = 'Too many wrong tries. Wait 15 minutes, then try again.';
    } else {
        $nameOk = hash_equals($login['user'], (string)($_POST['user'] ?? ''));
        $passOk = password_verify((string)($_POST['pass'] ?? ''), $login['hash']);   // always run: same timing
        if ($nameOk && $passOk) {
            issue_login_cookie($login, !empty($_POST['remember']));
            header('Location: ./', true, 303);
            exit;
        }
        recent_fails($ip, true);
        usleep(700000);
        $loginError = 'Wrong username or password.';
    }
}

if ($user === '') {
    if (isset($_GET['api']) || isset($_GET['asset'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['error' => 'You were logged out. Log in again in a new tab, then save here again.']));
    }
    login_page($loginError);
}

function login_page(string $error): never
{
    global $SITE;
    $host = htmlspecialchars((string)(parse_url($SITE, PHP_URL_HOST) ?: 'site'));
    $err = $error === '' ? '' : '<p class="err" role="alert">' . htmlspecialchars($error) . '</p>';
    $days = SESSION_DAYS;
    // Ticked unless this is a failed try with it unticked.
    $checked = isset($_POST['login']) && empty($_POST['remember']) ? '' : ' checked';
    $brand = brand_link(22);
    $icon = favicon_href();
    $colours = theme_css();
    $theme = theme_attr();
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
<!doctype html>
<html lang="en"$theme>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Log in · $host · pagepotter</title>
<link rel="icon" href="$icon">
<style>
$colours* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--text);
       font: 15px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
form { width: 100%; max-width: 340px; background: var(--overlay); border: 1px solid var(--line); border-radius: 10px; padding: 24px; }
h1 { font-size: 20px; margin: 0 0 4px; }
.sub { color: var(--muted); margin: 0 0 18px; font-size: 14px; }
label { display: block; font-size: 14px; margin: 12px 0 4px; }
input { width: 100%; font: inherit; color: inherit; background: var(--bg); border: 1px solid var(--line); border-radius: 6px; padding: 8px 10px; }
input:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
button { width: 100%; margin-top: 18px; font: inherit; font-weight: 600; padding: 9px; border: 0; border-radius: 6px;
         background: var(--accent); color: var(--accent-text); cursor: pointer; }
.err { background: var(--err-bg); color: var(--err); border-radius: 6px; padding: 8px 10px; margin: 0 0 6px; font-size: 14px; }
.remember { display: flex; align-items: center; gap: 8px; margin: 14px 0 0; cursor: pointer; }
.remember input { width: auto; margin: 0; accent-color: var(--accent); }
.remember input:focus { outline-offset: 2px; }
.pp-brand { display: inline-flex; align-items: center; gap: 7px; margin: 0 0 18px; color: var(--text); text-decoration: none;
            font-weight: 700; font-size: 15px; }
.pp-brand:hover span { text-decoration: underline; text-underline-offset: 3px; }
.pp-logo { display: block; flex: none; }
</style>
</head>
<body>
<form method="post" action="./">
  $brand
  <h1>Code editor</h1>
  <p class="sub">for $host</p>
  $err
  <input type="hidden" name="login" value="1">
  <label for="user">Username</label>
  <input id="user" name="user" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
  <label for="pass">Password</label>
  <input id="pass" name="pass" type="password" autocomplete="current-password" required>
  <label class="remember"><input type="checkbox" name="remember" value="1"$checked> Remember me for $days days</label>
  <button type="submit">Log in</button>
</form>
</body>
</html>
HTML;
    exit;
}

final class ApiError extends Exception
{
    public function __construct(public int $status, string $message)
    {
        parent::__construct($message);
    }
}

function out(array $data): never
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(int $status, string $message): never
{
    http_response_code($status);
    out(['error' => $message]);
}

// --- paths --------------------------------------------------------------------------------

/** Normalise a path relative to ROOT: forward slashes, no empty or "." parts, never "..". */
function clean_rel(string $rel): string
{
    $rel = str_replace('\\', '/', $rel);
    if (str_contains($rel, "\0")) {
        throw new ApiError(400, 'Bad path');
    }
    $parts = [];
    foreach (explode('/', $rel) as $p) {
        if ($p === '' || $p === '.') {
            continue;
        }
        if ($p === '..') {
            throw new ApiError(400, 'Paths with ".." are not allowed');
        }
        $parts[] = $p;
    }
    return implode('/', $parts);
}

function inside_root(string $real): bool
{
    global $ROOT_REAL;
    return $real === $ROOT_REAL || str_starts_with($real, $ROOT_REAL . '/');
}

/** Absolute path of something that must already exist inside ROOT. */
function existing(string $rel): string
{
    global $ROOT_REAL;
    $rel = clean_rel($rel);
    $real = realpath($rel === '' ? $ROOT_REAL : $ROOT_REAL . '/' . $rel);
    if ($real === false) {
        throw new ApiError(404, "Not found: /$rel");
    }
    if (!inside_root($real)) {
        throw new ApiError(403, 'That is outside the website folder');
    }
    return $real;
}

function check_name(string $name): void
{
    if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 150
        || preg_match('/[\x00-\x1f\/\\\\]/', $name)) {
        throw new ApiError(400, "\"$name\" can't be used as a name");
    }
}

/** Absolute path for something new: its folder must exist inside ROOT, the name must be free. */
function fresh(string $rel): string
{
    $rel = clean_rel($rel);
    if ($rel === '') {
        throw new ApiError(400, 'A name is needed');
    }
    $slash = strrpos($rel, '/');
    $parentRel = $slash === false ? '' : substr($rel, 0, $slash);
    $name = $slash === false ? $rel : substr($rel, $slash + 1);
    check_name($name);
    $dir = existing($parentRel);
    if (!is_dir($dir)) {
        throw new ApiError(400, "/$parentRel is not a folder");
    }
    $path = $dir . '/' . $name;
    if (file_exists($path) || is_link($path)) {
        throw new ApiError(409, "/$rel already exists");
    }
    return $path;
}

function rel_of(string $abs): string
{
    global $ROOT_REAL;
    return ltrim(substr($abs, strlen($ROOT_REAL)), '/');
}

function ext_of(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

/** Text we can show in the editor: not a known binary type, no NUL bytes, valid UTF-8. */
function is_text_file(string $path): bool
{
    if (in_array(ext_of($path), BINARY_EXT, true)) {
        return false;
    }
    $head = (string)@file_get_contents($path, false, null, 0, 8192);
    return !str_contains($head, "\0");
}

// --- operations ---------------------------------------------------------------------------

function tree(): array
{
    global $ROOT_REAL;
    $count = 0;
    $walk = function (string $dir, string $rel, int $depth) use (&$walk, &$count): array {
        $items = [];
        $names = @scandir($dir);
        if ($names === false) {
            return [];
        }
        foreach ($names as $n) {
            if ($n === '.' || $n === '..' || str_starts_with($n, '.~')) {   // .~ = our own temp files
                continue;
            }
            $p = "$dir/$n";
            if (is_link($p)) {
                continue;   // could point anywhere; leave symlinks alone
            }
            if (++$count > MAX_TREE_ITEMS) {
                break;
            }
            $r = $rel === '' ? $n : "$rel/$n";
            if (is_dir($p)) {
                $items[] = ['name' => $n, 'path' => $r, 'dir' => true,
                            'children' => $depth < 15 ? $walk($p, $r, $depth + 1) : []];
            } else {
                $items[] = ['name' => $n, 'path' => $r, 'dir' => false, 'size' => @filesize($p) ?: 0];
            }
        }
        usort($items, fn($a, $b) => ($b['dir'] <=> $a['dir']) ?: strnatcasecmp($a['name'], $b['name']));
        return $items;
    };
    return $walk($ROOT_REAL, '', 0);
}

function read_file(string $rel): never
{
    $p = existing($rel);
    if (!is_file($p)) {
        throw new ApiError(400, 'That is a folder, not a file');
    }
    $size = (int)filesize($p);
    if (!is_text_file($p)) {
        $info = ['path' => rel_of($p), 'binary' => true, 'size' => $size];
        if (in_array(ext_of($p), IMAGE_EXT, true) && ($dims = @getimagesize($p))) {
            [$info['width'], $info['height']] = $dims;
        }
        out($info);
    }
    if ($size > MAX_EDIT_BYTES) {
        throw new ApiError(413, 'This file is too big to edit here (over 2 MB)');
    }
    $content = (string)file_get_contents($p);
    if (!preg_match('//u', $content)) {
        out(['path' => rel_of($p), 'binary' => true, 'size' => $size]);   // not UTF-8 text
    }
    out(['path' => rel_of($p), 'content' => $content, 'hash' => sha1($content), 'size' => $size]);
}

/** Replace a file's contents in one step, so the website never serves a half-written file. */
function write_file(string $path, string $content): void
{
    $perm = file_exists($path) ? (fileperms($path) & 0777) : 0644;
    $tmp = dirname($path) . '/.~' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $content, LOCK_EX) !== false) {
        @chmod($tmp, $perm ?: 0644);
        if (@rename($tmp, $path)) {
            return;
        }
        @unlink($tmp);
    }
    // The folder isn't writable but maybe the file is: write it in place.
    if (@file_put_contents($path, $content, LOCK_EX) === false) {
        throw new ApiError(500, 'Could not save: no permission to write ' . '/' . rel_of($path));
    }
}

/** For PHP files: the first syntax error, if any. Saving still happens either way. */
function lint(string $path, string $code): ?array
{
    if (!preg_match('/\.(php\d?|phtml)$/i', $path) || !function_exists('token_get_all')) {
        return null;
    }
    try {
        token_get_all($code, TOKEN_PARSE);
        return null;
    } catch (ParseError $e) {
        return ['line' => $e->getLine(), 'message' => $e->getMessage()];
    }
}

function save(array $in): never
{
    $p = existing((string)($in['path'] ?? ''));
    if (!is_file($p)) {
        throw new ApiError(400, 'That is a folder, not a file');
    }
    $content = $in['content'] ?? null;
    if (!is_string($content)) {
        throw new ApiError(400, 'Nothing to save');
    }
    if (strlen($content) > MAX_EDIT_BYTES) {
        throw new ApiError(413, 'Too big to save from here (over 2 MB)');
    }
    $base = $in['base'] ?? null;
    $old = (string)@file_get_contents($p);
    if (empty($in['force']) && is_string($base) && sha1($old) !== $base) {
        throw new ApiError(409, 'This file was changed somewhere else since you opened it');
    }
    if ($old !== $content) {
        keep_version(rel_of($p), $old);
    }
    write_file($p, $content);
    clearstatcache();
    out(['ok' => true, 'path' => rel_of($p), 'hash' => sha1($content), 'lint' => lint($p, $content)]);
}

function create(array $in): never
{
    $p = fresh((string)($in['path'] ?? ''));
    if (($in['type'] ?? 'file') === 'dir') {
        if (!@mkdir($p, 0755)) {
            throw new ApiError(500, 'Could not make the folder (permissions?)');
        }
    } else {
        if (@file_put_contents($p, '') === false) {
            throw new ApiError(500, 'Could not make the file (permissions?)');
        }
        @chmod($p, 0644);
    }
    out(['ok' => true, 'path' => rel_of($p)]);
}

function rename_item(array $in): never
{
    $from = existing((string)($in['from'] ?? ''));
    if (rel_of($from) === '') {
        throw new ApiError(400, "The main folder can't be renamed");
    }
    $to = fresh((string)($in['to'] ?? ''));
    if (is_dir($from) && str_starts_with($to . '/', $from . '/')) {
        throw new ApiError(400, "A folder can't be moved inside itself");
    }
    $fromRel = rel_of($from);
    if (!@rename($from, $to)) {
        throw new ApiError(500, 'Could not rename (permissions?)');
    }
    $toRel = rel_of($to);
    foreach (is_dir($to) ? files_under($to) : [$to] as $f) {   // the history moves along
        $rel = rel_of($f);
        move_history($fromRel . substr($rel, strlen($toRel)), $rel);
    }
    out(['ok' => true, 'path' => $toRel]);
}

function remove_tree(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        if (!@unlink($path)) {
            throw new ApiError(500, 'Could not delete /' . rel_of($path));
        }
        return;
    }
    foreach (scandir($path) ?: [] as $n) {
        if ($n !== '.' && $n !== '..') {
            remove_tree("$path/$n");
        }
    }
    if (!@rmdir($path)) {
        throw new ApiError(500, 'Could not delete /' . rel_of($path));
    }
}

function delete_item(array $in): never
{
    $rel = clean_rel((string)($in['path'] ?? ''));
    if ($rel === '') {
        throw new ApiError(400, "The main folder can't be deleted");
    }
    global $ROOT_REAL;
    $path = $ROOT_REAL . '/' . $rel;
    if (is_link($path)) {                       // delete the link itself, never what it points to
        $parent = existing(dirname($rel) === '.' ? '' : dirname($rel));
        if (!@unlink($parent . '/' . basename($rel))) {
            throw new ApiError(500, 'Could not delete');
        }
        out(['ok' => true]);
    }
    $target = existing($rel);
    // Keep the last version of each text file in its history: making a file with the same
    // name again and opening History brings it back.
    foreach (array_slice(is_dir($target) ? files_under($target) : [$target], 0, 500) as $f) {
        if (is_text_file($f) && (int)filesize($f) <= MAX_EDIT_BYTES) {
            keep_version(rel_of($f), (string)@file_get_contents($f));
        }
    }
    remove_tree($target);
    out(['ok' => true]);
}

function upload(): never
{
    $dirRel = clean_rel((string)($_POST['dir'] ?? ''));
    $dir = existing($dirRel);
    if (!is_dir($dir)) {
        throw new ApiError(400, "/$dirRel is not a folder");
    }
    $overwrite = ($_POST['overwrite'] ?? '') === '1';
    $files = $_FILES['files'] ?? null;
    if (!$files || !is_array($files['name'])) {
        throw new ApiError(400, 'No files received (maybe too big? The limit is 50 MB)');
    }
    $done = [];
    $errors = [];
    foreach ($files['name'] as $i => $name) {
        $name = basename(str_replace('\\', '/', (string)$name));
        try {
            if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                $why = in_array($files['error'][$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'too big' : 'upload error ' . $files['error'][$i];
                throw new ApiError(400, "$name: $why");
            }
            check_name($name);
            $target = $dir . '/' . $name;
            $rel = ltrim("$dirRel/$name", '/');
            if (file_exists($target)) {
                if (!$overwrite || is_dir($target)) {
                    throw new ApiError(409, "$name already exists");
                }
                if (!is_link($target) && is_text_file($target) && (int)filesize($target) <= MAX_EDIT_BYTES) {
                    keep_version($rel, (string)@file_get_contents($target));
                }
            } else {
                $target = fresh($rel);
            }
            if (!move_uploaded_file($files['tmp_name'][$i], $target)) {
                throw new ApiError(500, "$name: could not store it (permissions?)");
            }
            @chmod($target, 0644);
            $done[] = $rel;
        } catch (ApiError $e) {
            $errors[] = $e->getMessage();
        }
    }
    out(['ok' => !$errors, 'uploaded' => $done, 'errors' => $errors]);
}

// --- copying -------------------------------------------------------------------------------
/** A free path for $name in $dir: the name itself, else "name copy.ext", "name copy 2.ext", ... */
function free_name(string $dir, string $name): string
{
    $taken = fn($n) => file_exists("$dir/$n") || is_link("$dir/$n");
    if (!$taken($name)) {
        return "$dir/$name";
    }
    $dot = strrpos($name, '.');
    [$base, $ext] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
    for ($i = 1; $i < 1000; $i++) {
        $try = $base . ' copy' . ($i > 1 ? " $i" : '') . $ext;
        if (!$taken($try)) {
            return "$dir/$try";
        }
    }
    throw new ApiError(409, "No free name for a copy of $name");
}

function copy_tree(string $from, string $to, int &$count): void
{
    if (++$count > MAX_TREE_ITEMS) {
        throw new ApiError(413, 'Too many files to copy at once');
    }
    if (is_dir($from)) {
        if (!@mkdir($to, 0755)) {
            throw new ApiError(500, 'Could not make /' . rel_of($to) . ' (permissions?)');
        }
        foreach (@scandir($from) ?: [] as $n) {
            if ($n !== '.' && $n !== '..' && !is_link("$from/$n") && !str_starts_with($n, '.~')) {
                copy_tree("$from/$n", "$to/$n", $count);
            }
        }
        return;
    }
    if (!@copy($from, $to)) {
        throw new ApiError(500, 'Could not copy /' . rel_of($from) . ' (permissions?)');
    }
    @chmod($to, (fileperms($from) & 0777) ?: 0644);
}

/** Copy a file or folder into a folder; a name that's taken gets " copy" added. */
function copy_item(array $in): never
{
    $from = existing((string)($in['from'] ?? ''));
    $dirRel = clean_rel((string)($in['dir'] ?? ''));
    $dir = existing($dirRel);
    if (!is_dir($dir)) {
        throw new ApiError(400, "/$dirRel is not a folder");
    }
    if (rel_of($from) === '' || (is_dir($from) && str_starts_with($dir . '/', $from . '/'))) {
        throw new ApiError(400, "A folder can't be copied into itself");
    }
    $to = free_name($dir, basename($from));
    $count = 0;
    copy_tree($from, $to, $count);
    out(['ok' => true, 'path' => rel_of($to)]);
}

/** Every file under a folder (symlinks are left alone). */
function files_under(string $dir): array
{
    $files = [];
    foreach (@scandir($dir) ?: [] as $n) {
        $p = "$dir/$n";
        if ($n === '.' || $n === '..' || is_link($p)) {
            continue;
        }
        if (is_dir($p)) {
            array_push($files, ...files_under($p));
        } else {
            $files[] = $p;
        }
    }
    return $files;
}

// --- file history -------------------------------------------------------------------------
// Every save keeps the version it replaces, in the state folder (outside the site): the newest
// KEEP_VERSIONS of each file, plus the last one of each day for a month. Restoring loads a
// version into the editor; saving it makes it the file again.

function history_dir(string $rel): string
{
    global $STATE;
    return "$STATE/history/" . sha1($rel);
}

/** The version files in a history folder, newest first. */
function version_files(string $dir): array
{
    $files = glob("$dir/*.v") ?: [];
    rsort($files);
    return $files;
}

/** Remember $content as an earlier version of the file at $rel. Never stops a save. */
function keep_version(string $rel, string $content): void
{
    if ($content === '' || strlen($content) > MAX_EDIT_BYTES) {
        return;
    }
    $dir = history_dir($rel);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return;
    }
    @file_put_contents("$dir/path", $rel);
    $versions = version_files($dir);
    if ($versions && @sha1_file($versions[0]) === sha1($content)) {
        return;   // already the newest version
    }
    @file_put_contents($dir . '/' . sprintf('%013d', (int)(microtime(true) * 1000)) . '.v', $content);
    prune_versions($dir);
}

function prune_versions(string $dir): void
{
    $days = [];
    $monthAgo = (time() - 30 * 86400) * 1000;
    foreach (version_files($dir) as $i => $f) {
        $ms = (int)basename($f, '.v');
        $day = gmdate('Y-m-d', intdiv($ms, 1000));
        if ($i >= KEEP_VERSIONS && (isset($days[$day]) || $ms < $monthAgo)) {
            @unlink($f);
        }
        $days[$day] = true;
    }
}

function move_history(string $fromRel, string $toRel): void
{
    $from = history_dir($fromRel);
    if ($fromRel === $toRel || !is_dir($from)) {
        return;
    }
    $to = history_dir($toRel);
    if (!is_dir($to) && !@rename($from, $to)) {
        return;
    }
    if (is_dir($from)) {   // the new name already had a history: put them together
        foreach (version_files($from) as $f) {
            @rename($f, "$to/" . basename($f));
        }
        @unlink("$from/path");
        @rmdir($from);
        prune_versions($to);
    }
    @file_put_contents("$to/path", $toRel);
}

function history(string $rel): never
{
    $rel = clean_rel($rel);
    $list = [];
    foreach (version_files(history_dir($rel)) as $f) {
        $list[] = ['id' => basename($f, '.v'), 'time' => (int)basename($f, '.v'), 'size' => (int)@filesize($f)];
    }
    out(['path' => $rel, 'versions' => $list]);
}

function get_version(string $rel, string $id): never
{
    if (!preg_match('/^\d{13}$/', $id)) {
        throw new ApiError(400, 'Bad version');
    }
    $content = @file_get_contents(history_dir(clean_rel($rel)) . "/$id.v");
    if ($content === false) {
        throw new ApiError(404, 'That version is gone');
    }
    out(['content' => $content]);
}

// --- settings -----------------------------------------------------------------------------
// The typing-help choice, kept on the server so it follows the learner to any computer.
const HELPER_FLAGS = ['lineNumbers', 'indent', 'closeTags', 'closeBrackets', 'matching', 'emmet'];

function load_settings(): array
{
    global $STATE;
    $s = json_decode((string)@file_get_contents("$STATE/settings.json"), true);
    return is_array($s) ? $s : [];
}

function save_settings(array $in): never
{
    global $STATE;
    $h = $in['helpers'] ?? null;
    if (!is_array($h)) {
        throw new ApiError(400, 'Bad settings');
    }
    $clean = ['preset' => in_array($h['preset'] ?? '', ['plain', 'helpers', 'full', 'custom'], true) ? $h['preset'] : 'plain',
              'suggest' => in_array($h['suggest'] ?? '', ['off', 'key', 'typing'], true) ? $h['suggest'] : 'typing'];
    foreach (HELPER_FLAGS as $k) {
        $clean[$k] = !empty($h[$k]);
    }
    $s = load_settings();
    $s['helpers'] = $clean;
    $tmp = "$STATE/.settings." . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT) . "\n") === false || !@rename($tmp, "$STATE/settings.json")) {
        @unlink($tmp);
        throw new ApiError(500, "Could not save the settings in $STATE");
    }
    out(['ok' => true]);
}

// --- the site's error logs ----------------------------------------------------------------
// The Errors drawer shows the newest entries of the logs editor.json names: PHP's error log,
// nginx's error log for the site, and the ones pagepotter writes itself.
const LOG_FORMATS = [
    // [05-Dec-2026 14:03:21 UTC] PHP Warning:  Undefined variable $x in /var/www/site/index.php on line 3
    'php'   => '/^\[(\d{2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2}(?: [\w\/+-]+)?)\] (?:PHP )?(.*)$/',
    // 2026/12/05 14:03:21 [error] 812#812: *3 open() "/var/www/site/x" failed (13: Permission denied), client: ...
    'nginx' => '/^(\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}) \[(\w+)\] (.*)$/',
    // [2026-12-05 14:03:21] ... (pagepotter's own logs, in UTC)
    'other' => '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] (.*)$/',
];

/** The end of a file: about the last $bytes, starting at a whole line. */
function log_tail(string $path, int $bytes = 65536): string
{
    $f = @fopen($path, 'r');
    if (!$f) {
        return '';
    }
    $size = (int)(fstat($f)['size'] ?? 0);
    if ($size > $bytes) {
        fseek($f, $size - $bytes);
    }
    $text = (string)stream_get_contents($f);
    fclose($f);
    if ($size > $bytes) {
        $nl = strpos($text, "\n");
        $text = $nl === false ? '' : substr($text, $nl + 1);
    }
    return $text;
}

function parse_log(string $source, string $text): array
{
    $re = LOG_FORMATS[$source] ?? LOG_FORMATS['other'];
    $entries = [];
    $skip = false;
    foreach (explode("\n", rtrim($text, "\n")) as $line) {
        if (!preg_match($re, $line, $m)) {
            if ($entries && !$skip && strlen($entries[count($entries) - 1]['text']) < 4000) {
                $entries[count($entries) - 1]['text'] .= "\n" . rtrim($line);   // the rest of a stack trace
            }
            continue;
        }
        $msg = $m[2];
        $skip = false;
        if ($source === 'nginx') {
            $skip = !in_array($m[2], ['error', 'crit', 'alert', 'emerg'], true);   // not warnings and notices
            $msg = preg_replace(['/^\d+#\d+: (\*\d+ )?/', '/, (client|server|host|referrer|upstream): ("[^"]*"|[^,]*)/'],
                                '', $m[3]);
            // pagepotter's own deny rules (dotfiles, private/, vendor/, ...) at work: on a public
            // site that is almost always a bot looking for /.git/config or /.env, not a mistake.
            $skip = $skip || str_starts_with($msg, 'access forbidden by rule');
        }
        if (preg_match('/^pagepotter check [0-9a-f]+$/', $msg)) {
            $skip = true;   // left by "sudo pagepotter status", which checks that the log works
        }
        $time = strtotime($source === 'php' || $source === 'nginx' ? $m[1] : $m[1] . ' UTC');
        if (!$skip) {
            $entries[] = ['source' => $source, 'time' => $time ?: 0, 'text' => rtrim((string)$msg)];
        }
    }
    return $entries;
}

function read_logs(): never
{
    global $LOGS, $ROOT, $ROOT_REAL;
    $entries = [];
    foreach ($LOGS as $source => $path) {
        foreach (parse_log((string)$source, log_tail($path)) as $i => $e) {
            $e['seq'] = $i;
            $entries[] = $e;
        }
    }
    usort($entries, fn($a, $b) => [$b['time'], $b['seq']] <=> [$a['time'], $a['seq']]);
    $entries = array_slice($entries, 0, 200);
    $prefixes = array_unique([$ROOT_REAL . '/', $ROOT . '/']);
    foreach ($entries as &$e) {   // site paths as the editor shows them: /index.php
        $e['text'] = str_replace($prefixes, '/', $e['text']);
        unset($e['seq']);
    }
    unset($e);
    out(['entries' => $entries]);
}

// --- looking inside a SQLite database -----------------------------------------------------
// Opened read-only: the editor shows tables and runs SELECTs, the site's own code changes it.
function db_view(string $rel, string $sql): never
{
    $p = existing($rel);
    if (!is_file($p)) {
        throw new ApiError(400, 'That is a folder, not a file');
    }
    if (!class_exists('SQLite3')) {
        throw new ApiError(501, "Looking inside a database needs PHP's SQLite extension. On the server: "
            . 'sudo pagepotter setup, and say yes to the PHP extensions.');
    }
    try {
        $db = new SQLite3($p, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $db->busyTimeout(2000);
        $tables = [];
        $res = $db->query("SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view') "
            . "AND name NOT LIKE 'sqlite_%' ORDER BY name");
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $count = $row['type'] === 'table'
                ? (int)$db->querySingle('SELECT COUNT(*) FROM "' . str_replace('"', '""', $row['name']) . '"') : null;
            $tables[] = ['name' => $row['name'], 'rows' => $count];
        }
        $result = ['path' => rel_of($p), 'tables' => $tables];
        if (trim($sql) !== '') {
            $stmt = $db->prepare($sql);
            if (!$stmt->readOnly()) {
                throw new ApiError(400, "Only reading here (SELECT ...): the editor never changes the database. "
                    . "The site's code can.");
            }
            $res = $stmt->execute();
            $columns = [];
            for ($i = 0; $i < $res->numColumns(); $i++) {
                $columns[] = $res->columnName($i);
            }
            $rows = [];
            $more = false;
            while ($row = $res->fetchArray(SQLITE3_NUM)) {   // (reading past the end would start over)
                if (count($rows) === 500) {
                    $more = true;
                    break;
                }
                $rows[] = array_map(fn($v) => !is_string($v) ? $v
                    : (!preg_match('//u', $v) ? '(' . strlen($v) . ' bytes)' : (strlen($v) > 500 ? substr($v, 0, 500) . '…' : $v)),
                    $row);
            }
            $result += ['columns' => $columns, 'rows' => $rows, 'more' => $more];
        }
        out($result);
    } catch (ApiError $e) {
        throw $e;
    } catch (Exception $e) {
        throw new ApiError(400, 'SQLite: ' . $e->getMessage());
    }
}

// --- the whole site as a .zip -------------------------------------------------------------
// Written straight to the browser, so a big site needs no temporary space on the server.
const STORED_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'mp3', 'ogg', 'm4a', 'mp4', 'webm', 'mov', 'mkv',
                    'zip', 'gz', 'tgz', '7z', 'rar', 'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx'];   // already compressed

/** One file as a download (also the ones in private/, which the site doesn't serve). */
function download_file(string $path): never
{
    $name = basename($path);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $name)
        . "\"; filename*=UTF-8''" . rawurlencode($name));
    header('Content-Length: ' . (int)filesize($path));
    while (ob_get_level()) {
        ob_end_clean();
    }
    readfile($path);
    exit;
}

function download(string $kind, string $rel): never
{
    try {
        if ($kind === 'backup') {
            zip_backup((string)($_GET['day'] ?? ''));
        }
        $path = existing($rel);
        if ($kind === 'file' && is_file($path)) {
            download_file($path);
        }
        if ($kind === 'zip' && is_dir($path)) {
            zip_site($path);
        }
        throw new ApiError(400, $kind === 'zip' ? 'That is not a folder' : 'That is not a file');
    } catch (ApiError $e) {
        http_response_code($e->status);
        header('Content-Type: text/plain; charset=utf-8');
        exit($e->getMessage() . "\n");
    }
}

/** A .zip written straight to the browser, one entry at a time (no temp file, no ZipArchive):
 *  deflated up to 8 MB, stored as it is above that or when it's compressed already. */
final class ZipOut
{
    private $out;
    private int $offset = 0;
    private string $central = '';
    private int $count = 0;

    public function __construct(string $filename)
    {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        while (ob_get_level()) {
            ob_end_clean();
        }
        $this->out = fopen('php://output', 'wb');
    }

    /** A folder ($isDir), a file with its $data, or the file at $path copied as it is. */
    public function add(string $name, bool $isDir, int $mtime, ?string $data = null, ?string $path = null): void
    {
        $t = getdate($mtime ?: time());
        $time = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $date = (max(0, $t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
        $method = $crc = $size = 0;
        if (!$isDir && $data !== null) {
            $size = strlen($data);
            $crc = crc32($data);
            if (!in_array(ext_of($name), STORED_EXT, true) && ($packed = gzdeflate($data, 6)) !== false
                && strlen($packed) < $size) {
                [$method, $data] = [8, $packed];
            }
        } elseif (!$isDir && $path !== null) {
            $size = (int)filesize($path);
            $crc = (int)hexdec((string)hash_file('crc32b', $path));
        }
        $packedSize = $data === null ? $size : strlen($data);
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc, $packedSize, $size,
                       strlen($name), 0) . $name;
        fwrite($this->out, $header);
        if ($data !== null) {
            fwrite($this->out, $data);
        } elseif ($size > 0 && $path !== null && ($f = @fopen($path, 'rb'))) {
            stream_copy_to_stream($f, $this->out, $size);
            fclose($f);
        }
        $attrs = (($isDir ? 040755 : 0100644) << 16) | ($isDir ? 0x10 : 0);
        $this->central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0x0800, $method, $time, $date, $crc,
                               $packedSize, $size, strlen($name), 0, 0, 0, 0, $attrs, $this->offset) . $name;
        $this->offset += strlen($header) + $packedSize;
        $this->count++;
    }

    public function finish(): never
    {
        fwrite($this->out, $this->central);
        fwrite($this->out, pack('VvvvvVVv', 0x06054b50, 0, 0, $this->count, $this->count, strlen($this->central),
                                $this->offset, 0));
        fclose($this->out);
        exit;
    }
}

/** A folder (the whole site by default) as a .zip. */
function zip_site(?string $base = null): never
{
    global $ROOT_REAL, $SITE;
    $base ??= $ROOT_REAL;
    $items = [];
    $total = 0;
    $walk = function (string $dir) use (&$walk, &$items, &$total): void {
        foreach (@scandir($dir) ?: [] as $n) {
            $p = "$dir/$n";
            if ($n === '.' || $n === '..' || str_starts_with($n, '.~') || is_link($p)) {
                continue;
            }
            if (is_dir($p)) {
                $items[] = [$p, true];
                $walk($p);
            } elseif (is_file($p) && is_readable($p)) {
                $items[] = [$p, false];
                $total += (int)filesize($p);
            }
        }
    };
    if ($base !== false) {
        $walk($base);
    }
    if (count($items) > 65000 || $total > 3900 * 1024 * 1024) {
        http_response_code(413);
        header('Content-Type: text/plain; charset=utf-8');
        exit("That is too big for a .zip download from here (over 65,000 files or 3.9 GB).\n");
    }
    $name = $base === $ROOT_REAL ? (string)parse_url($SITE, PHP_URL_HOST) : basename($base);
    $zip = new ZipOut((preg_replace('/[^A-Za-z0-9._-]/', '', $name) ?: 'site') . '-' . date('Y-m-d') . '.zip');
    foreach ($items as [$path, $isDir]) {
        $name = ltrim(substr($path, strlen((string)$base)), '/') . ($isDir ? '/' : '');
        $mtime = (int)@filemtime($path);
        if ($isDir) {
            $zip->add($name, true, $mtime);
        } elseif (filesize($path) <= 8 * 1024 * 1024 && !in_array(ext_of($path), STORED_EXT, true)) {
            $zip->add($name, false, $mtime, (string)@file_get_contents($path));
        } else {
            $zip->add($name, false, $mtime, null, $path);
        }
    }
    $zip->finish();
}

// --- backups ------------------------------------------------------------------------------
// Every night the server copies the whole site into a .tar.gz (pagepotter backup-sites) and
// keeps the last 7. The editor lists them, shows the files of one, puts a file back into the
// site (what the file has now goes to its history first), or sends a whole day as a .zip.

const MAX_RESTORE_BYTES = 64 * 1024 * 1024;

function backup_dir(): ?string
{
    global $CONFIG;
    $dir = $CONFIG['backups'] ?? null;
    return is_string($dir) && @is_dir($dir) ? rtrim($dir, '/') : null;
}

function backup_file(string $day): string
{
    $dir = backup_dir();
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        throw new ApiError(400, 'Bad day');
    }
    if ($dir === null || !is_file("$dir/$day.tar.gz")) {
        throw new ApiError(404, "There is no copy from $day (only the last 7 days are kept)");
    }
    return "$dir/$day.tar.gz";
}

function gz_bytes($gz, int $length): string
{
    $data = '';
    while (strlen($data) < $length && ($chunk = gzread($gz, $length - strlen($data))) !== false && $chunk !== '') {
        $data .= $chunk;
    }
    return $data;
}

/** Go through a .tar.gz one entry at a time, without unpacking it anywhere:
 *  $each(path, isDir, isFile, size, mtime, read). read() returns the content, or with a stream
 *  writes it there. Returning false stops. Long names (GNU and pax) are understood. */
function tar_walk(string $file, callable $each): void
{
    $gz = @gzopen($file, 'rb');
    if (!$gz) {
        throw new ApiError(500, 'Could not open the copy ' . basename($file));
    }
    $long = null;
    try {
        while (strlen($h = gz_bytes($gz, 512)) === 512 && trim($h, "\0") !== '') {
            $size = (int)octdec(trim(substr($h, 124, 12), "\0 "));
            $mtime = (int)octdec(trim(substr($h, 136, 12), "\0 "));
            $type = $h[156];
            $name = rtrim(substr($h, 0, 100), "\0");
            if (substr($h, 257, 5) === 'ustar' && ($prefix = rtrim(substr($h, 345, 155), "\0")) !== '') {
                $name = "$prefix/$name";
            }
            $padded = $size + (512 - $size % 512) % 512;
            if ($type === 'L' || $type === 'x' || $type === 'g') {   // the name of the next entry, or pax data
                $data = substr(gz_bytes($gz, $padded), 0, $size);
                if ($type === 'L') {
                    $long = rtrim($data, "\0");
                } elseif ($type === 'x' && preg_match('/^\d+ path=(.*)$/m', $data, $m)) {
                    $long = $m[1];
                }
                continue;
            }
            if ($long !== null) {
                [$name, $long] = [$long, null];
            }
            $done = 0;
            $read = function ($to = null) use ($gz, $size, &$done): string {
                $data = '';
                while ($done < $size && ($chunk = gzread($gz, min($size - $done, 1 << 20))) !== false && $chunk !== '') {
                    $done += strlen($chunk);
                    if ($to) {
                        fwrite($to, $chunk);
                    } else {
                        $data .= $chunk;
                    }
                }
                return $data;
            };
            $path = trim(preg_replace('#^(\./)+#', '', $name), '/');
            $go = $path === '' || $each($path, $type === '5', $type === '0' || $type === "\0" || $type === '7',
                                          $size, $mtime, $read);
            if ($padded - $done > 0) {
                gz_bytes($gz, $padded - $done);
            }
            if ($go === false) {
                break;
            }
        }
    } finally {
        gzclose($gz);
    }
}

function backups_list(): never
{
    $dir = backup_dir();
    $list = [];
    foreach ($dir === null ? [] : (glob("$dir/*.tar.gz") ?: []) as $f) {
        $day = basename($f, '.tar.gz');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $list[] = ['day' => $day, 'size' => (int)@filesize($f), 'time' => (int)@filemtime($f) * 1000];
        }
    }
    usort($list, fn($a, $b) => strcmp($b['day'], $a['day']));
    out(['backups' => $list]);
}

function backup_files(string $day): never
{
    $files = [];
    $more = false;
    tar_walk(backup_file($day), function ($path, $isDir, $isFile, $size, $mtime) use (&$files, &$more) {
        if ($isFile && !str_starts_with(basename($path), '.~')) {
            if (count($files) >= MAX_TREE_ITEMS) {
                $more = true;
                return false;
            }
            $files[] = ['path' => $path, 'size' => $size, 'time' => $mtime * 1000];
        }
        return true;
    });
    usort($files, fn($a, $b) => strnatcasecmp($a['path'], $b['path']));
    out(['day' => $day, 'files' => $files, 'more' => $more]);
}

/** The folders of $relDir, made inside the site where they're missing. */
function make_folders(string $relDir): void
{
    $done = '';
    foreach ($relDir === '' ? [] : explode('/', $relDir) as $part) {
        $next = $done === '' ? $part : "$done/$part";
        $parent = existing($done);
        if (!is_dir("$parent/$part")) {
            check_name($part);
            if (file_exists("$parent/$part") || !@mkdir("$parent/$part", 0755)) {
                throw new ApiError(409, "Could not make the folder /$next");
            }
        }
        $done = $next;
    }
}

function restore_backup(array $in): never
{
    $rel = clean_rel((string)($in['path'] ?? ''));
    $day = (string)($in['day'] ?? '');
    if ($rel === '') {
        throw new ApiError(400, 'Which file?');
    }
    $content = null;
    tar_walk(backup_file($day), function ($path, $isDir, $isFile, $size, $mtime, $read) use ($rel, &$content) {
        if (!$isFile || $path !== $rel) {
            return true;
        }
        if ($size > MAX_RESTORE_BYTES) {
            throw new ApiError(413, 'That file is too big to put back from here (over 64 MB): download the copy as a .zip instead');
        }
        $content = $read();
        return false;
    });
    if ($content === null) {
        throw new ApiError(404, "/$rel isn't in the copy from $day");
    }
    $slash = strrpos($rel, '/');
    make_folders($slash === false ? '' : substr($rel, 0, $slash));
    global $ROOT_REAL;
    if (file_exists("$ROOT_REAL/$rel") || is_link("$ROOT_REAL/$rel")) {
        $path = existing($rel);
        if (!is_file($path)) {
            throw new ApiError(409, "/$rel is a folder now");
        }
        $old = (string)@file_get_contents($path);
        if ($old !== $content && is_text_file($path)) {
            keep_version($rel, $old);
        }
    } else {
        $path = fresh($rel);
    }
    write_file($path, $content);
    clearstatcache();
    out(['ok' => true, 'path' => rel_of($path), 'hash' => sha1($content)]);
}

/** One day's copy of the site as a .zip. */
function zip_backup(string $day): never
{
    global $SITE;
    $file = backup_file($day);
    $host = preg_replace('/[^A-Za-z0-9._-]/', '', (string)parse_url($SITE, PHP_URL_HOST)) ?: 'site';
    $zip = new ZipOut("$host-$day-backup.zip");
    tar_walk($file, function ($path, $isDir, $isFile, $size, $mtime, $read) use ($zip) {
        if ($isDir) {
            $zip->add("$path/", true, $mtime);
        } elseif ($isFile && $size <= 8 * 1024 * 1024) {
            $zip->add($path, false, $mtime, $read());
        } elseif ($isFile) {   // big: through a temp file, since the .zip needs its checksum first
            $tmp = tempnam(sys_get_temp_dir(), 'pp-backup-');
            $f = fopen($tmp, 'wb');
            $read($f);
            fclose($f);
            $zip->add($path, false, $mtime, null, $tmp);
            @unlink($tmp);
        }
        return true;
    });
    $zip->finish();
}

function api(string $op): never
{
    header('Content-Type: application/json; charset=utf-8');
    global $ROOT_REAL;
    if ($ROOT_REAL === false || !is_dir($ROOT_REAL)) {
        fail(500, 'The website folder is missing on the server');
    }
    if (($_SERVER['HTTP_X_EDITOR'] ?? '') !== '1') {
        fail(403, 'Missing X-Editor header');
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $in = [];
    if ($post && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) {
            fail(400, 'Bad request body');
        }
    }
    $writes = ['save', 'create', 'rename', 'copy', 'delete', 'upload', 'settings', 'restore'];
    if (in_array($op, $writes, true) && !$post) {
        fail(405, 'Use POST');
    }
    try {
        match ($op) {
            'tree'     => out(['tree' => tree()]),
            'read'     => read_file((string)($_GET['path'] ?? '')),
            'save'     => save($in),
            'create'   => create($in),
            'rename'   => rename_item($in),
            'delete'   => delete_item($in),
            'upload'   => upload(),
            'copy'     => copy_item($in),
            'history'  => history((string)($_GET['path'] ?? '')),
            'version'  => get_version((string)($_GET['path'] ?? ''), (string)($_GET['id'] ?? '')),
            'settings' => save_settings($in),
            'log'      => read_logs(),
            'db'       => db_view((string)($_GET['path'] ?? ''), (string)($_GET['sql'] ?? '')),
            'backups'  => backups_list(),
            'backup'   => backup_files((string)($_GET['day'] ?? '')),
            'restore'  => restore_backup($in),
            default    => fail(404, 'Unknown action'),
        };
    } catch (ApiError $e) {
        fail($e->status, $e->getMessage());
    } catch (Throwable $e) {
        error_log('pagepotter: ' . $e);
        fail(500, 'Something went wrong on the server: ' . $e->getMessage());
    }
}

if (isset($_GET['api'])) {
    api((string)$_GET['api']);
}
if (isset($_GET['download'])) {
    download((string)$_GET['download'], (string)($_GET['path'] ?? ''));
}

// The editor's own CSS and JS live at the end of this file and are served as separate files
// with the content's hash in the URL, so the browser keeps them for a year and only fetches
// them again after an update (the hash changes, so the URL does too).
if (isset($_GET['asset'])) {
    $kind = (string)$_GET['asset'];
    if (!in_array($kind, ['css', 'js'], true)) {
        http_response_code(404);
        exit;
    }
    header($kind === 'css' ? 'Content-Type: text/css; charset=utf-8' : 'Content-Type: text/javascript; charset=utf-8');
    if (($_GET['v'] ?? '') === asset_version($kind)) {
        header('Cache-Control: private, max-age=31536000, immutable');
    } else {
        header('Cache-Control: no-cache');   // old or missing version: don't pin it
    }
    echo asset_body($kind);
    exit;
}

function asset_body(string $kind): string
{
    return $kind === 'css' ? editor_css() : editor_js();
}

function asset_version(string $kind): string
{
    static $v = [];
    return $v[$kind] ??= substr(sha1(asset_body($kind)), 0, 12);
}

// --- the page -----------------------------------------------------------------------------

header('Content-Type: text/html; charset=utf-8');
$config = json_encode(['site' => $SITE, 'user' => $user, 'version' => $VERSION, 'settings' => load_settings(),
                       'logs' => (bool)$LOGS] + $FEATURES,
                      JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
$host = htmlspecialchars((string)(parse_url($SITE, PHP_URL_HOST) ?: 'site'));
$monaco = 'assets/monaco-0.58.0-2';   // bundled (tools/build-monaco.sh); nginx serves assets/ with a long cache
?>
<!doctype html>
<html lang="en"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $host ?> · pagepotter</title>
<link rel="icon" href="<?= favicon_href() ?>">
<link rel="stylesheet" href="<?= $monaco ?>/monaco.css">
<link rel="stylesheet" href="?asset=css&amp;v=<?= asset_version('css') ?>">
</head>
<body>
<header class="bar">
  <?= brand_link(20) ?>
  <button id="sideBtn" title="Show or hide the file list" aria-pressed="true">Files</button>
  <span class="host"><?= $host ?></span>
  <span id="filePath" class="path">no file open</span>
  <span id="dirty" class="dirty" title="Not saved yet" hidden>●</span>
  <span class="grow"></span>
  <span id="status" class="status" role="status"></span>
  <button id="historyBtn" disabled title="Earlier versions of this file" aria-expanded="false">History</button>
  <button id="saveBtn" class="primary" disabled title="Save (Ctrl+S)">Save <kbd>Ctrl+S</kbd></button>
  <button id="previewBtn" aria-pressed="false" title="Show the page next to the code">Preview</button>
  <a id="siteLink" class="btn" target="_blank" rel="noopener" title="Open the website in a new tab">Site ↗</a>
  <a id="logoutBtn" class="btn" href="?logout=1" title="Log out on this computer">Log out</a>
</header>
<main class="layout" id="layout">
  <aside class="side" id="side">
    <div class="side-tools">
      <button id="newFileBtn" title="New file in the selected folder">+ File</button>
      <button id="newDirBtn" title="New folder in the selected folder">+ Folder</button>
      <button id="uploadBtn" title="Upload images or other files (or drag them onto the list)">Upload</button>
      <button id="refreshBtn" title="Reload the file list">↻</button>
      <div class="where" id="where"></div>
      <input type="file" id="uploadInput" multiple hidden>
    </div>
    <div class="tree" id="tree" role="tree"></div>
    <div class="side-hint" id="sideHint" hidden></div>
    <div class="side-foot">
      <a id="zipBtn" class="btn" href="?download=zip" download title="Download the whole site as a .zip file">⤓ .zip</a>
      <button id="backupBtn" hidden aria-expanded="false" title="The site as it was on each of the last 7 nights: get a file back">Backups</button>
      <span class="grow"></span>
      <button id="tipsBtn" class="foot-btn" aria-expanded="false" title="Show or hide the keys worth knowing">Tips</button>
    </div>
  </aside>
  <section class="editor-wrap" id="editorWrap">
    <div class="code-area">
      <div id="editor"></div>
      <div id="empty" class="empty">Pick a file on the left, or make a new one with “+ File”.</div>
      <div id="dbView" class="db-view" hidden>
        <div class="db-head"><strong id="dbTitle"></strong><span class="muted">only looking: the editor never changes the database, the site's code does</span></div>
        <div class="db-tables" id="dbTables"></div>
        <form class="db-query" id="dbForm"><input id="dbSql" spellcheck="false" autocomplete="off" placeholder="SELECT * FROM ..." aria-label="SQL query"><button type="submit">Run</button></form>
        <div class="db-result" id="dbResult"></div>
      </div>
      <div id="backupView" class="db-view" hidden>
        <div class="db-head"><strong id="bkTitle"></strong><span class="muted">Put back copies a file into the site. If it's there now, a text file's current content goes to its History first.</span>
          <span class="grow"></span><button id="bkClose" title="Back to the code">✕ Close</button></div>
        <input id="bkFilter" class="bk-filter" spellcheck="false" autocomplete="off" placeholder="Find a file: type part of its name" aria-label="Find a file">
        <div class="bk-list" id="bkList"></div>
      </div>
    </div>
    <div id="lintBar" class="lint" hidden></div>
    <div id="drawer" class="drawer" hidden>
      <div class="drawer-head">
        <strong>Errors and messages from the site</strong><span class="muted">newest first</span>
        <span class="grow"></span>
        <button id="logReload" title="Look for new errors">↻</button>
        <button id="logClear" title="Hide the errors listed now">Clear</button>
        <button id="logClose" title="Close">✕</button>
      </div>
      <div class="drawer-list" id="logList"></div>
    </div>
    <div class="foot">
      <button id="errBtn" class="foot-btn" aria-expanded="false" title="Errors from the site's PHP and web server">Errors <span id="errCount" class="count"></span></button>
      <span class="grow"></span>
      <button id="themeBtn" class="foot-btn" title="Light or dark (auto: like the computer)">Theme: auto</button>
      <button id="helpBtn" class="foot-btn" aria-expanded="false" title="How much the editor helps while you type">Typing help</button>
    </div>
    <div id="helpPanel" class="pop help-pop" hidden role="dialog" aria-label="Typing help">
      <div class="pop-title">Typing help</div>
      <div class="presets" id="presets">
        <button data-preset="plain">Beginner</button><button data-preset="helpers">Intermediate</button><button data-preset="full">Pro</button><button data-preset="custom">Custom</button>
      </div>
      <p class="pop-note" id="presetNote"></p>
      <label><input type="checkbox" data-h="lineNumbers"> Line numbers</label>
      <label><input type="checkbox" data-h="indent"> Indent new lines</label>
      <label><input type="checkbox" data-h="closeTags"> Close HTML tags</label>
      <label><input type="checkbox" data-h="closeBrackets"> Close brackets and quotes</label>
      <label><input type="checkbox" data-h="matching"> Highlight the matching tag or bracket</label>
      <label><input type="checkbox" data-h="emmet"> Emmet (<code>ul>li*3</code> then <kbd>Tab</kbd>)</label>
      <label class="sel">Suggestions
        <select data-h="suggest"><option value="off">off</option><option value="key">on Ctrl+Space</option><option value="typing">while typing</option></select>
      </label>
    </div>
  </section>
  <div class="splitter" id="splitter" hidden title="Drag to resize"></div>
  <section class="preview" id="preview" hidden>
    <div class="preview-bar">
      <span class="url" id="previewUrl"></span>
      <select id="sizeSel" title="How wide the preview is">
        <option value="0">Fit</option><option value="390">Phone</option><option value="768">Tablet</option><option value="1280">Laptop</option>
      </select>
      <button id="reloadBtn" title="Reload the preview">↻</button>
      <a id="popBtn" class="btn" target="_blank" rel="noopener" title="Open this page in a new tab">↗</a>
    </div>
    <div class="frame-box" id="frameBox">
      <!-- sandbox without allow-top-navigation: a script on the page can't send this tab away (and lose unsaved work) -->
      <iframe id="frame" title="Page preview" allow="fullscreen"
              sandbox="allow-scripts allow-forms allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-modals allow-downloads"></iframe>
    </div>
  </section>
</main>
<div id="menu" class="pop menu" hidden role="menu"></div>
<div id="quickOpen" class="pop quick" hidden role="dialog" aria-label="Go to file">
  <input id="qoInput" spellcheck="false" autocomplete="off" placeholder="Go to file: type part of its name" aria-label="File name">
  <div id="qoList" class="qo-list"></div>
</div>
<div id="backupPanel" class="pop history-pop" hidden role="dialog" aria-label="Backups">
  <div class="pop-title">Backups</div>
  <p class="pop-note">The server copies the whole site every night and keeps the last 7. Open one to get a file back, or download it.</p>
  <div class="versions" id="backupList"></div>
</div>
<div id="historyPanel" class="pop history-pop" hidden role="dialog" aria-label="History">
  <div class="pop-title" id="historyTitle">History</div>
  <p class="pop-note">Every save keeps the version before it. Pick one to load it here, then save to keep it (or press <kbd>Ctrl+Z</kbd> to go back).</p>
  <div class="versions" id="versions"></div>
</div>

<script src="<?= $monaco ?>/monaco.js"></script>
<script type="application/json" id="pp-config"><?= $config ?></script>
<script src="?asset=js&amp;v=<?= asset_version('js') ?>"></script>
</body>
</html>
<?php
// --- the editor's CSS and JS (served by ?asset=css / ?asset=js) ---------------------------

function editor_css(): string
{
    return theme_css() . <<<'EDITOR_CSS_END'
* { box-sizing: border-box; }
html, body { height: 100%; margin: 0; }
body { background: var(--panel); color: var(--text); font: 14px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
       display: flex; flex-direction: column; overflow: hidden; }
button, .btn { font: inherit; color: inherit; background: var(--button); border: 1px solid var(--line); border-radius: 6px;
       padding: 4px 10px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
button:hover:not(:disabled), .btn:hover { background: var(--button-hover); }
button:disabled { opacity: .5; cursor: default; }
button.primary { background: var(--accent); border-color: var(--accent); color: var(--accent-text); font-weight: 600; }
button.primary:hover:not(:disabled) { background: var(--accent); filter: brightness(1.08); }
button[aria-pressed="true"] { background: var(--active); border-color: var(--accent); }
kbd { font: 11px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; opacity: .75; }
code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

.bar { display: flex; align-items: center; gap: 8px; padding: 6px 10px; background: var(--panel); border-bottom: 1px solid var(--line); min-height: 46px; }
.pp-brand { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px 2px 0; margin-right: 2px;
            border-right: 1px solid var(--line); color: var(--text); text-decoration: none; font-weight: 700; white-space: nowrap; }
.pp-brand:hover span { text-decoration: underline; text-underline-offset: 3px; }
.pp-logo { display: block; flex: none; }
.host { font-weight: 700; }
.path { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; color: var(--muted);
        overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.path.open { color: var(--text); }
.dirty { color: var(--warn); font-size: 18px; line-height: 1; }
.grow { flex: 1; }
.status { font-size: 13px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 40vw; }
.status.ok { color: var(--ok); } .status.warn { color: var(--warn); } .status.err { color: var(--err); }

.layout { flex: 1; display: flex; min-height: 0; }
.side { width: 250px; flex: none; display: flex; flex-direction: column; background: var(--panel); border-right: 1px solid var(--line); min-height: 0; }
.side.hidden { display: none; }
.side-tools { display: flex; flex-wrap: wrap; gap: 6px; padding: 8px; border-bottom: 1px solid var(--line); }
.side-tools button, .side-tools .btn { padding: 3px 8px; font-size: 13px; }
.where { width: 100%; font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tree { flex: 1; overflow: auto; padding: 4px 0; user-select: none; }
.tree:focus { outline: none; }
.row.sel { background: var(--mark); }
.row.active, .row.active.sel { background: var(--active); }
.row.cut { opacity: .45; }
.row.drop { background: var(--active); box-shadow: inset 0 0 0 2px var(--accent); }
.menu { position: fixed; width: auto; min-width: 210px; padding: 4px; }
.menu-item { display: flex; width: 100%; justify-content: space-between; gap: 24px; border: 0; background: transparent;
             padding: 5px 10px; font-size: 13px; border-radius: 4px; }
.menu-item:hover, .menu-item:focus { background: var(--hover); outline: none; }
.menu-item kbd { color: var(--muted); }
.menu-sep { height: 1px; background: var(--line); margin: 4px 2px; }
.quick { position: fixed; top: 56px; left: 50%; transform: translateX(-50%); width: min(560px, calc(100vw - 32px)); padding: 6px; }
.quick input { width: 100%; font: inherit; color: inherit; background: var(--bg); border: 1px solid var(--line); border-radius: 6px; padding: 6px 9px; }
.quick input:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
.qo-list { max-height: 50vh; overflow: auto; margin-top: 6px; color: var(--muted); font-size: 13px; }
.qo-item { display: flex; width: 100%; gap: 10px; align-items: baseline; border: 0; background: transparent; padding: 4px 8px;
           border-radius: 4px; font-size: 13px; color: var(--text); }
.qo-item.on { background: var(--active); }
.qo-item .muted { font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.row { display: flex; align-items: center; gap: 6px; height: 26px; padding-right: 6px; cursor: pointer; font-size: 13.5px; white-space: nowrap; }
.row:hover { background: var(--hover); }
.row.active { background: var(--active); }
.row.cwd .name { font-weight: 600; }
.row .name { overflow: hidden; text-overflow: ellipsis; flex: 1; }
.row .twist { width: 12px; text-align: center; color: var(--muted); flex: none; }
.row .dot { width: 9px; height: 9px; border-radius: 2px; flex: none; background: var(--muted); }
.dot.html { background: #e44d26; } .dot.css { background: #2965f1; } .dot.js { background: #e5b800; }
.dot.php { background: #8892bf; } .dot.img { background: #2da44e; } .dot.folder { background: transparent; border: 1.5px solid var(--muted); }
.row .acts { display: none; gap: 2px; }
.row:hover .acts, .row:focus-within .acts { display: flex; }
.acts button { border: 0; background: transparent; padding: 0 5px; font-size: 13px; color: var(--muted); height: 22px; }
.acts button:hover { color: var(--text); background: var(--line); }
.side-hint { padding: 8px 10px; font-size: 12px; color: var(--muted); border-top: 1px solid var(--line); }
.side-hint[hidden] { display: none; }
.side-foot { display: flex; align-items: center; gap: 6px; padding: 2px 6px; min-height: 28px; border-top: 1px solid var(--line); }
.side-foot button, .side-foot .btn { padding: 1px 8px; font-size: 12.5px; }

.editor-wrap { flex: 1; min-width: 0; position: relative; display: flex; flex-direction: column; }
.code-area { flex: 1; min-height: 0; position: relative; }
#editor { height: 100%; }
.empty { position: absolute; inset: 0; display: grid; place-items: center; color: var(--muted); background: var(--bg); text-align: center; padding: 20px; }
.empty[hidden] { display: none; }
.lint { padding: 6px 12px; background: var(--err-bg); color: var(--err); font-size: 13px; cursor: pointer; border-top: 1px solid var(--line); }
.lint[hidden] { display: none; }
.lint .hint, .entry .hint { display: block; color: var(--text); margin-top: 3px; font: 13px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
.pp-lint-line { background: var(--lint-line); }
.db-view { position: absolute; inset: 0; overflow: auto; padding: 12px 14px; background: var(--bg); display: flex; flex-direction: column; gap: 10px; }
.db-view[hidden] { display: none; }
.db-head { display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; font-size: 13px; }
.db-head strong { font-size: 15px; }
.db-tables { display: flex; flex-wrap: wrap; gap: 6px; font-size: 13px; color: var(--muted); }
.db-tables button { font-size: 13px; padding: 2px 10px; }
.db-query { display: flex; gap: 6px; }
.db-query input { flex: 1; min-width: 0; font: 13px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: inherit;
                  background: var(--bg); border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; }
.db-result { font-size: 13px; }
.db-result.err { color: var(--err); }
.db-result table { border-collapse: collapse; font: 12.5px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
.db-result th, .db-result td { border: 1px solid var(--line); padding: 3px 8px; text-align: left; vertical-align: top;
                               max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.db-result th { background: var(--hover); position: sticky; top: 0; }
.db-result td.null { color: var(--muted); font-style: italic; }

.foot { display: flex; align-items: center; gap: 6px; padding: 2px 6px; min-height: 28px; background: var(--panel); border-top: 1px solid var(--line); }
.foot-btn { border: 0; background: transparent; padding: 2px 8px; font-size: 12.5px; color: var(--muted); }
.foot-btn:hover:not(:disabled), .foot-btn[aria-expanded="true"] { background: var(--hover); color: var(--text); }
.side-foot .foot-btn { padding: 2px 8px; font-size: 12.5px; }
.foot-btn.has-new { color: var(--err); font-weight: 600; }
.count:empty { display: none; }
.drawer { height: 34%; min-height: 120px; display: flex; flex-direction: column; background: var(--panel); border-top: 1px solid var(--line); }
.drawer[hidden] { display: none; }
.drawer-head { display: flex; align-items: center; gap: 8px; padding: 4px 8px; border-bottom: 1px solid var(--line); font-size: 13px; }
.drawer-head button { padding: 1px 8px; font-size: 12.5px; }
.muted { color: var(--muted); }
.drawer-list { flex: 1; overflow: auto; }
.entry { padding: 6px 10px; border-bottom: 1px solid var(--line); }
.entry.go { cursor: pointer; }
.entry.go:hover { background: var(--hover); }
.entry .meta { font-size: 12px; color: var(--muted); display: flex; gap: 8px; align-items: center; }
.entry .msg { margin: 2px 0 0; white-space: pre-wrap; word-break: break-word; font: 12.5px/1.45 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
.entry .empty-note, .drawer-list .empty-note { padding: 14px 10px; color: var(--muted); }
.src { font-size: 11px; font-weight: 600; padding: 0 6px; border-radius: 4px; background: var(--hover); color: var(--text); }
.src.php { background: #8892bf; color: #fff; } .src.nginx { background: #2da44e; color: #fff; }
.src.python { background: #3572a5; color: #fff; } .src.packages { background: #b35900; color: #fff; }

.pop { position: absolute; z-index: 40; width: 300px; padding: 10px 12px; font-size: 13px; background: var(--overlay); color: var(--text);
       border: 1px solid var(--line); border-radius: 8px; box-shadow: 0 8px 24px rgba(0,0,0,.25); }
.pop[hidden] { display: none; }
.help-pop { right: 8px; bottom: 34px; }
.history-pop { position: fixed; width: 340px; }
.pop-title { font-weight: 700; margin-bottom: 6px; }
.pop-note { color: var(--muted); margin: 4px 0 8px; font-size: 12.5px; }
.pop label { display: flex; align-items: center; gap: 8px; padding: 3px 0; cursor: pointer; }
.pop label.sel { justify-content: space-between; }
.pop select, .preview-bar select { font: inherit; font-size: 12.5px; color: inherit; background: var(--button); border: 1px solid var(--line); border-radius: 6px; padding: 2px 4px; }
.presets { display: flex; gap: 4px; }
.presets button { flex: 1 1 auto; justify-content: center; padding: 3px 6px; font-size: 12.5px; }
.versions { max-height: 50vh; overflow: auto; margin: 0 -6px; }
.versions button { display: flex; width: 100%; justify-content: space-between; border: 0; background: transparent; padding: 5px 6px; font-size: 13px; }
.versions .size { color: var(--muted); font-size: 12px; }
.backup-row { display: flex; align-items: center; gap: 8px; padding: 4px 6px; font-size: 13px; }
.backup-row .when { flex: 1; }
.versions .backup-row button, .backup-row .btn { display: inline-flex; width: auto; padding: 1px 8px; font-size: 12.5px;
                                                  border: 1px solid var(--line); background: var(--button); }
.backup-row .size { font-size: 12px; white-space: nowrap; }
.bk-filter { font: 13px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: inherit; background: var(--bg);
             border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; }
.bk-list { font-size: 13px; }
.bk-row { display: flex; align-items: center; gap: 10px; padding: 3px 4px; border-bottom: 1px solid var(--line); }
.bk-row:hover { background: var(--hover); }
.bk-path { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
           font: 12.5px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
.bk-row button { padding: 1px 8px; font-size: 12.5px; }

.splitter { width: 6px; flex: none; cursor: col-resize; background: var(--line); }
.splitter:hover, .splitter.drag { background: var(--accent); }
.preview { width: 45%; min-width: 220px; flex: none; display: flex; flex-direction: column; background: var(--panel); }
.preview[hidden], .splitter[hidden] { display: none; }
.preview-bar { display: flex; gap: 6px; padding: 6px; border-bottom: 1px solid var(--line); align-items: center; }
.preview-bar .url { flex: 1; min-width: 0; font: 12.5px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: var(--muted);
                    overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.preview-bar button, .preview-bar .btn { padding: 2px 8px; }
.frame-box { flex: 1; position: relative; overflow: hidden; background: var(--bg); }
#frame { position: absolute; left: 0; top: 0; width: 100%; height: 100%; border: 0; background: #fff; transform-origin: 0 0; }
.frame-box.sized #frame { box-shadow: 0 0 0 1px var(--line), 0 4px 16px rgba(0,0,0,.15); }
.layout.dragging iframe { pointer-events: none; }

@media (max-width: 760px) {
  .bar { flex-wrap: wrap; }
  .status { order: 10; width: 100%; max-width: none; }
  .side { position: absolute; z-index: 20; top: 92px; bottom: 0; left: 0; box-shadow: 4px 0 16px rgba(0,0,0,.25); }
  .preview { position: absolute; z-index: 15; top: 92px; bottom: 0; right: 0; width: 100% !important; }
  .splitter { display: none !important; }
  kbd { display: none; }
  .pp-brand span { display: none; }
  .help-pop { left: 8px; right: 8px; width: auto; }
  .history-pop { left: 8px !important; right: 8px; width: auto; }
}
EDITOR_CSS_END;
}

function editor_js(): string
{
    return <<<'EDITOR_JS_END'
"use strict";
const CONFIG = JSON.parse(document.getElementById('pp-config').textContent);
const $ = (id) => document.getElementById(id);
const store = {
  get(k, d) { try { const v = localStorage.getItem('pp.' + k); return v === null ? d : JSON.parse(v); } catch { return d; } },
  set(k, v) { try { localStorage.setItem('pp.' + k, JSON.stringify(v)); } catch {} },
};

// ---- server calls -------------------------------------------------------------------------
async function api(op, body, query) {
  let url = '?api=' + encodeURIComponent(op);
  if (query) url += '&' + new URLSearchParams(query);
  const opts = { headers: { 'X-Editor': '1' }, credentials: 'same-origin' };
  if (body instanceof FormData) { opts.method = 'POST'; opts.body = body; }
  else if (body) { opts.method = 'POST'; opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  let res;
  try { res = await fetch(url, opts); }
  catch { const e = new Error('Can\'t reach the server. Check the internet connection.'); e.status = 0; throw e; }
  let data = null;
  try { data = await res.json(); } catch {}
  if (!res.ok || !data || data.error) {
    let msg = data && data.error;
    if (!msg) msg = res.status === 413 ? 'Too big for the server (limit 50 MB)'
                 : res.status === 401 ? 'You were logged out. Log in again in a new tab, then save here again.'
                 : 'Server error ' + res.status;
    const e = new Error(msg); e.status = res.status; throw e;
  }
  return data;
}

// ---- status line --------------------------------------------------------------------------
let statusTimer = 0;
function setStatus(text, kind = '', sticky = false) {
  const s = $('status');
  s.textContent = text; s.className = 'status ' + kind; s.title = text;
  clearTimeout(statusTimer);
  if (!sticky && kind !== 'err' && text) statusTimer = setTimeout(() => { s.textContent = ''; }, 6000);
}
const timeNow = () => new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

// ---- file types ---------------------------------------------------------------------------
const ext = (p) => { const m = /\.([^./]+)$/.exec(p); return m ? m[1].toLowerCase() : ''; };
const isPage = (p) => ['html', 'htm', 'php'].includes(ext(p));
// The languages a beginner's site uses. Other text files open as plain text.
function languageFor(p) {
  switch (ext(p)) {
    case 'html': case 'htm': return 'html';
    case 'php': case 'phtml': return 'php';
    case 'css': return 'css';
    case 'py': return 'python';
    case 'js': case 'mjs': return 'javascript';
    case 'json': return 'json';
    case 'md': return 'markdown';
    case 'sql': return 'sql';
    case 'svg': case 'xml': return 'xml';
    default: return 'plaintext';
  }
}
function dotClass(p, dir) {
  if (dir) return 'folder';
  const e = ext(p);
  if (['html', 'htm'].includes(e)) return 'html';
  if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'avif'].includes(e)) return 'img';
  return ['css', 'js', 'php'].includes(e) ? e : '';
}

// ---- typing help --------------------------------------------------------------------------
// How much the editor does on its own. Beginners often learn best when it types nothing for them;
// the code is coloured in every preset. The choice is saved on the server, so it follows the
// learner to any computer. (The keys plain/helpers/full are what settings.json stores.)
const PRESETS = {
  plain:   { lineNumbers: true, indent: false, closeTags: false, closeBrackets: false, matching: false, suggest: 'off', emmet: false },
  helpers: { lineNumbers: true, indent: true, closeTags: true, closeBrackets: true, matching: true, suggest: 'off', emmet: false },
  full:    { lineNumbers: true, indent: true, closeTags: true, closeBrackets: true, matching: true, suggest: 'typing', emmet: true },
};
const mac = /Mac|iPhone|iPad/.test(navigator.platform);
const PRESET_NAMES = { plain: 'Beginner', helpers: 'Intermediate', full: 'Pro', custom: 'Custom' };
const PRESET_NOTES = {
  plain: 'The editor types only what you type, and shows no pop-ups. Good for learning the tags by heart.',
  helpers: 'Indenting, and closing tags and brackets for you.',
  full: 'Everything: also suggestions while you type, and Emmet.',
  custom: 'Your own mix of the switches below.',
};
function helpersFrom(saved) {
  const preset = saved && PRESET_NAMES[saved.preset] ? saved.preset : 'plain';
  const h = { preset, ...(PRESETS[preset] || PRESETS.plain) };
  if (preset === 'custom') for (const k of Object.keys(PRESETS.full)) if (saved[k] !== undefined) h[k] = saved[k];
  return h;
}
let helpers = helpersFrom(CONFIG.settings && CONFIG.settings.helpers);

// ---- editor -------------------------------------------------------------------------------
// Monaco, the editor inside VS Code, in GitHub's light or dark colours (built into the bundle by
// tools/build-monaco.sh), with its own keys and its own indenting (4 spaces, or what the file
// already uses). pagepotter adds only what it lacks: closing HTML tags as they're
// typed, HTML suggestions and Enter between tags in .php files, and the PHP words.
// Light or dark: like the computer (auto), or picked with the Theme button, which keeps the
// choice in a cookie so the server colours the page right from the start.
const dark = matchMedia('(prefers-color-scheme: dark)');
let theme = document.documentElement.dataset.theme || 'auto';
const isDark = () => theme === 'dark' || (theme === 'auto' && dark.matches);
const editor = monaco.editor.create($('editor'), {
  model: null, theme: isDark() ? 'github-dark' : 'github-light', automaticLayout: true, fixedOverflowWidgets: true,
  wordWrap: store.get('wrap', true) ? 'on' : 'off', minimap: { enabled: false },
});
function applyTheme() {
  if (theme === 'auto') delete document.documentElement.dataset.theme;
  else document.documentElement.dataset.theme = theme;
  monaco.editor.setTheme(isDark() ? 'github-dark' : 'github-light');
  $('themeBtn').textContent = 'Theme: ' + theme;
}
function nextTheme() {
  theme = { auto: 'light', light: 'dark', dark: 'auto' }[theme];
  document.cookie = 'pp_theme=' + (theme === 'auto' ? '; Max-Age=0' : theme + '; Max-Age=31536000')
    + '; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  applyTheme();
}
dark.addEventListener('change', applyTheme);

function toggleWrap() {
  const on = editor.getOption(monaco.editor.EditorOption.wordWrap) !== 'on';
  editor.updateOptions({ wordWrap: on ? 'on' : 'off' });
  store.set('wrap', on);
}
const suggestOff = editor.createContextKey('ppSuggestOff', false);
editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.Space, () => {}, 'ppSuggestOff');   // suggestions off: not even on Ctrl+Space
editor.addCommand(monaco.KeyMod.Alt | monaco.KeyCode.KeyZ, toggleWrap);

// Where the cursor is in a page: in PHP code (<?php ... ?>), in a <script> or <style>, in a
// comment, or in the HTML itself.
function textBefore(model, pos) {
  return model.getValueInRange(new monaco.Range(1, 1, pos.lineNumber, pos.column));
}
function inPhpCode(text) { return text.lastIndexOf('<?') > text.lastIndexOf('?>'); }
function inHtml(model, text) {
  const lang = model.getLanguageId(), low = text.toLowerCase();
  if (lang !== 'html' && lang !== 'php') return false;
  if (lang === 'php' && inPhpCode(text)) return false;
  return low.lastIndexOf('<script') <= low.lastIndexOf('</script') && low.lastIndexOf('<style') <= low.lastIndexOf('</style')
      && low.lastIndexOf('<!--') <= low.lastIndexOf('-->');
}

// Typing ">" at the end of an opening tag adds its closing tag after the cursor: <p>|</p>.
// Enter between the two then puts the closing tag two lines down, indented (Monaco does that).
const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
editor.onDidChangeModelContent((e) => {
  if (!helpers.closeTags || e.isUndoing || e.isRedoing || e.changes.length !== 1 || e.changes[0].text !== '>') return;
  const model = editor.getModel(), r = e.changes[0].range;
  const pos = new monaco.Position(r.startLineNumber, r.startColumn + 1);
  const before = textBefore(model, pos);
  const m = /<([a-zA-Z][\w:.-]*)(\s[^<>]*)?>$/.exec(before);
  if (!m || before.endsWith('/>') || VOID_TAGS.includes(m[1].toLowerCase()) || !inHtml(model, before.slice(0, m.index))) return;
  const closing = '</' + m[1] + '>';
  if (model.getLineContent(pos.lineNumber).slice(pos.column - 1).toLowerCase().startsWith(closing.toLowerCase())) return;
  queueMicrotask(() => {   // (not from inside the change itself)
    if (editor.getModel() !== model || !pos.equals(editor.getPosition())) return;
    const at = monaco.Selection.fromPositions(pos, pos);
    editor.executeEdits('close-tag', [{ range: at, text: closing }], [at]);
  });
});

// VS Code's indenting rules for HTML, which Monaco's own HTML lacks: a closing tag typed by hand
// (</tr>) moves back to line up with its opening tag.
const HTML_INDENT = {
  increaseIndentPattern: /<(?!\?|(?:area|base|br|col|frame|hr|html|img|input|keygen|link|menuitem|meta|param|source|track|wbr)\b|[^>]*\/>)([-_.A-Za-z0-9]+)(?=\s|>)\b[^>]*>(?!.*<\/\1>)|<!--(?!.*-->)|\{[^}"']*$/i,
  decreaseIndentPattern: /^\s*(<\/(?!html)[-_.A-Za-z0-9]+\b[^>]*>|-->|\})/i,
};
monaco.languages.setLanguageConfiguration('html', { indentationRules: HTML_INDENT });

// In .php files: the same, Enter between <p> and </p> works as in .html files, and the HTML
// parts get HTML's suggestions. (Monaco's PHP knows only the PHP.)
const OPEN_TAG = '<(?!(?:' + VOID_TAGS.join('|') + ')\\b)[a-zA-Z][\\w:.-]*(?:\\s[^<>]*)?(?<!/)>\\s*$';
monaco.languages.setLanguageConfiguration('php', { indentationRules: HTML_INDENT, onEnterRules: [
  { beforeText: new RegExp(OPEN_TAG, 'i'), afterText: /^<\/[a-zA-Z][\w:.-]*\s*>/i, action: { indentAction: monaco.languages.IndentAction.IndentOutdent } },
  { beforeText: new RegExp(OPEN_TAG, 'i'), action: { indentAction: monaco.languages.IndentAction.Indent } },
] });
monacoHtml.registerHTMLLanguageService('php', { suggest: {}, data: { useDefaultDataProvider: true } },
                                       { completionItems: true, hovers: true });

// The PHP functions and words beginners use most, offered inside <?php ... ?>. (Variables already
// in the file come from Monaco's own word suggestions.)
const PHP_WORDS = (
  'echo print if else elseif endif foreach endforeach as for while do switch case break continue default ' +
  'function return isset unset empty array list true false null include include_once require require_once ' +
  'new class public private protected static const global try catch finally throw match fn and or ' +
  'strlen str_replace str_contains str_starts_with str_ends_with strtoupper strtolower ucfirst ucwords ' +
  'trim ltrim rtrim substr strpos explode implode sprintf printf number_format nl2br htmlspecialchars ' +
  'strip_tags str_repeat str_pad strrev wordwrap count in_array array_push array_pop array_shift array_unshift ' +
  'array_merge array_keys array_values array_key_exists array_search array_slice array_map array_filter ' +
  'array_sum array_reverse array_unique range sort rsort asort arsort ksort krsort shuffle ' +
  'is_numeric is_string is_array is_int intval floatval strval round floor ceil abs min max rand random_int ' +
  'pow sqrt date time mktime strtotime var_dump print_r var_export json_encode json_decode ' +
  'file_exists file_get_contents file_put_contents fopen fclose fgets fwrite file unlink mkdir is_file is_dir ' +
  'scandir basename dirname header setcookie session_start session_destroy filter_var password_hash ' +
  'password_verify md5 uniqid mysqli_connect mysqli_query mysqli_fetch_assoc mysqli_close ' +
  '$_GET $_POST $_REQUEST $_SERVER $_SESSION $_COOKIE $_FILES').split(' ');
monaco.languages.registerCompletionItemProvider('php', {
  provideCompletionItems(model, pos) {
    if (!inPhpCode(textBefore(model, pos))) return { suggestions: [] };
    const w = model.getWordUntilPosition(pos);
    const range = new monaco.Range(pos.lineNumber, w.startColumn, pos.lineNumber, w.endColumn);
    const kind = monaco.languages.CompletionItemKind;
    return { suggestions: PHP_WORDS.map((word) => ({ label: word, insertText: word, range,
      kind: word.startsWith('$') ? kind.Variable : /_|^[a-z]+[a-z]$/.test(word) && word.length > 6 ? kind.Function : kind.Keyword })) };
  },
});

// Emmet's HTML abbreviations only where HTML goes: not in <?php ... ?>, <script> or <style>.
const htmlOnly = { ...monaco, languages: { ...monaco.languages,
  registerCompletionItemProvider: (lang, p) => monaco.languages.registerCompletionItemProvider(lang, { ...p,
    provideCompletionItems: (model, pos, ...rest) => inHtml(model, textBefore(model, pos)) ? p.provideCompletionItems(model, pos, ...rest) : undefined }) } };
let emmetOff = null;
function applyHelpers() {
  const h = helpers, close = h.closeBrackets ? 'languageDefined' : 'never';
  const quiet = h.preset === 'plain';   // Beginner: no pop-ups over the code, nothing that looks like VS Code
  editor.updateOptions({
    hover: { enabled: !quiet },                 // what a tag or property means, when the mouse rests on it
    parameterHints: { enabled: !quiet },        // a function's arguments, while typing a call
    lineNumbers: h.lineNumbers ? 'on' : 'off',
    autoIndent: h.indent ? 'full' : 'none',
    autoClosingBrackets: close, autoClosingQuotes: close, autoSurround: close,
    matchBrackets: h.matching ? 'always' : 'never',
    occurrencesHighlight: h.matching ? 'singleFile' : 'off', selectionHighlight: h.matching,   // other copies of the selected word
    quickSuggestions: h.suggest === 'typing', suggestOnTriggerCharacters: h.suggest === 'typing',
    wordBasedSuggestions: h.suggest === 'off' ? 'off' : 'matchingDocuments',
  });
  suggestOff.set(h.suggest === 'off');
  if (h.suggest === 'off') editor.trigger('pagepotter', 'hideSuggestWidget', null);
  if (h.emmet && !emmetOff) {
    // 'standard': Emmet's other way of finding abbreviations reads Monaco internals that 0.58 changed
    const opts = { tokenizer: 'standard' };
    const offHtml = emmetMonaco.emmetHTML(htmlOnly, ['html', 'php'], opts), offCss = emmetMonaco.emmetCSS(monaco, ['css'], opts);
    emmetOff = () => { offHtml(); offCss(); };
  } else if (!h.emmet && emmetOff) { emmetOff(); emmetOff = null; }
  $('helpBtn').textContent = 'Typing help: ' + PRESET_NAMES[h.preset];
  for (const b of document.querySelectorAll('#presets button')) b.setAttribute('aria-pressed', String(b.dataset.preset === h.preset));
  $('presetNote').textContent = PRESET_NOTES[h.preset];
  for (const el of document.querySelectorAll('#helpPanel [data-h]')) {
    if (el.type === 'checkbox') el.checked = !!h[el.dataset.h]; else el.value = h[el.dataset.h];
  }
  const tips = [];
  if (h.emmet) tips.push('Emmet: type <code>!</code> or <code>ul>li*3</code>, then <kbd>Tab</kbd> picks it from the list');
  if (h.suggest === 'typing') tips.push('Suggestions: <kbd>Enter</kbd> picks, <kbd>Esc</kbd> closes, <kbd>Ctrl+Space</kbd> opens');
  if (h.suggest === 'key') tips.push('Suggestions: <kbd>Ctrl+Space</kbd> opens, <kbd>Enter</kbd> picks');
  tips.push('<kbd>Ctrl+S</kbd> saves, <kbd>Ctrl+F</kbd> searches' + (quiet ? '' : ', <kbd>F1</kbd> lists all commands'));
  $('sideHint').innerHTML = tips.join('<br>');
}
let helpersTimer = 0;
function setHelpers(h) {
  helpers = h;
  applyHelpers();
  clearTimeout(helpersTimer);
  helpersTimer = setTimeout(() => {
    api('settings', { helpers }).catch((e) => setStatus('Typing help not saved: ' + e.message, 'err'));
  }, 400);
}

let cur = null;          // { path, hash, cleanVersion }
let saving = false;
const lintMark = editor.createDecorationsCollection();

const isDirty = () => !!cur && editor.getModel().getAlternativeVersionId() !== cur.cleanVersion;
function updateDirty() {
  const d = isDirty();
  $('dirty').hidden = !d;
  $('saveBtn').disabled = !cur;
  $('historyBtn').disabled = !cur;
  document.title = (d ? '● ' : '') + (cur ? cur.path.split('/').pop() + ' · ' : '') + 'pagepotter';
}
editor.onDidChangeModelContent(updateDirty);

function goToLine(line) {
  const model = editor.getModel();
  if (!model) return;
  const l = Math.max(1, Math.min(model.getLineCount(), line));
  editor.setPosition({ lineNumber: l, column: 1 });
  editor.revealLineInCenter(l);
  editor.focus();
}
function clearLint() {
  lintMark.clear();
  $('lintBar').hidden = true;
}
function showLint(lint) {
  clearLint();
  if (!lint) return;
  const line = Math.max(1, Math.min(editor.getModel().getLineCount(), lint.line));
  lintMark.set([{ range: new monaco.Range(line, 1, line, 1), options: { isWholeLine: true, className: 'pp-lint-line' } }]);
  const bar = $('lintBar');
  bar.textContent = (lint.html ? 'HTML problem on line ' : 'PHP error on line ') + lint.line + ': ' + lint.message
    + '  (click to jump there)';
  const hint = hintFor(lint.message);
  if (hint) { const h = document.createElement('span'); h.className = 'hint'; h.textContent = 'Hint: ' + hint; bar.append(h); }
  bar.onclick = () => goToLine(line);
  bar.hidden = false;
}

// ---- HTML check -----------------------------------------------------------------------------
// After saving an .html file: a tag that's never closed, a closing tag with nothing to close,
// or a picture without alt text. Browsers show the page anyway, often not as meant. Tags HTML
// lets you leave open (<p>, <li>, <td>, ...) don't count, and neither does what's inside
// <script>, <style> and comments.
const VOID_ELEMENTS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr']);
const MAY_STAY_OPEN = new Set(['p', 'li', 'dt', 'dd', 'option', 'optgroup', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
  'rt', 'rp', 'colgroup', 'caption', 'html', 'head', 'body']);
const CLOSES_P = new Set(['address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure',
  'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section',
  'table', 'ul']);
const ENDS_SIBLING = { li: ['li'], dt: ['dt', 'dd'], dd: ['dt', 'dd'], option: ['option'], tr: ['tr', 'td', 'th'],
  td: ['td', 'th'], th: ['td', 'th'], tbody: ['thead', 'tbody', 'tr', 'td', 'th'], tfoot: ['thead', 'tbody', 'tr', 'td', 'th'] };
function checkHtml(text) {
  const lineAt = (i) => text.slice(0, i).split('\n').length;
  const stack = [];
  let alt = null;
  const re = /<!--[\s\S]*?(?:-->|$)|<(script|style|textarea|title)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)|<(\/?)([a-zA-Z][\w:-]*)((?:[^>"']|"[^"]*"|'[^']*')*)>/gi;
  for (let m; (m = re.exec(text));) {
    if (m[0].startsWith('<!--')) continue;
    if (m[1]) {   // a whole <script>...</script>: check that it closes, skip what's inside
      if (!new RegExp('</' + m[1] + '\\s*>$', 'i').test(m[0])) return { html: true, line: lineAt(m.index), message: '<' + m[1].toLowerCase() + '> is never closed.' };
      continue;
    }
    const closing = m[2] === '/', name = m[3].toLowerCase(), line = lineAt(m.index);
    if (VOID_ELEMENTS.has(name)) {
      if (name === 'img' && !closing && !alt && !/\salt\s*=/i.test(m[4])) alt = line;
      continue;
    }
    if (!closing) {
      if (/\/\s*$/.test(m[4])) continue;   // <svg ... /> and the like
      const ends = ENDS_SIBLING[name] || [];
      while (stack.length && (ends.includes(stack[stack.length - 1].name) || (stack[stack.length - 1].name === 'p' && CLOSES_P.has(name)))) stack.pop();
      stack.push({ name, line });
      continue;
    }
    let i = stack.length - 1;
    while (i >= 0 && stack[i].name !== name) i--;
    if (i < 0) return { html: true, line, message: '</' + name + '> has no <' + name + '> before it to close.' };
    const open = stack.slice(i + 1).filter((t) => !MAY_STAY_OPEN.has(t.name));
    if (open.length) {
      const t = open[open.length - 1];
      return { html: true, line: t.line, message: '<' + t.name + '> is never closed: </' + name + '> on line ' + line + ' comes first.' };
    }
    stack.length = i;
  }
  const open = stack.filter((t) => !MAY_STAY_OPEN.has(t.name));
  if (open.length) {
    const t = open[open.length - 1];
    return { html: true, line: t.line, message: '<' + t.name + '> is never closed (there is no </' + t.name + '> after it).' };
  }
  if (alt) return { html: true, line: alt, message: 'This <img> has no alt text. Add alt="..." with a few words about the picture, for people who can\'t see it.' };
  return null;
}

// ---- plain-English hints for the PHP errors beginners meet most -------------------------
const HINTS = [
  [/unexpected end of file/i, 'PHP got to the end of the file while something was still open: a { without its }, a quote that never closes, or a missing ; near the end.'],
  [/Unclosed '[{([]'/, 'A bracket that opens here never closes. Count the { ( [ and their } ) ].'],
  [/Unmatched '[})\]]'/, 'A closing bracket has no opening one before it.'],
  [/syntax error, unexpected/i, 'PHP found something it didn\'t expect here. Most often the line before is missing a ; at its end, or a quote or bracket isn\'t closed.'],
  [/Undefined variable \$(\w+)/, (m) => '$' + m[1] + ' is used before it has a value. Check the spelling (PHP cares about upper and lower case), or give it a value first.'],
  [/Undefined (array key|index)/, 'The array has no item with that name. For $_GET and $_POST it means the form or link didn\'t send it (when the page first opens, nothing has been sent yet): check with isset() first.'],
  [/Call to undefined function ([\w\\]+)\(\)/, (m) => 'PHP doesn\'t know a function called ' + m[1] + '(). Check the spelling, or define it before calling it.'],
  [/Call to a member function (\w+)\(\) on (null|bool|false)/, (m) => 'What comes before ->' + m[1] + '() is ' + m[2] + ', not an object: whatever should have made it failed (a database connection or query, for example).'],
  [/Class "?([\w\\]+)"? not found/, (m) => 'PHP doesn\'t know the class ' + m[1] + '. Check the spelling, or include the file that defines it.'],
  [/Undefined constant "?(\w+)"?/, (m) => m[1] + ' has no $ and no quotes, so PHP takes it for a constant. Text needs quotes; a variable needs a $.'],
  [/[Ff]ailed to open stream: No such file or directory/, 'The file isn\'t where the code looks for it. Paths count from the page that was opened; __DIR__ . \'/file.php\' always works.'],
  [/^open\(\) .*Permission denied/, 'The web server may not read this file. Files copied in some other way than the editor (SFTP, say) can have the wrong permissions: chmod 644 for files, 755 for folders.'],
  [/Permission denied/, 'The site\'s code may read the site\'s files, but it can only save files in the private/ folder: for example __DIR__ . \'/private/messages.txt\' in PHP. The folder shows in the file list once something is in it.'],
  [/readonly database|unable to open database file/, 'The site\'s code can only write in private/, so keep the database there: for example __DIR__ . \'/private/site.db\' in PHP.'],
  [/ModuleNotFoundError: No module named '([\w.]+)'/, (m) => 'Python can\'t find ' + m[1] + '. If it\'s a package, add its name to requirements.txt and save: it gets installed a few seconds later.'],
  [/IndentationError|TabError/, 'Python goes by the spaces at the start of lines: the lines of one block must start with the same number of them.'],
  [/NameError: name '(\w+)' is not defined/, (m) => m[1] + ' is used before it exists. Check the spelling, or make it (or import it) first.'],
  [/TemplateNotFound/, 'Flask looks for templates in the templates/ folder next to app.py.'],
  [/SyntaxError/, 'Python couldn\'t read this line: often a missing : at the end of an if, for or def line, or a bracket or quote that isn\'t closed.'],
  [/headers already sent/, 'header(), setcookie() and session_start() must come before anything is sent to the page, even a space or an empty line before <?php.'],
  [/Allowed memory size of \d+ bytes exhausted/, 'The script used too much memory, usually a loop that never stops or a huge array.'],
  [/Maximum execution time of \d+ seconds? exceeded/, 'The script ran too long, usually a loop that never stops.'],
  [/Array to string conversion/, 'An array was used where text is expected (echo $list, say). Show it with print_r($list), or join it with implode(\', \', $list).'],
  [/Division by zero/, 'A number was divided by 0.'],
  [/open_basedir restriction in effect/, 'The site\'s PHP can only open files inside the site\'s folder.'],
];
function hintFor(text) {
  for (const [re, hint] of HINTS) {
    const m = re.exec(text);
    if (m) return typeof hint === 'function' ? hint(m) : hint;
  }
  return '';
}

async function openFile(path, { quiet = false } = {}) {
  if (cur && cur.path === path) {   // already open: just bring the preview back to it
    if (isPage(path) && !$('preview').hidden && previewPath !== path) previewGo(path);
    return;
  }
  if (isDirty() && !confirm('"' + cur.path + '" has changes that are not saved.\n\nOK = throw the changes away\nCancel = stay here')) return;
  let r;
  try { r = await api('read', null, { path }); }
  catch (e) { if (!quiet) setStatus(e.message, 'err'); return; }
  if (r.binary && isDb(r.path)) return openDb(r.path);
  if (r.binary) {
    previewGo(r.path); showPreview(true);
    if (r.width) setStatus(r.path.split('/').pop() + ': ' + r.width + ' × ' + r.height + ' pixels, ' + niceSize(r.size), 'ok');
    else setStatus(r.path + ' is not a text file, so it is shown in the preview', 'warn');
    return;
  }
  closePops();
  closeDb();
  closeBackup();
  clearLint();
  cur = { path: r.path, hash: r.hash };
  const old = editor.getModel();
  editor.setModel(monaco.editor.createModel(r.content, languageFor(r.path)));
  if (old) old.dispose();
  cur.cleanVersion = editor.getModel().getAlternativeVersionId();
  $('empty').hidden = true;
  $('filePath').textContent = '/' + r.path; $('filePath').classList.add('open');
  store.set('last', r.path);
  store.set('recent', [r.path, ...store.get('recent', []).filter((p) => p !== r.path)].slice(0, 10));
  cwd = parentOf(r.path);
  renderTree(); updateDirty();
  if (isPage(r.path) && !$('preview').hidden) previewGo(r.path);
  else if (isPage(r.path)) previewPath = r.path;
  editor.focus();
}

function closeFile() {
  cur = null; clearLint(); closePops();
  const old = editor.getModel();
  editor.setModel(null);
  if (old) old.dispose();
  $('empty').hidden = false;
  $('filePath').textContent = 'no file open'; $('filePath').classList.remove('open');
  updateDirty();
}

async function save(force = false) {
  if (!cur || saving) return;
  const version = editor.getModel().getAlternativeVersionId();
  const content = editor.getModel().getValue();
  const file = cur;
  saving = true; setStatus('Saving…', '', true);
  let r, conflict = false;
  try {
    r = await api('save', { path: file.path, content, base: file.hash, force });
  } catch (e) {
    if (e.status === 409 && !force) conflict = true;
    else setStatus('Not saved: ' + e.message, 'err');
  } finally { saving = false; }
  if (conflict) {
    setStatus('');
    if (confirm('"' + file.path + '" was changed somewhere else (another program or another tab) after you opened it.\n\nOK = overwrite it with what you have here\nCancel = don\'t save now')) return save(true);
    setStatus('Not saved. Copy your changes somewhere, then reopen the file to see the other version.', 'warn', true);
    return;
  }
  if (!r || cur !== file) return;
  file.hash = r.hash; file.cleanVersion = version;
  const lint = r.lint || (['html', 'htm'].includes(ext(file.path)) ? checkHtml(content) : null);
  updateDirty(); showLint(lint);
  if (lint) setStatus(lint.html ? 'Saved, but the HTML has a problem (see below)' : 'Saved, but the PHP has an error (see below)', 'warn', true);
  else setStatus('Saved ' + timeNow(), 'ok');
  if (CONFIG.packages && ['composer.json', 'requirements.txt'].includes(file.path)) {
    // The server installs them in a few seconds; what the install says shows under Errors.
    setStatus('Saved. The packages are being installed; the result shows under Errors.', 'ok', true);
    for (const s of [4, 10, 20, 40, 80, 160]) setTimeout(loadLog, s * 1000);
  }
  if (CONFIG.python && ext(file.path) === 'py') {
    // The Python app starts again with the new code; give it a moment before reloading the page.
    setStatus('Saved ' + timeNow() + '. The Python app is starting again…', 'ok');
    setTimeout(() => refreshPreviewAfterSave(file.path), 1500);
  } else refreshPreviewAfterSave(file.path);
}

// ---- file tree ----------------------------------------------------------------------------
// A click opens a file or a folder; Ctrl+click (Cmd on a Mac) and Shift+click select several.
// Drag rows onto a folder to move them (hold Ctrl, or Option on a Mac, to copy instead), or use
// the right-click menu. While the list has the focus, Ctrl+C / Ctrl+X / Ctrl+V, Delete and F2
// work too, and files pasted from the computer (a screenshot, say) are uploaded.
let treeData = [];
let cwd = '';
const open = new Set(store.get('open', []));
let selected = new Set();   // paths selected in the list
let anchor = null;          // where a Shift+click range starts
let clip = null;            // { cut, paths } after Copy or Cut
let shown = [];             // the paths in the order the list shows them
const DRAG_TYPE = 'application/x-pagepotter-paths';
const parentOf = (p) => p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
const joinPath = (dir, name) => dir ? dir + '/' + name : name;
const inside = (p, dir) => p === dir || p.startsWith(dir + '/');
const isPrivate = (p) => !!CONFIG.private && inside(p, 'private');
// private/ (where the site's code may write) stays out of the list while it's empty: until the
// code saves something there, it's only one more thing to wonder about. Making a folder called
// "private" shows it.
let showPrivate = false;
function itemAt(path) {
  let found = null;
  const walk = (items) => items.some((it) => (it.path === path && (found = it)) || (it.dir && walk(it.children)));
  walk(treeData);
  return found;
}
const exists = (path) => itemAt(path) !== null;
/** Leave out what is inside another one of the paths (moving a folder moves what's in it). */
const topmost = (paths) => paths.filter((p) => !paths.some((q) => q !== p && p.startsWith(q + '/')));

async function loadTree() {
  try { treeData = (await api('tree')).tree; }
  catch (e) { setStatus(e.message, 'err'); }
  for (const p of [...selected]) if (!exists(p)) selected.delete(p);
  renderTree();
}

function renderTree() {
  const box = $('tree');
  const scroll = box.scrollTop;
  box.textContent = '';
  shown = [];
  const addRows = (items, depth) => {
    for (const it of items) {
      if (it.path === 'private' && CONFIG.private && !it.children.length && !showPrivate) continue;   // see showPrivate
      const row = document.createElement('div');
      row.className = 'row';
      row.setAttribute('role', 'treeitem');
      row.dataset.path = it.path;
      if (it.dir) row.dataset.dir = '1';
      row.style.paddingLeft = (8 + depth * 14) + 'px';
      row.draggable = true;
      if ((cur && it.path === cur.path) || it.path === dbPath) row.classList.add('active');
      if (it.dir && it.path === cwd) row.classList.add('cwd');
      const twist = document.createElement('span'); twist.className = 'twist';
      twist.textContent = it.dir ? (open.has(it.path) ? '▾' : '▸') : '';
      const dot = document.createElement('span'); dot.className = 'dot ' + dotClass(it.name, it.dir);
      const name = document.createElement('span'); name.className = 'name'; name.textContent = it.name;
      name.title = '/' + it.path;
      if (it.dir && it.path === 'private' && CONFIG.private) {
        name.textContent = 'private 🔒';
        name.title = 'Visitors can\'t open this folder. It\'s where your site\'s code saves files, like a database or the messages from a form.';
      }
      const acts = document.createElement('span'); acts.className = 'acts';
      if (!it.dir) {
        const cp = document.createElement('button'); cp.textContent = '⧉'; cp.title = 'Copy its path, for a link or a src';
        cp.onclick = (e) => { e.stopPropagation(); copyText(linkTo(it.path), 'the path'); };
        acts.append(cp);
        if (isImage(it.path)) {
          const tag = document.createElement('button'); tag.textContent = '<img>'; tag.title = 'Copy an <img> tag for this picture';
          tag.onclick = (e) => { e.stopPropagation(); copyText('<img src="' + linkTo(it.path) + '" alt="">', 'an <img> tag'); };
          acts.append(tag);
        }
        name.title = '/' + it.path + ' (' + niceSize(it.size || 0) + ')';
      }
      const ren = document.createElement('button'); ren.textContent = '✎'; ren.title = 'Rename or move';
      ren.onclick = (e) => { e.stopPropagation(); renameItem(it); };
      const del = document.createElement('button'); del.textContent = '✕'; del.title = 'Delete';
      del.onclick = (e) => { e.stopPropagation(); deleteItems([it.path]); };
      acts.append(ren, del);
      row.append(twist, dot, name, acts);
      row.onclick = (e) => clickRow(e, it);
      row.oncontextmenu = (e) => { e.stopPropagation(); treeMenu(e, it); };
      row.ondragstart = (e) => dragStart(e, it);
      box.append(row);
      shown.push(it.path);
      if (it.dir && open.has(it.path)) addRows(it.children, depth + 1);
    }
  };
  const top = document.createElement('div');
  top.className = 'row' + (cwd === '' ? ' cwd' : '');
  top.dataset.path = ''; top.dataset.dir = '1';
  top.style.paddingLeft = '8px';
  top.innerHTML = '<span class="twist">▾</span><span class="dot folder"></span><span class="name">/ (website)</span>';
  top.onclick = () => { cwd = ''; select([], null); renderTree(); };
  top.oncontextmenu = (e) => { e.stopPropagation(); treeMenu(e, null); };
  box.append(top);
  addRows(treeData, 1);
  box.scrollTop = scroll;
  paintSelection();
  $('where').textContent = 'New files go in: /' + cwd;
}

function select(paths, from = anchor) {
  selected = new Set(paths);
  anchor = from;
  paintSelection();
}
function paintSelection() {
  for (const row of $('tree').querySelectorAll('.row')) {
    const p = row.dataset.path;
    row.classList.toggle('sel', selected.has(p));
    row.classList.toggle('cut', !!(clip && clip.cut && p && clip.paths.some((c) => inside(p, c))));
  }
}

function clickRow(e, it) {
  if (e.shiftKey && anchor !== null && shown.includes(anchor)) {   // a range, in the order shown
    const a = shown.indexOf(anchor), b = shown.indexOf(it.path);
    select(shown.slice(Math.min(a, b), Math.max(a, b) + 1));
    $('tree').focus({ preventScroll: true });
    return;
  }
  if (e.ctrlKey || e.metaKey) {
    const s = new Set(selected);
    if (s.has(it.path)) s.delete(it.path); else s.add(it.path);
    select([...s], it.path);
    $('tree').focus({ preventScroll: true });
    return;
  }
  select([it.path], it.path);
  if (it.dir) {
    if (open.has(it.path) && cwd === it.path) open.delete(it.path); else open.add(it.path);
    cwd = it.path; store.set('open', [...open]); renderTree();
    $('tree').focus({ preventScroll: true });
  } else openFile(it.path);
}

/** The folder something goes into when it's dropped or pasted on this row (a file: its folder). */
function folderOf(row) {
  if (!row) return '';
  return row.dataset.dir ? row.dataset.path : parentOf(row.dataset.path);
}

function dragStart(e, it) {
  if (!selected.has(it.path)) select([it.path], it.path);
  const paths = topmost([...selected]);
  e.dataTransfer.setData(DRAG_TYPE, JSON.stringify(paths));
  e.dataTransfer.setData('text/plain', paths.map(linkTo).join('\n'));   // dropped into the code: the path
  e.dataTransfer.effectAllowed = 'copyMove';
}

let dropShown = null;
function markDrop(dir) {
  if (dir === dropShown) return;
  dropShown = dir;
  for (const row of $('tree').querySelectorAll('.row')) row.classList.toggle('drop', dir !== null && !!row.dataset.dir && row.dataset.path === dir);
}

function moved(from, to) {   // something was renamed or moved: the open file, folders and preview follow
  const remap = (p) => p === from ? to : p.startsWith(from + '/') ? to + p.slice(from.length) : p;
  if (cur && cur.path !== remap(cur.path)) { cur.path = remap(cur.path); $('filePath').textContent = '/' + cur.path; store.set('last', cur.path); }
  if (dbPath && dbPath !== remap(dbPath)) { dbPath = remap(dbPath); $('filePath').textContent = '/' + dbPath; }
  for (const p of [...open]) { const q = remap(p); if (q !== p) { open.delete(p); open.add(q); } }
  store.set('open', [...open]);
  cwd = remap(cwd);
  if (previewPath) previewPath = remap(previewPath);
  selected = new Set([...selected].map(remap));
  updateDirty();
}

async function newItem(type, dir = cwd) {
  const what = type === 'dir' ? 'folder' : 'file';
  const name = prompt('Name of the new ' + what + ' in /' + dir + (type === 'dir' ? '' : '\n(for example: about.html, style.css, test.php)'), '');
  if (!name || !name.trim()) return;
  if (type === 'dir' && joinPath(dir, name.trim()) === 'private' && CONFIG.private && exists('private')) {
    showPrivate = true;   // it was there all along, only hidden while empty
    open.add('private'); cwd = 'private'; store.set('open', [...open]);
    renderTree();
    setStatus('private/ is ready: visitors can\'t open it, and your site\'s code can save files in it', 'ok');
    return;
  }
  try {
    const r = await api('create', { path: joinPath(dir, name.trim()), type });
    if (dir) open.add(dir);
    if (type === 'dir') { open.add(r.path); cwd = r.path; }
    store.set('open', [...open]);
    await loadTree();
    if (type !== 'dir') await openFile(r.path);
    setStatus('Created /' + r.path, 'ok');
  } catch (e) { setStatus(e.message, 'err'); }
}

async function renameItem(it) {
  const to = prompt('New name for /' + it.path + '\n(you can also move it: type a path like images/' + it.name + ')', it.path);
  if (!to || to.trim() === it.path) return;
  if (cur && inside(cur.path, it.path) && isDirty()) { alert('Save the open file first.'); return; }
  try {
    const r = await api('rename', { from: it.path, to: to.trim() });
    moved(it.path, r.path);
    await loadTree();
    setStatus('Renamed to /' + r.path, 'ok');
  } catch (e) { setStatus(e.message, 'err'); }
}

function setClip(paths, cut) {
  clip = { cut, paths: topmost(paths) };
  paintSelection();
  const what = clip.paths.length === 1 ? '/' + clip.paths[0] : clip.paths.length + ' items';
  setStatus((cut ? 'Cut ' : 'Copied ') + what + ': paste into a folder with Ctrl+V or the right-click menu', 'ok');
}

async function paste(dir) {
  if (!clip) return;
  const { cut, paths } = clip;
  if (cut) clip = null;   // what was cut moves once; a copy can be pasted again
  await pasteInto(dir, paths, cut);
}

/** Copy or move paths into a folder. A copy whose name is taken gets " copy" added; a move
 *  never replaces anything. */
async function pasteInto(dir, paths, move) {
  paths = topmost(paths);
  if (move && cur && isDirty() && paths.some((p) => inside(cur.path, p))) { alert('Save the open file first.'); return; }
  const done = [], problems = [];
  for (const p of paths) {
    try {
      if (!move) { done.push((await api('copy', { from: p, dir })).path); continue; }
      if (parentOf(p) === dir) continue;
      if (inside(dir, p)) throw new Error('/' + p + ' can\'t go inside itself');
      const r = await api('rename', { from: p, to: joinPath(dir, p.split('/').pop()) });
      moved(p, r.path);
      done.push(r.path);
    } catch (e) { problems.push(e.message); }
  }
  if (dir) { open.add(dir); store.set('open', [...open]); }
  await loadTree();
  if (done.length) select(done, done[0]);
  if (problems.length) setStatus(problems.join('; '), 'err');
  else if (done.length) setStatus((move ? 'Moved ' : 'Copied ') + (done.length === 1 ? 'to /' + done[0] : done.length + ' items to /' + dir), 'ok');
}

async function duplicate(paths) {
  for (const p of topmost(paths)) await pasteInto(parentOf(p), [p], false);
}

async function deleteItems(paths) {
  paths = topmost(paths);
  const items = paths.map(itemAt).filter(Boolean);
  if (!items.length) return;
  const count = (list) => list.reduce((n, x) => n + 1 + (x.dir ? count(x.children) : 0), 0);
  const what = items.length > 1 ? items.length + ' items (' + count(items) + ' with what is in the folders)'
    : items[0].dir ? 'the folder /' + items[0].path + ' and everything in it (' + count(items[0].children) + ' items)'
    : '/' + items[0].path;
  if (!confirm('Delete ' + what + '?\n\nThe history of text files is kept: to get one back, make a new file with the same name and open History.')) return;
  let gone = 0;
  for (const it of items) {
    try { await api('delete', { path: it.path }); gone++; }
    catch (e) { setStatus(e.message, 'err'); continue; }
    if (cur && inside(cur.path, it.path)) closeFile();
    if (dbPath && inside(dbPath, it.path)) { closeDb(); closeFile(); }
    if (inside(cwd, it.path)) cwd = parentOf(it.path);
  }
  selected.clear();
  await loadTree();
  if (gone) setStatus('Deleted ' + (items.length === 1 ? '/' + items[0].path : gone + ' items'), 'ok');
}

function stampName(name) {   // a screenshot pasted as "image.png" gets a name of its own
  const d = new Date(), two = (n) => String(n).padStart(2, '0');
  const stamp = d.getFullYear() + two(d.getMonth() + 1) + two(d.getDate()) + '-' + two(d.getHours()) + two(d.getMinutes()) + two(d.getSeconds());
  return 'pasted-' + stamp + '.' + ext(name);
}

async function uploadFiles(fileList, dir = cwd, pasted = false) {
  const files = [...fileList].map((f) => pasted && /^image\.(png|jpe?g|gif|webp)$/i.test(f.name)
    ? new File([f], stampName(f.name), { type: f.type }) : f);
  if (!files.length) return;
  const clash = files.filter((f) => exists(joinPath(dir, f.name))).map((f) => f.name);
  let overwrite = false;
  if (clash.length) {
    overwrite = confirm('These already exist in /' + dir + ':\n' + clash.join('\n') + '\n\nOK = replace them\nCancel = skip them');
  }
  const big = files.find((f) => f.size > 50 * 1024 * 1024);
  if (big) { setStatus(big.name + ' is over 50 MB, too big', 'err'); return; }
  const fd = new FormData();
  fd.append('dir', dir);
  fd.append('overwrite', overwrite ? '1' : '0');
  files.forEach((f) => { if (overwrite || !clash.includes(f.name)) fd.append('files[]', f, f.name); });
  if (!fd.has('files[]')) return;
  setStatus('Uploading…', '', true);
  try {
    const r = await api('upload', fd);
    if (dir) { open.add(dir); store.set('open', [...open]); }
    await loadTree();
    select(r.uploaded, r.uploaded[0] || null);
    if (r.errors.length) setStatus('Uploaded ' + r.uploaded.length + '. Problems: ' + r.errors.join('; '), 'err');
    else setStatus('Uploaded ' + r.uploaded.length + ' file(s) to /' + dir, 'ok');
  } catch (e) { setStatus('Upload failed: ' + e.message, 'err'); }
}

function downloadUrl(url) {
  const a = document.createElement('a');
  a.href = url; a.download = '';
  document.body.append(a); a.click(); a.remove();
}

/** The right-click menu: for a row (it), or for the whole site (it = null). */
function treeMenu(e, it) {
  e.preventDefault();
  $('tree').focus({ preventScroll: true });
  if (it && !selected.has(it.path)) select([it.path], it.path);
  if (!it) select([], null);
  const paths = it ? topmost([...selected]) : [];
  const one = paths.length === 1 ? itemAt(paths[0]) : null;
  const dir = !it ? '' : one && one.dir ? one.path : parentOf(it.path);
  const items = [];
  if (!it || (one && one.dir)) {
    items.push({ label: 'New file', act: () => newItem('file', dir) },
               { label: 'New folder', act: () => newItem('dir', dir) },
               { label: 'Upload here…', act: () => { cwd = dir; renderTree(); $('uploadInput').click(); } }, '-');
  }
  if (paths.length) {
    items.push({ label: 'Cut', key: mac ? '⌘X' : 'Ctrl+X', act: () => setClip(paths, true) },
               { label: 'Copy', key: mac ? '⌘C' : 'Ctrl+C', act: () => setClip(paths, false) });
  }
  if (clip) {
    const n = clip.paths.length;
    items.push({ label: 'Paste' + (n > 1 ? ' ' + n + ' items' : '') + (dir ? ' into /' + dir : ''), key: mac ? '⌘V' : 'Ctrl+V', act: () => paste(dir) });
  }
  if (paths.length) items.push({ label: 'Duplicate', act: () => duplicate(paths) });
  if (one) items.push('-', { label: 'Rename or move…', key: 'F2', act: () => renameItem(one) });
  if (one && !one.dir) {
    items.push({ label: 'Copy path', act: () => copyText(linkTo(one.path), 'the path') });
    if (isImage(one.path)) items.push({ label: 'Copy <img> tag', act: () => copyText('<img src="' + linkTo(one.path) + '" alt="">', 'an <img> tag') });
    if (!isPrivate(one.path)) items.push({ label: 'Open on the site ↗', act: () => window.open(siteUrl(one.path), '_blank', 'noopener') });
    items.push({ label: 'Download', act: () => downloadUrl('?download=file&path=' + encodeURIComponent(one.path)) });
  }
  if (!it || (one && one.dir)) items.push({ label: 'Download as .zip', act: () => downloadUrl('?download=zip&path=' + encodeURIComponent(dir)) });
  if (paths.length) items.push('-', { label: paths.length > 1 ? 'Delete ' + paths.length + ' items' : 'Delete', key: mac ? '⌘⌫' : 'Delete', act: () => deleteItems(paths) });
  showMenu(e.clientX, e.clientY, items);
}

function showMenu(x, y, items) {
  closePops();
  const m = $('menu');
  m.textContent = '';
  let sep = false;
  for (const item of items) {
    if (item === '-') { sep = m.children.length > 0; continue; }
    if (sep) { const hr = document.createElement('div'); hr.className = 'menu-sep'; m.append(hr); sep = false; }
    const b = document.createElement('button');
    b.className = 'menu-item'; b.setAttribute('role', 'menuitem');
    const label = document.createElement('span'); label.textContent = item.label;
    b.append(label);
    if (item.key) { const k = document.createElement('kbd'); k.textContent = item.key; b.append(k); }
    b.onclick = () => { closePops(); item.act(); };
    m.append(b);
  }
  m.hidden = false;
  const r = m.getBoundingClientRect();
  m.style.left = Math.max(4, Math.min(x, innerWidth - r.width - 4)) + 'px';
  m.style.top = Math.max(4, Math.min(y, innerHeight - r.height - 4)) + 'px';
  m.querySelector('button').focus();
}

// ---- small helpers ------------------------------------------------------------------------
const isImage = (p) => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'].includes(ext(p));
const niceSize = (n) => n < 1024 ? n + ' bytes' : n < 1048576 ? (n / 1024).toFixed(1) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
function niceTime(ms) {
  const d = new Date(ms), now = new Date();
  const day = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const ago = Math.round((day(now) - day(d)) / 86400000);
  if (ago === 0) return 'Today ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  const t = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (ago === 1) return 'Yesterday ' + t;
  return d.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' }) + ' ' + t;
}
// How the open file points at another one: images/cat.png from index.html, ../images/cat.png
// from a page inside a folder. With no file open: /images/cat.png, which works from any page.
function linkTo(target) {
  if (!cur) return '/' + target;
  const from = cur.path.split('/').slice(0, -1), to = target.split('/');
  let i = 0;
  while (i < from.length && i < to.length - 1 && from[i] === to[i]) i++;
  return '../'.repeat(from.length - i) + to.slice(i).join('/');
}
async function copyText(text, what) {
  try { await navigator.clipboard.writeText(text); setStatus('Copied ' + what + ': ' + text, 'ok'); }
  catch { prompt('Copy ' + what + ' with Ctrl+C:', text); }
}

// ---- pop-up panels ------------------------------------------------------------------------
function closePops() {
  for (const p of document.querySelectorAll('.pop')) p.hidden = true;
  for (const b of [$('helpBtn'), $('historyBtn'), $('backupBtn')]) b.setAttribute('aria-expanded', 'false');
}
function togglePop(pop, btn) {
  const opening = pop.hidden;
  closePops();
  if (opening) { pop.hidden = false; btn.setAttribute('aria-expanded', 'true'); }
  return opening;
}
function placeBelow(pop, btn) {   // or above it, when there's no room below
  const r = btn.getBoundingClientRect();
  const below = r.bottom + 6, room = innerHeight - below - 8;
  pop.style.top = (pop.offsetHeight > room && r.top > room ? Math.max(8, r.top - 6 - pop.offsetHeight) : below) + 'px';
  pop.style.left = Math.max(8, Math.min(innerWidth - pop.offsetWidth - 8, r.right - pop.offsetWidth)) + 'px';
}
document.addEventListener('mousedown', (e) => { if (!e.target.closest('.pop, #helpBtn, #historyBtn, #backupBtn')) closePops(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closePops(); });

// ---- go to file (Ctrl+P) ------------------------------------------------------------------
// Type a few letters of a file's name, Enter opens it. The last opened files come first.
let qoItems = [], qoIndex = 0;
function allFiles() {
  const out = [];
  const walk = (items) => { for (const it of items) { if (it.dir) walk(it.children); else out.push(it.path); } };
  walk(treeData);
  return out;
}
function fuzzy(path, q) {   // every typed letter in order; letters in the file name and back to back count more
  const p = path.toLowerCase(), base = p.lastIndexOf('/') + 1;
  let score = 0, at = 0, run = 0;
  for (const ch of q) {
    const i = p.indexOf(ch, at);
    if (i < 0) return -1;
    run = i === at ? run + 1 : 0;
    score += 1 + run * 2 + (i >= base ? 2 : 0);
    at = i + 1;
  }
  return score - p.length / 100;
}
function quickOpen() {
  closePops();
  $('quickOpen').hidden = false;
  $('qoInput').value = '';
  renderQuickOpen();
  $('qoInput').focus();
}
function renderQuickOpen() {
  const q = $('qoInput').value.toLowerCase().replace(/\s+/g, '');
  const files = allFiles(), recent = store.get('recent', []).filter((p) => files.includes(p));
  qoItems = (q ? files.map((p) => [p, fuzzy(p, q)]).filter(([, s]) => s >= 0).sort((a, b) => b[1] - a[1]).map(([p]) => p)
               : [...recent, ...files.filter((p) => !recent.includes(p))]).slice(0, 50);
  qoIndex = 0;
  const list = $('qoList');
  list.textContent = qoItems.length ? '' : 'No file matches';
  qoItems.forEach((p, i) => {
    const b = document.createElement('button');
    b.className = 'qo-item' + (i === 0 ? ' on' : '');
    const name = document.createElement('span'); name.textContent = p.split('/').pop();
    const where = document.createElement('span'); where.className = 'muted'; where.textContent = '/' + parentOf(p);
    b.append(name, where);
    b.onmousedown = (e) => e.preventDefault();   // the typing stays in the box
    b.onclick = () => pickQuickOpen(i);
    list.append(b);
  });
}
function quickOpenKeys(e) {
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    if (!qoItems.length) return;
    qoIndex = (qoIndex + (e.key === 'ArrowDown' ? 1 : -1) + qoItems.length) % qoItems.length;
    [...$('qoList').children].forEach((b, i) => b.classList.toggle('on', i === qoIndex));
    $('qoList').children[qoIndex].scrollIntoView({ block: 'nearest' });
  } else if (e.key === 'Enter') {
    e.preventDefault();
    pickQuickOpen(qoIndex);
  }
}
function pickQuickOpen(i) {
  const p = qoItems[i];
  closePops();
  if (p) openFile(p); else if (cur) editor.focus();
}

// ---- history ------------------------------------------------------------------------------
async function showHistory() {
  if (!cur || !togglePop($('historyPanel'), $('historyBtn'))) return;
  const file = cur, box = $('versions');
  $('historyTitle').textContent = 'History of /' + file.path;
  box.textContent = 'Loading…';
  placeBelow($('historyPanel'), $('historyBtn'));
  let r;
  try { r = await api('history', null, { path: file.path }); }
  catch (e) { box.textContent = e.message; return; }
  box.textContent = '';
  if (!r.versions.length) {
    box.innerHTML = '<p class="pop-note">No earlier versions yet. From now on, every save keeps one.</p>';
  }
  for (const v of r.versions) {
    const b = document.createElement('button');
    const when = document.createElement('span'); when.textContent = niceTime(v.time);
    const size = document.createElement('span'); size.className = 'size'; size.textContent = niceSize(v.size);
    b.append(when, size);
    b.title = 'Load this version into the editor';
    b.onclick = () => loadVersion(file, v);
    box.append(b);
  }
  placeBelow($('historyPanel'), $('historyBtn'));
}
async function loadVersion(file, v) {
  let r;
  try { r = await api('version', null, { path: file.path, id: v.id }); }
  catch (e) { setStatus(e.message, 'err'); return; }
  if (cur !== file) return;
  closePops();
  // One ordinary change, so Ctrl+Z goes back to what was there.
  editor.pushUndoStop();
  editor.executeEdits('restore', [{ range: editor.getModel().getFullModelRange(), text: r.content }]);
  editor.pushUndoStop();
  editor.focus();
  setStatus('Loaded the version from ' + niceTime(v.time) + '. Save to keep it, or press Ctrl+Z to go back.', 'warn', true);
}

// ---- databases ----------------------------------------------------------------------------
// A SQLite file opens as its tables and a box for SELECTs. The editor only reads it; the
// site's code is what changes it.
const isDb = (p) => ['db', 'sqlite', 'sqlite3'].includes(ext(p));
let dbPath = null;
function closeDb() { dbPath = null; $('dbView').hidden = true; }
async function openDb(path) {
  closeFile();
  closeBackup();
  dbPath = path;
  $('dbView').hidden = false; $('empty').hidden = true;
  $('filePath').textContent = '/' + path; $('filePath').classList.add('open');
  $('dbTitle').textContent = path.split('/').pop();
  $('dbSql').value = ''; $('dbResult').textContent = '';
  renderTree();
  await runDb('');
}
async function runDb(sql) {
  const path = dbPath, res = $('dbResult');
  let r;
  try { r = await api('db', null, { path, sql }); }
  catch (e) { if (dbPath === path) { res.className = 'db-result err'; res.textContent = e.message; } return; }
  if (dbPath !== path) return;
  const box = $('dbTables');
  box.textContent = r.tables.length ? '' : 'No tables yet: the site\'s code makes them (CREATE TABLE ...).';
  for (const t of r.tables) {
    const b = document.createElement('button');
    b.textContent = t.name + (t.rows === null ? '' : ' (' + t.rows + ')');
    b.title = 'Show what is in ' + t.name;
    b.onclick = () => { $('dbSql').value = 'SELECT * FROM "' + t.name.replace(/"/g, '""') + '" LIMIT 100'; runDb($('dbSql').value); };
    box.append(b);
  }
  res.className = 'db-result'; res.textContent = '';
  if (!r.columns) return;
  const table = document.createElement('table');
  const head = table.createTHead().insertRow();
  for (const c of r.columns) { const th = document.createElement('th'); th.textContent = c; head.append(th); }
  const body = table.createTBody();
  for (const row of r.rows) {
    const tr = body.insertRow();
    for (const v of row) { const td = tr.insertCell(); td.textContent = v === null ? 'NULL' : String(v); if (v === null) td.className = 'null'; td.title = td.textContent; }
  }
  const note = document.createElement('p'); note.className = 'muted';
  note.textContent = r.rows.length + (r.rows.length === 1 ? ' row' : ' rows') + (r.more ? ' (only the first 500 are shown)' : '');
  res.append(table, note);
}

// ---- backups ------------------------------------------------------------------------------
// The server copies the whole site every night and keeps the last 7. Open a day to see its
// files and put one back (what the file has now goes to its History first), or download the
// day as a .zip. A file deleted by mistake, or a picture that got overwritten, comes back here.
let backupDay = null, backupFiles = [];
function niceDay(day) {
  const [y, m, d] = day.split('-').map(Number), date = new Date(y, m - 1, d);
  const ago = Math.round((new Date().setHours(0, 0, 0, 0) - date.getTime()) / 86400000);
  return date.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' }) + (ago === 0 ? ' (last night)' : '');
}
async function showBackups() {
  if (!togglePop($('backupPanel'), $('backupBtn'))) return;
  const box = $('backupList');
  box.textContent = 'Loading…';
  placeBelow($('backupPanel'), $('backupBtn'));
  let r;
  try { r = await api('backups'); }
  catch (e) { box.textContent = e.message; return; }
  box.textContent = '';
  if (!r.backups.length) box.innerHTML = '<p class="pop-note">No copies yet: the first one is made tonight.</p>';
  for (const b of r.backups) {
    const row = document.createElement('div'); row.className = 'backup-row';
    const when = document.createElement('span'); when.className = 'when'; when.textContent = niceDay(b.day);
    const size = document.createElement('span'); size.className = 'size muted'; size.textContent = niceSize(b.size);
    const files = document.createElement('button'); files.textContent = 'Open'; files.title = 'See the files of this copy, and get one back';
    files.onclick = () => openBackup(b.day);
    const zip = document.createElement('a'); zip.className = 'btn'; zip.textContent = '⤓ .zip';
    zip.href = '?download=backup&day=' + encodeURIComponent(b.day); zip.download = '';
    zip.title = 'Download this copy of the whole site';
    row.append(when, size, files, zip);
    box.append(row);
  }
  placeBelow($('backupPanel'), $('backupBtn'));
}
async function openBackup(day) {
  closePops();
  closeDb();
  backupDay = day;
  $('backupView').hidden = false; $('empty').hidden = true;
  $('bkTitle').textContent = 'Backup from ' + niceDay(day);
  $('bkFilter').value = '';
  $('bkList').textContent = 'Loading…';
  let r;
  try { r = await api('backup', null, { day }); }
  catch (e) { if (backupDay === day) $('bkList').textContent = e.message; return; }
  if (backupDay !== day) return;
  backupFiles = r.files;
  renderBackup();
  $('bkFilter').focus();
}
function renderBackup() {
  const q = $('bkFilter').value.trim().toLowerCase(), list = $('bkList');
  const files = backupFiles.filter((f) => !q || f.path.toLowerCase().includes(q));
  list.textContent = '';
  for (const f of files.slice(0, 500)) {
    const row = document.createElement('div'); row.className = 'bk-row';
    const name = document.createElement('span'); name.className = 'bk-path'; name.textContent = '/' + f.path; name.title = '/' + f.path;
    const note = document.createElement('span'); note.className = 'muted';
    note.textContent = exists(f.path) ? niceSize(f.size) : niceSize(f.size) + ', not in the site now';
    const btn = document.createElement('button'); btn.textContent = 'Put back';
    btn.title = 'Copy this file into the site as it was then';
    btn.onclick = () => restoreFile(f.path);
    row.append(name, note, btn);
    list.append(row);
  }
  if (!files.length) list.innerHTML = '<div class="empty-note">' + (backupFiles.length ? 'No file matches.' : 'This copy has no files.') + '</div>';
  else if (files.length > 500) list.insertAdjacentHTML('beforeend', '<div class="empty-note">Type part of a name to see the others.</div>');
}
async function restoreFile(path) {
  const day = backupDay, when = niceDay(day);
  const kept = isImage(path) ? 'The picture there now is replaced.' : 'What it has now goes to its History, so that can come back too.';
  if (exists(path) && !confirm('Put back /' + path + ' as it was on ' + when + '?\n\n' + kept)) return;
  if (cur && cur.path === path && isDirty() && !confirm('"' + path + '" has changes that are not saved here. Throw them away?')) return;
  try { await api('restore', { day, path }); }
  catch (e) { setStatus(e.message, 'err'); return; }
  await loadTree();
  if (cur && cur.path === path) {   // the open file: show what it has now (this closes the backup)
    cur = null;
    await openFile(path, { quiet: true });
  } else if (backupDay === day) renderBackup();
  setStatus('Put back /' + path + ' from ' + when, 'ok');
  refreshPreviewAfterSave(path);
}
function closeBackup() {
  backupDay = null;
  $('backupView').hidden = true;
  if (!cur && !dbPath) $('empty').hidden = false;
}

// ---- errors drawer ------------------------------------------------------------------------
// The newest entries of the site's error logs (PHP, the web server, ...), with a hint for the
// common ones. A count of new ones shows on the Errors button after the preview loads.
const SOURCE_NAMES = { php: 'PHP', nginx: 'web server', python: 'Python', packages: 'packages' };
let logEntries = [], logBusy = false, logTimer = 0;
let logSeen = store.get('logSeen', 0), logCleared = store.get('logCleared', 0);
async function loadLog() {
  if (!CONFIG.logs || logBusy) return;
  logBusy = true;
  let r = null;
  try { r = await api('log'); } catch {}
  logBusy = false;
  if (!r) return;
  logEntries = r.entries.filter((e) => e.time > logCleared);
  renderLog();
}
function renderLog() {
  const open = !$('drawer').hidden;
  const fresh = logEntries.filter((e) => e.time > logSeen).length;
  if (open && logEntries.length && logEntries[0].time > logSeen) { logSeen = logEntries[0].time; store.set('logSeen', logSeen); }
  $('errCount').textContent = !open && fresh ? fresh + ' new' : '';
  $('errBtn').classList.toggle('has-new', !open && fresh > 0);
  if (!open) return;
  const list = $('logList');
  list.textContent = '';
  if (!logEntries.length) {
    list.innerHTML = '<div class="empty-note">No errors. When PHP or the web server reports a problem with the site, it shows up here.</div>';
  }
  for (const e of logEntries) list.append(logEntry(e));
}
function logEntry(e) {
  const div = document.createElement('div'); div.className = 'entry';
  const meta = document.createElement('div'); meta.className = 'meta';
  const src = document.createElement('span'); src.className = 'src ' + e.source; src.textContent = SOURCE_NAMES[e.source] || e.source;
  const when = document.createElement('span'); when.textContent = e.time ? niceTime(e.time * 1000) : '';
  meta.append(src, when);
  const msg = document.createElement('div'); msg.className = 'msg'; msg.textContent = e.text.replace(/: {2,}/, ': ');
  div.append(meta, msg);
  const hint = hintFor(e.text);
  if (hint) { const h = document.createElement('div'); h.className = 'hint'; h.textContent = 'Hint: ' + hint; div.append(h); }
  const at = /(\/[^\s"':,()]+\.\w+)"?(?:, line | on line |:)(\d+)/.exec(e.text);
  if (at && exists(at[1].slice(1))) {
    div.classList.add('go');
    div.title = 'Open ' + at[1] + ' at line ' + at[2];
    div.onclick = () => openAt(at[1].slice(1), +at[2]);
  }
  return div;
}
async function openAt(path, line) {
  await openFile(path);
  if (cur && cur.path === path) goToLine(line);
}
function toggleDrawer() {
  const open = $('drawer').hidden;
  $('drawer').hidden = !open;
  $('errBtn').setAttribute('aria-expanded', String(open));
  renderLog();
  if (open) loadLog();
}

// ---- preview ------------------------------------------------------------------------------
let previewPath = null;
const siteUrl = (p) => CONFIG.site + '/' + (p || '').split('/').map(encodeURIComponent).join('/');
function showPreview(on) {
  $('preview').hidden = !on; $('splitter').hidden = !on;
  $('previewBtn').setAttribute('aria-pressed', String(on));
  if (on) {
    const w = store.get('previewWidth', 0);
    if (w) $('preview').style.width = w + 'px';
    if (!$('frame').getAttribute('src')) previewGo(previewPath || (cur && isPage(cur.path) ? cur.path : ''));
  }
}
function previewGo(path) {
  previewPath = path;
  const url = siteUrl(path);
  $('frame').src = url;
  $('previewUrl').textContent = url.replace(/^https?:\/\//, ''); $('previewUrl').title = url;
  $('popBtn').href = url;
}
function reloadPreview() {
  const f = $('frame');
  const url = f.getAttribute('src');
  if (!url) return;
  // The site lives on another address, so the browser only lets us send the frame to a URL
  // (location.replace), not call reload(). The site sends no-cache, so this fetches it fresh.
  try { f.contentWindow.location.replace(url); }
  catch { f.src = 'about:blank'; setTimeout(() => { f.src = url; }, 0); }
}
function refreshPreviewAfterSave(path) {
  if ($('preview').hidden) { if (isPage(path)) previewPath = path; return; }
  if (isPage(path) && path !== previewPath) previewGo(path);
  else reloadPreview();
}
$('frame').addEventListener('load', () => {
  try {   // keep the address line in step when links are clicked inside the preview
    const href = $('frame').contentWindow.location.href;
    if (href && href !== 'about:blank') { $('previewUrl').textContent = href.replace(/^https?:\/\//, ''); $('popBtn').href = href; }
  } catch {}
  clearTimeout(logTimer);
  logTimer = setTimeout(loadLog, 300);   // the page has run: any new errors?
});

// The preview at a phone's, a tablet's or a laptop's width, scaled down when the pane is narrower.
function layoutFrame() {
  const w = +$('sizeSel').value, box = $('frameBox'), f = $('frame');
  box.classList.toggle('sized', w > 0);
  if (!w) { f.style.width = f.style.height = '100%'; f.style.left = f.style.transform = ''; return; }
  if (!box.clientWidth) return;   // hidden
  const s = Math.min(1, box.clientWidth / w);
  f.style.width = w + 'px';
  f.style.height = (box.clientHeight / s) + 'px';
  f.style.left = s < 1 ? '0' : ((box.clientWidth - w) / 2) + 'px';
  f.style.transform = s < 1 ? 'scale(' + s + ')' : '';
  $('sizeSel').title = 'How wide the preview is' + (s < 1 ? ' (shown at ' + Math.round(s * 100) + '%)' : '');
}

// drag the bar between code and preview
(() => {
  const sp = $('splitter'), pv = $('preview'), lay = $('layout');
  let startX = 0, startW = 0;
  const move = (e) => {
    const w = Math.max(220, Math.min(lay.clientWidth - 320, startW + (startX - e.clientX)));
    pv.style.width = w + 'px';
  };
  const up = () => {
    sp.classList.remove('drag'); lay.classList.remove('dragging');
    removeEventListener('pointermove', move); removeEventListener('pointerup', up);
    store.set('previewWidth', pv.getBoundingClientRect().width);
  };
  sp.addEventListener('pointerdown', (e) => {
    e.preventDefault(); startX = e.clientX; startW = pv.getBoundingClientRect().width;
    sp.classList.add('drag'); lay.classList.add('dragging');
    addEventListener('pointermove', move); addEventListener('pointerup', up);
  });
})();

// ---- wiring -------------------------------------------------------------------------------
$('siteLink').href = CONFIG.site + '/';
applyHelpers();
$('helpBtn').onclick = () => togglePop($('helpPanel'), $('helpBtn'));
document.querySelectorAll('#presets button').forEach((b) => {
  b.onclick = () => setHelpers(b.dataset.preset === 'custom' ? { ...helpers, preset: 'custom' }
                                                            : { preset: b.dataset.preset, ...PRESETS[b.dataset.preset] });
});
document.querySelectorAll('#helpPanel [data-h]').forEach((el) => {
  el.onchange = () => setHelpers({ ...helpers, preset: 'custom', [el.dataset.h]: el.type === 'checkbox' ? el.checked : el.value });
});
$('historyBtn').onclick = showHistory;
$('themeBtn').onclick = nextTheme;
applyTheme();
$('backupBtn').hidden = !CONFIG.backups;
$('backupBtn').onclick = showBackups;
$('bkClose').onclick = closeBackup;
$('bkFilter').addEventListener('input', renderBackup);
$('dbForm').onsubmit = (e) => { e.preventDefault(); runDb($('dbSql').value); };
$('errBtn').hidden = !CONFIG.logs;
$('errBtn').onclick = toggleDrawer;
$('logClose').onclick = toggleDrawer;
$('logReload').onclick = loadLog;
$('logClear').onclick = () => {
  if (logEntries.length) logCleared = Math.max(logCleared, logEntries[0].time);
  store.set('logCleared', logCleared);
  logEntries = [];
  renderLog();
};
addEventListener('focus', loadLog);
$('sizeSel').value = String(store.get('previewSize', 0));
$('sizeSel').onchange = () => { store.set('previewSize', +$('sizeSel').value); layoutFrame(); };
new ResizeObserver(layoutFrame).observe($('frameBox'));
$('saveBtn').onclick = () => save();
$('previewBtn').onclick = () => showPreview($('preview').hidden);
$('reloadBtn').onclick = reloadPreview;
// The file list and the tips under it stay as they were left (in this browser).
function showSide(on) {
  $('side').classList.toggle('hidden', !on);
  $('sideBtn').setAttribute('aria-pressed', String(on));
}
$('sideBtn').onclick = () => {
  const on = $('side').classList.contains('hidden');
  showSide(on);
  store.set('side', on);
};
function showTips(on) {
  $('sideHint').hidden = !on;
  $('tipsBtn').setAttribute('aria-expanded', String(on));
}
$('tipsBtn').onclick = () => { const on = $('sideHint').hidden; showTips(on); store.set('tips', on); };
showTips(store.get('tips', false));
$('newFileBtn').onclick = () => newItem('file');
$('newDirBtn').onclick = () => newItem('dir');
$('refreshBtn').onclick = loadTree;
$('uploadBtn').onclick = () => $('uploadInput').click();
$('uploadInput').onchange = (e) => { uploadFiles(e.target.files); e.target.value = ''; };
const treeBox = $('tree');
treeBox.tabIndex = 0;
treeBox.addEventListener('contextmenu', (e) => { if (!e.target.closest('.row')) treeMenu(e, null); });
treeBox.addEventListener('dragover', (e) => {
  const ours = e.dataTransfer.types.includes(DRAG_TYPE);
  if (!ours && !e.dataTransfer.types.includes('Files')) return;
  e.preventDefault();
  e.dataTransfer.dropEffect = !ours || e.ctrlKey || (mac && e.altKey) ? 'copy' : 'move';
  markDrop(folderOf(e.target.closest('.row')));
});
treeBox.addEventListener('dragleave', (e) => { if (!treeBox.contains(e.relatedTarget)) markDrop(null); });
treeBox.addEventListener('dragend', () => markDrop(null));
treeBox.addEventListener('drop', (e) => {
  e.preventDefault();
  const dir = folderOf(e.target.closest('.row'));
  markDrop(null);
  if (e.dataTransfer.types.includes(DRAG_TYPE)) {
    pasteInto(dir, JSON.parse(e.dataTransfer.getData(DRAG_TYPE) || '[]'), !(e.ctrlKey || (mac && e.altKey)));
  } else if (e.dataTransfer.files.length) uploadFiles(e.dataTransfer.files, dir);
});
treeBox.addEventListener('keydown', (e) => {
  const one = selected.size === 1 ? itemAt([...selected][0]) : null;
  if ((e.key === 'Delete' || (mac && e.metaKey && e.key === 'Backspace')) && selected.size) { e.preventDefault(); deleteItems([...selected]); }
  else if (e.key === 'F2' && one) { e.preventDefault(); renameItem(one); }
  else if (e.key === 'Enter' && one && !one.dir) { e.preventDefault(); openFile(one.path); }
  else if (e.key === 'Escape') { select([], null); if (clip) { clip = null; paintSelection(); } }
});
// Ctrl+C / Ctrl+X / Ctrl+V while the file list has the focus. A copied file also lands in the
// clipboard as its path, for pasting into the code. Pasted files from the computer are uploaded.
const listFocused = () => treeBox.contains(document.activeElement);
function clipEvent(e, cut) {
  if (!listFocused() || !selected.size) return;
  e.preventDefault();
  setClip([...selected], cut);
  e.clipboardData.setData('text/plain', clip.paths.map(linkTo).join('\n'));
}
document.addEventListener('copy', (e) => clipEvent(e, false));
document.addEventListener('cut', (e) => clipEvent(e, true));
document.addEventListener('paste', (e) => {
  if (!listFocused()) return;
  e.preventDefault();
  const one = selected.size === 1 ? itemAt([...selected][0]) : null;
  const dir = one ? (one.dir ? one.path : parentOf(one.path)) : cwd;
  const files = [...((e.clipboardData && e.clipboardData.files) || [])];
  if (files.length) uploadFiles(files, dir, true);
  else if (clip) paste(dir);
});
$('menu').addEventListener('keydown', (e) => {
  if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
  e.preventDefault();
  const items = [...$('menu').querySelectorAll('button')];
  const i = items.indexOf(document.activeElement);
  items[(i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
});
$('qoInput').addEventListener('input', renderQuickOpen);
$('qoInput').addEventListener('keydown', quickOpenKeys);
document.addEventListener('keydown', (e) => {
  const mod = e.ctrlKey || e.metaKey;
  if (mod && !e.altKey && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
  if (mod && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'p') { e.preventDefault(); quickOpen(); }
});
addEventListener('beforeunload', (e) => { if (isDirty()) { e.preventDefault(); e.returnValue = ''; } });
showSide(store.get('side', true) && !matchMedia('(max-width: 760px)').matches);   // phones: closed at first

(async () => {
  await loadTree();
  loadLog();
  const last = store.get('last', null);
  const first = (last && exists(last)) ? last : ['index.html', 'index.php', 'index.htm'].find(exists);
  if (first) {
    if (first.includes('/')) { let p = parentOf(first); while (p) { open.add(p); p = parentOf(p); } }
    await openFile(first, { quiet: true });
  }
})();
EDITOR_JS_END;
}
