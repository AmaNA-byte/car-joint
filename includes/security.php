<?php
/**
 * Loaded as the FIRST line of every page. It:
 *   1. hides PHP errors from visitors (they go to the PHP error log instead)
 *   2. starts the session with safe cookie settings
 *   3. logs people out after 30 minutes of inactivity
 *   4. sends security headers
 *   5. protects every POST request with a CSRF token
 *
 * CSRF: every <form method="post"> on the page automatically gets a hidden
 * csrf_token field (see csrf_inject_into_forms), and every POST without a
 * valid token is rejected. JavaScript requests send the token in an
 * X-CSRF-Token header; the token is in <meta name="csrf-token">.
 */

if (defined('CJ_SECURITY_LOADED')) return;
define('CJ_SECURITY_LOADED', true);

const SESSION_IDLE_SECONDS = 1800; // 30 minutes

// ---------- 1. Errors: log them, never show them ----------
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$cjHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443);

// ---------- 2. Session with safe cookies ----------
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');   // refuse session IDs the server didn't create
    ini_set('session.use_only_cookies', '1');  // never accept a session ID in the URL
    session_set_cookie_params([
        'lifetime' => 0,          // ends when the browser closes
        'path'     => '/',
        'httponly' => true,       // JavaScript can't read the cookie
        'secure'   => $cjHttps,   // HTTPS-only once the site runs on HTTPS
        'samesite' => 'Lax',      // not sent on form posts from other sites
    ]);
    session_start();
}

// ---------- 3. Log out after inactivity ----------
if (!empty($_SESSION['user_id'])) {
    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > SESSION_IDLE_SECONDS) {
        $keepToken = $_SESSION['csrf_token'] ?? null;
        $_SESSION = [];
        session_regenerate_id(true);
        if ($keepToken) $_SESSION['csrf_token'] = $keepToken;
        $_SESSION['session_expired'] = true;  // login page shows a message
    } else {
        $_SESSION['last_activity'] = time();
    }
}

// ---------- 3b. Account still allowed? ----------
// Re-read the account on every request, so deactivating someone (or changing
// their role) in the admin panel takes effect at once, not at their next login.
if (!empty($_SESSION['user_id'])) {
    require_once dirname(__DIR__) . '/config/database.php';
    try {
        $cjAcct = (new Database())->getConnection()->prepare('SELECT role, is_active FROM users WHERE user_id = ?');
        $cjAcct->execute([(int)$_SESSION['user_id']]);
        $cjRow = $cjAcct->fetch(PDO::FETCH_ASSOC);
        if (!$cjRow || !(int)$cjRow['is_active']) {
            $_SESSION = [];
            session_regenerate_id(true);
        } else {
            $_SESSION['role'] = $cjRow['role'];
        }
    } catch (Throwable $e) {
        error_log('account check: ' . $e->getMessage());
    }
}

// ---------- 4. Security headers ----------
// A fresh random "nonce" per page: only <script> tags carrying it may run (the output
// filter below adds it to every <script> tag this site prints). Scripts injected by an
// attacker, inline onclick="" handlers and javascript: links are all blocked.
function csp_nonce(): string {
    static $nonce = null;
    if ($nonce === null) $nonce = base64_encode(random_bytes(18));
    return $nonce;
}

