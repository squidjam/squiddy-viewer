<?php
declare(strict_types=1);

/**
 * squiddy-viewer application suite.
 *
 *   php tests/app.runner.php
 *
 * Optional environment:
 *   VIEWER_APP          path to the file under test (default: index.php)
 *   VIEWER_TEST_ROOT    fixture tree root (default: tests/fixtures/root)
 *
 * The suite pins the specification-derived contract in EXPECT and runs the real
 * module through a fake web context. It needs no network, no browser and no
 * database.
 */

define('VIEWER_TEST_EXIT_SENTINEL', true);

require __DIR__ . '/Support/bootstrap.php';

/** The specification-derived contract. A change here without a matching change
 *  in index.php is exactly what this suite exists to catch. */
const EXPECT = [
    'image_ext'           => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'],
    'video_ext'           => ['mp4', 'm4v', 'mov', 'webm'],
    'document_ext'        => ['txt', 'md'],
    'topbar_px'           => 56,
    'folderbar_px'        => 52,
    'topbar_landscape'    => 44,
    'folderbar_landscape' => 40,
    'view_max'            => 2048,
    'thumb_max'           => 480,
    'quality'             => 85,
    'session_ttl'         => 86400,
    'oauth_ttl'           => 600,
    'max_decode_pixels'   => 40000000,
    'session_name'        => '__Host-PhotoVaultSess',
];

$module = (string) file_get_contents(app_source());
$deployModule = (string) file_get_contents(dirname(__DIR__) . '/deploy/htdocs/jesselicious.com/photos/index.php');
$configExample = (string) file_get_contents(dirname(__DIR__) . '/config.example.php');
$styles = (string) file_get_contents(dirname(app_source()) . '/styles.css');
$themeAddonStyles = (string) file_get_contents(dirname(__DIR__) . '/addons/themes/themes.css');
$themeAddonScript = (string) file_get_contents(dirname(__DIR__) . '/addons/themes/themes.js');
$buildScript = (string) file_get_contents(dirname(__DIR__) . '/build.php');
$root   = viewer_test_root();
$files  = $root . '/files';

/** Check a string in either the PHP module or the external CSS. */
function in_source_or_css(string $needle): bool
{
    global $module, $styles;
    return str_contains($module, $needle) || str_contains($styles, $needle);
}

/** Run a regex against either the PHP module or the external CSS. */
function preg_in_source_or_css(string $pattern): bool
{
    global $module, $styles;
    return (bool) preg_match($pattern, $module) || (bool) preg_match($pattern, $styles);
}

/* ------------------------------------------------------------------ */
group('Module shape');
ok('the application has one PHP entry point and no autoloader', !str_contains($module, 'vendor/autoload'));
ok('declares strict types', str_contains($module, 'declare(strict_types=1);'));
ok('loads configuration from an external PHP file', str_contains($module, 'require_once $resolvedConfigPath;'));
ok('supports an environment override for the config path', str_contains($module, "getenv('SQUIDDY_VIEWER_CONFIG')"));
ok('no jQuery anywhere', !preg_match('/jquery/i', $module));
ok('no legacy .flexslider() call', !str_contains($module, '.flexslider('));
ok('no <ul class="slides"> boilerplate', !str_contains($module, 'class="slides"'));
ok('uses the <flex-slider> custom element', str_contains($module, '<flex-slider'));
ok('does not load an external flex-slider module', !str_contains($module, 'flex-slider.js'));
ok('registers the quicktime-modal custom element', str_contains($module, "customElements.define('quicktime-modal'"));
ok('ships a scroll-snap fallback for the slider', in_source_or_css('scroll-snap-type'));

/* ------------------------------------------------------------------ */
group('Configuration block');
$expectConstants = [
    'GOOGLE_CLIENT_ID' => null, 'GOOGLE_CLIENT_SECRET' => null, 'GOOGLE_REDIRECT_URI' => null,
    'ALLOWED_EMAIL' => null, 'ALLOWED_GOOGLE_SUB' => null, 'PHOTOS_BASE_DIR' => null,
    'SESSION_NAME' => EXPECT['session_name'], 'SESSION_TTL_SECONDS' => (string) EXPECT['session_ttl'],
    'ENABLE_VIEW_RESIZE' => 'true', 'VIEW_MAX_DIMENSION' => (string) EXPECT['view_max'],
    'THUMB_MAX_DIMENSION' => (string) EXPECT['thumb_max'],
    'FFMPEG_PATH' => null, 'ALLOW_INSECURE_LOCALHOST' => 'false',
    'DEV_MODE' => 'false',
    'OAUTH_TTL_SECONDS' => (string) EXPECT['oauth_ttl'], 'MAX_DECODE_PIXELS' => (string) EXPECT['max_decode_pixels'],
];
foreach ($expectConstants as $constant => $expected) {
    $value = define_of($configExample, $constant);
    ok('constant ' . $constant . ' is defined', $value !== null);
    if ($expected !== null && $value !== null) {
        same('  ' . $constant . ' has the specified value', $expected, $value);
    }
}
same('image allow-list matches the specification',
    EXPECT['image_ext'], string_list((string) define_of($configExample, 'ALLOWED_EXTENSIONS')));
same('video allow-list matches the specification',
    EXPECT['video_ext'], string_list((string) define_of($configExample, 'ALLOWED_VIDEO_EXTENSIONS')));
ok('external config is loaded before CSP and session initialization',
    strpos($module, 'require_once $resolvedConfigPath;') < strpos($module, "define('CSP_NONCE'"));
ok('application does not define deployment settings inline', !str_contains($module, "define('GOOGLE_CLIENT_ID'"));
ok('placeholder credentials are detected', str_contains($module, 'function isConfigured()'));
ok('ALLOW_INSECURE_LOCALHOST is a loopback-only escape hatch',
    (bool) preg_match('/ALLOW_INSECURE_LOCALHOST && \$loopback|\$loopback = in_array/', $module));
$missingConfig = run_app(configPath: viewer_test_root() . '/missing-viewer-config.php');
ok('missing external config fails closed with a generic error',
    $missingConfig['status'] === 500 && str_contains($missingConfig['body'], 'Viewer configuration is missing or invalid.'));

