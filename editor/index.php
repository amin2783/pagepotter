<?php
// =============================================================================
// pagepotter editor: a small in-browser code editor for one website folder
// https://github.com/amin2783/pagepotter
// =============================================================================
// GET / shows the editor; GET|POST ?api=... is the JSON API it talks to; ?asset=css|js
// serves the editor's own CSS and JS (app.css, app.js); ?download=zip sends the whole site as a
// .zip. The code editor itself (Monaco) is in assets/.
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
// folder, /var/lib/pagepotter. The environment variables PAGEPOTTER_CONFIG and PAGEPOTTER_STATE
// point elsewhere, for local testing only (php-fpm passes no environment to the pool).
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
// What the site uses besides files: a private/ folder for its data, the nightly copies.
$FEATURES = ['private' => !empty($CONFIG['private']), 'backups' => backup_dir() !== null];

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
    // Logins only from the editor's own page. The whole address counts: behind Tailscale Funnel
    // the site has the same name on another port.
    $origin = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $own = strtolower(rtrim((string)($CONFIG['editor_url'] ?? ''), '/'))
        ?: ($HTTPS ? 'https://' : 'http://') . strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($origin !== '' && $origin !== $own) {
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

// --- the server's nightly check ----------------------------------------------------------------
// The nightly job (pagepotter nightly) writes health.json next to the copies: how the copy went,
// disk space, the certificates, a newer pagepotter. What needs the server's admin is shown in the
// editor (the ⚠ Server button), since nobody looks at the server itself.

function nice_bytes(int $n): string
{
    return $n >= 1 << 30 ? round($n / (1 << 30), 1) . ' GB' : round($n / (1 << 20)) . ' MB';
}

/** What the last nightly check found that needs the admin: [{level: warn|info, text, fix}]. */
function health_notices(): array
{
    $dir = backup_dir();
    $h = $dir === null ? null : json_decode((string)@file_get_contents("$dir/health.json"), true);
    if (!is_array($h)) {
        return [];   // a new install: the first check runs tonight
    }
    $notes = [];
    $days = intdiv(time() - (int)($h['time'] ?? 0), 86400);
    if ($days >= 3) {
        $notes[] = ['level' => 'warn', 'text' => "The server's nightly job last ran $days days ago, so there are no new backups.",
                    'fix' => 'sudo systemctl status pagepotter-backup.timer'];
    }
    $backup = is_array($h['backup'] ?? null) ? $h['backup'] : [];
    $msg = (string)($backup['message'] ?? 'no reason given');
    $skipped = empty($backup['ok']) && str_starts_with($msg, 'skipped: ');   // for want of disk space
    $free = (int)($h['disk']['free'] ?? 0);
    $total = (int)($h['disk']['total'] ?? 0);
    if ($skipped || ($total > 0 && ($free < (1 << 30) || $free < $total / 10))) {
        $notes[] = ['level' => 'warn', 'text' => 'The server\'s disk is almost full: ' . nice_bytes($free) . ' free of '
                        . nice_bytes($total) . ($skipped ? ', so last night\'s backup was skipped.' : '.')
                        . ' This shows what takes the room; then remove what isn\'t needed:',
                    'fix' => 'df -h'];
    } elseif (empty($backup['ok'])) {
        $notes[] = ['level' => 'warn', 'text' => "Last night's backup didn't work: $msg.", 'fix' => 'sudo pagepotter nightly'];
    }
    foreach (is_array($h['certificates'] ?? null) ? $h['certificates'] : [] as $domain => $left) {
        if (is_int($left) && $left < 14) {
            $notes[] = ['level' => 'warn', 'text' => "The certificate for $domain runs out in $left days: renewing it isn't working.",
                        'fix' => 'sudo pagepotter status'];
        }
    }
    if (is_string($h['update'] ?? null) && preg_match('/^v\d+\.\d+\.\d+$/', $h['update'])) {
        $notes[] = ['level' => 'info', 'text' => "pagepotter {$h['update']} is out.", 'fix' => 'sudo pagepotter update'];
    }
    return $notes;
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
                       'logs' => (bool)$LOGS, 'health' => health_notices()] + $FEATURES,
                      JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
$host = htmlspecialchars((string)(parse_url($SITE, PHP_URL_HOST) ?: 'site'));
$monaco = 'assets/monaco-0.58.0-3';   // bundled (tools/build-monaco.sh); nginx serves assets/ with a long cache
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
      <button id="healthBtn" class="foot-btn" hidden aria-expanded="false" title="What the server's nightly check found">⚠ Server</button>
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
<div id="healthPanel" class="pop history-pop" hidden role="dialog" aria-label="The server">
  <div class="pop-title">The server</div>
  <p class="pop-note">The server checks itself every night. This needs whoever looks after it, in a terminal on the server:</p>
  <div class="health-list" id="healthList"></div>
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
// --- the editor's own CSS and JS: app.css and app.js next to this file -----------------------
// Served by ?asset=css / ?asset=js with their hash in the URL (asset_version), so browsers keep
// them until they change. The colours come first, from PHP, because the login page uses them too.

function editor_css(): string
{
    return theme_css() . (string)file_get_contents(__DIR__ . '/app.css');
}

function editor_js(): string
{
    return (string)file_get_contents(__DIR__ . '/app.js');
}