const CSP_SOURCES = [
    'default-src' => "'self'",
    'script-src'  => "'self' 'wasm-unsafe-eval' https://cdn.jsdelivr.net", // jsDelivr: the 3D viewer (model-viewer); wasm: our meshopt decoder for compressed 3D cars
    'style-src'   => "'self' 'unsafe-inline' https://fonts.googleapis.com",  // style="" attributes are used widely
    'font-src'    => "'self' https://fonts.gstatic.com",
    'img-src'     => "'self' data: blob:",
    'media-src'   => "'self'",
    'connect-src' => "'self' blob: data:",                      // 3D models and their textures
    'worker-src'  => "'self' blob:",
    'frame-src'   => "'none'",
    'object-src'  => "'none'",
    'base-uri'    => "'self'",
    'frame-ancestors' => "'self'",
    'form-action' => "'self' https://checkout.paystack.com",    // checkout redirects to Paystack
];

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');               // don't guess file types
    header('X-Frame-Options: SAMEORIGIN');                    // no embedding in other sites (clickjacking)
    header('Referrer-Policy: strict-origin-when-cross-origin');
    $csp = [];
    $sources = CSP_SOURCES;
    // 3D models may come from a separate fast static host (MODELS_BASE_URL in .env, see store_model_url())
    require_once __DIR__ . '/env.php';
    $modelsOrigin = preg_match('#^https://[^/]+#', (string)env('MODELS_BASE_URL', ''), $m) ? $m[0] : '';
    if ($modelsOrigin !== '') $sources['connect-src'] .= ' ' . $modelsOrigin;
    foreach ($sources as $k => $v) $csp[] = $k . ' ' . ($k === 'script-src' ? "'nonce-" . csp_nonce() . "' " . $v : $v);
    header('Content-Security-Policy: ' . implode('; ', $csp));
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if ($cjHttps) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// ---------- 5. CSRF protection ----------
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden input for a form (forms get one automatically; use this for forms built in JS). */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

/** The page the form came from, if it was on this site; otherwise the home page. */
function csrf_safe_back(): string {
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($ref !== '' && $host !== '' && parse_url($ref, PHP_URL_HOST) . (parse_url($ref, PHP_URL_PORT) ? ':' . parse_url($ref, PHP_URL_PORT) : '') === $host) return $ref;
    return '/';
}

function csrf_reject(): void {
    http_response_code(400);
    $wantsJson = !empty($_SERVER['HTTP_X_CSRF_TOKEN'])
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'csrf']);
    } else {
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Please try again</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1.25rem;line-height:1.5">'
            . '<h1 style="font-size:1.4rem">This form has expired</h1>'
            . '<p>For your security, the page needs to be reloaded before it can be sent. '
            . 'Go back, refresh the page, and try again.</p>'
            . '<p><a href="' . htmlspecialchars(csrf_safe_back()) . '">&larr; Go back</a></p></body></html>';
    }
    exit;
}

// Pages called by other servers (not by a browser form) are exempt. They must check
// their own signature instead: the Paystack webhook checks X-Paystack-Signature.
const CSRF_EXEMPT_SCRIPTS = ['/cart/paystack-webhook.php'];
$cjScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
$cjExempt = false;
foreach (CSRF_EXEMPT_SCRIPTS as $ex) {
    if ($cjScript !== '' && realpath($cjScript) === realpath(dirname(__DIR__) . $ex)) $cjExempt = true;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$cjExempt) {
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        csrf_reject();
    }
}

/** Output filter: adds the hidden token to every POST form and a meta tag to <head>. */
function csrf_inject_into_forms(string $html): string {
    if (stripos($html, '<form') === false && stripos($html, '</head>') === false && stripos($html, '<script') === false) return $html;
    // Let this site's own scripts run under the Content Security Policy
    $nonce = csp_nonce();
    $html = preg_replace('/<script\b(?![^>]*\bnonce=)/i', '<script nonce="' . $nonce . '"', $html);
    $field = csrf_field();
    $html = preg_replace_callback('/<form\b[^>]*>/i', function ($m) use ($field) {
        return preg_match('/\bmethod\s*=\s*["\']?post\b/i', $m[0]) ? $m[0] . $field : $m[0];
    }, $html);
    return preg_replace('#</head>#i', '<meta name="csrf-token" content="' . csrf_token() . '"></head>', $html, 1);
}

if (PHP_SAPI !== 'cli') {
    csrf_token(); // create it now, before any output
    ob_start('csrf_inject_into_forms');
}