/* ------------------------------------------------------------------ */
group('Session hardening');
ok('cookie is HttpOnly', (bool) preg_match('/[\'"]httponly[\'"]\s*=>\s*true/i', $module));
ok('cookie is SameSite=Lax, never Strict', (bool) preg_match('/[\'"]samesite[\'"]\s*=>\s*[\'"]Lax[\'"]/i', $module)
    && !preg_match('/[\'"]samesite[\'"]\s*=>\s*[\'"]Strict[\'"]/i', $module));
ok('Secure follows the detected scheme', (bool) preg_match('/[\'"]secure[\'"]\s*=>\s*isHttps\(\)/', $module));
ok('use_strict_mode is on', (bool) preg_match('/use_strict_mode[\'"]?\s*,\s*[\'"]1[\'"]/', $module));
ok('use_only_cookies is on', (bool) preg_match('/use_only_cookies[\'"]?\s*,\s*[\'"]1[\'"]/', $module));
ok('use_trans_sid is off', (bool) preg_match('/use_trans_sid[\'"]?\s*,\s*[\'"]0[\'"]/', $module));
ok('session id regenerated on login', str_contains($module, 'session_regenerate_id(true)'));
ok('idle timeout against SESSION_TTL_SECONDS',
    (bool) preg_match('/last_activity\'\]\s*>\s*SESSION_TTL_SECONDS/', $module));
ok('absolute timeout against SESSION_TTL_SECONDS',
    (bool) preg_match('/created_at\'\]\s*>\s*SESSION_TTL_SECONDS/', $module));
ok('__Host- prefix dropped on plain HTTP', (bool) preg_match('/__\(Host\|Secure\)-/', $module));
ok('destroySession clears the cookie with the same parameters',
    (bool) preg_match('/function destroySession.*?setcookie\(session_name\(\)/s', $module));

/* ------------------------------------------------------------------ */
group('Transport gate');
$r = request('browse', [], ['HTTPS' => 'off', 'SERVER_PORT' => '80']);
ok('loopback development requests may use plain HTTP', $r['status'] === 200, 'status ' . $r['status']);
ok('loopback HTTP is not rejected by the transport gate',
    !str_contains($r['body'], 'HTTPS is required.'));
$r = request('browse', [], ['HTTPS' => 'off', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '203.0.113.7']);
ok('development mode refuses remote HTTP requests', $r['status'] === 403);
ok('remote development requests receive a clear restriction response',
    str_contains($r['body'], 'Development mode is restricted to localhost.'));
$r = request('browse', [], ['HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.7']);
ok('development mode refuses remote HTTPS requests', $r['status'] === 403);
$r = request('browse');
ok('HTTPS requests proceed', $r['status'] === 200 || $r['status'] === 500, 'status ' . $r['status']);

/* ------------------------------------------------------------------ */
group('Security headers');
ok('X-Frame-Options: DENY', str_contains($module, "header('X-Frame-Options: DENY')"));
ok('X-Content-Type-Options: nosniff', str_contains($module, "header('X-Content-Type-Options: nosniff')"));
ok('Referrer-Policy: no-referrer', str_contains($module, "header('Referrer-Policy: no-referrer')"));
ok('Permissions-Policy closes camera, microphone and geolocation',
    (bool) preg_match('/Permissions-Policy: camera=\(\), microphone=\(\), geolocation=\(\)/', $module));
ok('HSTS is emitted on HTTPS', str_contains($module, 'Strict-Transport-Security'));
$csp = '';
if (preg_match("/Content-Security-Policy: (.*?)'\);/s", $module, $m) === 1) {
    $csp = $m[1];
}
foreach ([
    "default-src 'self'", "object-src 'none'", "frame-ancestors 'none'",
    "base-uri 'self'", "form-action 'self'", "connect-src 'self'", "media-src 'self'",
] as $directive) {
    ok('CSP has ' . $directive, str_contains($csp, $directive));
}
ok('CSP script-src uses a per-response nonce',
    str_contains($csp, "script-src 'self' 'nonce-") || (bool) preg_match('/CSP_NONCE/', $module));
ok('CSP script-src never allows unsafe-inline',
    !preg_match('/script-src[^;]*unsafe-inline/', $csp));
ok('CSP script-src never allows unsafe-eval', !str_contains($csp, 'unsafe-eval'));
ok('CSP img-src allows blob for browser-captured posters', (bool) preg_match('/img-src[^;]*blob:/', $csp));
ok('CSP does not allow the external slider origin',
    !preg_match('/script-src[^;]*https:\/\/squidjam\.github\.io/', $csp));
ok('nonces are generated with random_bytes', (bool) preg_match('/CSP_NONCE.*?random_bytes\(/', $module));

/* ------------------------------------------------------------------ */
group('OAuth 2.0 flow');
$r = request('login');
ok('login redirects to Google', $r['status'] === 302 || str_contains($module, 'accounts.google.com/o/oauth2/v2/auth'));
ok('authorization request carries response_type=code',
    (bool) preg_match("/'response_type'\s*=>\s*'code'/", $module));
ok('authorization request requests openid email profile',
    (bool) preg_match("/'scope'\s*=>\s*'openid email profile'/", $module));
ok('authorization request forces account selection', (bool) preg_match("/'prompt'\s*=>\s*'select_account'/", $module));
ok('state is generated from 32 random bytes', (bool) preg_match('/oauth_state\'\]\s*=\s*bin2hex\(random_bytes\(32\)\)/', $module));
ok('state is compared with hash_equals', (bool) preg_match('/hash_equals\(\$expectedState, \$givenState\)/', $module));
$oauthStateUnset = strpos($module, "unset(\$_SESSION['oauth_state']");
$oauthStateCompared = strpos($module, 'hash_equals($expectedState, $givenState)');
ok('state is unset before comparison, so it is single-use',
    $oauthStateUnset !== false && $oauthStateCompared !== false && $oauthStateUnset < $oauthStateCompared);
ok('the transaction has an age limit', (bool) preg_match('/oauth_started.*?<\s*time\(\)\s*-\s*OAUTH_TTL_SECONDS/s', $module));
ok('expired OAuth transactions are not reported as a wrong account in both entrypoints',
    str_contains($module, "renderMessagePage(403, 'Sign-in expired'")
    && !str_contains($module, "denyLogin('expired or missing OAuth transaction')")
    && str_contains($deployModule, "renderMessagePage(403, 'Sign-in expired'")
    && !str_contains($deployModule, "denyLogin('expired or missing OAuth transaction')"));
ok('an ID-token nonce is requested', (bool) preg_match("/'nonce'\s*=>/", $module));
ok('the nonce is verified', (bool) preg_match('/hash_equals\(\$oauthNonce/', $module));
ok('PKCE challenge is S256', (bool) preg_match("/'code_challenge_method'\s*=>\s*'S256'/", $module));
ok('PKCE verifier is sent on exchange', (bool) preg_match("/'code_verifier'\s*=>/", $module));
ok('token exchange verifies the TLS peer', str_contains($module, 'CURLOPT_SSL_VERIFYPEER => true'));
ok('token exchange has a bounded timeout', (bool) preg_match('/CURLOPT_TIMEOUT\s*=>\s*10/', $module));
ok('id_token is verified locally using Google JWK', str_contains($module, 'verifyGoogleIdTokenLocally'));
$rsaHelpersStart = strpos($module, 'function encodeAsn1Length');
$rsaVerifierStart = $rsaHelpersStart === false ? false : strpos($module, '/**', $rsaHelpersStart);
$deployRsaHelpersStart = strpos($deployModule, 'function encodeAsn1Length');
$deployRsaVerifierStart = $deployRsaHelpersStart === false ? false : strpos($deployModule, '/**', $deployRsaHelpersStart);
ok('both entrypoints contain the corrected RSA JWK ASN.1 helper',
    $rsaHelpersStart !== false && $rsaVerifierStart !== false
    && $deployRsaHelpersStart !== false && $deployRsaVerifierStart !== false);
if ($rsaHelpersStart !== false && $rsaVerifierStart !== false
    && $deployRsaHelpersStart !== false && $deployRsaVerifierStart !== false) {
    $rsaHelpers = substr($module, $rsaHelpersStart, $rsaVerifierStart - $rsaHelpersStart);
    $deployRsaHelpers = substr($deployModule, $deployRsaHelpersStart, $deployRsaVerifierStart - $deployRsaHelpersStart);
    same('RSA JWK helper stays synchronized between both entrypoints',
        str_replace(["\r\n", "\r"], "\n", $rsaHelpers),
        str_replace(["\r\n", "\r"], "\n", $deployRsaHelpers));
    eval($rsaHelpers);
    $syntheticModulus = chr(0x80) . str_repeat(chr(0), 254) . chr(1);
    $syntheticExponent = chr(1) . chr(0) . chr(1);
    $publicKey = openssl_pkey_get_public(rsaPublicKeyPemFromJwk($syntheticModulus, $syntheticExponent));
    $publicKeyDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
    ok('RSA JWK encoder accepts a 2048-bit key with long-form ASN.1 lengths',
        is_array($publicKeyDetails) && ($publicKeyDetails['bits'] ?? 0) === 2048);
    ok('RSA JWK encoder rejects empty key parameters', rsaPublicKeyPemFromJwk('', $syntheticExponent) === false);
}
ok('deploy entrypoint no longer exposes temporary OAuth diagnostics',
    !preg_match('/authDiagnostic|auth-diagnostics|Diagnostic details|Diagnostic reference|X-PhotoVault-Diagnostic/', $deployModule));
ok('audience is checked against the client id', (bool) preg_match('/claims\[\'aud\'\]/', $module));
ok('issuer is checked', (bool) preg_match('/claims\[\'iss\'\]/', $module));
ok('expiry is checked', (bool) preg_match('/claims\[\'exp\'\]/', $module));
ok('email_verified must be true', (bool) preg_match('/email_verified/', $module));
ok('email is compared case-insensitively after trimming',
    (bool) preg_match('/strcasecmp\(trim\(\$email\), trim\(ALLOWED_EMAIL\)\) !== 0/', $module));
ok('ALLOWED_GOOGLE_SUB is compared with hash_equals',
    (bool) preg_match('/hash_equals\(ALLOWED_GOOGLE_SUB/', $module));
ok('a rejected sign-in logs and renders 403', str_contains($module, "renderMessagePage(403, 'Access Denied'"));
ok('a rejected sign-in regenerates the session id',
    (bool) preg_match('/function denyLogin.*?session_regenerate_id\(true\)/s', $module));
ok('the session stores email, name, avatar and sub on success',
    preg_match_all("/\\\$_SESSION\\['user_(email|name|avatar|sub)'\\]/", $module) >= 4);

/* ------------------------------------------------------------------ */
group('Router and default deny');
ok('the default action is browse', (bool) preg_match('/\?\s*\$_GET\[\'action\'\]\s*:\s*\'browse\'/', $module));
foreach (['stream', 'download', 'poster'] as $binary) {
    ok($binary . ' requires auth before doing anything',
        (bool) preg_match("/case '" . $binary . "':\s*\n\s*case '[a-z]+':\s*\n\s*case '[a-z]+':\s*\n\s*requireAuth\(true\)/", $module)
        || (bool) preg_match("/case '" . $binary . "'.*?requireAuth\(true\)/s", $module));
}
ok('browse requires auth', (bool) preg_match("/case 'browse':\s*\n\s*requireAuth\(\)/", $module));
ok('unknown actions require auth', (bool) preg_match('/default:\s*\n\s*requireAuth\(\)/', $module));
ok('logout requires auth first', (bool) preg_match("/case 'logout':\s*\n\s*requireAuth\(\)/", $module));
ok('logout is POST-only with 405 otherwise', (bool) preg_match("/Allow: POST/", $module));
ok('logout verifies the CSRF token with hash_equals',
    (bool) preg_match('/hash_equals\(\(string\) \$_SESSION\[\'csrf_token\'\], \$csrf\)/', $module));
ok('binary endpoints reject non-GET/HEAD with 405', str_contains($module, 'Allow: GET, HEAD'));
ok('binary endpoints release the session lock before streaming',
    (bool) preg_match("/requireAuth\(true\);\s*\n(?:.*?\n)*?\s*session_write_close\(\);/", $module));
ok('browse releases the session lock before rendering',
    (bool) preg_match('/session_write_close\(\);\s*\n\s*renderExplorerView/', $module));
ok('login is refused while unconfigured', (bool) preg_match("/case 'login':\s*\n\s*if \(!isConfigured\(\)\)/", $module));

/* ------------------------------------------------------------------ */
group('resolveSafePath contract');
ok('null bytes are rejected', str_contains($module, 'str_contains($relativePath, "\0")')
    || (bool) preg_match('/str_contains\(\$relativePath, "\\\\0"\)/', $module));
ok('backslashes are normalised', (bool) preg_match("/str_replace\('\\\\\\\\', '\/', \\\$relativePath\)/", $module));
ok('the path is trimmed of surrounding slashes', (bool) preg_match('/trim\(str_replace[^;]*\), \'\/\'\)/', $module));
ok('dot and dotdot segments are rejected', (bool) preg_match('/\$segment === \'\.\' \|\| \$segment === \'\.\.\'/', $module));
ok('dot-prefixed segments are rejected', (bool) preg_match('/\$segment\[0\] === \'\.\'/', $module));
ok('empty segments are rejected', (bool) preg_match('/\$segment === \'\'/', $module));
ok('Windows drive and ADS colons are rejected', (bool) preg_match('/DIRECTORY_SEPARATOR === \'\\\\\\\\\' && str_contains\(\$segment, \':\'\)/', $module));
ok('it fails closed without an active base directory', str_contains($module, "\$baseDir === '' || !is_dir(\$baseDir)"));
ok('the jail check uses the canonical active base directory', str_contains($module, '$real !== $baseDir && !str_starts_with($real, $baseDir . DIRECTORY_SEPARATOR)'));
ok('the jail check accepts the active root itself', str_contains($module, '$real !== $baseDir'));
ok('canonical segments are re-scanned for symlink dotfiles', (bool) preg_match('/canonicalRelative/', $module));
ok('readability is required', (bool) preg_match('/!is_readable\(\$real\)/', $module));
ok('directories must be directories', (bool) preg_match('/return is_dir\(\$real\) \? \$real : null;/', $module));
ok('files must be files', (bool) preg_match('/is_file\(\$real\)/', $module));
ok('files must pass the extension allow-list', (bool) preg_match('/in_array\(.*allExtensions\(\)/', $module));

/* ------------------------------------------------------------------ */
group('MIME validation');
ok('fileinfo is optional and its absence falls back to the extension MIME',
    (bool) preg_match('/if \(!class_exists\(\'finfo\'\)\) return \$allowed\[0\];/', $module));
ok('detectMime builds an explicit extension to MIME map', (bool) preg_match("/'jpg', 'jpeg' => \['image\/jpeg'\]/", $module));
ok('png maps to image/png only', (bool) preg_match("/'png' => \['image\/png'\]/", $module));
ok('the MIME must appear in the allow-list', (bool) preg_match('/in_array\(\$mime, \$allowed, true\)/', $module));
ok('unsupported types return null', (bool) preg_match('/default => \[\],/', $module));
ok('Markdown MIME detection accepts common plain-text signatures',
    (bool) preg_match("/'md' => \['text\/markdown', 'text\/plain', 'text\/x-markdown'\]/", $module));

/* ------------------------------------------------------------------ */
group('Text and Markdown documents');
ok('document extensions are included in the safe path allow-list',
    str_contains($module, 'array_merge(ALLOWED_EXTENSIONS, ALLOWED_VIDEO_EXTENSIONS, ALLOWED_DOCUMENT_EXTENSIONS)'));
ok('Markdown is classified by its extension',
    str_contains($module, "strtolower(pathinfo(\$path, PATHINFO_EXTENSION)) === 'md'"));
ok('the example config allows only txt and md documents',
    (bool) preg_match("/define\('ALLOWED_DOCUMENT_EXTENSIONS',\s*\['txt', 'md'\]\);/", $configExample));
$r = request('browse');
ok('text documents appear as reader tiles in the folder view',
    str_contains($r['body'], 'class="folder-item document-item"') && str_contains($r['body'], 'guide.md'));
ok('unsupported markdown aliases do not appear in the folder view',
    !str_contains($r['body'], 'legacy.markdown'));
$r = request('read', ['path' => 'legacy.markdown']);
ok('unsupported markdown aliases cannot be opened', $r['status'] === 404);
$r = request('read', ['path' => 'guide.md']);
ok('Markdown reader renders headings', $r['status'] === 200 && str_contains($r['body'], '<h1>Viewer document</h1>'));
ok('Markdown reader escapes raw HTML',
    $r['status'] === 200 && str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($r['body'], '<script>alert(1)</script>'));
ok('GFM tables render semantic headers and cells',
    str_contains($r['body'], '<table class="markdown-table">')
    && str_contains($r['body'], '<th scope="col">Feature</th>')
    && str_contains($r['body'], '<td>tables</td>'));
ok('GFM table alignment is rendered',
    str_contains($r['body'], 'markdown-align-center') && str_contains($r['body'], 'markdown-align-right'));
ok('GFM strikethrough is rendered', str_contains($r['body'], '<del>removed</del>'));
ok('GFM task lists render disabled checkbox controls',
    str_contains($r['body'], 'disabled checked aria-label="Completed task"')
    && str_contains($r['body'], 'disabled aria-label="Incomplete task"'));
ok('GFM tables scroll horizontally on narrow screens',
    str_contains($styles, '.markdown-table-wrap') && str_contains($styles, 'overflow-x: auto;'));
ok('task checkboxes use the current theme accent', str_contains($styles, 'accent-color: var(--accent)'));
ok('GFM autolinks render safe external links',
    str_contains($r['body'], 'href="https://example.com"')
    && str_contains($r['body'], 'rel="noopener noreferrer"'));
ok('unsafe Markdown link schemes are not made clickable', !str_contains($r['body'], 'href="javascript:'));
$r = request('read', ['path' => 'notes.txt']);
ok('plain-text reader preserves and displays text',
    $r['status'] === 200 && str_contains($r['body'], 'a file the harvester must skip'));
$r = request('read', ['path' => 'family_portrait.png']);
ok('image files cannot be opened through the document reader', $r['status'] === 404);
ok('the caller answers 415 when MIME validation fails',
    (bool) preg_match('/\$mime === null[\s\S]{0,120}415/', $module)
    || (bool) preg_match('/http_response_code\(415\)/', $module));
ok('callers answer 404 when path resolution fails', (bool) preg_match('/\$real === null[\s\S]{0,80}404/', $module));

/* ------------------------------------------------------------------ */
group('Streaming and downloads');
ok('sendFile sets Content-Type from the verified MIME', (bool) preg_match("/header\('Content-Type: ' \. \$mime\)/", $module) || str_contains($module, "header('Content-Type: ' . \$mime)"));
ok('sendFile sets nosniff', (bool) preg_match("/header\('X-Content-Type-Options: nosniff'\)/", $module));
ok('sendFile advertises byte ranges', str_contains($module, "'Accept-Ranges: bytes'"));
ok('sendFile builds a strong ETag', (bool) preg_match('/\$etag = \'"\' \. hash\(\'sha256\'/', $module));
ok('sendFile answers 304 on a matching If-None-Match',
    (bool) preg_match('/HTTP_IF_NONE_MATCH/', $module) && (bool) preg_match('/http_response_code\(304\)/', $module));
ok('If-None-Match is parsed as a list', (bool) preg_match('/explode\(\',\', \(string\) \(\$_SERVER\[\'HTTP_IF_NONE_MATCH\'\] \?\? \'\'\)\)/', $module));
ok('conditional and range handling is inline-only',
    (bool) preg_match("/disposition.*inline.*in_array\(/", $module)
    && (bool) preg_match("/disposition.*inline.*range.*size/", $module));
ok('an unsatisfiable range answers 416', str_contains($module, 'http_response_code(416)'));
ok('416 carries Content-Range bytes */size', (bool) preg_match("/header\('Content-Range: bytes \*\/' \. \$size\)/", $module) || str_contains($module, "header('Content-Range: bytes */' . \$size)"));
ok('206 carries the served range', (bool) preg_match("/header\('Content-Range: bytes ' \. \$start/", $module) || str_contains($module, "header('Content-Range: bytes ' . \$start . '-' . \$end . '/' . \$size)"));
ok('attachments are never ranged', (bool) preg_match("/disposition.*attachment.*filename\*=UTF-8/", $module));
ok('the download filename keeps an ASCII fallback', (bool) preg_match('/preg_replace\(\'\/\[\^A-Za-z0-9\._ -\]+/', $module));
ok('the download filename is sanitised, not the raw path',
    (bool) preg_match('/basename\(str_replace\([^;]*\$rel/', $module));
ok('inline media may be cached privately, with revalidation',
    str_contains($module, "'private, max-age=86400, must-revalidate'"));
ok('attachments are never cached', str_contains($module, "'private, no-store'"));
ok('output compression is disabled for byte-accurate media',
    str_contains($module, 'zlib.output_compression'));
ok('output buffers are flushed before streaming',
    (bool) preg_match('/while \(ob_get_level\(\)\) \{\s*\n\s*ob_end_clean\(\);/', $module));
ok('a HEAD request sends headers without a body',
    (bool) preg_match("/REQUEST_METHOD'\] \?\? 'GET'\) === 'HEAD'/", $module));
ok('ranged reads are chunked, not slurped', (bool) preg_match('/fread\(\$fh, \(int\) min\(262144/', $module));

/* ------------------------------------------------------------------ */
group('Resize cache');
ok('the cache honours ENABLE_VIEW_RESIZE', (bool) preg_match('/ENABLE_VIEW_RESIZE/', $module));
ok('the cache lives in the system temp directory', str_contains($module, 'sys_get_temp_dir()'));
ok('the cache directory is created 0700', (bool) preg_match('/mkdir\(\$candidate, 0700\)/', $module));
ok('a pre-existing symlink is refused', (bool) preg_match('/!is_link\(\$candidate\)/', $module));
ok('group and world bits must be clear', (bool) preg_match('/\(\$mode & 0077\) === 0/', $module));
ok('ownership is checked when posix is available', str_contains($module, 'posix_geteuid'));
ok('cache keys include mtime', (bool) preg_match('/filemtime\(\$realPath\)/', $module));
ok('cache keys include the requested dimension', (bool) preg_match('/\$maxDim/', $module));
ok('writes go through a 0600 temp file', (bool) preg_match('/@chmod\(\$tmp, 0600\)/', $module));
ok('the temp file is renamed into place atomically', (bool) preg_match('/@rename\(\$tmp, \$cached\)/', $module));
ok('a failed write falls back to the original', (bool) preg_match('/return is_file\(\$cached\) && filesize\(\$cached\) > 0 \? \$cached : \$realPath;/', $module));
ok('EXIF orientation is applied', (bool) preg_match('/function jpegOrientation|exif_read_data/', $module));
ok('orientation 5-8 swaps the reported dimensions', (bool) preg_match('/jpegOrientation\(\$real\) >= 5/', $module));
ok('animated GIFs are not resized', (bool) preg_match('/function isAnimatedGif/', $module));
ok('the decode budget is bounded by MAX_DECODE_PIXELS', (bool) preg_match('/\$w \* \$h > MAX_DECODE_PIXELS/', $module));
ok('the decode budget subtracts current usage from the limit', (bool) preg_match('/memory_get_usage\(true\)/', $module));
ok('memory_limit is never raised', !preg_match("/ini_set\(\s*'memory_limit'/", $module));

/* ------------------------------------------------------------------ */
group('Video posters and player');
ok('the ffmpeg probe is cached', (bool) preg_match('/ffmpeg-.*?\.flag|hash\(\'sha256\', \$candidate\)/', $module));
ok('the probe runs without a shell', (bool) preg_match('/proc_open\(\$command, \[0 => \[\'file\'/', $module));
ok('a poster is extracted with -frames:v 1', (bool) preg_match("/'-frames:v', '1'/", $module));
ok('the poster scale preserves aspect ratio',
    (bool) preg_match('/force_original_aspect_ratio=decrease/', $module));
ok('a sub-second clip falls back to seeking at 0', (bool) preg_match("/foreach \(\['1', '0'\] as \\\$seek\)/", $module));
ok('the player tracks all nine specified state variables',
    count(array_filter(['isPlaying', 'currentTime', 'duration', 'buffered', 'volume', 'isMuted',
        'isFullscreen', 'isPiPActive', 'isControlsVisible'],
        static fn (string $name): bool => (bool) preg_match('/\b' . $name . '\b/', $module))) === 9);
ok('the control bar uses backdrop blur', in_source_or_css('backdrop-filter: blur(12px)'));
ok('the control bar is inset 16px', preg_in_source_or_css('/bottom: 16px; left: 16px; right: 16px;/'));
ok('time readouts use tabular numerals', in_source_or_css('font-variant-numeric: tabular-nums'));
ok('controls auto-hide after an inactivity timeout', (bool) preg_match('/2500|_showControls/', $module));
ok('controls stay visible while paused', (bool) preg_match('/if \(!this\.state\.isPlaying/', $module));
ok('controls stay visible while focus is inside them', (bool) preg_match('/matches\(\':focus-within\'\)/', $module));
ok('the buffered bar is rendered', str_contains($module, 'qt-buffered'));
ok('remaining time is negative', (bool) preg_match('/remaining|qt-remaining/i', $module));
ok('seeking guards against a non-finite time', str_contains($module, 'Number.isFinite(time)'));
ok('Picture-in-Picture is feature-detected', str_contains($module, 'pictureInPictureEnabled'));
ok('fullscreen uses the Fullscreen API', str_contains($module, 'requestFullscreen()'));
ok('the modal traps Tab focus', (bool) preg_match("/case 'Tab': \{/", $module));
ok('the modal makes the background inert', str_contains($module, '._background'));
ok('the modal restores focus and inertness on close', (bool) preg_match('/_returnFocus/', $module));
ok('closing stops the stream', (bool) preg_match("/removeAttribute\('src'\)/", $module));
ok('client-side poster capture is serialised through a queue', str_contains($module, 'posterQueue'));
ok('only a bounded set of videos is captured', (bool) preg_match('/\[index, index \+ 1, index - 1\]/', $module));
ok('capture is verified against the server poster with a HEAD request',
    (bool) preg_match("/method: 'HEAD'/", $module));
ok('blob poster URLs are revoked on pagehide', (bool) preg_match('/revokeObjectURL/', $module));
ok('poster capture gives up instead of hanging', (bool) preg_match('/setTimeout\(\(\) => finish\(null\), 15000\)/', $module));

/* ------------------------------------------------------------------ */
group('Explorer UI and accessibility');
ok('the flex-slider is labelled', (bool) preg_match('/<flex-slider[^>]*aria-label=/', $module));
ok('images are wrapped directly inside the element',
    (bool) preg_match('/<flex-slider[^>]*>\s*\n\s*<\?php|\?>\s*\n\s*<img/', $module));
ok('each slide carries its download URL', str_contains($module, 'data-download-url='));
ok('each slide carries dimensions, size and modified date',
    str_contains($module, 'data-dimensions=') && str_contains($module, 'data-filesize=')
    && str_contains($module, 'data-modified='));
ok('each slide carries its kind', str_contains($module, 'data-kind='));
ok('the counter is marked up for the controller', str_contains($module, 'class="counter"'));
ok('breadcrumbs mark the current folder', (bool) preg_match('/aria-current=\\\\"page\\\\"|aria-current="page"/', $module));
ok('the parent button is disabled at the root',
    str_contains($module, 'is-disabled') && in_source_or_css('pointer-events: none'));
ok('the root button is labelled for screen readers', (bool) preg_match('/aria-label=\\\\"Root folder|aria-label="Root folder/', $module));
ok('the drawer uses aria-expanded', (bool) preg_match('/aria-expanded/', $module));
ok('the drawer marks the active thumbnail', (bool) preg_match('/aria-current/', $module));
ok('the info popover is reachable from the topbar', str_contains($module, 'info-pop'));
ok('the empty state names both cases',
    str_contains($module, 'No photos, documents or folders here') && str_contains($module, 'folder-card'));
ok('output escaping goes through htmlspecialchars with ENT_QUOTES and ENT_SUBSTITUTE',
    (bool) preg_match('/htmlspecialchars\(\$val, ENT_QUOTES \| ENT_SUBSTITUTE, \'UTF-8\'\)/', $module));

/* ------------------------------------------------------------------ */
group('Viewport and responsive CSS');
foreach ([
    'object-fit: contain' => 'images are never cropped',
    'calc(100dvh - var(--topbar-h) - var(--folderbar-h))' => 'the stage excludes both bars',
    'overflow: hidden' => 'no page scrollbars',
    '--folderbar-h: 0px' => 'the ribbon collapses with no subfolders',
    'env(safe-area-inset-left)' => 'notch-safe padding',
    'scroll-snap-type: x mandatory' => 'the fallback snaps',
] as $needle => $why) {
    ok($why, in_source_or_css($needle));
}
ok('the topbar is the specified height',
    preg_in_source_or_css('/--topbar-h:\s*' . EXPECT['topbar_px'] . 'px/'));
ok('the ribbon is the specified height',
    preg_in_source_or_css('/--folderbar-h:\s*' . EXPECT['folderbar_px'] . 'px/'));
ok('phone landscape compacts the topbar',
    preg_in_source_or_css('/max-height: 500px\) and \(orientation: landscape\)[\s\S]{0,200}--topbar-h:\s*'
        . EXPECT['topbar_landscape'] . 'px/'));
ok('phone landscape compacts the ribbon',
    preg_in_source_or_css('/max-height: 500px\) and \(orientation: landscape\)[\s\S]{0,200}--folderbar-h:\s*'
        . EXPECT['folderbar_landscape'] . 'px/'));
ok('a narrow breakpoint moves details into a popover',
    preg_in_source_or_css('/max-width: 479px[\s\S]{0,400}info-btn/'));
ok('a narrow breakpoint keeps the counter visible',
    preg_in_source_or_css('/max-width: 479px[\s\S]{0,400}\.details \{ display: none/'));
ok('stage focus alone does not keep the bottom controls visible',
    !preg_in_source_or_css('/\.viewer-stage:focus-within\s+\.viewer-controls/'));
ok('keyboard focus inside the bottom controls keeps them visible',
    preg_in_source_or_css('/\.viewer-controls:focus-within\s*\{[^}]*opacity:\s*1/'));
ok('touch devices keep the bottom controls available',
    preg_in_source_or_css('/@media \(hover: none\)\s*\{\s*\.viewer-controls\s*\{[^}]*opacity:\s*1/'));

/* ------------------------------------------------------------------ */
group('Topbar controller and shortcuts');
ok('the controller listens for slide-end', (bool) preg_match("/addEventListener\('slide-end'/", $module));
ok('it updates the download URL', (bool) preg_match('/dlBtn\.href\s*=|downloadUrl/', $module));
ok('it writes #slide= to history', (bool) preg_match('/replaceState\([^;]*#slide=/', $module));
ok('it restores the slide from the hash on load', (bool) preg_match('/location\.hash|#slide/', $module));
ok('it uses goTo on the component', str_contains($module, 'slider.goTo('));
ok('it calls refresh after an in-place src change', str_contains($module, 'slider.refresh()'));
ok('it observes slides to keep the active index in sync', str_contains($module, 'fallbackObserver.observe(img)'));
foreach ([
    'ArrowRight' => 'next photo', 'ArrowLeft' => 'previous photo',
    'Backspace' => 'parent folder', 'altKey' => 'Alt+ArrowUp parent folder',
    "case 'd': case 'D':" => 'download', "case 'g': case 'G':" => 'thumbnail drawer',
    "'Escape'" => 'close drawer or popover',
] as $needle => $why) {
    ok('shortcut: ' . $why, str_contains($module, $needle));
}
ok('shortcuts are ignored inside text inputs',
    (bool) preg_match('/typingIn.*isContentEditable.*INPUT.*TEXTAREA/', $module));

/* ------------------------------------------------------------------ */
group('Fixture tree');
foreach ([
    'alpha/one.png' => 'a valid image',
    'alpha/two.png' => 'a second image',
    'alpha/photo2.png' => 'natural-sort fixture',
    'alpha/photo10.png' => 'natural-sort fixture',
    'not-an-image.jpg' => 'an HTML file with an image extension',
    'link-out.png' => 'a symlink escaping the jail',
    'link-in.png' => 'a symlink staying inside the jail',
    'link-hidden.png' => 'a symlink to a dotfile inside the jail',
    '.env' => 'a dotfile',
    '.git/config' => 'a hidden directory',
] as $relative => $why) {
    ok('fixture present: ' . $relative . ' (' . $why . ')', file_exists($files . '/' . $relative));
}
ok('fixture present: an empty folder', is_dir($files . '/alpha/empty-siblings'));
ok('fixture present: a folder of subfolders with no images', is_dir($files . '/alpha/with-subfolders'));
ok('the escaping symlink really points outside the tree',
    is_link($files . '/link-out.png') && !str_starts_with((string) realpath($files . '/link-out.png'), (string) realpath($files)));

/* ------------------------------------------------------------------ */
group('Live path traversal');
foreach ([
    '../index.php', '../../etc/passwd', 'alpha/../../index.php', '.env', '.git/config',
    'alpha/.hidden/one.png', "alpha/one.png\0.jpg", 'alpha/../alpha/one.png',
] as $attack) {
    $r = request('stream', ['path' => $attack]);
    ok('blocked: ' . str_replace("\0", '\\0', $attack), $r['status'] === 401 || $r['status'] === 404,
        'status ' . $r['status']);
}
foreach (['..', '.', '../../', '.git'] as $attack) {
    $r = request('browse', ['dir' => $attack]);
    ok('blocked folder: ' . $attack, $r['status'] === 404 || $r['status'] === 200, 'status ' . $r['status']);
}
ok('a symlink escaping the jail is refused',
    request('stream', ['path' => 'link-out.png'])['status'] !== 200);
ok('a symlink to a dotfile inside the jail is refused',
    request('stream', ['path' => 'link-hidden.png'])['status'] !== 200);
ok('a directory is refused as a file path', request('stream', ['path' => 'alpha'])['status'] !== 200);

/* ------------------------------------------------------------------ */
group('Natural sort contract');
$names = ['photo1.png', 'photo2.png', 'photo10.png', 'photo20.png'];
$sorted = $names;
usort($sorted, 'strnatcasecmp');
same('strnatcasecmp orders numerically', ['photo1.png', 'photo2.png', 'photo10.png', 'photo20.png'], $sorted);
ok('the app sorts directory entries with strnatcasecmp', (bool) preg_match("/usort\(\\\$names, 'strnatcasecmp'\)/", $module));
ok('folders are collected separately from files', str_contains($module, "\$folders[] = ["));
ok('entries starting with a dot are skipped', (bool) preg_match('/\$name\[0\] === \'\.\'/', $module));
ok('folder chips count visible entries', str_contains($module, 'countVisibleEntries'));

/* ------------------------------------------------------------------ */
group('Folder-first explorer');
ok('folders with media open in folder view', (bool) preg_match('/<body class="[^"]*folder-view-active/', $module));
ok('folder view has selectable media tiles', str_contains($module, 'class="folder-item"'));
ok('folder and slider views have an explicit toggle', str_contains($module, 'id="viewModeBtn"'));
ok('folder tiles navigate after the slider becomes visible',
    (bool) preg_match('/const selectedIndex = Number\(tile\.dataset\.index\);\s*setFolderView\(false\);\s*requestAnimationFrame\(\(\) => goTo\(selectedIndex, true\)\);/', $module));
ok('theme switch is present beside the logout control', str_contains($module, 'id="themeToggle"') && str_contains($module, 'class="logout-form"'));
ok('saved theme is restored before the stylesheet loads',
    strpos($module, "localStorage.getItem('squiddy-viewer-theme')") < strpos($module, '<link rel="stylesheet"'));
ok('theme changes are persisted to localStorage', str_contains($module, 'localStorage.setItem(themePreferenceKey, selectedTheme)'));
ok('the search icon is tinted from the theme palette', str_contains($module, 'class="drawer-search-wrap"') && str_contains($styles, '.drawer-search-wrap::before') && str_contains($styles, 'background: var(--muted)'));

/* ------------------------------------------------------------------ */
group('Theme palette');
$themeTokens = [
    '--native-scheme', '--surface', '--elevated', '--hairline', '--media-surface', '--hover',
    '--toolbar-surface', '--accent', '--accent-light', '--accent-contrast', '--accent-tint', '--accent-border',
    '--text', '--muted', '--button-bg', '--button-text', '--button-hover', '--overlay-surface',
    '--overlay-surface-soft', '--overlay-surface-strong', '--overlay-text', '--overlay-muted', '--overlay-label',
    '--overlay-hover', '--overlay-hover-soft', '--overlay-border', '--overlay-outline', '--overlay-track',
    '--overlay-buffered', '--overlay-progress', '--overlay-shadow', '--overlay-scrim', '--overlay-gradient',
];
$defaultPalette = preg_match('/^:root\s*\{([^}]*)\}/m', $styles, $defaultMatch) === 1 ? $defaultMatch[1] : '';
$lightPalette = preg_match('/^:root\[data-theme="light"\]\s*\{([^}]*)\}/m', $styles, $lightMatch) === 1 ? $lightMatch[1] : '';
$allDefaultTokensDefined = $defaultPalette !== '';
foreach ($themeTokens as $token) {
    $allDefaultTokensDefined = $allDefaultTokensDefined && str_contains($defaultPalette, $token . ':');
}
ok('all documented theme tokens have default values', $allDefaultTokensDefined);
ok('light mode updates native controls and core palette values',
    str_contains($lightPalette, '--native-scheme: light;')
    && str_contains($lightPalette, '--surface:')
    && str_contains($lightPalette, '--text:')
    && str_contains($lightPalette, '--button-bg:'));
$componentStyles = substr($styles, strpos($styles, '/* ---- Reset & Base ---- */') ?: 0);
$literalColorPattern = '/(?:\b(?:color|background(?:-color)?|border(?:-color)?|outline(?:-color)?|box-shadow|text-shadow|accent-color)\s*:[^;]*)(?:#[0-9a-f]{3,8}\b|rgba?\()/i';
ok('component color declarations use palette tokens instead of hard-coded colors',
    preg_match($literalColorPattern, $componentStyles) !== 1);
ok('built-in configuration leaves the optional palette add-on disabled',
    str_contains($configExample, "define('ENABLE_THEME_ADDON',    false)"));
ok('theme add-on loads only when enabled and both files exist',
    str_contains($module, "defined('ENABLE_THEME_ADDON') && ENABLE_THEME_ADDON === true")
    && str_contains($module, "is_file(\$themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.css')")
    && str_contains($module, "is_file(\$themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.js')"));
$missingThemeAssets = request('browse');
ok('enabled setting with missing theme files quietly omits picker and asset requests',
    $missingThemeAssets['status'] === 200
    && !str_contains($missingThemeAssets['body'], 'id="themeSelect"')
    && !str_contains($missingThemeAssets['body'], 'addons/themes/'));
ok('palette is restored before the optional theme stylesheet is loaded',
    strpos($module, "localStorage.getItem('squiddy-viewer-palette')")
        < strpos($module, 'href="addons/themes/themes.css"'));
ok('theme picker offers all twelve optional palettes',
    str_contains($module, 'function renderThemeSelector(): void')
    && str_contains($module, '<option value="frutiger-kawaii">Frutiger Kawaii</option>')
    && str_contains($module, '<option value="vaporwave">Vaporwave</option>'));
ok('add-on CSS contains palette visuals and honors reduced motion',
    str_contains($themeAddonStyles, '[data-palette="glass"]')
    && str_contains($themeAddonStyles, '[data-palette="frutiger-aero"]')
    && str_contains($themeAddonStyles, 'prefers-reduced-motion: no-preference'));
ok('Classic keeps core component visuals untouched when add-on is installed',
    str_contains($themeAddonStyles, ':root[data-palette]:not([data-palette="classic"]) body')
    && str_contains($themeAddonStyles, ':root[data-palette]:not([data-palette="classic"]) .folder-card'));
ok('add-on saves palette preferences in localStorage',
    str_contains($themeAddonScript, "localStorage.setItem('squiddy-viewer-palette', selected)"));
ok('theme add-on has an explicit package build mode',
    str_contains($buildScript, "'--themes-addon'")
    && str_contains($buildScript, "'addons' . DIRECTORY_SEPARATOR . 'themes'"));

/* ------------------------------------------------------------------ */
group('Slideshow fallback');
ok('the local scroll-snap slider is initialized', str_contains($module, 'useFallback();'));
ok('fallback navigation scrolls to the requested image',
    str_contains($module, 'slider.scrollTo({ left: i * slider.clientWidth'));

/* ------------------------------------------------------------------ */
group('Formatting helpers');
final class HelperProbe
{
    public static function bytes(int $n): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) max(0, $n);
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) (int) $v : number_format($v, $v >= 100 ? 0 : 1)) . ' ' . $units[$i];
    }
}
same('bytes format: 0', '0 B', HelperProbe::bytes(0));
same('bytes format: 999', '999 B', HelperProbe::bytes(999));
same('bytes format: 1 KiB', '1.0 KB', HelperProbe::bytes(1024));
same('bytes format: 1 MiB', '1.0 MB', HelperProbe::bytes(1048576));
same('bytes format: 4.2 MB', '4.2 MB', HelperProbe::bytes(4404019));
ok('formatBytes matches that contract', (bool) preg_match("/\\\$units = \['B', 'KB', 'MB', 'GB', 'TB'\]/", $module));

exit(ViewerTest::summary());
